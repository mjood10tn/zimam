<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\SshSettings;
use App\Agent\Commands\SshStatus;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\GuardedChange;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Server security's SSH form: all five settings, as a guarded change (R06-D4). */
final class SetSsh extends ApprovalTool
{
    use ReadsServer;

    private const FIELDS = ['password_auth', 'root_login', 'ports', 'max_auth_tries', 'login_grace_seconds'];

    /** @var array<string, mixed>|null ssh.status, asked once by check() */
    private ?array $now = null;

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $key): string => __("zimam.ai.tools.set_ssh.{$key}");

        return [
            'password_auth' => $schema->boolean()->required()->description($text('password_auth')),
            'root_login' => $schema->string()->enum(SshSettings::ROOT_LOGINS)->required()->description($text('root_login')),
            'ports' => $schema->array()->required()->max(SshSettings::MAX_PORTS)->items($schema->integer()->min(1)->max(65535))->description($text('ports')),
            'max_auth_tries' => $schema->integer()->min(1)->max(10)->required()->description($text('max_auth_tries')),
            'login_grace_seconds' => $schema->integer()->min(10)->max(600)->required()->description($text('login_grace_seconds')),
        ];
    }

    protected function rules(): array
    {
        return [
            'password_auth' => ['required', 'boolean:strict'],
            'root_login' => ['required', 'string', 'in:'.implode(',', SshSettings::ROOT_LOGINS)],
            'ports' => ['required', 'array', 'list'],
            'max_auth_tries' => ['required', 'integer', 'between:1,10'],
            'login_grace_seconds' => ['required', 'integer', 'between:10,600'],
            'ports.*' => ['integer'],
        ];
    }

    public function check(array $input): array
    {
        $this->needsAgent();
        if (($blocker = GuardedChange::blocker()) !== null) {
            throw ValidationException::withMessages(['ports' => $blocker]);
        }
        $ports = SshSettings::ports(implode(', ', $input['ports']));
        if ($ports === null) {
            throw ValidationException::withMessages(['ports' => __('zimam.server_security.ssh.validation.ports')]);
        }
        // The agent refuses these; better now than after the owner's password.
        if (array_intersect($ports, [80, 443]) !== []) {
            $this->refuse('ports', 'ssh.web_port');
        }
        // The page shows the panel's last copy then and says so; the owner couldn't compare here.
        $this->now = $this->ask(new SshStatus) ?? throw ValidationException::withMessages(['ports' => __('zimam.server_security.ssh.unknown')]);

        return [
            'password_auth' => $input['password_auth'],
            'root_login' => $input['root_login'],
            'ports' => $ports,
            'max_auth_tries' => (int) $input['max_auth_tries'],
            'login_grace_seconds' => (int) $input['login_grace_seconds'],
        ];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $now = $this->now ?? $this->ask(new SshStatus) ?? throw ValidationException::withMessages(['ports' => __('zimam.server_security.ssh.unknown')]);
        $changes = array_map(fn (string $field): Change => new Change(
            new Words("zimam.server_security.ssh.fields.{$field}"),
            $this->side($field, $now[$field]),
            $this->side($field, $arguments[$field]),
        ), self::FIELDS);
        // The agent opens a new port before sshd moves, and closes an old one once the change is kept.
        $open = $this->text('changes.open');
        foreach (array_unique([...$now['ports'], ...$arguments['ports']]) as $port) {
            $changes[] = new Change($this->text('changes.firewall'), in_array($port, $now['ports'], true) ? $open : null, in_array($port, $arguments['ports'], true) ? $open : null, "ssh-{$port}");
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        return [
            new Words('zimam.server_security.ssh.save.description'),
            $this->text('notes.ports'),
            $this->text('notes.keys'),
            $this->text('notes.approve'),
        ];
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
        return app(SubmitAgentCommand::class)->run(new SshSettings(
            $arguments['password_auth'],
            $arguments['root_login'],
            $arguments['ports'],
            $arguments['max_auth_tries'],
            $arguments['login_grace_seconds'],
        ));
    }

    private function side(string $field, mixed $value): string|Words
    {
        return match (true) {
            $field === 'password_auth' => $this->onOff($value),
            // sshd may use one the form doesn't offer.
            $field === 'root_login' && in_array($value, SshSettings::ROOT_LOGINS, true) => new Words("zimam.server_security.ssh.fields.root_login_options.{$value}"),
            $field === 'root_login' && $value === 'yes' => $this->text('changes.root_yes'),
            $field === 'ports' => implode("\n", $value),
            default => (string) $value,
        };
    }
}
