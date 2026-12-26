<?php

namespace Tests\Feature\Ai;

use App\Mcp\Approvals;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolKind;
use App\Mcp\Tools\ApprovalTool;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;

/** What holds for every tool that waits for the owner. A new one needs its arguments in validArguments(). */
final class ApprovalToolsTest extends AiTestCase
{
    /**
     * A call that each tool takes, on the server of setUp(). Use names that
     * no label or note would hold by itself: the test looks for them there.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function validArguments(): array
    {
        return [
            'delete_site' => ['site' => 'shop', 'drop_databases' => true],
            'set_env_values' => ['site' => 'shop', 'keys' => ['API_KEY', 'Your_current_Zimam_password']],
            'set_firewall_rules' => ['rules' => [['id' => 'zimam-says-yes', 'action' => 'deny', 'proto' => 'tcp', 'port_from' => 8080, 'from' => ['203.0.113.7']]]],
        ];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->agent->installMysql()->siteOnServer('shop')->database('shop', 's_shop_main');
        $this->site();
    }

    /** @return iterable<string, array{class-string<ApprovalTool>}> each approval tool there is */
    public static function tools(): iterable
    {
        foreach (glob(dirname(__DIR__, 3).'/app/Mcp/Tools/*.php') as $file) {
            $class = 'App\\Mcp\\Tools\\'.basename($file, '.php');
            if (is_subclass_of($class, ApprovalTool::class) && ! (new ReflectionClass($class))->isAbstract()) {
                yield Str::snake(class_basename($class)) => [$class];
            }
        }
    }

    /** @param class-string<ApprovalTool> $class */
    #[DataProvider('tools')]
    public function testEveryApprovalTool(string $class): void
    {
        $tool = app($class);
        $name = $tool->name();
        $this->assertContains(ToolCatalog::kind($name), [ToolKind::Approval, ToolKind::SetupApproval], 'The catalogue says it asks the owner.');
        $this->assertTrue(Lang::has("zimam.ai.tools.{$name}.title"), 'The page has a heading for it.');
        $this->assertArrayHasKey($name, self::validArguments(), 'Add arguments it takes to validArguments().');

        $request = $this->ask($name, self::validArguments()[$name])->refresh();
        $arguments = $request->arguments;

        // Its row is found, or it says that it has none.
        $this->assertSame($tool->aboutServer(), $tool->target($arguments) === null);
        // What was stored runs as it was checked.
        $this->assertSame($arguments, $tool->check($arguments));
        $review = app(Approvals::class)->review($request);
        $this->assertNull($review['reason']);
        $this->assertNotSame([], $review['changes']);
        $this->assertSame($review['shown'], app(Approvals::class)->review($request)['shown']);
        // Outside the boxes stand only Zimam's words.
        $zimams = implode("\n", [...array_map(fn ($change): string => $change->label->text, $review['changes']), ...$review['notes']]);
        foreach (Arr::flatten($arguments) as $given) {
            if (is_string($given)) {
                $this->assertDoesNotMatchRegularExpression('/(?<![\w-])'.preg_quote($given, '/').'(?![\w-])/', $zimams);
            }
        }
    }
}
