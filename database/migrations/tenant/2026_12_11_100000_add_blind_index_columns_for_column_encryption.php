<?php

use App\Support\ColumnCrypt;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Settings > Data Protection: the columns an admin may encrypt (ColumnCrypt::CATALOG) must be able to hold ciphertext
 * (TEXT) and get indexed blind-index hash columns (`<col>_bidx`, `<col>_bidx_dom`, `<col>_bidx_l4`) so search keeps working.
 * Nothing is encrypted here; that is the Data Protection tab / `php artisan data:encrypt`. Safe to repeat.
 * Same file lives in database/migrations/tenant.
 */
return new class extends Migration
{
    public function up(): void
    {
        $name = $this->getConnection();
        $schema = Schema::connection($name);
        $db = DB::connection($name);

        foreach (ColumnCrypt::CATALOG as $table => $columns) {
            if (! $schema->hasTable($table)) {
                continue;
            }
            foreach (array_keys($columns) as $column) {
                if (! $schema->hasColumn($table, $column)) {
                    continue;
                }
                // The old index on a column that becomes TEXT cannot stay (the hash column carries the search now).
                foreach ($db->select('SHOW INDEX FROM `'.$table.'` WHERE Column_name = ?', [$column]) as $idx) {
                    if ($idx->Key_name !== 'PRIMARY' && (int) $idx->Non_unique === 1) {
                        $db->statement('ALTER TABLE `'.$table.'` DROP INDEX `'.$idx->Key_name.'`');
                    }
                }
                $type = strtolower((string) ($db->selectOne('SELECT DATA_TYPE t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $column])->t ?? ''));
                if ($type !== 'text') {
                    $db->statement('ALTER TABLE `'.$table.'` MODIFY `'.$column.'` TEXT NULL');
                }
                foreach (ColumnCrypt::hashColumns($table, $column) as $hash) {
                    if (! $schema->hasColumn($table, $hash)) {
                        $schema->table($table, fn ($t) => $t->string($hash, 64)->nullable()->index('idx_'.substr($table, 0, 20).'_'.substr($hash, 0, 30)));
                    }
                }
            }
        }
    }

    public function down(): void {}
};
