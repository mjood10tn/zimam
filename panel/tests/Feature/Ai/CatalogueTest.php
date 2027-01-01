<?php

namespace Tests\Feature\Ai;

use App\Actions\DisconnectGithub;
use App\Github\ManifestFlow;
use App\Mcp\Access;
use App\Mcp\Row;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolKind;
use App\Mcp\Tools\ApprovalTool;
use App\Mcp\Tools\ZimamTool;
use Illuminate\Support\Facades\Lang;
use ReflectionClass;
use ReflectionMethod;

/** What holds for the whole list of AI tools (D4, D10), whichever one is added next. */
final class CatalogueTest extends AiTestCase
{
    private const BASE = [ZimamTool::class, ApprovalTool::class];

    public function testEveryNameHasItsClassAndEveryClassItsName(): void
    {
        $named = array_map(ToolCatalog::className(...), self::names());
        $written = array_map(fn (string $file): string => 'App\\Mcp\\Tools\\'.basename($file, '.php'), glob(app_path('Mcp/Tools/*.php')));

        $this->assertEqualsCanonicalizing($named, array_values(array_diff($written, self::BASE)));
        foreach ($named as $class) {
            $this->assertTrue(is_subclass_of($class, ZimamTool::class), $class);
        }
    }

    public function testOnlyToolsThatAskExtendApprovalTool(): void
    {
        foreach (self::names() as $name) {
            $this->assertSame(
                in_array(ToolCatalog::kind($name), [ToolKind::Approval, ToolKind::SetupApproval], true),
                is_subclass_of(ToolCatalog::className($name), ApprovalTool::class),
                $name,
            );
        }
    }

    /** With one box ticked, the list is that row's tools and the ones everyone has: so no other box lists them. */
    public function testEachBoxListsItsRowsToolsAndNoOthers(): void
    {
        $this->assertEqualsCanonicalizing(ToolCatalog::ALWAYS, $this->toolNames($this->connection()));
        foreach (Row::cases() as $row) {
            foreach ($row->hasWrite() ? Access::cases() : [Access::Read] as $access) {
                $listed = array_filter(ToolCatalog::TOOLS, fn (array $tool): bool => $tool[0] === $row && ($access === Access::Write || $tool[1] === ToolKind::Read));

                $this->assertEqualsCanonicalizing(
                    array_values(array_unique([...array_keys($listed), ...ToolCatalog::ALWAYS])),
                    $this->toolNames($this->connection([$row->value => $access->value])),
                    "{$row->value} {$access->value}",
                );
            }
        }
    }

    public function testEveryToolSaysWhatItIsAndWhatItTakes(): void
    {
        $listed = array_column($this->rpc('tools/list', [], $this->token($this->everything()))->assertOk()->json('result.tools'), null, 'name');
        $this->assertEqualsCanonicalizing(self::names(), array_keys($listed));

        foreach ($listed as $name => $tool) {
            // __() answers a missing text with its key, which is long enough to pass for one.
            $this->assertTrue(Lang::has("zimam.ai.tools.{$name}.description"), "{$name}: it has no description.");
            if (is_subclass_of(ToolCatalog::className($name), ApprovalTool::class)) {
                $this->assertTrue(Lang::has("zimam.ai.tools.{$name}.title"), "{$name}: it has no title.");
            }
            // The tool's own words. What ApprovalTool adds is the same for all and alone longer than this.
            $own = __("zimam.ai.tools.{$name}.description");
            $this->assertStringStartsWith($own, $tool['description'], $name);
            $length = mb_strlen($own);
            $this->assertTrue($length >= 20 && $length <= 300, "{$name}: its description has {$length} characters.");
            $this->assertSame(ToolCatalog::kind($name) === ToolKind::Read || ToolCatalog::kind($name) === null, $tool['annotations']['readOnlyHint'], $name);
            $this->assertSame(ToolCatalog::destructive($name), $tool['annotations']['destructiveHint'], $name);

            $rules = new ReflectionMethod(ToolCatalog::className($name), 'rules');
            $this->assertInputs($name, array_keys($rules->invoke(app(ToolCatalog::className($name)))), $tool['inputSchema']);
        }
    }

    /**
     * A rule's key is a path into the schema: its first part is the input, a *
     * is the items of a list and any other part a property of an object. Every
     * property has a description; a list's entries are told by the list's, so
     * a path that ends in * needs no schema of its own.
     *
     * @param  list<string>  $rules
     * @param  array<string, mixed>  $schema
     */
    private function assertInputs(string $tool, array $rules, array $schema): void
    {
        $inputs = array_values(array_filter($rules, fn (string $key): bool => ! str_contains($key, '.')));
        $this->assertEqualsCanonicalizing($inputs, array_keys((array) ($schema['properties'] ?? [])), $tool);

        foreach ($rules as $key) {
            $at = $schema;
            $parts = explode('.', $key);
            foreach ($parts as $i => $part) {
                if ($part === '*' && $i === count($parts) - 1) {
                    break;
                }
                $at = $part === '*' ? ($at['items'] ?? null) : ($at['properties'][$part] ?? null);
                $this->assertNotNull($at, "{$tool}: the schema has no {$key}.");
            }
        }
        $this->assertDescribed($tool, $schema, '', $rules);
    }

    /**
     * The other way round: each property of the schema, however deep, has its
     * description and its rule.
     *
     * @param  array<string, mixed>  $schema
     * @param  list<string>  $rules
     */
    private function assertDescribed(string $tool, array $schema, string $path, array $rules): void
    {
        foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
            $this->assertContains($path.$name, $rules, "{$tool}: {$path}{$name} has no rule.");
            $text = trim($property['description'] ?? '');
            $this->assertTrue($text !== '' && ! str_starts_with($text, 'zimam.'), "{$tool}: {$path}{$name} has no description.");
            $this->assertDescribed($tool, $property, "{$path}{$name}.", $rules);
        }
        if (isset($schema['items'])) {
            $this->assertDescribed($tool, $schema['items'], "{$path}*.", $rules);
        }
    }

    /** That is the owner's, on the Settings page: a tool reads what is connected, and no more. */
    public function testNoToolConnectsOrDisconnectsAGithubAccount(): void
    {
        $this->assertSame(['list_github_repositories'], array_values(array_filter(self::names(), fn (string $name): bool => str_contains($name, 'github'))));
        foreach (self::names() as $name) {
            $source = (string) file_get_contents((string) (new ReflectionClass(ToolCatalog::className($name)))->getFileName());
            foreach ([ManifestFlow::class, DisconnectGithub::class] as $class) {
                $this->assertStringNotContainsString(class_basename($class), $source, $name);
            }
        }
    }

    /** @return list<string> */
    private static function names(): array
    {
        return array_values(array_unique([...array_keys(ToolCatalog::TOOLS), ...ToolCatalog::ALWAYS]));
    }
}
