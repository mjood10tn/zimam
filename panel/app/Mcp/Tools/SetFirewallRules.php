<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\FirewallRules;
use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\FirewallRule;
use App\Models\GuardedChange;
use App\Support\IpEntry;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The owner's whole list of firewall rules, as the firewall's page sends it. The locked rules stay the agent's. */
final class SetFirewallRules extends ApprovalTool
{
    /** The agent's cap on the sources of all rules together; "anywhere" counts as one. */
    private const MAX_SOURCES = 200;

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $key): string => __("zimam.ai.tools.set_firewall_rules.{$key}");

        return ['rules' => $schema->array()->required()->max(FirewallRule::MAX_RULES)->description($text('rules'))->items($schema->object([
            'id' => $schema->string()->required()->description($text('id')),
            'action' => $schema->string()->enum(FirewallRule::ACTIONS)->required()->description($text('action')),
            'proto' => $schema->string()->enum(FirewallRule::PROTOS)->required()->description($text('proto')),
            'port_from' => $schema->integer()->min(1)->max(65535)->required()->description($text('port_from')),
            'port_to' => $schema->integer()->min(1)->max(65535)->description($text('port_to')),
            'from' => $schema->array()->items($schema->string())->max(FirewallRule::MAX_SOURCES)->required()->description($text('from')),
        ]))];
    }

    protected function rules(): array
    {
        return [
            'rules' => ['present', 'array', 'list', 'max:'.FirewallRule::MAX_RULES],
            'rules.*' => ['array:id,action,proto,port_from,port_to,from'],
            'rules.*.id' => ['required', 'string'],
            'rules.*.action' => ['required', 'string'],
            'rules.*.proto' => ['required', 'string'],
            'rules.*.port_from' => ['required', 'integer'],
            'rules.*.port_to' => ['integer'],
            // An empty list means anywhere, so it can't be left out by mistake.
            'rules.*.from' => ['present', 'array', 'list'],
            'rules.*.from.*' => ['string'],
        ];
    }

    public function check(array $input): array
    {
        $errors = [];
        $rules = [];
        $places = [];
        $sources = 0;
        foreach ($input['rules'] as $i => $given) {
            // FirewallRule::errors() reads the page's text field; what it checked is what is sent.
            $from = implode("\n", $given['from']);
            $rule = [
                'id' => $given['id'], 'action' => $given['action'], 'proto' => $given['proto'],
                'port_from' => $given['port_from'], 'port_to' => $given['port_to'] ?? $given['port_from'], 'from' => IpEntry::lines($from),
            ];
            $wrong = FirewallRule::errors(['from' => $from] + $rule, new FirewallRule);
            if (($error = FirewallRule::keyError($rule['id'])) !== null) {
                $wrong['id'] = $error;
            } elseif (in_array($rule['id'], array_column($rules, 'id'), true)) {
                $wrong['id'] = __('zimam.server_security.firewall.validation.key_taken');
            }
            // An entry of nothing would leave a shorter list, and an empty one means anywhere.
            if (count($given['from']) !== count($rule['from'])) {
                $wrong['from'] ??= __('zimam.ai.firewall.source_each');
            }
            if ($wrong === []) {
                $rule['port_from'] = (int) $rule['port_from'];
                $rule['port_to'] = (int) $rule['port_to'];
                // UFW keeps one rule for each of these, whatever its action.
                foreach ($rule['from'] === [] ? [''] : array_map(self::source(...), $rule['from']) as $source) {
                    $sources++;
                    $place = "{$rule['proto']} {$rule['port_from']}:{$rule['port_to']} {$source}";
                    if (isset($places[$place])) {
                        $wrong['from'] = $places[$place] === $rule['id'] ? __('zimam.ai.firewall.source_twice') : __('zimam.ai.firewall.same_place', ['id' => $places[$place]]);
                    }
                    $places[$place] ??= $rule['id'];
                }
            }
            foreach ($wrong as $field => $message) {
                $errors["rules.{$i}.{$field}"] = $message;
            }
            $rules[] = $rule;
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if (count($rules) > FirewallRule::MAX_RULES) {
            throw ValidationException::withMessages(['rules' => __('zimam.server_security.firewall.validation.too_many_rules')]);
        }
        if ($sources > self::MAX_SOURCES) {
            $this->refuse('rules', 'firewall.too_many_sources', ['max' => self::MAX_SOURCES]);
        }
        if (($blocker = GuardedChange::blocker()) !== null) {
            throw ValidationException::withMessages(['rules' => $blocker]);
        }
        // The page's "now" has to be what the server has, not what the panel last saw.
        if (FirewallRule::readStatus() === null) {
            throw new Halt;
        }
        if ($this->places($rules) === $this->places($this->now())) {
            $this->refuse('rules', 'firewall.no_change');
        }

        return ['rules' => $rules];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    /** One for each rule in the old list or the new one, those that stay as they are too: the list is sent whole. */
    public function changes(array $arguments): array
    {
        $now = array_column($this->now(), null, 'id');
        $next = array_column($arguments['rules'], null, 'id');

        return array_map(
            fn (string $id): Change => new Change(new Words('zimam.ai.firewall.label'), isset($now[$id]) ? self::ruleText($now[$id]) : null, isset($next[$id]) ? self::ruleText($next[$id]) : null, $id),
            array_keys($next + $now),
        );
    }

    public function notes(array $arguments): array
    {
        $keys = ['countdown', 'locked', ...(in_array('deny', array_column($arguments['rules'], 'action'), true) ? ['deny'] : [])];

        return array_map(fn (string $key): Words => $this->text("notes.{$key}"), $keys);
    }

    /** Only a rule taken off the list is a delete. */
    public function danger(array $arguments): bool
    {
        return array_diff(array_column($this->now(), 'id'), array_column($arguments['rules'], 'id')) !== [];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function guarded(array $arguments): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(SubmitAgentCommand::class)->run(new FirewallRules($arguments['rules']));
    }

    /** @return list<array<string, mixed>> the owner's rules on the server */
    private function now(): array
    {
        return FirewallRule::query()->where('locked', false)->inOrder()->get()->map->spec()->all();
    }

    /**
     * The rules without their order, which the agent doesn't keep.
     *
     * @param  list<array<string, mixed>>  $rules
     * @return array<string, string>
     */
    private function places(array $rules): array
    {
        $places = [];
        foreach ($rules as $rule) {
            $from = array_map(self::source(...), $rule['from']);
            sort($from);
            $places[$rule['id']] = implode(' ', [$rule['action'], $rule['proto'], $rule['port_from'], $rule['port_to'], ...$from]);
        }
        ksort($places);

        return $places;
    }

    /** One source however it is spelled: 1.2.3.4 and 1.2.3.4/32 are one to UFW. */
    private static function source(string $entry): string
    {
        [$address, $bits] = explode('/', $entry) + [1 => null];
        $bytes = inet_pton($address);

        return bin2hex($bytes).'/'.($bits ?? strlen($bytes) * 8);
    }

    /** @param array<string, mixed> $rule */
    private static function ruleText(array $rule): string
    {
        return __('zimam.ai.firewall.rule', [
            'action' => __("zimam.server_security.firewall.actions.{$rule['action']}"),
            'proto' => strtoupper($rule['proto']),
            'ports' => (new FirewallRule($rule))->ports(),
            'from' => $rule['from'] === [] ? __('zimam.ai.firewall.anywhere') : __('zimam.ai.firewall.from', ['list' => implode("\n", $rule['from'])]),
        ]);
    }
}
