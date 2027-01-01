<?php

namespace App\Mcp\Tools;

use App\Agent\AgentClient;
use App\Agent\AgentCommand;
use App\Agent\AgentHealth;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentUnavailable;
use App\Agent\Exceptions\AgentValidationFailed;
use App\Agent\Exceptions\NoAnswer;
use App\Mcp\Access;
use App\Mcp\CurrentConnection;
use App\Mcp\Permissions;
use App\Mcp\ToolCatalog;
use App\Mcp\ToolKind;
use App\Models\AgentJob;
use App\Models\AiConnection;
use App\Models\Site;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * One thing an AI tool can do (D4, D10). A tool states its inputs and does
 * its work through the action the panel's page uses. This class does the
 * rest, the same for all: who may call it, which arguments get in, and what
 * a failure says.
 */
abstract class ZimamTool extends Tool
{
    /** Calls a connection may make to tools that change something (D9). */
    public const WRITES_PER_MINUTE = 10;

    /** An answer about bad arguments could otherwise be longer than the arguments. */
    private const MAX_ERROR = 4000;

    final public function name(): string
    {
        return Str::snake(class_basename($this));
    }

    public function description(): string
    {
        return __("zimam.ai.tools.{$this->name()}.description");
    }

    /**
     * Whether the calling connection may use it: the package lists no other
     * tool, and answers a call to one as if it didn't exist.
     */
    final public function shouldRegister(CurrentConnection $current): bool
    {
        $connection = $current->get();
        $row = ToolCatalog::row($this->name());

        return $connection !== null && (
            in_array($this->name(), ToolCatalog::ALWAYS, true)
            || ($row !== null && Permissions::fromArray($connection->permissions)->allows($row, $this->reads() ? Access::Read : Access::Write))
        );
    }

    final public function handle(Request $request, CurrentConnection $current): Response|ResponseFactory
    {
        try {
            if (! $this->reads() && RateLimiter::hit('ai:writes:'.$current->id(), 60) > self::WRITES_PER_MINUTE) {
                abort(429);
            }

            return Response::structured($this->run($this->input($request->all()), $current->get()));
        } catch (Throwable $e) {
            return Response::error(Str::limit($this->explain($e), self::MAX_ERROR));
        }
    }

    /** @return array{readOnlyHint: bool, destructiveHint: bool} for the AI app's own questions; Zimam doesn't rely on them */
    public function annotations(): array
    {
        return ['readOnlyHint' => $this->reads(), 'destructiveHint' => ToolCatalog::destructive($this->name())];
    }

    /** @return array<string, mixed> Laravel validation rules, one entry for each input: run() gets nothing else */
    protected function rules(): array
    {
        return [];
    }

    /**
     * The inputs that may be an empty string, named as in rules(), with a *
     * for each entry of a list: 'lines.*.text'. Laravel checks an empty
     * string against almost no rule, so run() must expect one there.
     *
     * @return list<string>
     */
    protected function mayBeBlank(): array
    {
        return [];
    }

    /** The same inputs for the AI, each with a description. Empty only for a tool without inputs. */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    /**
     * @param  array<string, mixed>  $input  what rules() let through
     * @return array<string, mixed> the answer, never empty
     */
    abstract protected function run(array $input, AiConnection $connection): array;

    /** @return array<string, Type> the one site a tool works on, described by the tool's "site" text */
    protected function siteSchema(JsonSchema $schema): array
    {
        return ['site' => $schema->string()->required()->description(__("zimam.ai.tools.{$this->name()}.site"))];
    }

    /** @return array<string, list<string>> the rules that go with siteSchema() */
    protected function siteRules(): array
    {
        return ['site' => ['required', 'string']];
    }

    /** @return array<string, Type> how many of a list to give, described by the tool's "limit" text */
    protected function limitSchema(JsonSchema $schema, int $default, int $max): array
    {
        return ['limit' => $schema->integer()->min(1)->max($max)->default($default)->description(__("zimam.ai.tools.{$this->name()}.limit"))];
    }

