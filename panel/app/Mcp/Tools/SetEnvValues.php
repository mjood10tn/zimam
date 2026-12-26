<?php

namespace App\Mcp\Tools;

use App\Actions\WriteCredentialsToEnv;
use App\Agent\AgentClient;
use App\Agent\Commands\SiteEnvRead;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentNotFound;
use App\Agent\Exceptions\AgentUnavailable;
use App\Mcp\Change;
use App\Mcp\SiteCode;
use App\Mcp\SiteSetup;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\Site;
use App\Support\EnvFile;
use App\Support\MalformedEnvFile;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use SensitiveParameter;

/**
 * Keys of a site's .env, by name only: the owner types the values on the
 * request's page, so none passes through the AI or is stored (D6).
 */
final class SetEnvValues extends ApprovalTool
{
    private const MAX_KEYS = 50;

    private const KEY_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,127}\z/';

    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->siteSchema($schema),
            'keys' => $schema->array()->items($schema->string())->min(1)->max(self::MAX_KEYS)->required()->description(__('zimam.ai.tools.set_env_values.keys')),
        ];
    }

    protected function rules(): array
    {
        return [...$this->siteRules(), 'keys' => ['bail', 'required', 'array', 'list', 'min:1', 'max:'.self::MAX_KEYS]];
    }

    public function check(array $input): array
    {
        $keys = $input['keys'];
        foreach ($keys as $i => $key) {
            // Told by its place only: an AI may have put a value beside the name, or in its stead.
            if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
                $this->refuse("keys.{$i}", 'env_key');
            }
            if (in_array($key, array_slice($keys, 0, $i), true)) {
                $this->refuse("keys.{$i}", 'env_key_twice');
            }
        }
        $site = $this->site($input['site']);
        $this->needsIdle($site);
        $this->needsAgent();
        $this->mustBeWritable($site);

        return ['site' => $site->name, 'keys' => $keys];
    }

    public function target(array $arguments): ?Site
    {
        return Site::where('name', $arguments['site'])->first();
    }

    public function changes(array $arguments): array
    {
        $words = fn (string $key): Words => new Words("zimam.ai.tools.set_env_values.changes.{$key}");
        $changes = [$this->siteChange($arguments['site']), ...array_map(fn (string $key): Change => new Change($words('key'), $words('old'), $words('new'), $key), $arguments['keys'])];
        if ($this->site($arguments['site'])->workers()->exists()) {
            $changes[] = new Change($words('workers'), $words('workers_now'), $words('workers_after'));
        }

        return $changes;
    }

    /** The code that will run beside the values, or has: a tool in setup may change it while the owner types them. */
    public function beside(array $arguments): string
    {
        return SiteCode::of($this->site($arguments['site']))->fingerprint();
    }

    public function notes(array $arguments): array
    {
        return [$this->text('notes.applies'), $this->text('notes.code')];
    }

    public function typed(array $arguments): array
    {
        return $arguments['keys'];
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        $site = $this->site($arguments['site']);
        // From here on the .env holds the owner's values, so no code gets beside it without asking (D7).
        SiteSetup::end($site);
        try {
            return app(WriteCredentialsToEnv::class)->run($site, $typed);
        } catch (AgentUnavailable $e) {
            throw $e;
        } catch (AgentException) {
            // Its text can name the key of a broken line, which may be a piece of a value.
            $this->refuse('keys', 'env_not_written');
        }
    }

    /** What WriteCredentialsToEnv would refuse, before the owner has typed anything. A site without a .env gets one. */
    private function mustBeWritable(Site $site): void
    {
        try {
            EnvFile::parse(app(AgentClient::class)->call(new SiteEnvRead($site->name))->data['content'])->toString();
        } catch (AgentNotFound) {
        } catch (MalformedEnvFile $e) {
            $this->refuse('site', 'env_malformed', ['line' => $e->envLine]);
        }
    }
}
