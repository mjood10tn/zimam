package jobs

import "strconv"

// Limits are a job unit's resource limits (§5.7).
type Limits struct {
	MemoryMax     string // systemd's MemoryMax=
	RuntimeMaxSec int
	// TimeoutStopSec, when set, is how long a stopped job may take to end
	// before systemd kills it (default 90 s): a panel restore puts the
	// database from before back after a stop, and an upgrade or a rollback
	// swaps back.
	TimeoutStopSec int
	// SurviveOOM lets the job go on when one of its programs is killed for
	// lack of memory (OOMPolicy=continue); by default systemd stops the job.
	// A backup run then loses one part, as in the plan's own service.
	SurviveOOM bool
	// Packages is for a job that changes packages and runs no site's code. At
	// an update MySQL's package starts mysqld inside the job, on its port,
	// which site-ports.conf denies every zimam- unit: the update would fail
	// and leave MySQL down.
	Packages bool
}

// limits copies the §5.7 table.
var limits = map[string]Limits{
	"php.install":    {MemoryMax: "1G", RuntimeMaxSec: 900, Packages: true},
	"php.uninstall":  {MemoryMax: "1G", RuntimeMaxSec: 900, Packages: true},
	"site.provision": {MemoryMax: "512M", RuntimeMaxSec: 300},
	"site.php":       {MemoryMax: "512M", RuntimeMaxSec: 300},
	"site.security":  {MemoryMax: "512M", RuntimeMaxSec: 300},
	"site.destroy":   {MemoryMax: "512M", RuntimeMaxSec: 300},
	"cert.issue":     {MemoryMax: "512M", RuntimeMaxSec: 300},
	"security.check": {MemoryMax: "512M", RuntimeMaxSec: 600},
	"php.default":    {MemoryMax: "256M", RuntimeMaxSec: 120},
	"logs.policy":    {MemoryMax: "256M", RuntimeMaxSec: 120},
	// v0.2.0's job commands (the plan's "New agent commands" table).
	"site.repo":      {MemoryMax: "512M", RuntimeMaxSec: 600},
	"site.deploy":    {MemoryMax: "2G", RuntimeMaxSec: 1800},
	"site.rollback":  {MemoryMax: "512M", RuntimeMaxSec: 300},
	"site.env.write": {MemoryMax: "256M", RuntimeMaxSec: 120},
	// v0.3.0 database and cache commands.
	"mysql.install":  {MemoryMax: "1G", RuntimeMaxSec: 900, Packages: true},
	"db.create":      {MemoryMax: "256M", RuntimeMaxSec: 120},
	"db.drop":        {MemoryMax: "256M", RuntimeMaxSec: 300},
	"db.user":        {MemoryMax: "256M", RuntimeMaxSec: 120},
	"valkey.install": {MemoryMax: "512M", RuntimeMaxSec: 900, Packages: true},
	"cache.user":     {MemoryMax: "256M", RuntimeMaxSec: 120},
	// v0.4.0 worker, cron and Node commands (the plan's "New agent commands" table).
	"site.workers":         {MemoryMax: "256M", RuntimeMaxSec: 300},
	"site.workers.restart": {MemoryMax: "128M", RuntimeMaxSec: 300},
	"site.cron":            {MemoryMax: "128M", RuntimeMaxSec: 120},
	"node.install":         {MemoryMax: "1G", RuntimeMaxSec: 900, Packages: true},
	"node.uninstall":       {MemoryMax: "512M", RuntimeMaxSec: 600, Packages: true},
	// v0.5.0 backup commands (the plan's "New agent commands" table; OQ5).
	"backup.destination":        {MemoryMax: "256M", RuntimeMaxSec: 300},
	"backup.destination.delete": {MemoryMax: "128M", RuntimeMaxSec: 120},
	"backup.destination.test":   {MemoryMax: "256M", RuntimeMaxSec: 300},
	"backup.plan":               {MemoryMax: "128M", RuntimeMaxSec: 120},
	"backup.plan.delete":        {MemoryMax: "128M", RuntimeMaxSec: 120},
	"backup.run":                {MemoryMax: "1G", RuntimeMaxSec: 21600, SurviveOOM: true},
	"backup.restore":            {MemoryMax: "1G", RuntimeMaxSec: 21600},
	// v0.6.0 server security commands (the plan's "New agent commands" table).
	"firewall.rules":  {MemoryMax: "256M", RuntimeMaxSec: 120},
	"ssh.settings":    {MemoryMax: "256M", RuntimeMaxSec: 120},
	"fail2ban.config": {MemoryMax: "512M", RuntimeMaxSec: 600, Packages: true},
	"fail2ban.unban":  {MemoryMax: "128M", RuntimeMaxSec: 60},
	"cloudflare.mode": {MemoryMax: "256M", RuntimeMaxSec: 300},
	// OS updates (R06-D12..D14).
	"updates.auto":         {MemoryMax: "512M", RuntimeMaxSec: 600, Packages: true},
	"updates.install":      {MemoryMax: "2G", RuntimeMaxSec: 3600, Packages: true},
	"system.reboot":        {MemoryMax: "64M", RuntimeMaxSec: 60},
	"system.reboot.cancel": {MemoryMax: "64M", RuntimeMaxSec: 60},
	// v0.7.0 upgrade commands (the plan's "New agent commands" table).
	// A stop leaves them swapBackTime (2 min) and a margin to swap back.
	"zimam.upgrade":  {MemoryMax: "1G", RuntimeMaxSec: 1800, TimeoutStopSec: 150},
	"zimam.rollback": {MemoryMax: "1G", RuntimeMaxSec: 900, TimeoutStopSec: 150},
	// R07-D6, D10: a refresh may wait 30 s for its one retry.
	"zimam.refresh_updates": {MemoryMax: "128M", RuntimeMaxSec: 120},
	"zimam.auto_patch":      {MemoryMax: "64M", RuntimeMaxSec: 60},
	// R10-D9: it refreshes too.
	"zimam.channel": {MemoryMax: "128M", RuntimeMaxSec: 120},
	// v0.9.0: site.domains may reissue a certificate (as cert.issue does);
	// panel.restore times are provisional until the e2e run (spec D9); a
	// stop leaves it putBackTimeout (3 min) and a margin to put back.
	"site.domains":  {MemoryMax: "512M", RuntimeMaxSec: 300},
	"panel.restore": {MemoryMax: "512M", RuntimeMaxSec: 1800, TimeoutStopSec: 240},
}

// LimitsFor returns a job command's limits. Every job command has them; a
// missing entry is a programming error, which the tests catch.
func LimitsFor(command string) (Limits, bool) {
	l, ok := limits[command]
	return l, ok
}

// properties are the unit properties systemd-run gets. MemorySwapMax=0 makes
// MemoryMax a hard limit: on a server with swap, a job over its limit would
// otherwise page instead of being killed (oom-kill).
func (l Limits) properties() []string {
	props := []string{
		"Type=exec",
		"MemoryMax=" + l.MemoryMax,
		"MemorySwapMax=0",
		"RuntimeMaxSec=" + strconv.Itoa(l.RuntimeMaxSec),
	}
	if l.TimeoutStopSec > 0 {
		props = append(props, "TimeoutStopSec="+strconv.Itoa(l.TimeoutStopSec))
	}
	if l.SurviveOOM {
		props = append(props, "OOMPolicy=continue")
	}
	if l.Packages {
		props = append(props, "SocketBindAllow=3306") // it wins over the denial
	}
	return props
}
