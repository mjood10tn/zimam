@php
    use App\Models\Deployment;
    use App\Models\Site;
    use App\Models\SiteRepository;
    use App\Support\DisplayTime;

    // A site that is read through the GitHub connection has no key and no webhook to set up.
    $usesGithub = $repository?->usesGithub() ?? false;
    $connected = $repository?->isConnected() ?? false;
    $pickSource = $githubAvailable && ! $connected;
    $connectingGithub = $usesGithub && ! $connected && $site->hasUnfinishedJob();
    $canSwitch = $githubAvailable && $repository?->usesDeployKey();
@endphp

{{--
    A site's Deployments tab (R02-D2–D12). What a visit is mostly for comes first: the deployments and the releases,
    then the setup. Until there is a repository, the setup is only its form. Every sheet has a key, so one that
    appears leaves the once-shown secrets of the others in the browser.
--}}
<div class="zimam-stack" @if ($polling) wire:poll.5s="mountedActions.length || $refresh()" @endif>
    @if ($repository !== null)
        <x-filament::section wire:key="sheet-deployments" :heading="__('zimam.deployments.list.heading')" :description="__('zimam.deployments.deploy.help', ['branch' => $repository->branch])">
            <x-slot name="afterHeader">
                <x-filament::button wire:click="deployNow" :disabled="! $repository->isConnected() || $site->hasUnfinishedJob() || ! app(\App\Agent\AgentHealth::class)->isReachable()">
                    {{ __('zimam.deployments.deploy.label') }}
                </x-filament::button>
            </x-slot>

            @if ($blocker = $site->jobBlocker())
                <p class="zimam-quiet">{{ $blocker }}</p>
            @endif

            @if ($deployments->isEmpty())
                <p class="zimam-quiet">{{ __('zimam.deployments.list.empty') }}</p>
            @else
                <ul>
                    @foreach ($deployments as $deployment)
                        @php($when = DisplayTime::format($deployment->created_at, 'j M Y H:i'))
                        <x-status-row
                            wire:key="deployment-{{ $deployment->id }}"
                            :name="__('zimam.deployments.triggers.'.$deployment->trigger).($deployment->creator ? ' · '.$deployment->creator->name : '')"
                            :age="$when"
                            :state="__('zimam.jobs.status.'.$deployment->status)"
                            :severity="$deployment->status === Deployment::FAILED ? 'critical' : null"
                            :pending="! $deployment->isFinished()"
                        >
                            @if ($deployment->commit)
                                <span>{{ __('zimam.deployments.list.commit') }} <code>{{ substr($deployment->commit, 0, 7) }}</code></span>
                            @endif
                            @if ($deployment->release)
                                <span>{{ __('zimam.deployments.list.release') }} <code>{{ $deployment->release }}</code></span>
                            @endif
                            <button type="button" class="zimam-link" wire:click="showLog({{ $deployment->id }})">{{ __('zimam.deployments.list.log') }}<span class="sr-only">, {{ $when }}</span></button>
                            @if ($waiting = $deployment->agentJob?->waitingForGithub())
                                <p class="zimam-quiet">{{ $waiting }}</p>
                            @endif
                            @if ($deployment->error_message)
                                <p class="zimam-error">{{ $deployment->error_message }}</p>
                            @endif
                        </x-status-row>
                    @endforeach
                </ul>
            @endif

            @if ($logDeploymentRow !== null)
                <h3 class="zimam-subhead">{{ __('zimam.deployments.list.log_of', ['when' => DisplayTime::format($logDeploymentRow->created_at, 'j M Y H:i')]) }}</h3>
                <livewire:job-log :agent-job="$logDeploymentRow->agentJob" :key="'deployment-log-'.$logDeploymentRow->id" />
            @endif
        </x-filament::section>

        <x-filament::section wire:key="sheet-releases" :heading="__('zimam.deployments.releases.heading')" :description="__('zimam.deployments.releases.help')">
            @if ($repository->isConnected() && $releases === null)
                <p class="zimam-quiet">{{ $releasesError ?? __('zimam.deployments.releases.unknown') }}</p>
            @elseif (($releases['releases'] ?? []) === [])
                <p class="zimam-quiet">{{ __('zimam.deployments.releases.empty') }}</p>
            @else
                <ul>
                    @foreach ($releases['releases'] as $release)
                        <li class="zimam-row" wire:key="release-{{ $release['id'] }}">
                            <span class="zimam-row-name"><code>{{ $release['id'] }}</code></span>
                            @if ($release['active'])
                                <x-filament::badge>{{ __('zimam.deployments.releases.live') }}</x-filament::badge>
                            @else
                                {{ ($this->rollbackAction)(['release' => $release['id']]) }}
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    @endif

    <x-filament::section wire:key="sheet-repository" :heading="__('zimam.deployments.repository.heading')">
        @if ($connectingGithub)
            <p class="zimam-quiet">{{ __('zimam.deployments.github.connecting') }}</p>
        @elseif ($usesGithub && $connected)
            <x-fact-grid>
                <div>
                    <dt>{{ __('zimam.deployments.github.repository') }}</dt>
                    <dd><a class="zimam-link" href="https://github.com/{{ $repository->repository }}" target="_blank" rel="noopener noreferrer">{{ $repository->repository }}</a></dd>
                </div>
                <div>
                    <dt>{{ __('zimam.deployments.fields.branch') }}</dt>
                    <dd>{{ $repository->branch }}</dd>
                </div>
                @if ($githubConnection !== null)
                    <div>
                        <dt>{{ __('zimam.deployments.github.account') }}</dt>
                        <dd>{{ __('zimam.deployments.github.account_value', ['account' => $githubConnection->account_login]) }}</dd>
                    </div>
                @endif
            </x-fact-grid>
            @if ($githubProblem !== null)
                <p class="zimam-note"><strong class="zimam-word-warning">{{ __('zimam.dashboard.severity.warning') }}</strong> {{ $githubProblem }}</p>
            @endif
            @if ($oldKeyDeleted)
                <div class="zimam-text zimam-spaced">
                    <p>{{ __('zimam.deployments.github.'.($oldKeyRepository === null ? 'left_unnamed' : 'left'), ['repository' => $oldKeyRepository, 'url' => $repository->webhookUrl()]) }}</p>
                </div>
                @if ($oldKeyRepository !== null)
                    <div class="zimam-buttons">
                        <x-filament::button tag="a" color="gray" :href="SiteRepository::settingsUrl($oldKeyRepository, 'keys')" target="_blank" rel="noopener noreferrer">{{ __('zimam.deployments.key.link') }}</x-filament::button>
                        <x-filament::button tag="a" color="gray" :href="SiteRepository::settingsUrl($oldKeyRepository, 'hooks')" target="_blank" rel="noopener noreferrer">{{ __('zimam.deployments.github.left_hooks') }}</x-filament::button>
                    </div>
                @endif
            @endif
            @if ($githubAvailable && $choosing)
                <div class="zimam-spaced"><livewire:github-repository-picker :site="$site" key="github-picker-change" /></div>
            @endif
            <div class="zimam-buttons">
                @if ($githubAvailable)
                    <x-filament::button color="gray" wire:click="$toggle('choosing')">{{ __($choosing ? 'zimam.deployments.github.keep' : 'zimam.deployments.github.change') }}</x-filament::button>
                    @if ($githubProblem !== null)
                        <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\Github::getUrl()">{{ __('zimam.deployments.github.page') }}</x-filament::button>
                    @endif
                @endif
                {{ $this->useDeployKeyAction }}
            </div>
        @elseif ($canSwitch && $choosing)
            <livewire:github-repository-picker :site="$site" key="github-picker-switch" />
            <div class="zimam-buttons">
                <x-filament::button color="gray" wire:click="$toggle('choosing')">{{ __('zimam.deployments.github.keep_key') }}</x-filament::button>
            </div>
        @else
            @if ($pickSource)
                {{ $this->sourceForm }}
            @endif
            @if ($pickSource && ($sourceData['source'] ?? null) === SiteRepository::SOURCE_GITHUB_APP)
                <div class="zimam-spaced">
                    @if ($hasGithubConnection)
                        <livewire:github-repository-picker :site="$site" :primary="$repository === null" :key="'github-picker-'.($repository->id ?? 'new')" />
                    @else
                        <p class="zimam-quiet">{{ __('zimam.deployments.github.none') }}</p>
                        <div class="zimam-buttons">
                            <x-filament::button tag="a" :color="$repository === null ? 'primary' : 'gray'" :href="\App\Filament\Pages\Github::getUrl()">{{ __('zimam.deployments.github.page') }}</x-filament::button>
                        </div>
                    @endif
                </div>
            @else
                <form wire:submit="connect" @class(['zimam-spaced' => $pickSource])>
                    {{ $this->repositoryForm }}
                    <div class="zimam-buttons">
                        <x-filament::button type="submit" :color="$repository === null ? 'primary' : 'gray'" :disabled="$site->hasUnfinishedJob() || ! app(\App\Agent\AgentHealth::class)->isReachable()">
                            {{ $repository === null ? __('zimam.deployments.repository.connect') : __('zimam.deployments.repository.update') }}
                        </x-filament::button>
                    </div>
                </form>
            @endif
            @if ($repository === null && ($blocker = $site->jobBlocker()))
                <p class="zimam-note">{{ $blocker }}</p>
            @endif
            @if ($canSwitch)
                <div class="zimam-text zimam-spaced">
                    <p>{{ __('zimam.deployments.github.'.($hasGithubConnection ? 'switch_help' : 'switch_none')) }}</p>
                </div>
                <div class="zimam-buttons">
                    @if ($hasGithubConnection)
                        <x-filament::button color="gray" wire:click="$toggle('choosing')">{{ __('zimam.deployments.github.switch') }}</x-filament::button>
                    @else
                        <x-filament::button tag="a" color="gray" :href="\App\Filament\Pages\Github::getUrl()">{{ __('zimam.deployments.github.switch') }}</x-filament::button>
                    @endif
                </div>
            @endif
        @endif
    </x-filament::section>

    @if ($repository !== null && ! $usesGithub)
        <x-filament::section wire:key="sheet-key" :heading="__('zimam.deployments.key.heading')">
            @if ($repository->isConnected())
                <div class="zimam-text">
                    <p>{{ __('zimam.deployments.key.hint') }}</p>
                    <pre class="zimam-code">{{ $repository->deploy_key_public }}</pre>
                    <p>{{ __('zimam.deployments.key.fingerprint') }} <code>{{ $repository->deploy_key_fingerprint }}</code></p>
                </div>
                <div class="zimam-buttons" x-data="{ copied: null }">
                    <x-filament::button color="gray" x-on:click="navigator.clipboard.writeText({{ Js::from($repository->deploy_key_public) }}).then(() => { copied = true; setTimeout(() => copied = null, 2000) }, () => copied = false)">
                        {{ __('zimam.deployments.copy') }}
                    </x-filament::button>
                    <x-filament::button tag="a" color="gray" href="{{ $repository->keyPageUrl() }}" target="_blank" rel="noopener noreferrer">{{ __('zimam.deployments.key.link') }}</x-filament::button>
                    <span role="status" class="zimam-said">
                        <span x-show="copied === true" x-cloak>{{ __('zimam.deployments.copied') }}</span>
                        <span x-show="copied === false" x-cloak>{{ __('zimam.deployments.copy_failed') }}</span>
                    </span>
                </div>
            @else
                <p class="zimam-quiet">{{ __('zimam.deployments.key.pending') }}</p>
            @endif
        </x-filament::section>

        <x-filament::section wire:key="sheet-webhook" :heading="__('zimam.deployments.webhook.heading')">
            <div class="zimam-text">
                <p>{{ __('zimam.deployments.webhook.setup', ['url' => $repository->webhookUrl()]) }}</p>
            </div>
            <x-fact-grid class="zimam-spaced">
                <div>
                    <dt>{{ __('zimam.deployments.webhook.url') }}</dt>
                    <dd><code>{{ $repository->webhookUrl() }}</code></dd>
                </div>
                <div>
                    <dt>{{ __('zimam.deployments.webhook.secret') }}</dt>
                    {{-- Rendered with the secret only in the response that made it; wire:ignore keeps it on screen through later polls, and a new key swaps in a new one. --}}
                    <dd wire:ignore wire:key="webhook-secret-{{ $webhookRevealKey ?? 'none' }}">
                        @if ($revealedWebhookSecret !== null)
                            <code>{{ $revealedWebhookSecret }}</code>
                            <p class="zimam-word-warning">{{ __('zimam.deployments.once') }}</p>
                        @else
                            {{ __('zimam.deployments.webhook.hidden') }}
                        @endif
                    </dd>
                </div>
            </x-fact-grid>
            <div class="zimam-buttons">{{ $this->regenerateWebhookSecretAction }}</div>
        </x-filament::section>
    @endif

    @if ($repository !== null)
        <x-filament::section wire:key="sheet-deploy-url" :heading="__('zimam.deployments.deploy_url.heading')">
            <div class="zimam-text">
                <p>{{ __('zimam.deployments.deploy_url.help') }}</p>
                {{-- As the webhook secret above: the token is in this response only. --}}
                <div wire:ignore wire:key="deploy-url-{{ $deployUrlRevealKey ?? 'none' }}">
                    @if ($revealedDeployToken !== null)
                        <code>{{ $repository->deployUrl($revealedDeployToken) }}</code>
                        <p class="zimam-word-warning">{{ __('zimam.deployments.once') }}</p>
                    @else
                        {{ __('zimam.deployments.deploy_url.hidden') }}
                    @endif
                </div>
            </div>
            <div class="zimam-buttons">{{ $this->regenerateDeployUrlAction }}</div>
        </x-filament::section>

        <x-filament::section wire:key="sheet-settings" :heading="__('zimam.deployments.settings.heading')">
            <form wire:submit="saveSettings">
                {{ $this->settingsForm }}
                <div class="zimam-buttons">
                    <x-filament::button type="submit" color="gray">{{ __('zimam.deployments.settings.save') }}</x-filament::button>
                    @if ($site->type === Site::LARAVEL)
                        <x-filament::button type="button" color="gray" wire:click="applyLaravelPreset">{{ __('zimam.deployments.settings.laravel_preset') }}</x-filament::button>
                    @endif
                </div>
            </form>
        </x-filament::section>
    @endif

    <x-filament-actions::modals />
</div>
