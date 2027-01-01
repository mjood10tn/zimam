// Package paths names every file and directory the agent uses (design §5.9
// and §9.1). Each path is a method, so tests can move all of them under a
// temporary root.
package paths

import (
	"path/filepath"

	"github.com/mjood10tn/zimam/agent/contract"
)

// Paths turns every §5.9 path into a method. Root is "" in production and
// t.TempDir() in tests. Arguments must already be validated: the typed ones
// by their contract type, a lock subject by the command that builds it.
type Paths struct{ Root string }

func (p Paths) at(elem ...string) string {
	return filepath.Join(append([]string{p.Root, "/"}, elem...)...)
}

func (p Paths) AgentBinary() string { return p.at("usr/local/sbin/zimam-agent") }

// /etc/zimam

func (p Paths) ConfigDir() string      { return p.at("etc/zimam") }
func (p Paths) AgentConfig() string    { return p.at("etc/zimam/agent.json") }
func (p Paths) InstallerState() string { return p.at("etc/zimam/installer.state") } // D17
func (p Paths) LogrotateConf() string  { return p.at("etc/zimam/logrotate.conf") }
func (p Paths) LogrotateDir() string   { return p.at("etc/zimam/logrotate.d") }
func (p Paths) SiteLogrotateConf(name contract.SiteName) string {
	return p.at("etc/zimam/logrotate.d", "site-"+string(name)+".conf")
}

// /run/zimam

func (p Paths) RunDir() string     { return p.at("run/zimam") }
func (p Paths) Socket() string     { return p.at("run/zimam/agent.sock") }
func (p Paths) LocksDir() string   { return p.at("run/zimam/locks") }
func (p Paths) SubmitLock() string { return p.at("run/zimam/locks/submit.lock") }
func (p Paths) AuditLock() string  { return p.at("run/zimam/locks/audit.lock") }
func (p Paths) ReloadLock() string { return p.at("run/zimam/locks/reload.lock") } // §5.5

// MaintenanceLock keeps two maintenance runs apart, and AptRepoLock two
// setups of the sury repository.
func (p Paths) MaintenanceLock() string { return p.at("run/zimam/locks/maintenance.lock") }
func (p Paths) AptRepoLock() string     { return p.at("run/zimam/locks/apt-repo.lock") }

// ComposerLock keeps two downloads of the pinned Composer apart.
func (p Paths) ComposerLock() string { return p.at("run/zimam/locks/composer.lock") }

// SitesLock keeps a site.provision's domain check and its state file
// together, so two provisions can't both take one domain (R07-D13).
func (p Paths) SitesLock() string { return p.at("run/zimam/locks/sites.lock") }

// LogrotateLock serialises every write of logrotate rules (root 0600).
func (p Paths) LogrotateLock() string { return p.at("run/zimam/locks/logrotate.lock") }

// SubjectLock is a job subject's lock (§5.7), such as "site:shop" or "server".
func (p Paths) SubjectLock(subject string) string {
	return p.at("run/zimam/locks", subject+".lock")
}

// JobSecretsDir holds, for each job that waits for its unit, the values
// that must never be on disk; /run is a tmpfs. Root only: 0700, files 0600.
func (p Paths) JobSecretsDir() string { return p.at("run/zimam/job-secrets") }
func (p Paths) JobSecrets(id contract.JobID) string {
	return filepath.Join(p.JobSecretsDir(), string(id))
}

// FPMReloadDir holds a root-owned mark per PHP version whose pools a deploy
// has served new code from; maintenance reloads each marked version
// gracefully and clears its mark (spike amendment A3).
func (p Paths) FPMReloadDir() string { return p.at("run/zimam/fpm-reload") }
func (p Paths) FPMReloadMark(v contract.PHPVersion) string {
	return p.at("run/zimam/fpm-reload", string(v))
}

// /var/lib/zimam

func (p Paths) StateDir() string { return p.at("var/lib/zimam") }
func (p Paths) JobsDir() string  { return p.at("var/lib/zimam/jobs") }

// ConfigTxDir holds the record of each config change in flight (configtx).
func (p Paths) ConfigTxDir() string { return p.at("var/lib/zimam/configtx") }

// ChangesDir holds the record of each guarded change waiting for its
// confirmation (R06-D1); ChangesLock keeps only one pending.
func (p Paths) ChangesDir() string { return p.at("var/lib/zimam/changes") }
func (p Paths) ChangeRecord(id contract.ChangeID) string {
	return p.at("var/lib/zimam/changes", string(id)+".json")
}
func (p Paths) ChangesLock() string { return p.at("run/zimam/locks/changes.lock") }

