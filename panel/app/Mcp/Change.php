<?php

namespace App\Mcp;

use App\Http\Controllers\Ai\RegisterController;

/**
 * One line of what an approval does (D6): what it is, how it is now and how
 * it will be. Null means that it isn't there. The label is Zimam's own text;
 * the values may be an AI's, so a page prints them through visible().
 */
final readonly class Change
{
    public function __construct(
        public string $label,
        public ?string $old,
        public ?string $new,
    ) {}

    /** Hidden characters as [U+XXXX]: those that draw nothing, look like a space, or turn the text around. */
    public static function visible(string $text): string
    {
        return (string) preg_replace_callback(
            '/(?![ \n\t])['.RegisterController::BLANK.']/u',
            fn (array $found): string => sprintf('[U+%04X]', mb_ord($found[0], 'UTF-8')),
            mb_scrub($text, 'UTF-8'),
        );
    }
}
