<?php

namespace Modules\Settings\Services;

/** A statement of the backup failed while restoring (which one is in $statement). */
final class RestoreFailure extends \RuntimeException
{
    public function __construct(string $message, public readonly int $statement)
    {
        parent::__construct($message);
    }
}
