<?php

namespace App\Support;

use Throwable;

/** The first line of an exception's message: what a command prints of it. */
final class FirstLine
{
    public static function of(Throwable $e): string
    {
        return trim(strtok($e->getMessage(), "\n") ?: '');
    }
}