    /** @return array<string, list<string>> the rules that go with limitSchema() */
    protected function limitRules(int $max): array
    {
        return ['limit' => ['integer', "between:1,{$max}"]];
    }

    protected function site(string $name): Site
    {
        return Site::where('name', $name)->first() ?? throw ValidationException::withMessages(['site' => __('zimam.ai.unknown_site')]);
    }

    /**
     * What a tool that started a job answers. A job that waits for the site to
     * be free, or for GitHub, says so.
     *
     * @return array<string, mixed>
     */
    protected function started(AgentJob $job): array
    {
        return ['job' => $job->id, 'title' => $job->title(), 'status' => $job->status]
            + ($job->status === AgentJob::WAITING ? ['note' => $job->waitingForGithub() ?? __('zimam.ai.waiting')] : []);
    }

    /**
     * @param  string  $key  under zimam.ai
     * @param  array<string, string|int>  $with
     */
    protected function refuse(string $field, string $key, array $with = []): never
    {
        throw ValidationException::withMessages([$field => __("zimam.ai.{$key}", $with)]);
    }

    /** As AgentHealth::guard disables the pages' buttons: nothing is tried while the agent is away. */
    protected function needsAgent(): void
    {
        if (! app(AgentHealth::class)->isReachable()) {
            throw new Halt;
        }
    }

    /** The pages' rule for a change to a site: it is active and none of its jobs is unfinished. */
    protected function needsIdle(Site $site): void
    {
        if (($blocker = $site->jobBlocker()) === null) {
            return;
        }
        if ($site->hasUnfinishedJob()) {
            $blocker .= ' '.__('zimam.ai.follow_job');
        }
        throw ValidationException::withMessages(['site' => $blocker]);
    }

