package sites

import (
	"context"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// One corrupt state file, a stray file and a state file that goes between
// the listing and the read must not stop the jail's sync: it needs only
// names, so it never opens the files.
func TestSyncFail2banLogsNeedsOnlyTheStateFileNames(t *testing.T) {
	e := newEnv(t)
	const f2b = "/usr/bin/fail2ban-client"
	mkdir(t, filepath.Dir(e.p.Fail2banClient()))
	writeFile(t, e.p.Fail2banClient(), "")
	mkdir(t, e.p.SitesStateDir())
	writeFile(t, e.p.SiteState("shop"), `{"name":"shop"`) // corrupt
	writeFile(t, e.p.SiteState("blog"), `{"name":"blog","domain":"blog.example.com","type":"static","template_version":1}`)
	writeFile(t, filepath.Join(e.p.SitesStateDir(), ".hidden.json"), "")
	writeFile(t, filepath.Join(e.p.SitesStateDir(), "Bad_Name.json"), "")
	writeFile(t, filepath.Join(e.p.SitesStateDir(), "notes.txt"), "")
	for _, name := range []string{"shop", "blog"} {
		mkdir(t, e.p.SiteLogDir(contract.SiteName(name)))
		writeFile(t, e.p.SiteAuthFailuresLog(contract.SiteName(name)), "")
	}
	e.run.Add(sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"is-active", "--quiet", "fail2ban.service"}})
	e.run.Add(sysexec.Script{Path: f2b, Args: []string{"status"}, Result: sysexec.Result{Stdout: []byte("`- Jail list:\tzimam-site-auth\n")}})
	e.run.Add(sysexec.Script{Path: f2b, Args: []string{"get", "zimam-site-auth", "logpath"}, Result: sysexec.Result{Stdout: []byte(
		"|- /etc/fail2ban/filter.d/zimam-site-auth.conf\n`- " + e.p.SiteAuthFailuresLog("gone") + "\n")}})
	e.run.Add(sysexec.Script{Path: f2b, Args: []string{"set"}, AnyArgs: true})
	n := len(e.run.Calls())
	SyncFail2banLogs(context.Background(), e.d, "")
	got := e.callsSince(n)
	for _, want := range []string{
		f2b + " set zimam-site-auth dellogpath " + e.p.SiteAuthFailuresLog("gone"),
		f2b + " set zimam-site-auth addlogpath " + e.p.SiteAuthFailuresLog("shop") + " tail",
		f2b + " set zimam-site-auth addlogpath " + e.p.SiteAuthFailuresLog("blog") + " tail",
	} {
		if !slices.Contains(got, want) {
			t.Errorf("missing %q in:\n%s", want, strings.Join(got, "\n"))
		}
	}
}
