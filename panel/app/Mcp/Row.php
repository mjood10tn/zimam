<?php

namespace App\Mcp;

use App\Github\Feature;

/** The rows of boxes on the approval page, in the order it shows them (D1). */
enum Row: string
{
    case Status = 'status';
    case Checks = 'checks';
    case Logs = 'logs';
    case Jobs = 'jobs';
    case Sites = 'sites';
    case Domains = 'domains';
    case SiteSecurity = 'site_security';
    case Deploys = 'deploys';
    case GithubRepositories = 'github_repositories';
    case Env = 'env';
    case Databases = 'databases';
    case Workers = 'workers';
    case Software = 'software';
    case Backups = 'backups';
    case Notifications = 'notifications';
    case ServerSecurity = 'server_security';
    case OsUpdates = 'os_updates';
    case ZimamUpdates = 'zimam_updates';

    /** @return list<self> the rows there are now: the one about GitHub only with the GitHub connection */
    public static function shown(): array
    {
        return array_values(array_filter(self::cases(), fn (self $row): bool => $row !== self::GithubRepositories || Feature::available()));
    }

    /** Whether there is anything to change here, so whether the row has a Write box. */
    public function hasWrite(): bool
    {
        return ! in_array($this, [self::Status, self::Logs, self::GithubRepositories], true);
    }

    public function label(): string
    {
        return __("zimam.ai.rows.{$this->value}");
    }

    /** What stands beside the Write box; a * marks what asks the owner each time. */
    public function approvalNote(): ?string
    {
        return match ($this) {
            self::Status, self::Checks, self::Logs, self::GithubRepositories => null,
            default => __("zimam.ai.row_notes.{$this->value}"),
        };
    }
}
