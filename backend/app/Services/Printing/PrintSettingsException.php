<?php

namespace App\Services\Printing;

use InvalidArgumentException;

/** Invalid printer settings, with one plain message per field. */
final class PrintSettingsException extends InvalidArgumentException
{
    /** @param array<string,string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
