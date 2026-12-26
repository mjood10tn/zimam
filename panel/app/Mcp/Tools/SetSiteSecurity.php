<?php

namespace App\Mcp\Tools;

use App\Actions\SaveSiteSecurity;
use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Certificate;
use App\Models\Site;
use App\Support\IpEntry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * The Security tab's Save. Only the settings given change; the rest are sent
 * as they are stored. The users of password protection are no input: a
 * password would pass through the AI.
 */
final class SetSiteSecurity extends ApprovalTool
{
    /** The settings in the form's order. */
    private const SETTINGS = [
        'force_https', 'hsts_max_age', 'hsts_include_subdomains', 'headers_preset', 'block_risky_functions',
        'restrict_to_site_folder', 'ip_allow', 'ip_deny', 'password_protection',
    ];

    private const LISTS = ['ip_allow', 'ip_deny'];

    /** The form's options, 0 for off. */
    private const HSTS = [0 => 'off', 86400 => 'day', 2592000 => 'month', 31536000 => 'year'];

    private ?Site $read = null;

    public function schema(JsonSchema $schema): array
    {
        $text = fn (string $input): string => __("zimam.ai.tools.set_site_security.{$input}");
        $schemas = $this->siteSchema($schema);
        foreach (self::SETTINGS as $setting) {
            $schemas[$setting] = match (true) {
                $setting === 'hsts_max_age' => $schema->integer()->enum(array_keys(self::HSTS)),
                in_array($setting, self::LISTS, true) => $schema->array()->items($schema->string())->max(IpEntry::MAX_ENTRIES),
                default => $schema->boolean(),
            };
            $schemas[$setting]->description($text($setting));
        }

        return $schemas;
    }

    protected function rules(): array
    {
        $rules = $this->siteRules();
        foreach (self::SETTINGS as $setting) {
            $rules[$setting] = match (true) {
                $setting === 'hsts_max_age' => ['integer'],
                in_array($setting, self::LISTS, true) => ['array', 'list'],
                default => ['boolean:strict'],
            };
        }

        // The rules of a list's entries come last.
        return $rules + ['ip_allow.*' => ['string'], 'ip_deny.*' => ['string']];
    }

