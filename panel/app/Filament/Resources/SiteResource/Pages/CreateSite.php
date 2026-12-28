<?php

namespace App\Filament\Resources\SiteResource\Pages;

use App\Actions\CreateSite as CreateSiteAction;
use App\Agent\AgentHealth;
use App\Agent\Exceptions\AgentException;
use App\Agent\Exceptions\AgentValidationFailed;
use App\Agent\ServerStatus;
use App\Filament\Resources\SiteResource;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Creates a site through the CreateSite action. A refusal leaves no rows:
 * the agent's field errors land on the form, any other reason in a
 * notification.
 */
class CreateSite extends CreateRecord
{
    protected static string $resource = SiteResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string
    {
        return __('zimam.dashboard.sites.new');
    }

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return ['zimam-form'];
    }

    /**
     * The versions a new site can use: installed and still supported (§8.1),
     * straight from system.status, since php_versions may not be synced yet.
     *
     * @return array<string, string> version => label
     */
    public function phpVersionOptions(): array
    {
        return ServerStatus::current()?->sitePhpOptions() ?? [];
    }

    public function defaultPhpVersion(): ?string
    {
        $default = ServerStatus::current()?->data['php']['default'] ?? null;

        return array_key_exists((string) $default, $this->phpVersionOptions()) ? $default : null;
    }

    protected function getCreateFormAction(): Action
    {
        return AgentHealth::guard(parent::getCreateFormAction());
    }

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(CreateSiteAction::class)->run($data);
        } catch (AgentValidationFailed $e) {
            throw ValidationException::withMessages(collect($e->fields())->mapWithKeys(fn (string $message, string $field): array => ["data.{$field}" => $message])->all());
        } catch (AgentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            throw new Halt;
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return __('zimam.sites.create.submitted', ['name' => $this->record->name]);
    }

    protected function getRedirectUrl(): string
    {
        return SiteResource::getUrl('view', ['record' => $this->record]);
    }
}
