<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * A GitHub App this panel made for one account (v1.2.0). Its private key and
 * webhook secret are stored encrypted, since both are needed back.
 */
class GithubConnection extends Model
{
    /** What status() answers, from what GitHub said at checked_at. */
    public const CONNECTED = 'connected';

    public const SUSPENDED = 'suspended';

    /** It was installed, and GitHub doesn't know the installation or the app any more. */
    public const LOST = 'lost';

    /** The app was made and never installed. */
    public const UNFINISHED = 'unfinished';

    /** The same for an organization, whose owners may have to approve the installation first. GitHub doesn't tell. */
    public const AWAITING_APPROVAL = 'awaiting_approval';

    public const ORGANIZATION = 'Organization';

    /** repository_selection. */
    public const ALL_REPOSITORIES = 'all';

    public const SELECTED_REPOSITORIES = 'selected';

    protected $fillable = [
        'app_id', 'client_id', 'slug', 'html_url', 'account_id', 'account_login', 'account_type',
        'private_key', 'webhook_secret', 'installation_id', 'repository_selection', 'suspended_at', 'checked_at',
    ];

    protected $hidden = ['private_key', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'app_id' => 'integer',
            'account_id' => 'integer',
            'installation_id' => 'integer',
            'private_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'suspended_at' => 'immutable_datetime',
            'checked_at' => 'immutable_datetime',
        ];
    }

    public function status(): string
    {
        return match (true) {
            $this->isInstalled() => $this->suspended_at === null ? self::CONNECTED : self::SUSPENDED,
            // Kept when an installation goes, so it tells the two apart.
            $this->repository_selection !== null => self::LOST,
            $this->account_type === self::ORGANIZATION && $this->checked_at !== null => self::AWAITING_APPROVAL,
            default => self::UNFINISHED,
        };
    }

    /** As GitHub said at checked_at. */
    public function isInstalled(): bool
    {
        return $this->installation_id !== null;
    }

    /** Whether the owner still has to install the app on GitHub for the first time. */
    public function awaitsInstallation(): bool
    {
        return in_array($this->status(), [self::UNFINISHED, self::AWAITING_APPROVAL], true);
    }

    /** @return Builder<SiteRepository> the rows of the sites that deploy through this connection's account */
    public function repositories(): Builder
    {
        return SiteRepository::query()
            ->where('source', SiteRepository::SOURCE_GITHUB_APP)
            ->where('github_account_id', $this->account_id);
    }

    /** @return Collection<int, Site> the sites that deploy through this connection's account */
    public function sites(): Collection
    {
        return Site::whereIn('id', $this->repositories()->select('site_id'))->orderBy('name')->get();
    }

    /** Where the owner allows the app to read repositories. */
    public function installUrl(): string
    {
        return 'https://github.com/apps/'.rawurlencode($this->slug).'/installations/new';
    }

    /** Where the owner changes which repositories are allowed. */
    public function manageUrl(): string
    {
        return $this->accountSettingsUrl()."/installations/{$this->installation_id}";
    }

    /** The app's own settings, where it can be deleted: GitHub has no API for that. */
    public function appUrl(): string
    {
        return $this->accountSettingsUrl().'/apps/'.rawurlencode($this->slug);
    }

    public static function isValidLogin(string $value): bool
    {
        return preg_match('/^'.SiteRepository::OWNER_PATTERN.'\z/', $value) === 1;
    }

    /** @param  ?string  $organization  null for the personal account of whoever is signed in to GitHub */
    public static function settingsUrl(?string $organization): string
    {
        return $organization === null
            ? 'https://github.com/settings'
            : 'https://github.com/organizations/'.rawurlencode($organization).'/settings';
    }

    private function accountSettingsUrl(): string
    {
        return self::settingsUrl($this->account_type === self::ORGANIZATION ? $this->account_login : null);
    }
}
