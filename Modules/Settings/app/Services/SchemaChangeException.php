<?php

namespace Modules\Settings\Services;

/** A schema change request that is not allowed or not valid. `$field` names the form field to show the message under. */
final class SchemaChangeException extends \RuntimeException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
