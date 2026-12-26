<?php

namespace App\Mcp\Tools;

use App\Actions\InstallService;
use App\Actions\ManagePhp;
use App\Actions\SubmitAgentCommand;
use App\Actions\SyncPhpVersions;
use App\Agent\Commands\NodeInstall;
use App\Agent\ServerStatus;
use App\Mcp\Change;
use App\Mcp\Words;
use App\Models\AgentJob;
use App\Models\PhpVersion;
use App\Models\ServerService;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** The Install of the PHP versions, Databases, Cache and Node.js pages. */
final class InstallSoftware extends ApprovalTool
{
    /** The page that words each one's state. */
    private const SERVICES = [ServerService::MYSQL => 'databases', ServerService::VALKEY => 'cache'];

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->enum(['php', 'mysql', 'valkey', 'node'])->required()->description(__('zimam.ai.tools.install_software.name')),
            'version' => $schema->string()->description(__('zimam.ai.tools.install_software.version')),
        ];
    }

    protected function rules(): array
    {
        return ['name' => ['required', 'string', 'in:php,mysql,valkey,node'], 'version' => ['string']];
    }

    public function check(array $input): array
    {
        $name = $input['name'];
        $version = $input['version'] ?? null;
        if (isset(self::SERVICES[$name])) {
            if ($version !== null) {
                $this->refuse('version', 'software.no_version');
            }
            $this->checkService($name);

            return ['name' => $name];
        }
        if ($version === null) {
            $this->refuse('version', 'software.version_needed');
        }
        $name === 'php' ? $this->checkPhp($version) : $this->checkNode($version);

        return ['name' => $name, 'version' => $version];
    }

    public function target(array $arguments): null
    {
        return null;
    }

    public function changes(array $arguments): array
    {
        $name = $arguments['name'];
        if (isset(self::SERVICES[$name])) {
            return [new Change($this->text("changes.{$name}"), $this->text('changes.not_installed'), $this->text('changes.installed'))];
        }
        $status = ServerStatus::current();
        if ($name === 'php') {
            $now = array_column($status->data['php']['installed'] ?? [], 'version');
            $after = [...$now, $arguments['version']];
            sort($after, SORT_NATURAL);

            return [new Change($this->text('changes.php'), implode("\n", $now), implode("\n", $after))];
        }
        $node = $status->data['node'] ?? [];
        $installed = $node['installed'] ?? false;
        $changes = [
            new Change($this->text('changes.node_major'), $installed ? $node['major'] : null, $arguments['version']),
            new Change($this->text('changes.node_release'), $installed ? $node['version'] : null, $this->text('changes.node_newest')),
        ];
        if ($installed && $node['major'] !== $arguments['version']) {
            $changes[] = new Change($this->text('changes.globals'), $this->text('changes.globals_now'), $this->text('changes.globals_after'));
        }

        return $changes;
    }

    public function notes(array $arguments): array
    {
        return match ($arguments['name']) {
            'php' => [$this->text('notes.php')],
            'mysql' => [new Words('zimam.databases.install.description')],
            'valkey' => [new Words('zimam.cache.install.description')],
            default => [$this->text('notes.node_deploys'), $this->text('notes.node_waits')],
        };
    }

    /** Only a switch of the Node.js major replaces something. */
    public function danger(array $arguments): bool
    {
        $node = ServerStatus::current()?->data['node'] ?? [];

        return $arguments['name'] === 'node' && ($node['installed'] ?? false) && $node['major'] !== $arguments['version'];
    }

    public function aboutServer(): bool
    {
        return true;
    }

    public function perform(array $arguments, #[SensitiveParameter] array $typed = []): ?AgentJob
    {
        return match ($arguments['name']) {
            'php' => app(ManagePhp::class)->install($arguments['version']),
            'node' => app(SubmitAgentCommand::class)->run(new NodeInstall($arguments['version'])),
            default => app(InstallService::class)->run($arguments['name']),
        };
    }

    private function checkService(string $name): void
    {
        $this->needsAgent();
        $status = ServerStatus::fresh() ?? throw new Halt;
        $page = self::SERVICES[$name];
        if ($status->serviceUnknown($name)) {
            throw ValidationException::withMessages(['name' => __("zimam.{$page}.unknown")]);
        }
        $row = ServerService::named($name)?->status;
        if ($status->service($name)['installed'] ?? $row === ServerService::INSTALLED) {
            $this->refuse('name', 'software.installed');
        }
        if ($row === ServerService::INSTALLING) {
            throw ValidationException::withMessages(['name' => __("zimam.{$page}.installing")]);
        }
    }

    private function checkPhp(string $version): void
    {
        $this->needsAgent();
        // As the page does on opening, but not while a job works on the rows.
        if (! PhpVersion::changing()) {
            app(SyncPhpVersions::class)->run();
        }
        if (! array_key_exists($version, PhpVersion::installable())) {
            $this->refuse('version', 'software.php_versions', ['version' => $version]);
        }
    }

    private function checkNode(string $major): void
    {
        $this->needsAgent();
        $node = (ServerStatus::fresh() ?? throw new Halt)->data['node'] ?? null;
        if ($node === null) {
            throw ValidationException::withMessages(['name' => __('zimam.node.unknown')]);
        }
        if (AgentJob::nodeWorking()) {
            throw ValidationException::withMessages(['name' => __('zimam.node.working')]);
        }
        $majors = array_column(array_filter($node['available'] ?? [], fn (array $release): bool => $release['supported']), 'major');
        if (! in_array($major, $majors, true)) {
            $this->refuse('version', 'software.node_majors', ['versions' => implode(', ', $majors)]);
        }
    }
}
