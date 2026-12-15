<?php

namespace Tests\Unit;

use Modules\Settings\Services\GithubNewFileLink as L;
use Modules\Settings\Services\SchemaChangeGenerator as G;
use PHPUnit\Framework\TestCase;

class GithubNewFileLinkTest extends TestCase
{
    private const REPO = 'HiTechValley/erplyToShopifyIntegration';

    public function test_url_shape_and_round_trip_of_the_content(): void
    {
        $php = "<?php\n\nreturn new class { public function up(): void { \$x = 'a&b=c d/é#?%'; } };\n";
        $r = L::make(self::REPO, 'staging', 'database/migrations/2026_12_09_140000_ui_add_x.php', $php);

        $this->assertStringStartsWith('https://github.com/'.self::REPO.'/new/staging?filename=', $r['url']);
        $this->assertFalse($r['too_long']);

        parse_str((string) parse_url($r['url'], PHP_URL_QUERY), $q);
        $this->assertSame('database/migrations/2026_12_09_140000_ui_add_x.php', $q['filename']);
        $this->assertSame($php, $q['value']); // exactly the bytes that were generated
    }

    public function test_a_generated_migration_survives_the_link_and_is_valid_php(): void
    {
        $schema = ['columns' => ['id' => ['type' => 'bigint unsigned', 'nullable' => false, 'default' => null, 'extra' => 'auto_increment', 'comment' => '']],
            'indexes' => ['PRIMARY' => ['columns' => ['id'], 'unique' => true, 'primary' => true]], 'fk_columns' => [], 'rows' => 1];
        $built = G::build(['operation' => 'add_column', 'table' => 'warehouses', 'column' => 'notes', 'type' => 'varchar', 'length' => 100, 'nullable' => true, 'comment' => "it's a note"], $schema, 'tester', '2026_12_09_140000');

        $r = L::make(self::REPO, 'live', 'database/migrations/x.php', $built['php']);
        parse_str((string) parse_url($r['url'], PHP_URL_QUERY), $q);
        $this->assertSame($built['php'], $q['value']);

        $tmp = tempnam(sys_get_temp_dir(), 'mig').'.php';
        file_put_contents($tmp, $q['value']);
        exec('php -l '.escapeshellarg($tmp), $out, $code);
        @unlink($tmp);
        $this->assertSame(0, $code, implode("\n", $out));
    }

    public function test_branch_with_a_slash_keeps_the_slash(): void
    {
        $r = L::make(self::REPO, 'feature/schema-x', 'database/migrations/a.php', 'x');
        $this->assertStringContainsString('/new/feature/schema-x?filename=', $r['url']);
    }

    public function test_long_content_is_flagged(): void
    {
        $this->assertTrue(L::make(self::REPO, 'staging', 'database/migrations/a.php', str_repeat('x', 9000))['too_long']);
    }

    /** @dataProvider bad */
    public function test_unplain_values_are_rejected(string $repo, string $branch, string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        L::make($repo, $branch, $path, 'x');
    }

    public static function bad(): array
    {
        $ok = [self::REPO, 'staging', 'database/migrations/a.php'];

        return [
            'repo with scheme' => ['https://evil.test/x', $ok[1], $ok[2]],
            'repo one part' => ['onlyname', $ok[1], $ok[2]],
            'branch with query' => [$ok[0], 'staging?x=1', $ok[2]],
            'branch dotdot' => [$ok[0], 'a/../b', $ok[2]],
            'branch trailing slash' => [$ok[0], 'staging/', $ok[2]],
            'path dotdot' => [$ok[0], $ok[1], 'database/../.env'],
            'path absolute' => [$ok[0], $ok[1], '/etc/passwd'],
            'path with space' => [$ok[0], $ok[1], 'database/a b.php'],
        ];
    }
}