// UFW's own files: the rules it keeps (one "### tuple ###" line per rule,
// R06-D3), whether it is enabled, and whether it handles IPv6.
func (p Paths) UFWUserRules() string  { return p.at("etc/ufw/user.rules") }
func (p Paths) UFWUser6Rules() string { return p.at("etc/ufw/user6.rules") }
func (p Paths) UFWConf() string       { return p.at("etc/ufw/ufw.conf") }
func (p Paths) UFWDefaults() string   { return p.at("etc/default/ufw") }

// SSHDConfig and SSHDropIns are the files sshd reads: its own, and the glob
// for its drop-ins. Like sshd and systemd, the globs leave out hidden files.
func (p Paths) SSHDConfig() string { return p.at("etc/ssh/sshd_config") }
func (p Paths) SSHDropIns() string { return p.at("etc/ssh/sshd_config.d/[^.]*.conf") }

// SSHSocketDropIns is the glob for the owner's own drop-ins of ssh.socket.
func (p Paths) SSHSocketDropIns() string {
	return p.at("etc/systemd/system/ssh.socket.d/[^.]*.conf")
}

// SSHDropIn is Zimam's sshd settings (R06-D4).
func (p Paths) SSHDropIn() string { return p.at("etc/ssh/sshd_config.d/10-zimam.conf") }

// SSHDRunDir is sshd's privilege separation directory, which sshd -t and -T
// need.
func (p Paths) SSHDRunDir() string { return p.at("run/sshd") }

// fail2ban's files Zimam writes (R06-D5), and its client.
func (p Paths) Fail2banJails() string       { return p.at("etc/fail2ban/jail.d/zimam.local") }
func (p Paths) Fail2banPanelFilter() string { return p.at("etc/fail2ban/filter.d/zimam-panel.conf") }
func (p Paths) Fail2banSiteFilter() string {
	return p.at("etc/fail2ban/filter.d/zimam-site-auth.conf")
}
func (p Paths) Fail2banClient() string { return p.at("usr/bin/fail2ban-client") }

// Cloudflare mode (R06-D7): Nginx's realip settings, which exist only while
// the mode is on, and the ranges maintenance last fetched.
func (p Paths) NginxRealIPConf() string  { return p.at("etc/nginx/conf.d/zimam-realip.conf") }
func (p Paths) CloudflareRanges() string { return p.at("var/lib/zimam/cloudflare-ranges.json") }

// OS updates (R06-D12..D16): Zimam's apt drop-ins, needrestart's, and
// systemd's record of a scheduled shutdown.
func (p Paths) AptAutoUpgrades() string { return p.at("etc/apt/apt.conf.d/21zimam-auto-upgrades") }
func (p Paths) AptUnattendedReboot() string {
	return p.at("etc/apt/apt.conf.d/52zimam-unattended-reboot")
}
func (p Paths) NeedrestartConf() string   { return p.at("etc/needrestart/conf.d/50-zimam.conf") }
func (p Paths) ShutdownScheduled() string { return p.at("run/systemd/shutdown/scheduled") }
func (p Paths) UnattendedUpgrade() string { return p.at("usr/bin/unattended-upgrade") }
func (p Paths) JobDir(id contract.JobID) string {
	return p.at("var/lib/zimam/jobs", string(id))
}
func (p Paths) JobSpec(id contract.JobID) string  { return filepath.Join(p.JobDir(id), "spec.json") }
func (p Paths) JobState(id contract.JobID) string { return filepath.Join(p.JobDir(id), "state.json") }

// JobCancelLock is held while the job runs apt-get or dpkg, and by
// job.cancel while it stops the job, so a cancel never stops dpkg midway.
func (p Paths) JobCancelLock(id contract.JobID) string {
	return filepath.Join(p.JobDir(id), "cancel.lock")
}
func (p Paths) SitesStateDir() string { return p.at("var/lib/zimam/sites") }

// SiteState is the site's state file (D15).
func (p Paths) SiteState(name contract.SiteName) string {
	return p.at("var/lib/zimam/sites", string(name)+".json")
}
func (p Paths) DownloadsDir() string { return p.at("var/lib/zimam/downloads") }