    /**
     * alone() for a tool that acts on one site: two at once could both pass
     * its checks. $work gets the site as it is once the call is alone with it.
     *
     * @param  Closure(Site): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    protected function onSite(string $name, Closure $work): array
    {
        $id = $this->site($name)->id;

        return $this->alone("site:{$id}", fn (): array => $work($this->site($name)));
    }

    /**
     * For a tool whose check must still hold when it acts: of two calls at the
     * same moment, one is refused.
     *
     * @param  Closure(): array<string, mixed>  $work
     * @return array<string, mixed>
     */
    protected function alone(string $key, Closure $work): array
    {
        $lock = self::lock($key);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['call' => __('zimam.ai.same_time')]);
        }
        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    /**
     * The lock alone() takes; an approval takes the same one. It lasts longer
     * than a call can: create_database may wait for a hung agent four times,
     * 37 seconds each.
     */
    final public static function lock(string $key): Lock
    {
        return Cache::lock("ai:{$key}", 180);
    }

    /**
     * A reading the pages show the last value of, or none, when the agent
     * doesn't give it.
     *
     * @return array<string, mixed>|null the answer's data
     */
    protected function ask(AgentCommand $command): ?array
    {
        if (! app(AgentHealth::class)->isReachable()) {
            return null;
        }
        try {
            return app(AgentClient::class)->call($command)->data;
        } catch (AgentException) {
            return null;
        }
    }

    /**
     * The newest $limit of a list, and whether there are more.
     *
     * @param  Builder<covariant Model>  $query  in the list's order
     * @return array{0: Collection<int, covariant Model>, 1: bool}
     */
    protected function newest(Builder|Relation $query, int $limit): array
    {
        $rows = $query->limit($limit + 1)->get();

        return [$rows->take($limit), $rows->count() > $limit];
    }

    /** ISO 8601 with its offset, from a model's date or the agent's text; null when unknown. */
    protected static function time(DateTimeInterface|string|null $at): ?string
    {
        return $at === null || $at === '' ? null : CarbonImmutable::parse($at)->toIso8601String();
    }

    /** get_request isn't in the catalogue, and only reads. */
    private function reads(): bool
    {
        return in_array(ToolCatalog::kind($this->name()), [ToolKind::Read, null], true);
    }

    /**
     * An argument the tool doesn't know is refused: left out without a word,
     * the AI would think that it counted. So is an empty string: Laravel
     * would let it past the rules.
     *
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function input(array $arguments): array
    {
        $unknown = array_diff_key($arguments, $this->schema(new JsonSchemaTypeFactory));
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_map(fn (): string => __('zimam.ai.unknown_argument'), $unknown));
        }

        $blanks = $this->blanks($arguments);
        if ($blanks !== []) {
            throw ValidationException::withMessages(array_fill_keys($blanks, __('zimam.ai.blank')));
        }

        // Laravel's integer takes JSON true for 1; numeric before it does not.
        $rules = array_map(fn (array $rules): array => in_array('integer', $rules, true) ? ['bail', 'numeric', ...$rules] : $rules, $this->rules());

        return Validator::validate($arguments, $rules);
    }

    /**
     * Where the arguments hold an empty string that mayBeBlank() doesn't name.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $path  where $values is
     * @return list<string>
     */
    private function blanks(array $values, array $path = []): array
    {
        $found = [];
        foreach ($values as $key => $value) {
            $at = [...$path, (string) $key];
            if (is_array($value)) {
                array_push($found, ...$this->blanks($value, $at));
            } elseif (is_string($value) && trim($value) === '' && ! $this->allowsBlank($at)) {
                $found[] = implode('.', $at);
            }
        }

        return $found;
    }

    /** @param list<string> $path */
    private function allowsBlank(array $path): bool
    {
        foreach ($this->mayBeBlank() as $name) {
            // Part by part; the shorter of the two is filled with null.
            $same = array_map(fn (?string $part, ?string $at): bool => $at !== null && ($part === '*' || $part === $at), explode('.', $name), $path);
            if (! in_array(false, $same, true)) {
                return true;
            }
        }

        return false;
    }

    /** What the AI is told, so it can correct itself. */
    private function explain(Throwable $e): string
    {
        // A field's name can be the AI's own text, such as "API_KEY=secret": only what a name can hold is repeated.
        return implode("\n", array_map(
            fn (array $reason): string => $reason[0] === null ? $reason[1] : Str::match('/^[\w.-]{0,64}/', $reason[0]).': '.$reason[1],
            $this->reasons($e) ?? [[null, __('zimam.ai.error')]],
        ));
    }

    /**
     * Why it was refused or failed, each with its input's name, if it is
     * about one. What nobody expected is reported, and null: the caller says
     * so in words for its own reader.
     *
     * @return non-empty-list<array{0: string|null, 1: string}>|null
     */
    final public function reasons(Throwable $e): ?array
    {
        $fields = match (true) {
            $e instanceof ValidationException => $e->errors(),
            $e instanceof AgentValidationFailed => $e->fields(),
            default => [],
        };
        if ($fields !== []) {
            $lines = [];
            foreach ($fields as $field => $messages) {
                foreach ((array) $messages as $message) {
                    $lines[] = [(string) $field, $message];
                }
            }

            return $lines;
        }
        if ($e instanceof NoAnswer) {
            return [[null, __('zimam.ai.no_answer')]];
        }
        // Its own message names the socket, and tells the AI nothing it can act on.
        if ($e instanceof AgentUnavailable || $e instanceof Halt) {
            return [[null, __('zimam.agent.unavailable.body')]];
        }
        if ($e instanceof AgentException) {
            return [[null, $e->getMessage()]];
        }
        if ($e instanceof HttpExceptionInterface && $e->getStatusCode() === 429) {
            return [[null, __('zimam.ai.limits.later')]];
        }
        // Wrapped, because Laravel doesn't log some exceptions, such as a row that wasn't found.
        report(new RuntimeException("The AI tool {$this->name()} failed.", previous: $e));

        return null;
    }
}
