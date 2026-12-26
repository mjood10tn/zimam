<?php

namespace App\Mcp\Tools;

use App\Actions\SubmitAgentCommand;
use App\Agent\Commands\Fail2banStatus;
use App\Agent\Commands\Fail2banUnban;
use App\Mcp\Change;
use App\Mcp\Tools\Concerns\ReadsServer;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Fail2banJail;
use Carbon\CarbonImmutable;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Server security's Unban. The agent lists a jail's newest bans only, so for a
 * jail that bans more, an address it doesn't list can be given, as on the page.
 */
final class UnbanAddress extends ApprovalTool
{
    use ReadsServer;

    /** @var list<array<string, mixed>>|null the running jails, asked once by check() */
    private ?array $jails = null;

    public function schema(JsonSchema $schema): array
    {
        return [
            'address' => $schema->string()->required()->description(__('zimam.ai.tools.unban_address.address')),
            'jail' => $schema->string()->enum(array_keys(Fail2banJail::DEFAULTS))->description(__('zimam.ai.tools.unban_address.jail')),
        ];
    }

    protected function rules(): array
    {
        return ['address' => ['required', 'string'], 'jail' => ['string', 'in:'.implode(',', array_keys(Fail2banJail::DEFAULTS))]];
    }

    public function check(array $input): array
    {
        $this->needsAgent();
        $address = trim($input['address']);
        if (! Fail2banJail::isAddress($address)) {
            throw ValidationException::withMessages(['address' => __('zimam.server_security.fail2ban.validation.address')]);
        }
        // As fail2ban writes it, so 2001:DB8::1 is found too.
        $address = inet_ntop(inet_pton($address));
        $jails = array_column($this->jails = $this->running(), null, 'name');
        if ($jails === []) {
            $this->refuse('address', 'fail2ban.not_running');
        }
        $jail = $input['jail'] ?? null;
        if ($jail === null) {
            $banning = array_keys(array_filter($jails, fn (array $j): bool => self::ban($j, $address) !== null));
            if (count($banning) > 1) {
                $this->refuse('jail', 'fail2ban.which_jail');
            }
            $jail = $banning[0] ?? $this->refuse('address', 'fail2ban.not_banned');
        }
        if (! isset($jails[$jail]) || (self::ban($jails[$jail], $address) === null && ! self::cut($jails[$jail]))) {
            $this->refuse('address', 'fail2ban.not_banned');
        }

        return ['address' => $address, 'jail' => $jail];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $jail = array_column($this->jails ?? $this->running(), null, 'name')[$arguments['jail']] ?? null;
        $ban = $jail === null ? null : self::ban($jail, $arguments['address']);
        $name = new Words("zimam.server_security.fail2ban.jails.{$arguments['jail']}");

        return [
            new Change(new Words('zimam.server_security.fail2ban.unban_address.address'), $arguments['address'], $arguments['address']),
            new Change(new Words('zimam.server_security.fail2ban.unban_address.jail'), $name, $name),
            new Change(
                $this->text('changes.ban'),
                match (true) {
                    $ban !== null => $this->when(CarbonImmutable::parse($ban['until'])),
                    $jail !== null && self::cut($jail) => $this->text('changes.not_listed'),
                    default => $this->text('changes.not_banned'),
                },
                $this->text('changes.not_banned'),
            ),
        ];
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.again')];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return app(SubmitAgentCommand::class)->run(new Fail2banUnban($arguments['jail'], $arguments['address']));
    }

    /** @return list<array<string, mixed>> Zimam's running jails with their bans */
    private function running(): array
    {
        $status = $this->ask(new Fail2banStatus) ?? throw new Halt;

        return array_values(array_filter($status['jails'] ?? [], fn (array $jail): bool => isset(Fail2banJail::DEFAULTS[$jail['name']])));
    }

    /**
     * @param  array<string, mixed>  $jail
     * @return array{address: string, until: string}|null
     */
    private static function ban(array $jail, string $address): ?array
    {
        return array_column($jail['banned'], null, 'address')[$address] ?? null;
    }

    /** @param array<string, mixed> $jail whether it bans more than the agent listed */
    private static function cut(array $jail): bool
    {
        return ($jail['total'] ?? 0) > count($jail['banned']);
    }
}
