<?php

namespace Modules\Settings\Console\Commands;

use App\Support\ColumnCrypt;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Modules\Settings\Services\ColumnEncryptor;

class EncryptColumnsCommand extends Command
{
    protected $signature = 'data:encrypt
        {--table= : Only this table}
        {--column= : Only this column (needs --table)}
        {--decrypt : Turn encrypted values back into plain text}
        {--dry-run : Only count what would change}
        {--status : Show how many values are plain / encrypted and stop}';

    protected $description = 'Encrypt (or decrypt) the stored values of the columns chosen in Settings > Data Protection';

    public function handle(): int
    {
        if (! config('app.key')) {
            $this->error('APP_KEY is not set: encrypted data could never be read again. Run php artisan key:generate first.');

            return self::FAILURE;
        }
        $pairs = $this->pairs();
        if (! $pairs) {
            $this->warn('No columns selected. Tick columns in Settings > Data Protection first (or pass --table and --column).');

            return self::SUCCESS;
        }

        if ($this->option('status')) {
            $this->table(['Table', 'Column', 'Total', 'Plain', 'Encrypted', 'Empty'], array_map(fn ($r) => [$r['table'], $r['column'], $r['total'], $r['plain'], $r['encrypted'], $r['empty']], ColumnEncryptor::overview($pairs)));

            return self::SUCCESS;
        }

        $decrypt = (bool) $this->option('decrypt');
        $dry = (bool) $this->option('dry-run');
        $failed = false;
        foreach (ColumnEncryptor::targets() as $target) {
            $this->info($target['label']);
            $target['run'](function (Connection $db) use ($pairs, $decrypt, $dry, &$failed) {
                foreach ($pairs as [$table, $column]) {
                    try {
                        $r = ColumnEncryptor::convert($db, $table, $column, $decrypt, $dry);
                    } catch (\Throwable $e) {
                        $failed = true;
                        $this->error("  $table.$column: ".$e->getMessage());

                        continue;
                    }
                    $failed = $failed || $r['failed'] > 0;
                    $this->line(sprintf('  %s.%s: %d %s%s', $table, $column, $r['changed'], $dry ? 'would change' : ($decrypt ? 'decrypted' : 'encrypted'), $r['failed'] ? ", {$r['failed']} FAILED (left unchanged)" : ''));
                }
            });
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<array{0:string,1:string}> */
    private function pairs(): array
    {
        if ($this->option('table')) {
            $table = (string) $this->option('table');
            $cols = $this->option('column') ? [(string) $this->option('column')] : (ColumnCrypt::registry()[$table] ?? array_keys(ColumnCrypt::CATALOG[$table] ?? []));

            return array_map(fn ($c) => [$table, $c], $cols);
        }
        $out = [];
        foreach (ColumnCrypt::registry() as $table => $cols) {
            foreach ($cols as $c) {
                $out[] = [$table, $c];
            }
        }

        return $out;
    }
}
