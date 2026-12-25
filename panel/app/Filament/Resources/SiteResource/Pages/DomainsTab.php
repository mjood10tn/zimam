<?php

namespace App\Filament\Resources\SiteResource\Pages;

use App\Agent\Commands\SiteDomains;
use App\Agent\ServerStatus;
use App\Filament\Actions\ConfirmsPassword;
use App\Filament\Concerns\SubmitsSiteJobs;
use App\Models\Certificate;
use App\Models\Domain;
use App\Models\Site;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A site's Domains tab (v0.9.0, D1): the main domain and up to 20 extra
 * ones, which either redirect to it or serve the site. Every change submits
 * the site's whole new list as one site.domains job; the rows change only
 * when its outcome writes the list the agent reports (D4).
 */
class DomainsTab extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use SubmitsSiteJobs;

    #[Locked]
    public Site $site;

    /** Changes on every redirect click, so a refused one is drawn again from the stored value. */
    public int $redirectClicks = 0;

    public function addAction(): Action
    {
        return $this->guarded(
            Action::make('add')
                ->label(__('zimam.domains.add.label'))
                ->color('gray')
                ->modalHeading(fn (): string => __('zimam.domains.add.heading', ['name' => $this->site->name]))
                ->modalDescription(fn (): ?string => $this->reissueNote())
                ->modalSubmitActionLabel(__('zimam.domains.add.submit'))
                ->schema([
                    TextInput::make('domain')
                        ->label(__('zimam.domains.add.field'))
                        ->helperText(__('zimam.domains.add.field_help'))
                        ->required()
                        ->trim()
                        ->maxLength(253)
                        ->rule(fn (): Closure => $this->domainRule()),
                ])
                ->action(fn (array $data) => $this->change([...$this->site->aliasNames(), Domain::normalize((string) $data['domain'])], null)),
            fn (): ?string => $this->tooMany(),
        );
    }

    /** One click for the name most owners want. */
    public function addWwwAction(): Action
    {
        return $this->guarded(
            Action::make('addWww')
                ->label(fn (): string => __('zimam.domains.add_www.label', ['main' => $this->main()]))
                ->color('gray')
                ->visible(fn (): bool => ! in_array($this->wwwName(), $this->site->aliasNames(), true))
                ->requiresConfirmation(fn (): bool => $this->hasCertificate())
                ->modalHeading(fn (): string => __('zimam.domains.add_www.heading', ['main' => $this->main()]))
                ->modalDescription(fn (): ?string => $this->reissueNote())
                ->modalSubmitActionLabel(__('zimam.domains.add_www.submit'))
                ->action(fn () => $this->change([...$this->site->aliasNames(), $this->wwwName()], null)),
            fn (): ?string => $this->tooMany(),
        );
    }

    public function removeAction(): Action
    {
        return $this->guarded(
            ConfirmsPassword::apply(
                Action::make('remove')
                    ->label(__('zimam.domains.remove.label'))
                    ->extraAttributes(fn (array $arguments): array => ['aria-label' => __('zimam.domains.remove.heading', ['domain' => $arguments['domain'] ?? ''])])
                    ->color('danger')
                    ->link()
                    ->modalHeading(fn (array $arguments): string => __('zimam.domains.remove.heading', ['domain' => $arguments['domain'] ?? '']))
                    ->modalDescription(fn (): string => trim(__('zimam.domains.remove.description').' '.$this->reissueNote()))
                    ->modalSubmitActionLabel(__('zimam.domains.remove.submit'))
                    ->action(fn (array $arguments) => $this->change(array_values(array_diff($this->site->aliasNames(), [$arguments['domain'] ?? ''])), null)),
            ),
        );
    }

    /** Switches between redirecting the extra names and serving the site on them. */
    public function setRedirect(bool $redirect): void
    {
        $this->redirectClicks++;
        if ($redirect === $this->site->redirect_aliases || $this->site->aliasNames() === []) {
            return;
        }
        $this->change($this->site->aliasNames(), $redirect);
    }

    /**
     * Submits $aliases as the site's whole list. Nothing is stored yet: the
     * outcome writes what the agent says the site now answers on.
     *
     * @param  list<string>  $aliases
     */
    private function change(array $aliases, ?bool $redirect): void
    {
        $aliases = array_values(array_unique($aliases));
        sort($aliases, SORT_STRING);
        $command = new SiteDomains($this->site->name, $aliases, $redirect ?? $this->site->redirect_aliases);
        if (! $this->submit($command, __('zimam.domains.refused'))) {
            return;
        }
        $this->site->update(['last_error' => null]);
        Notification::make()->title(__('zimam.domains.submitted', ['name' => $this->site->name]))->body(__('zimam.domains.submitted_body'))->success()->send();
    }

    /** Why no more names can be added, or null. */
    private function tooMany(): ?string
    {
        return $this->site->aliases()->count() >= Site::MAX_ALIASES ? __('zimam.domains.validation.too_many', ['max' => Site::MAX_ALIASES]) : null;
    }

    /** What a typed name must be: a valid name that no site uses yet, and not the panel's. */
    private function domainRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $hostname = Domain::normalize(trim((string) $value));
            $panel = (string) (ServerStatus::current()?->data['panel_domain'] ?? '');
            match (true) {
                ! Domain::isValid($hostname) => $fail(__('zimam.domains.validation.invalid')),
                $hostname === $this->main() => $fail(__('zimam.domains.validation.main')),
                $panel !== '' && $hostname === $panel => $fail(__('zimam.domains.validation.panel')),
                Domain::where('hostname', $hostname)->exists() => $fail(__('zimam.domains.validation.taken')),
                default => null,
            };
        };
    }

    private function main(): string
    {
        return (string) $this->site->primaryDomain?->hostname;
    }

    private function wwwName(): string
    {
        return Domain::wwwOf($this->main());
    }

    private function hasCertificate(): bool
    {
        return $this->site->certificate?->status === Certificate::ISSUED;
    }

    /** What the owner must know before a change that reissues the certificate. */
    private function reissueNote(): ?string
    {
        return $this->hasCertificate() ? __('zimam.domains.reissue_warning') : null;
    }

    public function render(): View
    {
        return view('filament.sites.domains-tab', ['main' => $this->main(), 'aliases' => $this->site->aliasNames()]);
    }
}
