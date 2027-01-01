<?php

namespace App\Github;

/** Off until every part of the GitHub connection is there: no page, no menu entry and no route. */
final class Feature
{
    public static function available(): bool
    {
        return (bool) config('zimam.github.available');
    }
}
