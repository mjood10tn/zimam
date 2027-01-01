<?php

namespace App\Mcp;

/** One connected tool's boxes (D1). A row that isn't ticked isn't here, and one that is unknown or not shown is dropped. */
final readonly class Permissions
{
    /** @param array<string, Access> $boxes the most each row allows, by the row's value */
    private function __construct(private array $boxes) {}

    /** What the page starts from: Read on everything except the environment and the names of GitHub repositories, and no Write. */
    public static function defaults(): self
    {
        return self::each(fn (Row $row): ?Access => in_array($row, [Row::Env, Row::GithubRepositories], true) ? null : Access::Read);
    }

    /**
     * What a form sent. The page ties Write to Read as well, but this is what counts.
     *
     * @param  array<mixed>  $boxes  row => ['read' => '1', 'write' => '1'], without what isn't ticked
     */
    public static function fromForm(array $boxes): self
    {
        return self::each(fn (Row $row): ?Access => match (true) {
            $row->hasWrite() && ! empty($boxes[$row->value]['write']) => Access::Write,
            ! empty($boxes[$row->value]['read']) => Access::Read,
            default => null,
        });
    }

    /** @param  array<mixed>  $stored  what toArray() gave */
    public static function fromArray(array $stored): self
    {
        return self::each(fn (Row $row): ?Access => match ($stored[$row->value] ?? null) {
            Access::Write->value => $row->hasWrite() ? Access::Write : Access::Read,
            Access::Read->value => Access::Read,
            default => null,
        });
    }

    /** @return array<string, 'read'|'write'> */
    public function toArray(): array
    {
        return array_map(fn (Access $access): string => $access->value, $this->boxes);
    }

    public function allows(Row $row, Access $access): bool
    {
        $has = $this->boxes[$row->value] ?? null;

        return $has === $access || $has === Access::Write;
    }

    /** Whether this allows anything that $before didn't. */
    public function adds(self $before): bool
    {
        foreach ($this->boxes as $row => $access) {
            if (! $before->allows(Row::from($row), $access)) {
                return true;
            }
        }

        return false;
    }

    /** @param callable(Row): ?Access $access */
    private static function each(callable $access): self
    {
        $boxes = [];
        foreach (Row::cases() as $row) {
            $boxes[$row->value] = $access($row);
        }

        return new self(array_filter($boxes));
    }
}
