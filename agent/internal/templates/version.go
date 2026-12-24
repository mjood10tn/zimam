package templates

// Version is the template set's version, recorded per site as
// template_version (design §5.5). Raise it whenever a template's output
// changes, list it in History, and say how existing sites meet the change.
//
// Version 2 (v0.2.0, R02-D9) adds a laravel site's shared storage logs to
// logrotate/site.conf. Nothing else changed, so a static or PHP site
// renders byte-identical files at 2. Sites provisioned from now on record
// 2; existing ones keep template_version 1, with nothing to re-render.
//
// Version 3 (v0.4.0, R04-D7) adds the per-site worker units and target
// (systemd/zimam-worker.service, systemd/zimam-site.target) and the cron
// file. No existing site has them and no other output changed, so nothing
// is re-rendered on upgrade: existing sites keep their template_version.
//
// Version 4 (v0.7.0, R07-D14) is a security change: the PHP location tries
// the file first, pools allow only .php and root owns their socket, HSTS
// moves into the HTTPS server, a password-protected site with a
// certificate redirects HTTP, and security.conf is 0640 root:www-data.
// `bootstrap --repair` re-renders every existing site (R07-D12).
//
// Version 5 (v0.8.1) changes the pools from pm = ondemand to dynamic. An
// ondemand pool stops its last idle worker, and a request that arrives at
// that moment waits until another one starts a new worker. It is marked
// security, though it only affects availability, so that `bootstrap
// --repair` re-renders existing sites.
//
// Version 6 (v0.9.2) is a security change: every vhost also logs the wrong
// passwords of a password-protected site to auth-failures.log, a line with
// only the time and the address, which fail2ban reads instead of error.log.
// The format is in conf.d/zimam-auth-log.conf, which goes out with every vhost
// and which bootstrap's nginx step keeps in place. `bootstrap --repair`
// re-renders every existing site.
//
// It also changes three of Zimam's own units, so that one site can't hold
// them up: a backup plan's service and maintenance go on when a program they
// started runs out of memory (OOMPolicy=continue), and maintenance and the
// agent stop without waiting for one that can't be killed (KillMode=process).
// No site has these files; `bootstrap --repair` writes them again.
const Version = 6

// SecurityVersion is the newest Version whose changes are marked security
// (R07-D12): `bootstrap --repair` re-renders every site below it.
// Manifests carry it as template_versions.security.
const SecurityVersion = 6
