<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Cache;
use Modules\Settings\Models\AppSetting;
use Modules\Settings\Services\UiMigrator;
use Tests\TestCase;

class UiMigratorTest extends TestCase
{
    /**
     * The migrate switch is stored in app_settings and read through a cache. Give every test its own settings
     * (the test cache is in memory) so the real dev database, where an admin may have the switch on right now,
     * can never leak into the result.
     */
    private function settings(array $values): void
    {
        AppSetting::flushMemo();
        Cache::put('app_settings.all.'.AppSetting::companyId(), $values);
    }

    protected function tearDown(): void
    {
        AppSetting::flushMemo();
        Cache::forget('app_settings.all.'.AppSetting::companyId());
        parent::tearDown();
    }

    public function test_feature_is_off_by_default(): void
    {
        $this->settings([]);

        $this->assertFalse(UiMigrator::enabled());
        $this->assertNull(UiMigrator::until());
    }

    public function test_switch_is_on_only_until_the_stored_time(): void
    {
        $this->settings(['ui_migrate_until' => now()->addMinutes(10)->toIso8601String()]);
        $this->assertTrue(UiMigrator::enabled());
        $this->assertNotNull(UiMigrator::until());
        $this->assertFalse(UiMigrator::toolsEnabled(), 'the Database tools lock is separate');

        $this->settings(['ui_migrate_until' => now()->subMinute()->toIso8601String()]);
        $this->assertFalse(UiMigrator::enabled());

        $this->settings(['ui_migrate_until' => 'not a date']);
        $this->assertFalse(UiMigrator::enabled());
    }

    public function test_both_locks_are_locked_by_default_and_independent(): void
    {
        $this->settings([]);
        $this->assertFalse(UiMigrator::enabled());
        $this->assertFalse(UiMigrator::toolsEnabled());

        $this->settings(['db_lock_tools_until' => now()->addMinutes(10)->toIso8601String()]);
        $this->assertTrue(UiMigrator::toolsEnabled());
        $this->assertFalse(UiMigrator::enabled());
    }

    public function test_each_lock_has_its_own_minutes_clamped_to_1_120(): void
    {
        $this->settings([]);
        $this->assertSame([10, 10], [UiMigrator::minutes('migrations'), UiMigrator::minutes('tools')]);
        $this->settings(['migrations_auto_off_minutes' => '5', 'db_tools_auto_lock_minutes' => '999']);
        $this->assertSame([5, 120], [UiMigrator::minutes('migrations'), UiMigrator::minutes('tools')]);
        $this->assertSame(5, UiMigrator::state()['minutes'], 'the legacy field is the Migrations lock');
        $this->assertSame(['migrations', 'tools'], array_keys(UiMigrator::state()['locks']));
    }
    public function test_an_unknown_lock_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        UiMigrator::effective('nope');
    }
    public function test_adding_a_column_or_index_is_not_destructive(): void
    {
        $src = <<<'PHP'
        return new class extends Migration {
            public function up(): void {
                Schema::table('erply_brands', function (Blueprint $t) {
                    $t->string('note')->nullable();
                    $t->index('erply_brand_name');
                });
            }
            public function down(): void {
                Schema::table('erply_brands', fn ($t) => $t->dropColumn('note'));
            }
        };
        PHP;

        $this->assertFalse(UiMigrator::isDestructive($src));
    }

    public function test_drop_rename_change_truncate_are_flagged(): void
    {
        foreach ([
            '$t->dropColumn("x");',
            'Schema::dropIfExists("x");',
            'Schema::rename("a", "b");',
            '$t->string("x", 100)->change();',
            '$t->renameColumn("a", "b");',
            'DB::table("x")->truncate();',
            "DB::statement('DROP INDEX i ON t');",
            "DB::statement('ALTER TABLE t DROP COLUMN c');",
            'DB::table("x")->where("a", 1)->delete();',
        ] as $line) {
            $src = "public function up(): void { {$line} } public function down(): void {}";
            $this->assertTrue(UiMigrator::isDestructive($src), "should flag: {$line}");
        }
    }
}
