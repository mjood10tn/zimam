package paths

import (
	"reflect"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
)

// production is every method's path with Root "", for site "shop", PHP 8.4,
// job testJob and subject "site:shop" (design §5.5, §5.7, §5.9, §7.1, §7.5,
// §8.2, §8.3, §9.1, §9.3, §10, §11.3, D15, D17, D23).
var production = map[string]string{
	"AgentBinary":             "/usr/local/sbin/zimam-agent",
	"ConfigDir":               "/etc/zimam",
	"AgentConfig":             "/etc/zimam/agent.json",
	"InstallerState":          "/etc/zimam/installer.state",
	"LogrotateConf":           "/etc/zimam/logrotate.conf",
	"LogrotateDir":            "/etc/zimam/logrotate.d",
	"SiteLogrotateConf":       "/etc/zimam/logrotate.d/site-shop.conf",
	"RunDir":                  "/run/zimam",
	"Socket":                  "/run/zimam/agent.sock",
	"LocksDir":                "/run/zimam/locks",
	"SubmitLock":              "/run/zimam/locks/submit.lock",
	"AuditLock":               "/run/zimam/locks/audit.lock",
	"ReloadLock":              "/run/zimam/locks/reload.lock",
	"MaintenanceLock":         "/run/zimam/locks/maintenance.lock",
	"AptRepoLock":             "/run/zimam/locks/apt-repo.lock",
	"LogrotateLock":           "/run/zimam/locks/logrotate.lock",
	"SitesLock":               "/run/zimam/locks/sites.lock",
	"UIDLock":                 "/run/zimam/locks/uid.lock",
	"SubjectLock":             "/run/zimam/locks/site:shop.lock",
	"JobSecretsDir":           "/run/zimam/job-secrets",
	"JobSecrets":              "/run/zimam/job-secrets/" + testJob,
	"StateDir":                "/var/lib/zimam",
	"ConfigTxDir":             "/var/lib/zimam/configtx",
	"JobsDir":                 "/var/lib/zimam/jobs",
	"JobDir":                  "/var/lib/zimam/jobs/" + testJob,
	"JobSpec":                 "/var/lib/zimam/jobs/" + testJob + "/spec.json",
	"JobState":                "/var/lib/zimam/jobs/" + testJob + "/state.json",
	"JobCancelLock":           "/var/lib/zimam/jobs/" + testJob + "/cancel.lock",
	"SitesStateDir":           "/var/lib/zimam/sites",
	"SiteState":               "/var/lib/zimam/sites/shop.json",
	"DownloadsDir":            "/var/lib/zimam/downloads",
	"ReleaseState":            "/var/lib/zimam/release.json",
	"ChannelCache":            "/var/lib/zimam/channel.json",
	"AutoPatchState":          "/var/lib/zimam/auto-patch.json",
	"CLIRuns":                 "/var/lib/zimam/cli-runs.json",
	"ConfigLock":              "/run/zimam/locks/agent-config.lock",
	"AgentKeepDir":            "/usr/local/lib/zimam/agent",
	"AgentKept":               "/usr/local/lib/zimam/agent/zimam-agent-site:shop", // the version argument is "site:shop" too
	"UpgradeLock":             "/run/zimam/locks/release-swap.lock",
	"PanelRestoreLock":        "/run/zimam/locks/panel-restore.lock",
	"PanelRestoreRecord":      "/var/lib/zimam/panel-restore.json",
	"CertsDir":                "/var/lib/zimam/certs",
	"UpdatesCache":            "/var/lib/zimam/updates.json",
	"KeyringRefresh":          "/var/lib/zimam/keyring-refresh.json",
	"NodeKeyringRefresh":      "/var/lib/zimam/node-keyring-refresh.json",
	"ServicesState":           "/var/lib/zimam/services.json",
	"MySQLConf":               "/etc/mysql/mysql.conf.d/zz-zimam.cnf",
	"ValkeyDir":               "/etc/zimam/valkey",
	"ValkeyConf":              "/etc/zimam/valkey/valkey.conf",
	"ValkeyACL":               "/etc/zimam/valkey/users.acl",
	"ValkeyAdminPass":         "/etc/zimam/valkey/admin.pass",
	"ValkeyDropInDir":         "/etc/systemd/system/valkey-server.service.d",
	"ValkeyDropIn":            "/etc/systemd/system/valkey-server.service.d/50-zimam.conf",
	"ValkeyACLLock":           "/run/zimam/locks/valkey-acl.lock",
	"ValkeyTestDir":           "/run/zimam-valkey-test",
	"ValkeyDataDir":           "/var/lib/valkey",
	"ProcPID":                 "/proc/site:shop",
	"LogrotateState":          "/var/lib/zimam/logrotate.state",
	"SiteLogrotateState":      "/var/lib/zimam/logrotate-shop.state",
	"RebootRequired":          "/run/reboot-required",
	"Localtime":               "/etc/localtime",
	"AptCheck":                "/usr/lib/update-notifier/apt-check",
	"EtcGroup":                "/etc/group",
	"EtcPasswd":               "/etc/passwd",
	"EtcLoginDefs":            "/etc/login.defs",
	"Crontab":                 "/usr/bin/crontab",
	"Atq":                     "/usr/bin/atq",
	"CrontabSpool":            "/var/spool/cron/crontabs/site:shop",
	"UIDHighwater":            "/var/lib/zimam/uid-highwater.json",
	"ProcUptime":              "/proc/uptime",
	"ProcLoadavg":             "/proc/loadavg",
	"ProcStat":                "/proc/stat",
	"ProcMeminfo":             "/proc/meminfo",
	"ProcMounts":              "/proc/self/mounts",
	"ProcNetDev":              "/proc/net/dev",
	"ProcNetTCP":              "/proc/net/tcp",
	"ProcNetTCP6":             "/proc/net/tcp6",
	"PHPFPMBinary":            "/usr/sbin/php-fpm8.4",
	"LogDir":                  "/var/log/zimam",
	"AuditLog":                "/var/log/zimam/audit.log",
	"JobLogsDir":              "/var/log/zimam/jobs",
	"JobLog":                  "/var/log/zimam/jobs/" + testJob + ".log",
	"SitesLogDir":             "/var/log/zimam/sites",
	"SiteLogDir":              "/var/log/zimam/sites/shop",
	"SiteAccessLog":           "/var/log/zimam/sites/shop/access.log",
	"SiteErrorLog":            "/var/log/zimam/sites/shop/error.log",
	"SiteAuthFailuresLog":     "/var/log/zimam/sites/shop/auth-failures.log",
	"ACMEWebroot":             "/var/www/zimam-acme",
	"NginxZimamDir":           "/etc/nginx/zimam",
	"SiteNginxDir":            "/etc/nginx/zimam/shop",
	"SiteSecurityConf":        "/etc/nginx/zimam/shop/security.conf",
	"SiteHtpasswd":            "/etc/nginx/zimam/shop/htpasswd",
	"NginxSiteAvailable":      "/etc/nginx/sites-available/zimam-shop.conf",
	"NginxSiteEnabled":        "/etc/nginx/sites-enabled/zimam-shop.conf",
	"PHPPool":                 "/etc/php/8.4/fpm/pool.d/zimam-shop.conf",
	"PHPSocket":               "/run/php/zimam-shop-8.4.sock",
	"PHPPoolDir":              "/etc/php/8.4/fpm/pool.d",
	"PHPIni":                  "/etc/php/8.4/fpm/conf.d/99-zimam.ini",
	"PHPGlobalConf":           "/etc/php/8.4/fpm/pool.d/00-zimam-global.conf",
	"PHPWwwPool":              "/etc/php/8.4/fpm/pool.d/www.conf",
	"SuryKeyring":             "/etc/apt/keyrings/zimam-sury.gpg",
	"SurySources":             "/etc/apt/sources.list.d/zimam-sury.sources",
	"SuryPin":                 "/etc/apt/preferences.d/zimam-sury.pref",
	"NodeKeyring":             "/etc/apt/keyrings/zimam-nodesource.gpg",
	"NodeSources":             "/etc/apt/sources.list.d/zimam-nodesource.sources",
	"NodePin":                 "/etc/apt/preferences.d/zimam-nodesource.pref",
	"NginxTLSConf":            "/etc/nginx/zimam/tls.conf",
	"NginxAuthLogConf":        "/etc/nginx/conf.d/zimam-auth-log.conf",
	"NginxDefaultAvailable":   "/etc/nginx/sites-available/zimam-default.conf",
	"NginxDefaultEnabled":     "/etc/nginx/sites-enabled/zimam-default.conf",
	"NginxDistDefault":        "/etc/nginx/sites-enabled/default",
	"Alternative":             "/etc/alternatives/site:shop",
	"NginxPanelAvailable":     "/etc/nginx/sites-available/zimam-panel.conf",
	"NginxPanelEnabled":       "/etc/nginx/sites-enabled/zimam-panel.conf",
	"PanelPool":               "/etc/php/8.4/fpm/pool.d/zimam-panel.conf",
	"SystemdUnit":             "/etc/systemd/system/site:shop", // the test passes every string argument "site:shop"
	"JournaldDropIn":          "/etc/systemd/journald.conf.d/50-zimam.conf",
	"SystemdUnitDir":          "/etc/systemd/system",
	"CronDFile":               "/etc/cron.d/zimam-shop",
	"CronDDir":                "/etc/cron.d",
	"CronAllow":               "/etc/cron.allow",
	"AtAllow":                 "/etc/at.allow",
	"OwnLogrotateConf":        "/etc/zimam/logrotate.d/zimam-own.conf",
	"LetsEncryptCert":         "/etc/letsencrypt/live/site:shop/cert.pem",
	"CertRecord":              "/var/lib/zimam/certs/site:shop.json",
	"PanelHome":               "/home/zimam",
	"PanelReleasesDir":        "/home/zimam/panel/releases",
	"PanelCurrent":            "/home/zimam/panel/current",
	"PanelSharedDir":          "/home/zimam/panel/shared",
	"PanelDatabase":           "/home/zimam/panel/shared/database.sqlite",
	"PanelRestoreDir":         "/home/zimam/panel/shared/restore",
	"SiteHome":                "/home/s_shop",
	"SiteDir":                 "/home/s_shop/site",
	"SiteReleasesDir":         "/home/s_shop/site/releases",
	"SiteCurrent":             "/home/s_shop/site/current",
	"SiteTmpDir":              "/home/s_shop/tmp",
	"SiteHomeLogsDir":         "/home/s_shop/logs",
	"SitePHPErrorLog":         "/home/s_shop/logs/php-error.log",
	"ComposerLock":            "/run/zimam/locks/composer.lock",
	"ComposerDir":             "/usr/local/lib/zimam/composer",
	"ComposerPhar":            "/usr/local/lib/zimam/composer/composer-site:shop.phar", // the version argument is "site:shop" too
	"RcloneDir":               "/usr/local/lib/zimam/rclone",
	"RcloneBinary":            "/usr/local/lib/zimam/rclone/rclone-site:shop",
	"RcloneLock":              "/run/zimam/locks/rclone.lock",
	"BackupConfigDir":         "/etc/zimam/backup",
	"RcloneConf":              "/etc/zimam/backup/rclone.conf",
	"BackupSFTPKey":           "/etc/zimam/backup/offsite.key",
	"BackupKnownHosts":        "/etc/zimam/backup/offsite.known_hosts",
	"BackupStateDir":          "/var/lib/zimam/backups",
	"BackupDestinationsState": "/var/lib/zimam/backups/destinations.json",
	"BackupPlansState":        "/var/lib/zimam/backups/plans.json",
	"BackupPlansLock":         "/run/zimam/locks/backup-plans.lock",
	"BackupLock":              "/run/zimam/locks/backup-nightly.lock",
	"BackupRunsDir":           "/var/lib/zimam/backups/nightly/runs",
	"BackupRunRecord":         "/var/lib/zimam/backups/nightly/runs/20261123T033000Z.json",
	"BackupLogsDir":           "/var/log/zimam/backups",
	"BackupLog":               "/var/log/zimam/backups/nightly/20261123T033000Z.log",
	"RestoreSpoolDir":         "/var/lib/zimam/restore-spool",
	"TimerStamp":              "/var/lib/systemd/timers/stamp-site:shop",
	"GitBinary":               "/usr/bin/git",
	"UnzipBinary":             "/usr/bin/unzip",
	"FPMReloadDir":            "/run/zimam/fpm-reload",
	"FPMReloadMark":           "/run/zimam/fpm-reload/8.4",
	"ChangesDir":              "/var/lib/zimam/changes",
	"ChangeRecord":            "/var/lib/zimam/changes/01JD5Z3W4X6Y7Z8A9B0C1D2E3F.json",
	"ChangesLock":             "/run/zimam/locks/changes.lock",
	"UFWUserRules":            "/etc/ufw/user.rules",
	"UFWUser6Rules":           "/etc/ufw/user6.rules",
	"UFWConf":                 "/etc/ufw/ufw.conf",
	"UFWDefaults":             "/etc/default/ufw",
	"SSHDConfig":              "/etc/ssh/sshd_config",
	"SSHDropIn":               "/etc/ssh/sshd_config.d/10-zimam.conf",
	"SSHDropIns":              "/etc/ssh/sshd_config.d/[^.]*.conf",
	"SSHSocketDropIns":        "/etc/systemd/system/ssh.socket.d/[^.]*.conf",
	"SSHDRunDir":              "/run/sshd",
	"Fail2banJails":           "/etc/fail2ban/jail.d/zimam.local",
	"Fail2banPanelFilter":     "/etc/fail2ban/filter.d/zimam-panel.conf",
	"Fail2banSiteFilter":      "/etc/fail2ban/filter.d/zimam-site-auth.conf",
	"Fail2banClient":          "/usr/bin/fail2ban-client",
	"NginxRealIPConf":         "/etc/nginx/conf.d/zimam-realip.conf",
	"CloudflareRanges":        "/var/lib/zimam/cloudflare-ranges.json",
	"AptAutoUpgrades":         "/etc/apt/apt.conf.d/21zimam-auto-upgrades",
	"AptUnattendedReboot":     "/etc/apt/apt.conf.d/52zimam-unattended-reboot",
	"NeedrestartConf":         "/etc/needrestart/conf.d/50-zimam.conf",
	"ShutdownScheduled":       "/run/systemd/shutdown/scheduled",
	"UnattendedUpgrade":       "/usr/bin/unattended-upgrade",
}