// ReleaseState (root 0600) is the installed release, the one kept for a
// rollback and the floor (R07-D5).
func (p Paths) ReleaseState() string { return p.at("var/lib/zimam/release.json") }

// ChannelCache (root 0600) is the signed channel last downloaded and
// verified (R07-D6); AutoPatchState (root 0600) the window and the job of
// the last automatic patch (R07-D10).
func (p Paths) ChannelCache() string   { return p.at("var/lib/zimam/channel.json") }
func (p Paths) AutoPatchState() string { return p.at("var/lib/zimam/auto-patch.json") }

// CLIRuns (root 0600) is the last upgrades and rollbacks run as root from a
// shell, for the panel's history.
func (p Paths) CLIRuns() string { return p.at("var/lib/zimam/cli-runs.json") }

// ConfigLock is held while a job or maintenance rewrites agent.json from
// what it read, so two writers never undo each other.
func (p Paths) ConfigLock() string { return p.at("run/zimam/locks/agent-config.lock") }

// AgentKeepDir (root 0700) keeps the agent binary an upgrade replaced, for
// one rollback (R07-D7, D9, OQ7).
func (p Paths) AgentKeepDir() string { return p.at("usr/local/lib/zimam/agent") }
func (p Paths) AgentKept(version string) string {
	return p.at("usr/local/lib/zimam/agent", "zimam-agent-"+version)
}

// UpgradeLock is held for a whole upgrade or rollback, so the agent's own
// start doesn't take a swap in progress for an interrupted one. It isn't
// SubjectLock("upgrade"), which the job runner itself holds.
func (p Paths) UpgradeLock() string { return p.at("run/zimam/locks/release-swap.lock") }

// PanelRestoreLock is held for a whole panel.restore, after UpgradeLock:
// whatever else writes the panel's database or starts its units waits for
// it (v0.9.0 D9).
func (p Paths) PanelRestoreLock() string { return p.at("run/zimam/locks/panel-restore.lock") }

// PanelRestoreRecord (root 0600) is the last panel restore's outcome and
// kept file; "pending" during the swap, which the agent's start and
// maintenance undo when they find it (v0.9.0 D9).
func (p Paths) PanelRestoreRecord() string { return p.at("var/lib/zimam/panel-restore.json") }
func (p Paths) CertsDir() string           { return p.at("var/lib/zimam/certs") }

// UIDHighwater (root 0600) records the highest uid ever given to a site
// user, so a deleted site's uid is never handed out again.
func (p Paths) UIDHighwater() string { return p.at("var/lib/zimam/uid-highwater.json") }

// CertRecord is a certificate's expiry record (§10): name is "panel" or a
// site's name.
func (p Paths) CertRecord(name string) string { return p.at("var/lib/zimam/certs", name+".json") }
func (p Paths) UpdatesCache() string          { return p.at("var/lib/zimam/updates.json") }
func (p Paths) LogrotateState() string        { return p.at("var/lib/zimam/logrotate.state") }

// SiteLogrotateState is a site's own logrotate state: its user chooses the
// names in it, so no other site's run reads them.
func (p Paths) SiteLogrotateState(name contract.SiteName) string {
	return p.at("var/lib/zimam", "logrotate-"+string(name)+".state")
}

// ServicesState (root 0600) records which optional services, MySQL and
// Valkey, Zimam installed, and their versions.
func (p Paths) ServicesState() string { return p.at("var/lib/zimam/services.json") }

// KeyringRefresh records maintenance's last try at refreshing the sury
// keyring (D23).
func (p Paths) KeyringRefresh() string { return p.at("var/lib/zimam/keyring-refresh.json") }

// What system.status and maintenance read from the system (§7.5): Ubuntu's
// reboot marker and update counter.

func (p Paths) RebootRequired() string { return p.at("run/reboot-required") }
func (p Paths) AptCheck() string       { return p.at("usr/lib/update-notifier/apt-check") }

// Localtime is the symlink to the server's zone file; cron runs jobs in that
// zone (ruling R7), which system.status reports.
func (p Paths) Localtime() string { return p.at("etc/localtime") }

// What system.metrics reads from /proc (§7.5).

func (p Paths) ProcUptime() string  { return p.at("proc/uptime") }
func (p Paths) ProcLoadavg() string { return p.at("proc/loadavg") }
func (p Paths) ProcStat() string    { return p.at("proc/stat") }
func (p Paths) ProcMeminfo() string { return p.at("proc/meminfo") }
func (p Paths) ProcMounts() string  { return p.at("proc/self/mounts") }
func (p Paths) ProcNetDev() string  { return p.at("proc/net/dev") }

