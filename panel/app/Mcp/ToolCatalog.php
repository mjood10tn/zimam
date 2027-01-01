<?php

namespace App\Mcp;

use Illuminate\Support\Str;

/**
 * Every tool, the row whose box it needs, and whether it asks the owner
 * (D4). The approval page, the list of tools and the refusals all read this
 * one list, so they can't disagree (D10).
 */
final class ToolCatalog
{
    /** @var array<string, array{Row, ToolKind}> */
    public const TOOLS = [
        'get_health' => [Row::Status, ToolKind::Read],
        'get_server_status' => [Row::Status, ToolKind::Read],
        'get_metrics' => [Row::Status, ToolKind::Read],

        'get_security_checks' => [Row::Checks, ToolKind::Read],
        'run_security_checks' => [Row::Checks, ToolKind::Write],

        'list_logs' => [Row::Logs, ToolKind::Read],
        'read_log' => [Row::Logs, ToolKind::Read],

        'list_jobs' => [Row::Jobs, ToolKind::Read],
        'get_job' => [Row::Jobs, ToolKind::Read],
        'cancel_job' => [Row::Jobs, ToolKind::Write],

        'list_sites' => [Row::Sites, ToolKind::Read],
        'get_site' => [Row::Sites, ToolKind::Read],
        'create_site' => [Row::Sites, ToolKind::Write],
        'retry_site_setup' => [Row::Sites, ToolKind::Write],
        'switch_php' => [Row::Sites, ToolKind::Write],
        'delete_site' => [Row::Sites, ToolKind::Approval],

        'get_domains' => [Row::Domains, ToolKind::Read],
        'add_domain' => [Row::Domains, ToolKind::Write],
        'issue_certificate' => [Row::Domains, ToolKind::Write],
        'remove_domain' => [Row::Domains, ToolKind::Approval],

        'get_site_security' => [Row::SiteSecurity, ToolKind::Read],
        'set_site_security' => [Row::SiteSecurity, ToolKind::Approval],

        'get_repository' => [Row::Deploys, ToolKind::Read],
        'list_deployments' => [Row::Deploys, ToolKind::Read],
        'list_releases' => [Row::Deploys, ToolKind::Read],
        'deploy' => [Row::Deploys, ToolKind::Write],
        'set_deploy_settings' => [Row::Deploys, ToolKind::Write],
        'connect_repository' => [Row::Deploys, ToolKind::SetupApproval],
        'set_deploy_script' => [Row::Deploys, ToolKind::SetupApproval],
        'rollback_site' => [Row::Deploys, ToolKind::Approval],

        'list_github_repositories' => [Row::GithubRepositories, ToolKind::Read],

        'list_env_keys' => [Row::Env, ToolKind::Read],
        'set_env_values' => [Row::Env, ToolKind::Approval],

        'list_databases' => [Row::Databases, ToolKind::Read],
        'create_database' => [Row::Databases, ToolKind::Write],
        'connect_database' => [Row::Databases, ToolKind::SetupApproval],
        'connect_cache' => [Row::Databases, ToolKind::SetupApproval],
        'drop_database' => [Row::Databases, ToolKind::Approval],

        'list_workers' => [Row::Workers, ToolKind::Read],
        'list_cron_jobs' => [Row::Workers, ToolKind::Read],
        'restart_workers' => [Row::Workers, ToolKind::Write],
        'set_scheduler' => [Row::Workers, ToolKind::Write],
        'save_worker' => [Row::Workers, ToolKind::Approval],
        'delete_worker' => [Row::Workers, ToolKind::Approval],
        'save_cron_job' => [Row::Workers, ToolKind::Approval],
        'delete_cron_job' => [Row::Workers, ToolKind::Approval],

        'get_software' => [Row::Software, ToolKind::Read],
        'install_software' => [Row::Software, ToolKind::Approval],
        'uninstall_software' => [Row::Software, ToolKind::Approval],
        'set_default_php' => [Row::Software, ToolKind::Approval],

        'list_backup_plans' => [Row::Backups, ToolKind::Read],
        'list_backup_runs' => [Row::Backups, ToolKind::Read],
        'run_backup' => [Row::Backups, ToolKind::Write],
        'create_backup_plan' => [Row::Backups, ToolKind::Write],
        'edit_backup_plan' => [Row::Backups, ToolKind::Approval],
        'delete_backup_plan' => [Row::Backups, ToolKind::Approval],
        'restore_backup' => [Row::Backups, ToolKind::Approval],

        'list_notification_channels' => [Row::Notifications, ToolKind::Read],
        'set_channel_events' => [Row::Notifications, ToolKind::Approval],
        'test_channel' => [Row::Notifications, ToolKind::Approval],

        'get_firewall' => [Row::ServerSecurity, ToolKind::Read],
        'get_ssh' => [Row::ServerSecurity, ToolKind::Read],
        'get_fail2ban' => [Row::ServerSecurity, ToolKind::Read],
        'get_cloudflare' => [Row::ServerSecurity, ToolKind::Read],
        'set_firewall_rules' => [Row::ServerSecurity, ToolKind::Approval],
        'set_ssh' => [Row::ServerSecurity, ToolKind::Approval],
        'set_fail2ban' => [Row::ServerSecurity, ToolKind::Approval],
        'unban_address' => [Row::ServerSecurity, ToolKind::Approval],
        'set_cloudflare' => [Row::ServerSecurity, ToolKind::Approval],

        'get_os_updates' => [Row::OsUpdates, ToolKind::Read],
        'install_os_updates' => [Row::OsUpdates, ToolKind::Approval],
        'set_auto_updates' => [Row::OsUpdates, ToolKind::Approval],
        'reboot' => [Row::OsUpdates, ToolKind::Approval],
        'cancel_reboot' => [Row::OsUpdates, ToolKind::Approval],

        'get_zimam_updates' => [Row::ZimamUpdates, ToolKind::Read],
        'upgrade_zimam' => [Row::ZimamUpdates, ToolKind::Approval],
        'rollback_zimam' => [Row::ZimamUpdates, ToolKind::Approval],
        'set_auto_patch' => [Row::ZimamUpdates, ToolKind::Approval],
        'set_release_channel' => [Row::ZimamUpdates, ToolKind::Approval],
    ];

    /** Listed whatever is ticked, for the tool's own requests and jobs. get_request has no row at all. */
    public const ALWAYS = ['get_request', 'get_job'];

    /** The row whose box $tool needs, or null for get_request and an unknown tool. */
    public static function row(string $tool): ?Row
    {
        return self::TOOLS[$tool][0] ?? null;
    }

    public static function kind(string $tool): ?ToolKind
    {
        return self::TOOLS[$tool][1] ?? null;
    }

    public static function className(string $tool): string
    {
        return 'App\\Mcp\\Tools\\'.Str::studly($tool);
    }

    /**
     * Whether it can delete, replace or stop something: MCP's destructive mark,
     * for the AI app's own questions. The request's page asks
     * ApprovalTool::danger() instead, which knows the request.
     */
    public static function destructive(string $tool): bool
    {
        $byName = ['cancel_job', 'restore_backup', 'edit_backup_plan', 'reboot', 'rollback_zimam', 'install_software', 'set_firewall_rules', 'connect_database', 'connect_cache'];

        return in_array($tool, $byName, true) || Str::startsWith($tool, ['delete_', 'drop_', 'remove_', 'uninstall_']);
    }
}
