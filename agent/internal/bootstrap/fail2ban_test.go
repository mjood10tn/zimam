package bootstrap

import (
	"context"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// earlierJails is a zimam.local of the release before template version 6, on
// a server whose owner chose their own values.
const earlierJails = `[DEFAULT]
ignoreip = 127.0.0.1/8 ::1 203.0.113.7/32

[sshd]
enabled = true
maxretry = 3
findtime = 600
bantime = 3600

[zimam-panel]
enabled = false
maxretry = 5
findtime = 600
bantime = 3600
backend = systemd
filter = zimam-panel

[zimam-site-auth]
enabled = true
maxretry = 10
findtime = 600
bantime = 600
backend = auto
filter = nginx-http-auth
port = http,https
logpath = /var/log/nginx/error.log
          /var/log/zimam/sites/*/error.log
`

// upgraded is an installed server at template version 5, with a site and
// jails, whose new agent is about to repair it.
func upgraded(t *testing.T) *world {
	t.Helper()
	w := installedWithSites(t, 5, "shop")
	if err := os.Remove(w.p.NginxAuthLogConf()); err != nil {
		t.Fatal(err)
	}
	for _, dir := range []string{filepath.Dir(w.p.Fail2banJails()), filepath.Dir(w.p.Fail2banPanelFilter()), filepath.Dir(w.p.Fail2banClient())} {
		mustMkdir(t, dir)
	}
	mustWrite(t, w.p.Fail2banClient(), "")
	mustWrite(t, w.p.Fail2banJails(), earlierJails)
	mustWrite(t, w.p.EtcPasswd(), "zimam:x:999:999::/home/zimam:/usr/sbin/nologin\n")
	return w
}

// An upgrade's repair renews the vhosts and the jails, and the owner's
// settings stay. The log format is there before a vhost that names it is
// tested, and the vhosts' logs before the jails that read them are loaded.
func TestRepairRenewsTheJails(t *testing.T) {
	w := upgraded(t)
	w.sys.fail = func(c sysexec.Cmd) error {
		if vhost := mustRead(t, w.p.NginxSiteAvailable("shop")); c.Path == "/usr/sbin/nginx" && strings.Contains(vhost, "zimam_auth_failure") {
			if _, err := os.Stat(w.p.NginxAuthLogConf()); err != nil {
				t.Errorf("nginx tests a vhost whose log format isn't there: %v", err)
			}
		}
		return nil
	}
	entries := len(w.auditEntries())
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err != nil {
		t.Fatal(err)
	}
	if got := w.auditedSteps(entries); !slices.Equal(got, []string{"nginx", "site-templates", "fail2ban"}) {
		t.Fatalf("the repair applied %q", got)
	}
	jails := mustRead(t, w.p.Fail2banJails())
	for _, want := range []string{"ignoreip = 127.0.0.1/8 ::1 203.0.113.7/32\n", "maxretry = 3\n", "/*/auth-failures.log\n"} {
		if !strings.Contains(jails, want) {
			t.Errorf("zimam.local lacks %q:\n%s", want, jails)
		}
	}
	if !strings.Contains(mustRead(t, w.p.Fail2banPanelFilter()), "_UID=999\n") {
		t.Error("the panel's filter doesn't name the panel's user")
	}
	entries = len(w.auditEntries())
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err != nil {
		t.Fatal(err)
	}
	if got := w.auditedSteps(entries); len(got) != 0 {
		t.Errorf("a second repair applied %q", got)
	}
}

// Jails that fail their test don't fail the upgrade: the earlier ones are
// back and loaded, and the audit log says so.
func TestFailedJailRenewalKeepsTheUpgradeAndTheOldJails(t *testing.T) {
	w := upgraded(t)
	tested := false
	w.sys.fail = func(c sysexec.Cmd) error {
		if c.Path == "/usr/bin/fail2ban-client" && c.Args[0] == "-t" && !tested {
			tested = true // the new files; the earlier ones, put back, pass
			return &sysexec.ExitError{Path: c.Path, Code: 255}
		}
		return nil
	}
	entries := len(w.auditEntries())
	if _, err := w.b.Run(context.Background(), Options{Repair: true}); err != nil {
		t.Fatalf("the jails failed the repair: %v", err)
	}
	if got := w.auditedSteps(entries); !slices.Equal(got, []string{"nginx", "site-templates", "fail2ban error:internal: not re-rendered: fail2ban's jails"}) {
		t.Errorf("audited %q", got)
	}
	if got := mustRead(t, w.p.Fail2banJails()); got != earlierJails {
		t.Errorf("zimam.local =\n%s", got)
	}
	last := ""
	for _, c := range w.sys.commands() {
		if c.Path == "/usr/bin/fail2ban-client" {
			last = argv(c)
		}
	}
	if last != "/usr/bin/fail2ban-client reload --restart" {
		t.Errorf("fail2ban's last call is %q, want the earlier jails loaded", last)
	}
}