// What firewall_active reads for the listening TCP ports (§9.7).

func (p Paths) ProcNetTCP() string  { return p.at("proc/net/tcp") }
func (p Paths) ProcNetTCP6() string { return p.at("proc/net/tcp6") }

// EtcGroup lists each group's members: site.provision reads whether www-data
// is in a site's group yet (§9.2).
func (p Paths) EtcGroup() string { return p.at("etc/group") }

// EtcPasswd and EtcLoginDefs give site.provision the uids in use and the
// range new ones come from.
func (p Paths) EtcPasswd() string    { return p.at("etc/passwd") }
func (p Paths) EtcLoginDefs() string { return p.at("etc/login.defs") }

// GitBinary and UnzipBinary exist while git and unzip are installed;
// site.repo installs whichever is missing (R02-D7).
func (p Paths) GitBinary() string   { return p.at("usr/bin/git") }
func (p Paths) UnzipBinary() string { return p.at("usr/bin/unzip") }

// ComposerDir holds the pinned Composer (R02-D6, root 0755), and
// ComposerPhar is one version's phar in it (root 0644). The version comes
// from the agent's own pin, never from the panel.
func (p Paths) ComposerDir() string { return p.at("usr/local/lib/zimam/composer") }
func (p Paths) ComposerPhar(version string) string {
	return p.at("usr/local/lib/zimam/composer", "composer-"+version+".phar")
}

// RcloneDir holds the pinned rclone (R05-D1, root 0755), and RcloneBinary
// is one version's binary in it (root 0755). The version comes from the
// agent's own pin, never from the panel. RcloneLock keeps two downloads
// apart.
func (p Paths) RcloneDir() string { return p.at("usr/local/lib/zimam/rclone") }
func (p Paths) RcloneBinary(version string) string {
	return p.at("usr/local/lib/zimam/rclone", "rclone-"+version)
}
func (p Paths) RcloneLock() string { return p.at("run/zimam/locks/rclone.lock") }

// BackupConfigDir holds rclone.conf and the SFTP keys (R05-D2, root 0700).
// Only root reads them: they hold every destination's secrets.
func (p Paths) BackupConfigDir() string { return p.at("etc/zimam/backup") }
func (p Paths) RcloneConf() string      { return p.at("etc/zimam/backup/rclone.conf") }
func (p Paths) BackupSFTPKey(id contract.DestinationID) string {
	return p.at("etc/zimam/backup", string(id)+".key")
}
func (p Paths) BackupKnownHosts(id contract.DestinationID) string {
	return p.at("etc/zimam/backup", string(id)+".known_hosts")
}

// BackupStateDir holds the backup state (root 0700): the destinations'
// non-secret fields and the plans (R05-D2, R05-D9).
func (p Paths) BackupStateDir() string { return p.at("var/lib/zimam/backups") }
func (p Paths) BackupDestinationsState() string {
	return p.at("var/lib/zimam/backups/destinations.json")
}
func (p Paths) BackupPlansState() string { return p.at("var/lib/zimam/backups/plans.json") }

// BackupPlansLock keeps writers of plans.json apart: backup.plan under the
// server subject, and site.destroy or db.drop under a site's (R05-D13).
func (p Paths) BackupPlansLock() string { return p.at("run/zimam/locks/backup-plans.lock") }

// BackupLock is held by a plan's run, so a timer run and a panel run of one
// plan never overlap (R05 Task 7).
func (p Paths) BackupLock(plan contract.PlanID) string {
	return p.at("run/zimam/locks", "backup-"+string(plan)+".lock")
}

// BackupRunsDir holds a plan's run records (R05-D9, root 0600 each).
func (p Paths) BackupRunsDir(plan contract.PlanID) string {
	return p.at("var/lib/zimam/backups", string(plan), "runs")
}
func (p Paths) BackupRunRecord(plan contract.PlanID, id contract.BackupID) string {
	return p.at("var/lib/zimam/backups", string(plan), "runs", string(id)+".json")
}

// BackupLogsDir holds the run logs, per plan (R05-D9, root:zimam-agent 0640
// each, like job logs).
func (p Paths) BackupLogsDir() string { return p.at("var/log/zimam/backups") }
func (p Paths) BackupLog(plan contract.PlanID, id contract.BackupID) string {
	return p.at("var/log/zimam/backups", string(plan), string(id)+".log")
}

