<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\BackupManager;
use Modules\Settings\Services\DatabaseDumper;
use Tests\TestCase;

class DatabaseBackupTest extends TestCase
{
    private string $t;

    private string $v;

    protected function setUp(): void
    {
        parent::setUp();
        $this->t = 'zz_bk_'.substr(md5((string) microtime(true)), 0, 8);
        $this->v = $this->t.'_v';
    }

    protected function tearDown(): void
    {
        DB::statement("DROP VIEW IF EXISTS `{$this->v}`");
        DB::statement("DROP TABLE IF EXISTS `{$this->t}`");
        parent::tearDown();
    }

    /** Dump only the test objects: every other table keeps its structure but no rows. */
    private function dump(): string
    {
        $skip = array_values(array_diff(DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->pluck('TABLE_NAME')->map(fn ($x) => strtolower((string) $x))->all(), [$this->t, $this->v]));
        $buf = '';
        DatabaseDumper::dump(DB::connection(), function (string $c) use (&$buf) {
            $buf .= $c;
        }, ['skip_data' => $skip]);

        return $buf;
    }

    public function test_dump_is_restore_safe_and_does_not_mask_anything(): void
    {
        DB::statement("CREATE TABLE `{$this->t}` (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(40), password VARCHAR(80), blob_col BLOB NULL, note TEXT NULL)");
        DB::table($this->t)->insert([
            ['name' => "O'Brien", 'password' => '$2y$secret-hash', 'blob_col' => "\xFF\x00\xFE", 'note' => null],
            ['name' => 'Zoë', 'password' => 'eyJpdiI6ciphertext', 'blob_col' => null, 'note' => "line1\nline2"],
        ]);
        DB::statement("CREATE VIEW `{$this->v}` AS SELECT id, name FROM `{$this->t}`");

        $sql = $this->dump();

        $this->assertStringContainsString('SET FOREIGN_KEY_CHECKS=0;', $sql);
        $this->assertStringContainsString("DROP TABLE IF EXISTS `{$this->t}`;", $sql);
        $this->assertStringContainsString("CREATE TABLE `{$this->t}`", $sql);
        $this->assertStringContainsString('$2y$secret-hash', $sql, 'password hashes must be kept in a backup');
        $this->assertStringContainsString('eyJpdiI6ciphertext', $sql);
        $this->assertStringContainsString('0xff00fe', strtolower($sql));
        $this->assertStringContainsString("DROP VIEW IF EXISTS `{$this->v}`;", $sql);
        $this->assertStringNotContainsString('DEFINER=', explode("DROP VIEW IF EXISTS `{$this->v}`;", $sql)[1]);

        // Restore it: wipe the table and the view, replay the table's part and compare.
        DB::statement("DROP VIEW `{$this->v}`");
        DB::statement("DROP TABLE `{$this->t}`");
        $start = strpos($sql, "-- Table `{$this->t}`");
        $end = strpos($sql, '-- View', $start) ?: strlen($sql);
        DB::connection()->getPdo()->exec(substr($sql, $start, $end - $start));

        $this->assertSame(2, DB::table($this->t)->count());
        $row = DB::table($this->t)->where('id', 1)->first();
        $this->assertSame("O'Brien", $row->name);
        $this->assertSame('$2y$secret-hash', $row->password);
        $this->assertSame("\xFF\x00\xFE", $row->blob_col);
        $this->assertSame("line1\nline2", DB::table($this->t)->where('id', 2)->value('note'));
    }

    public function test_skipped_tables_keep_structure_but_no_rows(): void
    {
        DB::statement("CREATE TABLE `{$this->t}` (id INT PRIMARY KEY, a VARCHAR(10))");
        DB::table($this->t)->insert([['id' => 1, 'a' => 'x']]);

        $buf = '';
        $stats = DatabaseDumper::dump(DB::connection(), function (string $c) use (&$buf) {
            $buf .= $c;
        }, ['skip_data' => [$this->t, ...array_diff(DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->pluck('TABLE_NAME')->all(), [$this->t])]]);

        $this->assertStringContainsString("CREATE TABLE IF NOT EXISTS `{$this->t}`", $buf);
        $this->assertStringNotContainsString("DROP TABLE IF EXISTS `{$this->t}`", $buf, 'a table whose rows are left out is never dropped');
        $this->assertStringNotContainsString("INSERT INTO `{$this->t}`", $buf);
        $this->assertGreaterThan(0, $stats['tables']);
    }

    public function test_backup_names_are_checked_and_retention_keeps_the_newest(): void
    {
        Storage::fake('local');
        $d = Storage::disk('local');
        // This suite shares the dev database: put the real retention settings back afterwards.
        $orig = ['backup_keep_count' => AppSetting::get('backup_keep_count'), 'backup_keep_days' => AppSetting::get('backup_keep_days')];
        $this->beforeApplicationDestroyed(fn () => AppSetting::setMany($orig));
        foreach (['../.env', 'central/../../x.sql', 'central/db_1.sql', 'central/db_20250101_000000.sql', 'other/db_20250101_000000.sql'] as $bad) {
            $this->assertNull(BackupManager::resolve($bad), $bad);
        }

        // 5 backups, the oldest 3 older than a month.
        foreach ([1, 2, 3, 40, 50] as $daysAgo) {
            $stamp = now()->subDays($daysAgo)->format('Ymd_His');
            $d->put("backups/central/db_$stamp.sql", '-- x');
        }
        $d->put('backups/central/db_20990101_000000.sql.part', 'half');

        AppSetting::setMany(['backup_keep_count' => '4', 'backup_keep_days' => '30']);
        $this->assertCount(5, BackupManager::list('central'), '.part files are not backups');

        $removed = BackupManager::prune('central');
        // index 4 (50 days) is beyond keep 4 AND older than 30 days; index 3 (40 days) is older than 30 days.
        $this->assertSame(2, $removed);
        $left = BackupManager::list('central');
        $this->assertCount(3, $left);
        $this->assertNotNull(BackupManager::resolve($left[0]['file']));

        // Even absurd settings never delete the newest backup.
        AppSetting::setMany(['backup_keep_count' => '0', 'backup_keep_days' => '1']);
        BackupManager::prune('central');
        $this->assertCount(1, BackupManager::list('central'));

        $this->assertTrue(BackupManager::delete($left[0]['file']));
        $this->assertFalse(BackupManager::delete($left[0]['file']));
    }

    public function test_backup_endpoints_need_a_super_admin(): void
    {
        $this->getJson('/settings/system-monitor/migrate/schema/backup')->assertStatus(401);
    }
}
