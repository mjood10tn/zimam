<?php

namespace App\Mcp;

use App\Support\Bytes;
use Illuminate\Support\Facades\Lang;
use InvalidArgumentException;

/**
 * Zimam's own words on a request's page, which stand outside the boxes. It
 * takes a key of lang/ and nothing to fill in, so nothing from a call or a
 * row can get in; a value goes in a Change as plain text instead.
 */
final readonly class Words
{
    public string $text;

    /** @param int ...$numbers what the text takes, by name; one named "size" is bytes, shown in binary units. Never a text. */
    public function __construct(string $key, int ...$numbers)
    {
        if (isset($numbers['size'])) {
            $numbers['size'] = Bytes::format($numbers['size']);
        }
        $text = Lang::has($key) ? __($key, $numbers) : null;
        $this->text = is_string($text) ? $text : throw new InvalidArgumentException('Not one of Zimam\'s texts.');
    }
}