// RestoreSpoolDir holds a backup part while a restore checks its hash
// against the manifest, before anything is written (R05-D10, root 0700).
// It is outside BackupStateDir, whose folders are plans.
func (p Paths) RestoreSpoolDir() string { return p.at("var/lib/zimam/restore-spool") }

// TimerStamp is where systemd keeps a Persistent= timer's last run; a
// removed plan's goes with it (Task 1).
func (p Paths) TimerStamp(timer string) string {
	return p.at("var/lib/systemd/timers", "stamp-"+timer)
}

// Crontab and Atq exist while cron and at are installed; site.destroy
// clears a deleted user's jobs only then.
func (p Paths) Crontab() string { return p.at("usr/bin/crontab") }
func (p Paths) Atq() string     { return p.at("usr/bin/atq") }

// CrontabSpool is a user's crontab in Debian cron's spool. site.destroy
// removes it there: crontab -r -u refuses a user /etc/cron.allow doesn't
// list, as every site user since v0.4.0 (OQ1).
func (p Paths) CrontabSpool(username string) string {
	return p.at("var/spool/cron/crontabs", username)
}

// /var/log/zimam

func (p Paths) LogDir() string     { return p.at("var/log/zimam") }
func (p Paths) AuditLog() string   { return p.at("var/log/zimam/audit.log") }
func (p Paths) JobLogsDir() string { return p.at("var/log/zimam/jobs") }
func (p Paths) JobLog(id contract.JobID) string {
	return p.at("var/log/zimam/jobs", string(id)+".log")
}
func (p Paths) SitesLogDir() string { return p.at("var/log/zimam/sites") }
func (p Paths) SiteLogDir(name contract.SiteName) string {
	return p.at("var/log/zimam/sites", string(name))
}
func (p Paths) SiteAccessLog(name contract.SiteName) string {
	return filepath.Join(p.SiteLogDir(name), "access.log")
}
func (p Paths) SiteErrorLog(name contract.SiteName) string {
	return filepath.Join(p.SiteLogDir(name), "error.log")
}

// SiteAuthFailuresLog holds one line per wrong password on a protected site,
// for fail2ban.
func (p Paths) SiteAuthFailuresLog(name contract.SiteName) string {
	return filepath.Join(p.SiteLogDir(name), "auth-failures.log")
}

// Nginx

func (p Paths) ACMEWebroot() string   { return p.at("var/www/zimam-acme") }
func (p Paths) NginxZimamDir() string { return p.at("etc/nginx/zimam") }
func (p Paths) SiteNginxDir(name contract.SiteName) string {
	return p.at("etc/nginx/zimam", string(name))
}
func (p Paths) SiteSecurityConf(name contract.SiteName) string {
	return filepath.Join(p.SiteNginxDir(name), "security.conf")
}
func (p Paths) SiteHtpasswd(name contract.SiteName) string {
	return filepath.Join(p.SiteNginxDir(name), "htpasswd")
}
func (p Paths) NginxSiteAvailable(name contract.SiteName) string {
	return p.at("etc/nginx/sites-available", "zimam-"+string(name)+".conf")
}
func (p Paths) NginxSiteEnabled(name contract.SiteName) string {
	return p.at("etc/nginx/sites-enabled", "zimam-"+string(name)+".conf")
}

// NginxTLSConf is the TLS snippet every HTTPS vhost includes (§9.3).
func (p Paths) NginxTLSConf() string { return p.at("etc/nginx/zimam/tls.conf") }

// NginxAuthLogConf defines the format and the condition of the sites'
// auth-failures.log, which every site's vhost names. Nginx reads conf.d
// before sites-enabled.
func (p Paths) NginxAuthLogConf() string { return p.at("etc/nginx/conf.d/zimam-auth-log.conf") }

// The default server (§9.3), which answers names no site serves, and the
// stock default site's link that bootstrap removes (§4 step 5).
func (p Paths) NginxDefaultAvailable() string {
	return p.at("etc/nginx/sites-available/zimam-default.conf")
}
func (p Paths) NginxDefaultEnabled() string {
	return p.at("etc/nginx/sites-enabled/zimam-default.conf")
}
func (p Paths) NginxDistDefault() string { return p.at("etc/nginx/sites-enabled/default") }

