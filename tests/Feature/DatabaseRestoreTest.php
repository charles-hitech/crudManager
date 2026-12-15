<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\BackupManager;
use Modules\Settings\Services\BackupRemote;
use Modules\Settings\Services\DatabaseRestorer;
use Modules\Settings\Services\SchemaChangeException;
use Modules\Settings\Services\SqlStatementReader;
use Tests\TestCase;

/**
 * Restores only ever run against a throw-away scratch database created by the test itself, never against the dev database.
 */
class DatabaseRestoreTest extends TestCase
{
    private ?string $scratch = null;

    protected function tearDown(): void
    {
        BackupRemote::$diskResolver = null;
        if ($this->scratch) {
            DB::purge('zz_scratch');
            DB::statement('DROP DATABASE IF EXISTS `'.$this->scratch.'`');
        }
        parent::tearDown();
    }

    private function scratch(): Connection
    {
        $name = 'zz_restore_'.substr(md5((string) microtime(true)), 0, 8);
        try {
            DB::statement("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
        } catch (\Throwable $e) {
            $this->markTestSkipped('This MySQL user cannot create a scratch database: '.$e->getMessage());
        }
        $this->scratch = $name;
        config(['database.connections.zz_scratch' => array_merge(config('database.connections.'.config('database.default')), ['database' => $name])]);
        DB::purge('zz_scratch');

        return DB::connection('zz_scratch');
    }

    public function test_reader_splits_only_on_real_statement_ends(): void
    {
        $sql = "-- header; not a statement\nSET NAMES utf8mb4;\n/*!40101 SET x=1 */;\nINSERT INTO `t` (`a`) VALUES ('semi;colon\nnew line -- not a comment', 'it''s', 'back\\'slash;', `x;y`);\n"
            ."# hash comment;\nDROP TABLE IF EXISTS `t`;\nINSERT INTO `t` (`a`) VALUES (0x3b3b)";
        $st = SqlStatementReader::fromString($sql);

        $this->assertCount(4, $st);
        $this->assertSame('SET NAMES utf8mb4', $st[0]);
        $this->assertStringContainsString("'semi;colon\nnew line -- not a comment'", $st[1]);
        $this->assertStringContainsString("'it''s'", $st[1]);
        $this->assertStringContainsString("'back\\'slash;'", $st[1]);
        $this->assertSame('DROP TABLE IF EXISTS `t`', $st[2]);
        $this->assertSame('INSERT INTO `t` (`a`) VALUES (0x3b3b)', $st[3]);
    }

    public function test_reader_gives_the_same_result_from_files_gzip_and_single_bytes(): void
    {
        $sql = "SET NAMES utf8mb4;\nINSERT INTO `t` (`a`) VALUES ('a;\\'b''c -- d'),('x');\n-- c\nDROP TABLE IF EXISTS `t`;\n";
        $want = SqlStatementReader::fromString($sql);

        $dir = sys_get_temp_dir().'/zzrd_'.uniqid();
        mkdir($dir);
        file_put_contents("$dir/a.sql", $sql);
        $h = gzopen("$dir/a.sql.gz", 'wb');
        gzwrite($h, $sql);
        gzclose($h);

        $this->assertSame($want, iterator_to_array(SqlStatementReader::statements("$dir/a.sql"), false));
        $this->assertSame($want, iterator_to_array(SqlStatementReader::statements("$dir/a.sql.gz"), false));

        $ref = new \ReflectionMethod(SqlStatementReader::class, 'parse');
        $ref->setAccessible(true);
        $i = 0;
        $bytes = str_split($sql);
        $this->assertSame($want, iterator_to_array($ref->invoke(null, function () use (&$i, $bytes) {
            return $bytes[$i++] ?? null;
        }), false));

        @unlink("$dir/a.sql");
        @unlink("$dir/a.sql.gz");
        @rmdir($dir);
    }

    public function test_only_statements_the_dumper_writes_are_allowed(): void
    {
        foreach (['DROP TABLE IF EXISTS `a`', 'CREATE TABLE `a` (id int)', 'CREATE TABLE IF NOT EXISTS `a` (id int)', 'INSERT INTO `a` (`id`) VALUES (1)', 'SET FOREIGN_KEY_CHECKS=0', 'SET NAMES utf8mb4', 'CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `v` AS select 1'] as $ok) {
            $this->assertTrue(DatabaseRestorer::allowed($ok), $ok);
        }
        foreach (['DROP DATABASE x', 'GRANT ALL ON *.* TO x', 'DELETE FROM users', 'UPDATE users SET a=1', 'SET GLOBAL x=1', 'CREATE USER a', 'TRUNCATE users', 'DROP TABLE a', 'ALTER TABLE a ADD b int'] as $bad) {
            $this->assertFalse(DatabaseRestorer::allowed($bad), $bad);
        }
        $this->assertSame('users', DatabaseRestorer::tableOf('INSERT INTO `users` (`a`) VALUES (1)'));
        $this->assertSame('v', DatabaseRestorer::tableOf('CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `v` AS select 1'));
        $this->assertSame('sessions', DatabaseRestorer::tableOf('CREATE TABLE IF NOT EXISTS `sessions` (id int)'));
    }

    public function test_restore_brings_the_data_back_makes_a_pre_restore_backup_and_refuses_damaged_files(): void
    {
        $conn = $this->scratch();
        Storage::fake('local');

        $conn->statement('CREATE TABLE `items` (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40), bin BLOB NULL, note TEXT NULL)');
        $conn->statement('CREATE TABLE `kept_out` (id INT PRIMARY KEY, v VARCHAR(10))');
        $conn->table('items')->insert([
            ['name' => "O'Brien; DROP", 'bin' => "\xFF\x00\xFE", 'note' => "a;\nb -- c"],
            ['name' => 'Zoë', 'bin' => null, 'note' => null],
        ]);
        $conn->table('kept_out')->insert(['id' => 1, 'v' => 'live']);

        $b = BackupManager::backup($conn, 'central', null, 'manual', 'tester', ['kept_out']);
        $this->assertTrue($b['ok'], (string) $b['error']);

        $conn->table('items')->where('id', 1)->update(['name' => 'changed']);
        $conn->table('items')->insert(['name' => 'extra']);
        $conn->table('kept_out')->where('id', 1)->update(['v' => 'newer']);
        $this->assertSame(3, $conn->table('items')->count());

        $info = DatabaseRestorer::inspect($b['file'], $conn);
        $this->assertTrue($info['same_database']);
        $this->assertTrue($info['checksum_verified']);
        $this->assertSame($this->scratch, $info['target_database']);

        $r = DatabaseRestorer::restore($b['file'], 'tester', $conn);
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertNotEmpty($r['pre_restore']);
        $this->assertNotNull(BackupManager::resolve($r['pre_restore']), 'pre-restore backup exists');

        $this->assertSame(2, $conn->table('items')->count());
        $row = $conn->table('items')->where('id', 1)->first();
        $this->assertSame("O'Brien; DROP", $row->name);
        $this->assertSame("\xFF\x00\xFE", $row->bin);
        $this->assertSame("a;\nb -- c", $row->note);
        $this->assertSame('newer', $conn->table('kept_out')->value('v'), 'a table whose rows were left out is not emptied by a restore');
        $this->assertSame('done', DatabaseRestorer::progress()['state']);

        // a changed file no longer matches its checksum and nothing runs
        file_put_contents((string) BackupManager::resolve($b['file']), gzencode("-- Database backup of x\nDROP TABLE IF EXISTS `items`;\n"));
        try {
            DatabaseRestorer::inspect($b['file'], $conn);
            $this->fail('A damaged backup must be refused.');
        } catch (SchemaChangeException $e) {
            $this->assertStringContainsString('checksum', $e->getMessage());
        }
        $this->assertFalse(DatabaseRestorer::restore($b['file'], null, $conn)['ok']);
        $this->assertSame(2, $conn->table('items')->count());
    }

    public function test_a_file_with_foreign_statements_is_rejected_before_anything_runs(): void
    {
        $conn = $this->scratch();
        Storage::fake('local');
        Storage::disk('local')->put('backups/central/db_20250101_000000.sql', "-- Database backup of x\nSET NAMES utf8mb4;\nCREATE TABLE `late` (id int);\nDELETE FROM users;\n");

        $res = DatabaseRestorer::restore('central/db_20250101_000000.sql', null, $conn);

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('Statement 3', $res['message']);
        $this->assertSame(0, $conn->table('information_schema.TABLES')->where('TABLE_SCHEMA', $this->scratch)->count(), 'the CREATE before it never ran');
    }

    public function test_remote_copy_push_list_pull_prune_and_failure_never_breaks_the_local_backup(): void
    {
        Storage::fake('local');
        Storage::fake('remote');
        BackupRemote::$diskResolver = fn () => Storage::disk('remote');
        $body = "-- Database backup of x\nSET NAMES utf8mb4;\n";
        Storage::disk('local')->put('backups/central/db_20250101_000001.sql', $body);
        Storage::disk('local')->put('backups/central/db_20250101_000001.sql.json', json_encode(['database' => 'x', 'sha256' => hash('sha256', $body)]));

        $r = BackupRemote::push('central/db_20250101_000001.sql');
        $this->assertTrue($r['ok'], $r['message']);
        $this->assertTrue(Storage::disk('remote')->exists('central/db_20250101_000001.sql'));
        $this->assertTrue(Storage::disk('remote')->exists('central/db_20250101_000001.sql.json'));
        $this->assertTrue(BackupManager::list()[0]['remote']['ok']);
        $this->assertSame([], BackupRemote::pushPending(), 'nothing pending after the push');

        $list = BackupRemote::list();
        $this->assertSame('central/db_20250101_000001.sql', $list[0]['file']);
        $this->assertTrue($list[0]['local']);

        BackupManager::delete('central/db_20250101_000001.sql');
        $this->assertNull(BackupManager::resolve('central/db_20250101_000001.sql'));
        $p = BackupRemote::pull('central/db_20250101_000001.sql');
        $this->assertTrue($p['ok'], $p['message']);
        $this->assertNotNull(BackupManager::resolve('central/db_20250101_000001.sql'));
        $this->assertFalse(BackupRemote::pull('../x.sql')['ok']);
        $this->assertFalse(BackupRemote::delete('../.env'));

        foreach (['20250102_000000', '20250103_000000', '20250104_000000'] as $s) {
            Storage::disk('remote')->put("central/db_$s.sql", 'x');
        }
        $orig = ['backup_remote_keep_count' => AppSetting::get('backup_remote_keep_count'), 'backup_remote_keep_days' => AppSetting::get('backup_remote_keep_days')];
        $this->beforeApplicationDestroyed(fn () => AppSetting::setMany($orig));
        AppSetting::setMany(['backup_remote_keep_count' => '2', 'backup_remote_keep_days' => '0']);
        $this->assertSame(2, BackupRemote::prune());
        $this->assertTrue(Storage::disk('remote')->exists('central/db_20250104_000000.sql'));

        BackupRemote::$diskResolver = function () {
            throw new \RuntimeException('connection refused');
        };
        $bad = BackupRemote::push('central/db_20250101_000001.sql');
        $this->assertFalse($bad['ok']);
        $this->assertStringContainsString('connection refused', $bad['message']);
        $this->assertNotNull(BackupManager::resolve('central/db_20250101_000001.sql'), 'the local backup stays');
        $this->assertFalse(BackupManager::list()[0]['remote']['ok']);
    }

    public function test_remote_secrets_are_encrypted_and_never_returned(): void
    {
        $this->beforeApplicationDestroyed(function () {
            BackupRemote::save(['enabled' => false, 'driver' => 'sftp', 'host' => '', 'port' => 22, 'username' => '', 'root' => '/backups', 'clear_secrets' => true]);
        });
        BackupRemote::save(['enabled' => false, 'driver' => 'sftp', 'host' => 'backup.example.test', 'port' => 22, 'username' => 'bk', 'root' => '../etc/backups', 'password' => 'S3cret-pass', 'key' => '']);

        $s = BackupRemote::settings();
        $this->assertTrue($s['password_set']);
        $this->assertFalse($s['key_set']);
        $this->assertStringNotContainsString('S3cret-pass', json_encode($s));
        $this->assertSame('/etc/backups', $s['root'], 'no path climbing');
        $this->assertSame('backup.example.test', $s['host'], 'host is shown decrypted to the admin form');
        $this->assertSame('bk', $s['username']);
        $this->assertStringNotContainsString('backup.example.test', (string) AppSetting::get('backup_remote_host'), 'host is encrypted at rest');
        $this->assertNotSame('bk', AppSetting::get('backup_remote_username'), 'username is encrypted at rest');
        $this->assertStringNotContainsString('S3cret-pass', (string) AppSetting::get('backup_remote_password'));

        // a host saved in plain text before encryption still reads
        AppSetting::setMany(['backup_remote_host' => 'legacy.example.test']);
        $this->assertSame('legacy.example.test', BackupRemote::settings()['host']);
        $this->assertSame('S3cret-pass', AppSetting::getSecret('backup_remote_password'));

        BackupRemote::save(['enabled' => false, 'driver' => 'sftp', 'host' => 'backup.example.test', 'port' => 22, 'username' => 'bk', 'root' => '/backups', 'password' => '']);
        $this->assertSame('S3cret-pass', AppSetting::getSecret('backup_remote_password'), 'an empty password keeps the saved one');
    }

    public function test_restore_and_remote_endpoints_need_a_logged_in_super_admin(): void
    {
        foreach (['restore/inspect', 'restore', 'remote/settings', 'remote/test', 'remote/push', 'remote/pull', 'remote/delete'] as $u) {
            $this->postJson("/settings/system-monitor/migrate/schema/backup/$u", [])->assertStatus(401);
        }
        $this->getJson('/settings/system-monitor/migrate/schema/backup/restore/status')->assertStatus(401);
        $this->getJson('/settings/system-monitor/migrate/schema/backup/remote/list')->assertStatus(401);
    }
}
