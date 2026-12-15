<?php

namespace Tests\Unit;

use Modules\Settings\Services\SchemaInspector;
use PHPUnit\Framework\TestCase;

class UiCreatedTablesTest extends TestCase
{
    public function test_tables_created_from_the_ui_are_found_by_their_migration_file_name(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'uitables_'.uniqid();
        mkdir($dir);
        foreach ([
            '2026_12_09_100000_ui_create_table_ui_demo_items.php',
            '2026_12_09_110000_ui_create_table_notes2.php',
            '2026_12_09_120000_ui_add_notes_to_warehouses.php',   // not a create
            '2026_12_09_130000_ui_create_table_Bad-Name.php',      // not a valid table name
            '2026_12_09_140000_create_table_other.php',           // not made by the UI
        ] as $f) {
            touch($dir.DIRECTORY_SEPARATOR.$f);
        }

        $found = SchemaInspector::uiCreatedTables($dir);
        sort($found);
        $this->assertSame(['notes2', 'ui_demo_items'], $found);

        array_map('unlink', glob($dir.DIRECTORY_SEPARATOR.'*'));
        rmdir($dir);
    }
}