// The panel's vhost (§9.3). "panel" is a reserved site name, so no site's
// files can collide with the panel's.
func (p Paths) NginxPanelAvailable() string {
	return p.at("etc/nginx/sites-available/zimam-panel.conf")
}
func (p Paths) NginxPanelEnabled() string {
	return p.at("etc/nginx/sites-enabled/zimam-panel.conf")
}

// PHP-FPM

func (p Paths) PHPPool(v contract.PHPVersion, name contract.SiteName) string {
	return p.at("etc/php", string(v), "fpm/pool.d", "zimam-"+string(name)+".conf")
}
func (p Paths) PHPSocket(name contract.SiteName, v contract.PHPVersion) string {
	return p.at("run/php", "zimam-"+string(name)+"-"+string(v)+".sock")
}

// PHPFPMBinary is a version's FPM, which exists while the version is
// installed.
func (p Paths) PHPFPMBinary(v contract.PHPVersion) string {
	return p.at("usr/sbin", "php-fpm"+string(v))
}

// Alternative is the link update-alternatives keeps for name, such as php,
// which points at the default version's binary (§8.5).
func (p Paths) Alternative(name string) string { return p.at("etc/alternatives", name) }

func (p Paths) PHPPoolDir(v contract.PHPVersion) string {
	return p.at("etc/php", string(v), "fpm/pool.d")
}

// PanelPool is the panel's pool, on the panel's PHP version (§7.1).
func (p Paths) PanelPool(v contract.PHPVersion) string {
	return filepath.Join(p.PHPPoolDir(v), "zimam-panel.conf")
}

// PHPIni is Zimam's baseline ini file for a version's FPM (§8.3).
func (p Paths) PHPIni(v contract.PHPVersion) string {
	return p.at("etc/php", string(v), "fpm/conf.d/99-zimam.ini")
}

// PHPGlobalConf holds FPM's [global] settings. FPM reads it from pool.d
// like a pool file (§8.3).
func (p Paths) PHPGlobalConf(v contract.PHPVersion) string {
	return filepath.Join(p.PHPPoolDir(v), "00-zimam-global.conf")
}

// PHPWwwPool is the package's stock pool, which php.install deletes (§8.3).
func (p Paths) PHPWwwPool(v contract.PHPVersion) string {
	return filepath.Join(p.PHPPoolDir(v), "www.conf")
}

// MySQL: Zimam's drop-in beside the package's own files, which are never
// edited (§11.3). Files in this directory are read in name order and the
// later one wins, so the name starts with zz to sort after mysqld.cnf.
func (p Paths) MySQLConf() string { return p.at("etc/mysql/mysql.conf.d/zz-zimam.cnf") }

// Valkey: Zimam's own config directory (root:valkey 0750), which holds the
// rendered config and ACL file (root:valkey 0640) and the admin password
// (root 0600), and a systemd drop-in beside the package's unit, which is
// never edited (§11.3). The ACL lock keeps two writers of the ACL file apart.
// A candidate server for the config test runs in ValkeyTestDir, a fixed
// directory so a stale one is found and removed.
func (p Paths) ValkeyDir() string       { return p.at("etc/zimam/valkey") }
func (p Paths) ValkeyConf() string      { return p.at("etc/zimam/valkey/valkey.conf") }
func (p Paths) ValkeyACL() string       { return p.at("etc/zimam/valkey/users.acl") }
func (p Paths) ValkeyAdminPass() string { return p.at("etc/zimam/valkey/admin.pass") }
func (p Paths) ValkeyDropInDir() string { return p.at("etc/systemd/system/valkey-server.service.d") }
func (p Paths) ValkeyDropIn() string {
	return p.at("etc/systemd/system/valkey-server.service.d/50-zimam.conf")
}
func (p Paths) ValkeyACLLock() string { return p.at("run/zimam/locks/valkey-acl.lock") }
func (p Paths) ValkeyTestDir() string { return p.at("run/zimam-valkey-test") }

// systemd: Zimam's own units (§7.1) and the journal's limits (§11.3)

func (p Paths) SystemdUnit(name string) string { return p.at("etc/systemd/system", name) }
func (p Paths) JournaldDropIn() string         { return p.at("etc/systemd/journald.conf.d/50-zimam.conf") }

// CronDFile is a site's cron file (R04-D5). Cron ignores a name with a dot,
// and a site name has none.
func (p Paths) CronDFile(name contract.SiteName) string {
	return p.at("etc/cron.d", "zimam-"+string(name))
}