const testJob = "01JBX7Q2M5YQ8T3N6V0R4K9W1E"

// callAll calls every method of p with the test arguments and returns the
// results by method name.
func callAll(t *testing.T, p Paths) map[string]string {
	t.Helper()
	args := map[reflect.Type]reflect.Value{
		reflect.TypeFor[contract.SiteName]():      reflect.ValueOf(contract.SiteName("shop")),
		reflect.TypeFor[contract.PHPVersion]():    reflect.ValueOf(contract.PHPVersion("8.4")),
		reflect.TypeFor[contract.JobID]():         reflect.ValueOf(contract.JobID(testJob)),
		reflect.TypeFor[contract.DestinationID](): reflect.ValueOf(contract.DestinationID("offsite")),
		reflect.TypeFor[contract.PlanID]():        reflect.ValueOf(contract.PlanID("nightly")),
		reflect.TypeFor[contract.BackupID]():      reflect.ValueOf(contract.BackupID("20261123T033000Z")),
		reflect.TypeFor[contract.ChangeID]():      reflect.ValueOf(contract.ChangeID("01JD5Z3W4X6Y7Z8A9B0C1D2E3F")),
		reflect.TypeFor[string]():                 reflect.ValueOf("site:shop"),
	}
	v := reflect.ValueOf(p)
	got := map[string]string{}
	for i := range v.NumMethod() {
		m := v.Type().Method(i)
		in := make([]reflect.Value, m.Type.NumIn()-1)
		for j := range in {
			a, ok := args[m.Type.In(j+1)]
			if !ok {
				t.Fatalf("%s: no test argument for %v", m.Name, m.Type.In(j+1))
			}
			in[j] = a
		}
		out := v.Method(i).Call(in)
		if len(out) != 1 || out[0].Kind() != reflect.String {
			t.Fatalf("%s does not return one string", m.Name)
		}
		got[m.Name] = out[0].String()
	}
	return got
}

func TestPathsProduction(t *testing.T) {
	got := callAll(t, Paths{})
	for name, want := range production {
		if got[name] != want {
			t.Errorf("%s() = %q, want %q", name, got[name], want)
		}
	}
	for name := range got {
		if _, ok := production[name]; !ok {
			t.Errorf("%s has no expected path in the test table", name)
		}
	}
}

func TestPathsUnderRoot(t *testing.T) {
	root := t.TempDir()
	for name, got := range callAll(t, Paths{Root: root}) {
		if !strings.HasPrefix(got, root+"/") {
			t.Errorf("%s() = %q, not under %q", name, got, root)
		}
		if want := root + production[name]; got != want {
			t.Errorf("%s() = %q, want %q", name, got, want)
		}
	}
}

// The upgrade and rollback jobs hold their subject's lock; an upgrade then
// takes UpgradeLock in the same process, so the two must be other files.
func TestUpgradeLockIsntTheSubjectLock(t *testing.T) {
	p := Paths{}
	if p.UpgradeLock() == p.SubjectLock("upgrade") {
		t.Fatal("UpgradeLock is the upgrade subject's lock: a job would wait on itself")
	}
}
