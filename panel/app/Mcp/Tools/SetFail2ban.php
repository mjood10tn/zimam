<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\Fail2banConfig;
use App\Agent\Commands\Fail2banStatus;
use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Fail2banJail;
use App\Settings\PanelSettings;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Server security's fail2ban form (R06-D5). A jail or a setting left out stays
 * as saved, as the owner is shown it; the never-ban list is always given whole, and nothing is suggested
 * for it: the caller's own address here would be the AI provider's.
 */
final class SetFail2ban extends ApprovalTool
{
    private const SETTINGS = ['enabled', 'max_retry', 'find_minutes', 'ban_minutes'];

    /** @var array<string, mixed>|null fail2ban.status, asked once by check() */
    private ?array $now = null;

    /** @var array{jails: array<string, array<string, mixed>>, stored: list<string>, ignore: list<string>|null}|null the panel's copy, read once: what is shown is what is sent */
    private ?array $copy = null;

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $key): string => __("zimam.ai.tools.set_fail2ban.{$key}");

        return [
            'jails' => $schema->array()->max(count(Fail2banJail::DEFAULTS))->description($text('jails'))->items($schema->object([
                'name' => $schema->string()->enum(array_keys(Fail2banJail::DEFAULTS))->required()->description($text('name')),
                'enabled' => $schema->boolean()->description($text('enabled')),
                'max_retry' => $schema->integer()->min(1)->max(Fail2banJail::MAX_RETRY)->description($text('max_retry')),
                'find_minutes' => $schema->integer()->min(intdiv(Fail2banJail::FIND_TIME[0], 60))->max(intdiv(Fail2banJail::FIND_TIME[1], 60))->description($text('find_minutes')),
                'ban_minutes' => $schema->integer()->min(intdiv(Fail2banJail::BAN_TIME[0], 60))->max(intdiv(Fail2banJail::BAN_TIME[1], 60))->description($text('ban_minutes')),
            ])),
            'ignore' => $schema->array()->required()->items($schema->string())->description($text('ignore')),
        ];
    }

    protected function rules(): array
    {
        $minutes = fn (array $seconds): array => ['integer', 'between:'.intdiv($seconds[0], 60).','.intdiv($seconds[1], 60)];

        return [
            'jails' => ['array', 'list', 'max:'.count(Fail2banJail::DEFAULTS)],
            'ignore' => ['present', 'array', 'list'],
            'jails.*' => ['array:name,'.implode(',', self::SETTINGS)],
            'jails.*.name' => ['required', 'string', 'in:'.implode(',', array_keys(Fail2banJail::DEFAULTS))],
            'jails.*.enabled' => ['boolean:strict'],
            'jails.*.max_retry' => ['integer', 'between:1,'.Fail2banJail::MAX_RETRY],
            'jails.*.find_minutes' => $minutes(Fail2banJail::FIND_TIME),
            'jails.*.ban_minutes' => $minutes(Fail2banJail::BAN_TIME),
            'ignore.*' => ['string'],
        ];
    }

    public function check(array $input): array
    {
        $this->needsAgent();
        $given = array_column($input['jails'] ?? [], null, 'name');
        if (count($given) !== count($input['jails'] ?? [])) {
            $this->refuse('jails', 'fail2ban.jail_twice');
        }
        $ignore = $input['ignore'];
        // An entry of nothing, or of two lines, would save a list other than the one given.
        if (array_map('trim', $ignore) !== $ignore || preg_grep('/^$|\R/', $ignore) !== []) {
            $this->refuse('ignore', 'ip_each');
        }
        if (($error = Fail2banJail::ignoreError($ignore)) !== null) {
            throw ValidationException::withMessages(['ignore' => $error]);
        }
        $this->now = $this->ask(new Fail2banStatus) ?? throw new Halt;

        $this->copy = self::read();

        // Only what was given: the rest is taken from what is saved, as shown.
        $jails = [];
        foreach (array_keys(Fail2banJail::DEFAULTS) as $name) {
            if (isset($given[$name])) {
                $jail = ['name' => $name];
                foreach (array_intersect_key($given[$name], array_flip(self::SETTINGS)) as $setting => $value) {
                    $jail[$setting] = $setting === 'enabled' ? $value : (int) $value;
                }
                $jails[] = $jail;
            }
        }

        return ['jails' => $jails, 'ignore' => $ignore];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $status = $this->now ?? $this->ask(new Fail2banStatus) ?? throw new Halt;
        $state = $status['installed'] ? ($status['running'] ? 'running' : 'stopped') : 'absent';
        $changes = [new Change($this->text('changes.fail2ban'), $this->text("changes.{$state}"), $this->text('changes.applied'))];
        // fail2ban.status names no settings, so "now" is the panel's copy, and the labels say so.
        ['jails' => $saved, 'stored' => $stored, 'ignore' => $before] = $this->copy();
        foreach ($this->filled($arguments) as $jail) {
            $changes[] = new Change(
                new Words("zimam.server_security.fail2ban.jails.{$jail['name']}"),
                in_array($jail['name'], $stored, true) ? $this->jail($saved[$jail['name']]) : $this->text('changes.never_saved'),
                $this->jail($jail),
            );
        }
        $changes[] = new Change(
            new Words('zimam.server_security.fail2ban.fields.ignore'),
            $before === null ? $this->text('changes.never_saved') : implode("\n", $before),
            implode("\n", $arguments['ignore']),
        );
        $taken = array_diff($before ?? [], $arguments['ignore']);
        if ($taken !== []) {
            $changes[] = new Change($this->text('changes.taken_off'), implode("\n", $taken), null);
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        return [
            $this->text('notes.saved'),
            new Words('zimam.server_security.fail2ban.save.description'),
            $this->text('notes.bans'),
            $this->text('notes.always'),
            ...(app(PanelSettings::class)->cloudflare()['enabled'] ? [new Words('zimam.server_security.fail2ban.cloudflare_note')] : []),
        ];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $jails = array_map(fn (array $jail): array => [
            'name' => $jail['name'], 'enabled' => $jail['enabled'], 'max_retry' => $jail['max_retry'],
            'find_time' => 60 * $jail['find_minutes'], 'ban_time' => 60 * $jail['ban_minutes'],
        ], $this->filled($arguments));

        return app(SubmitAgentCommand::class)->run(new Fail2banConfig($jails, $arguments['ignore']));
    }

    /** @return array{jails: array<string, array<string, mixed>>, stored: list<string>, ignore: list<string>|null} the jails as the form shows them, those saved, and the never-ban list */
    private static function read(): array
    {
        return [
            'jails' => array_map(fn (array $jail): array => [
                'enabled' => $jail['enabled'], 'max_retry' => $jail['max_retry'],
                'find_minutes' => intdiv($jail['find_time'], 60), 'ban_minutes' => intdiv($jail['ban_time'], 60),
            ], Fail2banJail::settings()),
            'stored' => Fail2banJail::query()->pluck('name')->all(),
            'ignore' => app(PanelSettings::class)->fail2banIgnore(),
        ];
    }

    /** @return array{jails: array<string, array<string, mixed>>, stored: list<string>, ignore: list<string>|null} what check() read, else read now */
    private function copy(): array
    {
        return $this->copy ??= self::read();
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return list<array<string, mixed>> every jail as it will be applied
     */
    private function filled(array $arguments): array
    {
        $given = array_column($arguments['jails'], null, 'name');
        $jails = [];
        foreach ($this->copy()['jails'] as $name => $saved) {
            $jails[] = ['name' => $name] + ($given[$name] ?? []) + $saved;
        }

        return $jails;
    }

    /** @param array<string, mixed> $jail */
    private function jail(array $jail): Words
    {
        return $this->text($jail['enabled'] ? 'changes.jail_on' : 'changes.jail_off', retry: $jail['max_retry'], find: $jail['find_minutes'], ban: $jail['ban_minutes']);
    }
}
