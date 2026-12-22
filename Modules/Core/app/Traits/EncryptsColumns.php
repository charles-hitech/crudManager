<?php

namespace Modules\Core\Traits;

use App\Support\ColumnCrypt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Model side of Settings > Data Protection (see App\Support\ColumnCrypt).
 * Reads always decrypt (also in toArray / JSON, so Inertia props and API output carry plain text);
 * writes encrypt the columns that are registered and fill their blind-index hash columns.
 */
trait EncryptsColumns
{
    /** pluck() / value() skip the model, so they would return ciphertext: give them a builder that decrypts. */
    public function newEloquentBuilder($query)
    {
        return new class($query) extends Builder
        {
            public function pluck($column, $key = null)
            {
                $values = parent::pluck($column, $key);
                $name = is_string($column) ? (str_contains($column, '.') ? substr($column, strrpos($column, '.') + 1) : $column) : '';
                if ($name === '' || ! in_array($name, ColumnCrypt::knownColumns($this->getModel()->getTable()), true)) {
                    return $values;
                }

                return $values instanceof Collection ? $values->map(fn ($v) => ColumnCrypt::decrypt($v)) : $values;
            }
        };
    }

    public function getAttributeFromArray($key)
    {
        $value = parent::getAttributeFromArray($key);

        return ColumnCrypt::isCipher($value) ? ColumnCrypt::decrypt($value) : $value;
    }

    public function attributesToArray()
    {
        $attrs = parent::attributesToArray();
        foreach (ColumnCrypt::knownColumns($this->getTable()) as $c) {
            if (isset($attrs[$c]) && ColumnCrypt::isCipher($attrs[$c])) {
                $attrs[$c] = ColumnCrypt::decrypt($attrs[$c]);
            }
        }

        return $attrs;
    }

    public function setAttribute($key, $value)
    {
        $table = $this->getTable();
        if (is_string($key) && ColumnCrypt::isEncrypted($table, $key) && ($value === null || is_scalar($value))) {
            // Hash the plain value first; then store the encrypted one.
            $plain = $value === null ? null : (string) ColumnCrypt::decrypt((string) $value);
            foreach (ColumnCrypt::hashes($table, $key, $plain) as $h => $v) {
                if (ColumnCrypt::columnExists($this->getConnection(), $table, $h)) {
                    parent::setAttribute($h, $v);
                }
            }

            return parent::setAttribute($key, ColumnCrypt::encrypt($plain));
        }

        return parent::setAttribute($key, $value);
    }
}
