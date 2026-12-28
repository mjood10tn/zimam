<?php

namespace App\Models;

use App\Agent\AgentClient;
use App\Agent\AgentHealth;
use App\Agent\Commands\FirewallStatus;
use App\Agent\Exceptions\AgentException;
use App\Support\IpEntry;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * A UFW rule Zimam owns (R06-D3), copied from firewall.status: the owner's
 * own, and the locked ones the agent keeps (one per SSH port, http, https),
 * which the panel never sends. The patterns and limits mirror the agent's
 * FirewallRule, anchored with \z.
 */
class FirewallRule extends Model
{
    public const KEY_PATTERN = '/^[a-z][a-z0-9-]{0,22}[a-z0-9]\z/';

    public const ACTIONS = ['allow', 'deny', 'limit'];

    public const PROTOS = ['tcp', 'udp'];

    /** The agent's caps: rules per list, sources per rule. */
    public const MAX_RULES = 100;

    public const MAX_SOURCES = 20;

    protected $fillable = ['key', 'action', 'proto', 'port_from', 'port_to', 'from', 'locked'];

    protected function casts(): array
    {
        return ['from' => 'array', 'locked' => 'boolean', 'port_from' => 'integer', 'port_to' => 'integer'];
    }

    /** A key the agent keeps for itself (contract.LockedFirewallRule). */
    public static function isLockedKey(string $key): bool
    {
        return $key === 'http' || $key === 'https' || str_starts_with($key, 'ssh-');
    }

    /**
     * Why a rule can't have this key, or null: its shape, and the keys the
     * agent keeps. Whether another rule has it depends on the list it joins,
     * so that isn't checked here.
     */
    public static function keyError(mixed $key): ?string
    {
        return match (true) {
            ! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1 => __('zimam.server_security.firewall.validation.key'),
            self::isLockedKey($key) => __('zimam.server_security.firewall.validation.key_locked'),
            default => null,
        };
    }

    /**
     * Why a rule can't be saved from $data (the firewall form's fields), by
     * field; $editing keeps its key. The form calls this for the key, the last
     * port and the sources; the required, range and option rules are also the
     * form fields' own, and both must match. MAX_RULES is the list's limit,
     * not checked here.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string> field => message
     */
    public static function errors(array $data, ?self $editing): array
    {
        $rules = [];
        if ($editing === null) {
            $rules['key'] = ['bail', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                if (($error = self::keyError($value)) !== null) {
                    $fail($error);
                }
            }, Rule::unique(self::class, 'key')];
        }
        $rules += [
            'action' => ['bail', 'required', 'string', Rule::in(self::ACTIONS)],
            'proto' => ['bail', 'required', 'string', Rule::in(self::PROTOS)],
            'port_from' => ['bail', 'required', 'numeric', 'integer', 'min:1', 'max:65535'],
            // Empty means the first port alone.
            'port_to' => ['bail', 'nullable', 'numeric', 'integer', 'min:1', 'max:65535', function (string $attribute, mixed $value, Closure $fail) use ($data): void {
                $from = $data['port_from'] ?? null;
                if (is_numeric($from) && (int) $value < (int) $from) {
                    $fail(__('zimam.server_security.firewall.validation.port_order'));
                }
            }],
            'from' => ['bail', 'nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                $lines = IpEntry::lines($value);
                if (count($lines) > self::MAX_SOURCES) {
                    $fail(__('zimam.server_security.firewall.validation.too_many_sources'));

                    return;
                }
                foreach ($lines as $i => $line) {
                    if (($error = IpEntry::error($line)) !== null) {
                        $fail(__('zimam.server_security.firewall.validation.from', ['line' => $i + 1, 'error' => $error]));

                        return;
                    }
                }
            }],
        ];
        $validator = Validator::make($data, $rules, [
            'key.unique' => __('zimam.server_security.firewall.validation.key_taken'),
        ], array_map(fn (string $field): string => Str::lcfirst(__("zimam.server_security.firewall.fields.{$field}")), array_combine(array_keys($rules), array_keys($rules))));

        return array_map(fn (array $messages): string => $messages[0], $validator->errors()->toArray());
    }

    /**
     * The order the firewall's page lists the rules in: the locked ones first.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInOrder(Builder $query): void
    {
        $query->orderByDesc('locked')->orderBy('key');
    }

    /**
     * firewall.status, with the panel's rows brought in line with it (R06-D3).
     * Null when the agent doesn't answer: the rows then stay as they are, as
     * they do without $sync.
     *
     * @return array<string, mixed>|null
     */
    public static function readStatus(bool $sync = true): ?array
    {
        if (! app(AgentHealth::class)->isReachable()) {
            return null;
        }
        try {
            $status = app(AgentClient::class)->call(new FirewallStatus)->data;
        } catch (AgentException) {
            return null;
        }
        if ($sync) {
            self::syncFrom($status);
        }

        return $status;
    }

    /** "80", or "9000–9010" for a range. */
    public function ports(): string
    {
        return $this->port_from === $this->port_to ? (string) $this->port_from : "{$this->port_from}–{$this->port_to}";
    }

    /** @return array<string, mixed> the rule as firewall.rules takes it */
    public function spec(): array
    {
        return ['id' => $this->key, 'action' => $this->action, 'proto' => $this->proto, 'port_from' => $this->port_from, 'port_to' => $this->port_to, 'from' => array_values($this->from)];
    }

    /**
     * Makes the rows what firewall.status reports: its rules and locked rules.
     *
     * @param  array<string, mixed>  $status
     */
    public static function syncFrom(array $status): void
    {
        $keep = [];
        foreach ([[$status['rules'] ?? [], false], [$status['locked'] ?? [], true]] as [$rules, $locked]) {
            foreach ($rules as $r) {
                $keep[] = $r['id'];
                self::query()->updateOrCreate(['key' => $r['id']], [
                    'action' => $r['action'], 'proto' => $r['proto'], 'port_from' => $r['port_from'], 'port_to' => $r['port_to'],
                    'from' => array_values($r['from']), 'locked' => $locked,
                ]);
            }
        }
        self::query()->whereNotIn('key', $keep)->delete();
    }
}
