<?php

namespace App\Filament\Resources\SiteResource\Pages;

use App\Actions\DeleteSite;
use App\Actions\IssueCertificate;
use App\Actions\RetrySiteSetup;
use App\Actions\SwitchSitePhp;
use App\Agent\AgentHealth;
use App\Agent\Exceptions\AgentException;
use App\Agent\ServerStatus;
use App\Filament\Actions\ConfirmsPassword;
use App\Filament\Resources\SiteResource;
use App\Filament\Widgets\Warnings;
use App\Models\Certificate;
use App\Models\Deployment;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\SiteCredential;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\View\View;

/** A site's page: Overview, Jobs, Security, Deployments and Logs tabs; Issue certificate for an active site (§10); Switch PHP version for an active PHP site (§9.5); Retry for a site that failed to set up (§9.2); Delete for an active or failed one (§9.8). */
class ViewSite extends ViewRecord
{
    protected static string $resource = SiteResource::class;

    public function getTitle(): string
    {
        return $this->getRecord()->name;
    }

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return ['zimam-site'];
    }

    /** The site's name, its state in a sentence, its address, and the step that brings it further. */
    public function getHeader(): ?View
    {
        $site = $this->getRecord();
        $warnings = Warnings::forSite($site);

        return view('filament.opening', [
            'back' => [__('zimam.sites.title'), SiteResource::getUrl('index')],
            'headline' => $site->name,
            'lede' => match ($site->status) {
                Site::PROVISIONING => __('zimam.sites.lede.provisioning'),
                Site::DELETING => __('zimam.sites.lede.deleting'),
                default => Warnings::tally($warnings).' '.Warnings::sentence($warnings),
            },
            'address' => $site,
            'actions' => array_filter([$this->getAction('issueCertificate', false), $this->getAction('retry', false)], fn (Action $action): bool => $action->isVisible()),
        ]);
    }

    /** @return array<string, mixed> the Overview tab's data */
    public function bulletin(): array
    {
        $site = $this->getRecord();

        return [
            'site' => $site,
            'warnings' => Warnings::forSite($site),
            'job' => $site->jobs()->latest('id')->first(),
            'deployment' => $site->deployments()->where('status', Deployment::SUCCEEDED)->latest('finished_at')->first(),
            'passing' => $site->securityFindings->where('status', SecurityFinding::PASS)->count(),
            'checks' => $site->securityFindings->count(),
            'switchPhp' => $this->getAction('switchPhp', false),
            'delete' => $this->getAction('delete', false),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            AgentHealth::guard(
                Action::make('issueCertificate')
                    ->color('gray')
                    ->label(fn (Site $record): string => $record->certificate?->status === Certificate::FAILED
                        ? __('zimam.sites.certificate.retry')
                        : __('zimam.sites.certificate.issue'))
                    ->requiresConfirmation()
                    ->modalHeading(fn (Site $record): string => __('zimam.sites.certificate.heading', ['domain' => $record->primaryDomain?->hostname]))
                    ->modalDescription(__('zimam.sites.certificate.description'))
                    ->modalSubmitActionLabel(__('zimam.sites.certificate.issue'))
                    ->visible(fn (Site $record): bool => $record->status === Site::ACTIVE
                        && in_array($record->certificate?->status, [null, Certificate::FAILED], true))
                    ->action(fn (Site $record) => $this->issueCertificate($record)),
                fn (Site $record): ?string => $record->hasUnfinishedJob() ? __('zimam.sites.busy') : null,
            ),
            AgentHealth::guard(
                Action::make('switchPhp')
                    ->color('gray')
                    ->label(__('zimam.sites.switch.label'))
                    ->modalHeading(fn (Site $record): string => __('zimam.sites.switch.heading', ['name' => $record->name]))
                    ->modalDescription(__('zimam.sites.switch.description'))
                    ->modalSubmitActionLabel(__('zimam.sites.switch.submit'))
                    ->visible(fn (Site $record): bool => $record->runsPhp() && $record->status === Site::ACTIVE)
                    ->schema([
                        Select::make('php_version')
                            ->label(__('zimam.sites.fields.php_version'))
                            ->options(fn (): array => $this->switchPhpOptions())
                            ->noOptionsMessage(__('zimam.sites.switch.none'))
                            ->required()
                            ->in(fn (): array => array_keys($this->switchPhpOptions())),
                    ])
                    ->action(fn (Site $record, array $data) => $this->switchPhp($record, $data['php_version'])),
                fn (Site $record): ?string => $record->hasUnfinishedJob() ? __('zimam.sites.busy') : null,
            ),
            AgentHealth::guard(
                Action::make('retry')
                    ->color('gray')
                    ->label(__('zimam.sites.retry.label'))
                    ->visible(fn (Site $record): bool => $record->status === Site::FAILED && ! $record->deleteFailed())
                    ->action(fn (Site $record) => $this->retry($record)),
            ),
            AgentHealth::guard(
                ConfirmsPassword::apply(
                    Action::make('delete')
                        ->label(__('zimam.sites.delete.label'))
                        ->color('danger')
                        ->outlined()
                        ->modalHeading(fn (Site $record): string => __('zimam.sites.delete.heading', ['name' => $record->name]))
                        ->modalDescription(fn (Site $record): string => $record->credentials()->where('kind', SiteCredential::VALKEY)->exists()
                            ? __('zimam.sites.delete.description').' '.__('zimam.sites.delete.cache_keys')
                            : __('zimam.sites.delete.description'))
                        ->modalSubmitActionLabel(__('zimam.sites.delete.label'))
                        ->visible(fn (Site $record): bool => in_array($record->status, [Site::ACTIVE, Site::FAILED], true))
                        ->action(fn (Site $record, array $data) => $this->delete($record, (bool) ($data['drop_databases'] ?? false))),
                    [
                        Checkbox::make('drop_databases')
                            ->label(__('zimam.sites.delete.drop_databases'))
                            ->helperText(fn (): string => __('zimam.sites.delete.drop_databases_help', ['names' => $this->getRecord()->databases()->orderBy('name')->pluck('name')->implode(', ')]))
                            ->visible(fn (): bool => $this->getRecord()->databases()->exists()),
                    ],
                ),
                fn (Site $record): ?string => $record->hasUnfinishedJob() ? __('zimam.sites.busy') : null,
            ),
        ];
    }

    private function issueCertificate(Site $site): void
    {
        try {
            app(IssueCertificate::class)->run($site);
        } catch (AgentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }
        Notification::make()->title(__('zimam.sites.certificate.submitted', ['name' => $site->name]))->success()->send();
    }

    /** A site with nothing left on the server is gone at once; any other waits for its job. */
    private function delete(Site $site, bool $dropDatabases = false): void
    {
        try {
            $job = app(DeleteSite::class)->run($site, $dropDatabases);
        } catch (AgentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }
        Notification::make()->title(__($job === null ? 'zimam.sites.delete.done' : 'zimam.sites.delete.submitted', ['name' => $site->name]))->success()->send();
        $this->redirect(SiteResource::getUrl('index'));
    }

    /**
     * The versions the site can move to: installed, supported, and not the
     * one it runs.
     *
     * @return array<string, string> version => label
     */
    public function switchPhpOptions(): array
    {
        $options = ServerStatus::current()?->sitePhpOptions() ?? [];
        unset($options[$this->getRecord()->php_version]);

        return $options;
    }

    /** A refusal is shown as the agent worded it. */
    private function switchPhp(Site $site, string $version): void
    {
        try {
            app(SwitchSitePhp::class)->run($site, $version);
        } catch (AgentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }
        Notification::make()->title(__('zimam.sites.switch.submitted', ['name' => $site->name, 'version' => $version]))->success()->send();
    }

    private function retry(Site $site): void
    {
        try {
            app(RetrySiteSetup::class)->run($site);
        } catch (AgentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }
        Notification::make()->title(__('zimam.sites.retry.submitted', ['name' => $site->name]))->success()->send();
    }
}
