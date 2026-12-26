<?php

namespace App\Mcp;

use App\Http\Controllers\Ai\RegisterController;

/**
 * One line of what an approval does (D6): what it is, how it is now and how
 * it will be. Null means that it isn't there.
 *
 * The label must never hold anything from the arguments or a row: it reads as
 * Zimam's, so an AI's text there could pass for Zimam's. That text goes in
 * $name, such as a rule's id under the label "Rule". A name and a side that is
 * a string stand in a box, as may-be-an-AI's; a side that is Words is Zimam's
 * and stands outside one.
 */
final readonly class Change
{
    public function __construct(
        public Words $label,
        public string|Words|null $old,
        public string|Words|null $new,
        public ?string $name = null,
        public bool $fact = false,
    ) {}

    /** What the request works with and leaves as it is, so the page shows it once, under its label alone. */
    public static function fact(Words $label, string|Words $value): self
    {
        return new self($label, $value, $value, fact: true);
    }

    /** All of it, as an approval's fingerprint takes it. @return list<string|list<string>|null> */
    public function parts(): array
    {
        $side = fn (string|Words|null $side): string|array|null => $side instanceof Words ? [$side->text] : $side;

        return [$this->label->text, $this->name, $side($this->old), $side($this->new)];
    }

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