    public function check(array $input): array
    {
        $site = $this->read = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        $given = array_intersect_key($input, array_flip(self::SETTINGS));
        if (isset($given['hsts_max_age'])) {
            $given['hsts_max_age'] = (int) $given['hsts_max_age'];
            if (! isset(self::HSTS[$given['hsts_max_age']])) {
                $this->refuse('hsts_max_age', 'hsts_values');
            }
        }
        if (($given['force_https'] ?? false) && $site->certificate?->status !== Certificate::ISSUED) {
            throw ValidationException::withMessages(['force_https' => __('zimam.security.help.force_https_no_certificate')]);
        }
        if (($given['hsts_include_subdomains'] ?? false) && ($given['hsts_max_age'] ?? (int) $site->securitySettings->hsts_max_age) === 0) {
            $this->refuse('hsts_include_subdomains', 'hsts_off');
        }
        foreach (['block_risky_functions', 'restrict_to_site_folder'] as $setting) {
            if (isset($given[$setting]) && ! $site->runsPhp()) {
                $this->refuse($setting, 'no_php');
            }
        }
        foreach (self::LISTS as $list) {
            if (isset($given[$list])) {
                $this->checkAddresses($list, $given[$list]);
            }
        }
        if (($given['password_protection'] ?? false) && $site->basicAuthUsers()->doesntExist()) {
            $this->refuse('password_protection', 'no_users');
        }
        if ($given === [] || self::sent($site, $given) === self::stored($site)) {
            $this->refuse('site', 'nothing_changes');
        }

        return ['site' => $site->name] + $given;
    }

    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }

    public function changes(array $arguments): array
    {
        $site = $this->read($arguments['site']);
        $now = self::stored($site);
        $after = self::sent($site, $arguments);
        $changes = [$this->siteChange($site->name)];
        foreach (self::SETTINGS as $setting) {
            // Each one given, and one that another setting takes with it.
            if (array_key_exists($setting, $arguments) || $now[$setting] !== $after[$setting]) {
                $changes[] = new Change(new Words('zimam.security.fields.'.($setting === 'hsts_max_age' ? 'hsts' : $setting)), self::side($setting, $now[$setting]), self::side($setting, $after[$setting]));
            }
        }
        if (array_key_exists('password_protection', $arguments)) {
            $users = fn (bool $asked): Words => $this->text($asked ? 'changes.users_asked' : 'changes.users_not_asked');
            $changes[] = new Change(new Words('zimam.security.fields.users'), $users($now['password_protection']), $users($after['password_protection']));
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        $hsts = array_key_exists('hsts_max_age', $arguments) || array_key_exists('hsts_include_subdomains', $arguments);
        $site = $this->read($arguments['site']);
        $subdomains = self::stored($site)['hsts_include_subdomains'] || self::sent($site, $arguments)['hsts_include_subdomains'];
        $keys = array_keys(array_filter([
            'reload' => true,
            'allow' => ($arguments['ip_allow'] ?? []) !== [],
            'hsts' => $hsts && ! $subdomains,
            'hsts_subdomains' => $hsts && $subdomains,
        ]));

        return array_map(fn (string $key): Words => $this->text("notes.{$key}"), $keys);
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->read($arguments['site']);
        $state = self::sent($site, $arguments);
        foreach (self::LISTS as $list) {
            $state[$list] = implode("\n", $state[$list]);
        }

        // No users: the action sends those the site has.
        return app(SaveSiteSecurity::class)->run($site, $state);
    }

    /** The site as check() read it: its settings and certificate load once, so what is shown is what is sent. */
    private function read(string $name): Site
    {
        return $this->read ??= $this->site($name);
    }

    /**
     * The settings as they are stored, also one that needs what the site
     * doesn't have now: the next save turns it off, and the page says so.
     *
     * @return array<string, mixed>
     */
    private static function stored(Site $site): array
    {
        $state = [];
        foreach (self::SETTINGS as $setting) {
            $state[$setting] = $site->securitySettings->{$setting};
        }
        $state['hsts_max_age'] = (int) $state['hsts_max_age'] ?: null;
        foreach (self::LISTS as $list) {
            $state[$list] = IpEntry::lines(implode("\n", $state[$list] ?? []));
        }

        return $state;
    }

    /**
     * The settings as SaveSiteSecurity sends them, with $given over the stored
     * ones: a setting that needs a certificate, HSTS or PHP is off without it.
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function sent(Site $site, array $given): array
    {
        $state = [];
        foreach (self::SETTINGS as $setting) {
            $state[$setting] = array_key_exists($setting, $given) ? $given[$setting] : $site->securitySettings->{$setting};
        }
        $state['hsts_max_age'] = (int) $state['hsts_max_age'] ?: null;
        $state['force_https'] = $state['force_https'] && $site->certificate?->status === Certificate::ISSUED;
        $state['hsts_include_subdomains'] = $state['hsts_include_subdomains'] && $state['hsts_max_age'] !== null;
        foreach (self::LISTS as $list) {
            $state[$list] = IpEntry::lines(implode("\n", $state[$list] ?? []));
        }

        return $state;
    }

    /** @param list<string> $given */
    private function checkAddresses(string $list, array $given): void
    {
        $lines = IpEntry::lines(implode("\n", $given));
        // An entry of nothing, or of two lines, would send a list other than the one given.
        if (count($lines) !== count($given)) {
            $this->refuse($list, 'ip_each');
        }
        if (count($lines) > IpEntry::MAX_ENTRIES) {
            throw ValidationException::withMessages([$list => __('zimam.security.validation.too_many', ['max' => IpEntry::MAX_ENTRIES])]);
        }
        foreach ($lines as $i => $line) {
            if (($error = IpEntry::error($line)) !== null) {
                throw ValidationException::withMessages([$list => __('zimam.security.validation.line', ['line' => $i + 1, 'entry' => $line, 'error' => $error])]);
            }
        }
    }

    private static function side(string $setting, mixed $value): string|Words
    {
        return match (true) {
            $setting === 'hsts_max_age' => new Words('zimam.security.hsts.'.(self::HSTS[(int) $value] ?? 'off')),
            in_array($setting, self::LISTS, true) => implode("\n", $value),
            default => new Words($value ? 'zimam.ai.on' : 'zimam.ai.off'),
        };
    }
}