// CronDDir holds the cron files; the cron package makes it.
func (p Paths) CronDDir() string { return p.at("etc/cron.d") }

// CronAllow and AtAllow hold "root" only (OQ1): site users can't use crontab
// or at. Neither affects /etc/cron.d (spike).
func (p Paths) CronAllow() string { return p.at("etc/cron.allow") }
func (p Paths) AtAllow() string   { return p.at("etc/at.allow") }

// SystemdUnitDir holds the units, a site's worker units among them (R04-D2).
func (p Paths) SystemdUnitDir() string { return p.at("etc/systemd/system") }

// OwnLogrotateConf rotates the audit log and the panel's Laravel log (§11.3).
func (p Paths) OwnLogrotateConf() string { return p.at("etc/zimam/logrotate.d/zimam-own.conf") }

// LetsEncryptCert is the certificate certbot keeps in a lineage (§10), such
// as zimam-panel or zimam-shop.
func (p Paths) LetsEncryptCert(certName string) string {
	return p.at("etc/letsencrypt/live", certName, "cert.pem")
}

// APT: the sury repository (§8.2)

func (p Paths) SuryKeyring() string { return p.at("etc/apt/keyrings/zimam-sury.gpg") }
func (p Paths) SurySources() string { return p.at("etc/apt/sources.list.d/zimam-sury.sources") }
func (p Paths) SuryPin() string     { return p.at("etc/apt/preferences.d/zimam-sury.pref") }

// Homes. Root never opens these itself; the helper does, as the owner (D5).

func (p Paths) PanelHome() string        { return p.at("home/zimam") }
func (p Paths) PanelReleasesDir() string { return p.at("home/zimam/panel/releases") }
func (p Paths) PanelCurrent() string     { return p.at("home/zimam/panel/current") }
func (p Paths) PanelSharedDir() string   { return p.at("home/zimam/panel/shared") }

// PanelDatabase is the panel's live database; PanelRestoreDir (zimam 0700)
// holds a panel restore's downloaded copy and the database it kept (v0.9.0
// D9).
func (p Paths) PanelDatabase() string   { return p.at("home/zimam/panel/shared/database.sqlite") }
func (p Paths) PanelRestoreDir() string { return p.at("home/zimam/panel/shared/restore") }
func (p Paths) SiteHome(name contract.SiteName) string {
	return p.at("home", "s_"+string(name))
}
func (p Paths) SiteDir(name contract.SiteName) string {
	return filepath.Join(p.SiteHome(name), "site")
}
func (p Paths) SiteReleasesDir(name contract.SiteName) string {
	return filepath.Join(p.SiteDir(name), "releases")
}
func (p Paths) SiteCurrent(name contract.SiteName) string {
	return filepath.Join(p.SiteDir(name), "current")
}
func (p Paths) SiteTmpDir(name contract.SiteName) string {
	return filepath.Join(p.SiteHome(name), "tmp")
}
func (p Paths) SiteHomeLogsDir(name contract.SiteName) string {
	return filepath.Join(p.SiteHome(name), "logs")
}
func (p Paths) SitePHPErrorLog(name contract.SiteName) string {
	return filepath.Join(p.SiteHomeLogsDir(name), "php-error.log")
}

// UIDLock is held while a new site user's uid is chosen and used, so two
// provisions never take the same one (root 0600).
func (p Paths) UIDLock() string { return p.at("run/zimam/locks/uid.lock") }

// ValkeyDataDir is where the package's Valkey keeps its dump and append-only
// files. ProcPID is one process's directory in /proc, which the config test
// reads to find a candidate server a killed job left running.
func (p Paths) ValkeyDataDir() string     { return p.at("var/lib/valkey") }
func (p Paths) ProcPID(pid string) string { return p.at("proc", pid) }

// APT: the NodeSource repository (R04-D6)

func (p Paths) NodeKeyring() string { return p.at("etc/apt/keyrings/zimam-nodesource.gpg") }
func (p Paths) NodeSources() string { return p.at("etc/apt/sources.list.d/zimam-nodesource.sources") }
func (p Paths) NodePin() string     { return p.at("etc/apt/preferences.d/zimam-nodesource.pref") }

// NodeKeyringRefresh records maintenance's last try at refreshing the
// NodeSource keyring, as KeyringRefresh does for sury's.
func (p Paths) NodeKeyringRefresh() string { return p.at("var/lib/zimam/node-keyring-refresh.json") }
