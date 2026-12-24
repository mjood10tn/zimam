package templates

// Change is one template Version: whether it fixes something a site's
// files must not keep (Security), and why.
type Change struct {
	Version  int
	Security bool
	Reason   string
}

// History lists every Version in order (R07-D12). `bootstrap --repair`
// re-renders a site whose template_version is below the newest security
// entry; other changes wait for v1.1's diff and apply (OQ1).
var History = []Change{
	{1, false, "the first site templates"},
	{2, false, "a laravel site's shared storage logs are rotated (R02-D9)"},
	{3, false, "per-site worker units, target and cron file (R04-D7)"},
	{4, true, "PHP only for existing .php files, pool sockets owned by root, HSTS and the password over HTTPS only, security.conf 0640 (R07-D14)"},
	{5, true, "pools always keep a worker, so no request hangs when the last one stops"},
	{6, true, "wrong passwords on a protected site go to a log of their own, which holds nothing a visitor chose; one site's programs can't hold up the backup, maintenance and agent units"},
}
