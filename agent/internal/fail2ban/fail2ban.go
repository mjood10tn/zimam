// Package fail2ban runs fail2ban with Zimam's jails: SSH, the panel's
// sign-in and the sites' basic auth (R06-D5). Zimam writes only
// jail.d/zimam.local and filter.d/zimam-panel.conf.
package fail2ban

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"slices"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/php"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/systemd"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

const (
	client = "/usr/bin/fail2ban-client"
	regex  = "/usr/bin/fail2ban-regex"
	unit   = "fail2ban.service"

	// siteAuthJail is the jail on sites' basic auth, whose logpath names the
	// site error logs.
	siteAuthJail = "zimam-site-auth"

	// callTimeout bounds each fail2ban program run, reloadTimeout a reload.
	// fail2ban.config and SyncSiteLogs hold the reload lock around their
	// calls: a hung fail2ban-client must not hold up every Nginx and PHP-FPM
	// reload, and the whole hold must stay under logrotate's 120 s wait.
	callTimeout   = 10 * time.Second
	reloadTimeout = 30 * time.Second
)

// sampleLine is a failed sign-in as the journal backend hands it to the
// filter. The config test needs the filter to match it, not just compile.
const sampleLine = "zimam-panel-auth[1]: auth failure from 192.0.2.1 kind=password"

// Installed reports whether fail2ban's client is there.
func Installed(d sysexec.Deps) (bool, error) {
	_, err := os.Stat(d.Paths.Fail2banClient())
	if errors.Is(err, fs.ErrNotExist) {
		return false, nil
	}
	return err == nil, err
}

// Configure installs fail2ban on first use and applies the jails. The test
// reloads fail2ban on the new files and checks it runs exactly the enabled
// jails; when it fails, configtx puts the old files back and the same test
// reloads those.
func Configure(ctx context.Context, d sysexec.Deps, p contract.Fail2banConfigParams) (contract.Fail2banStatusResult, error) {
	jails, err := renderJails(p)
	if err != nil {
		return contract.Fail2banStatusResult{}, err
	}
	filter, err := templates.Render("fail2ban/zimam-panel.conf", nil)
	if err != nil {
		return contract.Fail2banStatusResult{}, err
	}
	if ok, err := Installed(d); err != nil {
		return contract.Fail2banStatusResult{}, err
	} else if !ok {
		if err := php.InstallPackages(ctx, d, "fail2ban"); err != nil {
			return contract.Fail2banStatusResult{}, err
		}
	}
	if err := systemd.Systemctl(ctx, d, "enable", "--now", unit); err != nil {
		return contract.Fail2banStatusResult{}, err
	}
	var want []string
	for _, j := range p.Jails {
		if j.Enabled {
			want = append(want, string(j.Name))
		}
	}
	first := true
	test := func(ctx context.Context) error {
		// fail2ban-client -t accepts a broken regex (spike), so the filter
		// must match a real line first.
		res, err := limited(ctx, d, sysexec.Cmd{Path: regex, Args: []string{sampleLine, d.Paths.Fail2banPanelFilter()}})
		if err != nil {
			return &configtx.TestFailed{Output: err.Error()}
		}
		if !bytes.Contains(res.Stdout, []byte("1 matched")) {
			return &configtx.TestFailed{Output: "the zimam-panel filter doesn't match a failed sign-in:\n" + string(res.Stdout)}
		}
		for _, t := range []struct {
			args  string
			limit time.Duration
		}{{"-t", callTimeout}, {"reload", reloadTimeout}} {
			if err := runTest(ctx, d, t.limit, t.args); err != nil {
				return err
			}
		}
		// Only the new files must run exactly these jails; the old ones,
		// put back after a failure, just have to load.
		if !first {
			return nil
		}
		first = false
		loaded, err := jailList(ctx, d)
		if err != nil {
			return &configtx.TestFailed{Output: err.Error()}
		}
		if slices.Sort(loaded); !slices.Equal(loaded, sorted(want)) {
			return &configtx.TestFailed{Output: fmt.Sprintf("fail2ban runs the jails %v, not %v", loaded, want)}
		}
		return nil
	}
	// Under the reload lock, so SyncSiteLogs never adds a log between the
	// jail's glob being read and the reload taking effect, where it would
	// be lost.
	err = configtx.WithReloadLock(ctx, d.Paths, func() error {
		return configtx.Apply(ctx, []configtx.Change{
			configtx.RootFile(d.Paths.Fail2banPanelFilter(), filter, 0o644),
			configtx.RootFile(d.Paths.Fail2banJails(), jails, 0o644),
		}, test)
	})
	if err != nil {
		return contract.Fail2banStatusResult{}, err
	}
	return Status(ctx, d)
}

// limited runs one program with the time limit callTimeout.
func limited(ctx context.Context, d sysexec.Deps, c sysexec.Cmd) (sysexec.Result, error) {
	ctx, cancel := context.WithTimeout(ctx, callTimeout)
	defer cancel()
	return d.Run.Run(ctx, c)
}

// runTest is configtx.RunTest of fail2ban-client with a time limit of its
// own. Not one limit around the whole transaction: its undo reuses the
// context.
func runTest(ctx context.Context, d sysexec.Deps, limit time.Duration, arg string) error {
	ctx, cancel := context.WithTimeout(ctx, limit)
	defer cancel()
	return configtx.RunTest(ctx, d.Run, sysexec.Cmd{Path: client, Args: []string{arg}})
}

// running reports whether fail2ban's service is active.
func running(ctx context.Context, d sysexec.Deps) bool {
	ctx, cancel := context.WithTimeout(ctx, callTimeout)
	defer cancel()
	return systemd.Systemctl(ctx, d, "is-active", "--quiet", unit) == nil
}

// SyncSiteLogs makes the running zimam-site-auth jail watch the error log
// of every site that has one and no log of a site that is gone, and clears
// an idle jail. It adds and removes single files, which touches no ban, and
// never touches a path outside the sites' log directory (Nginx's own log
// stays, so the jail always has one to load). It does nothing when fail2ban
// isn't installed or running or the jail isn't loaded.
//
// sites lists the sites that exist. It is called with the reload lock held,
// which fail2ban.config's reload holds too, so a site saved before the call
// is in the list and a reload's glob is never overwritten by an older list.
// Every change is tried and every failure returned.
func SyncSiteLogs(ctx context.Context, d sysexec.Deps, sites func() ([]contract.SiteName, error)) error {
	if ok, err := Installed(d); err != nil || !ok {
		return err
	}
	return configtx.WithReloadLock(ctx, d.Paths, func() error {
		if !running(ctx, d) {
			return nil
		}
		jails, err := jailList(ctx, d)
		if err != nil || !slices.Contains(jails, siteAuthJail) {
			return err
		}
		res, err := limited(ctx, d, sysexec.Cmd{Path: client, Args: []string{"get", siteAuthJail, "logpath"}})
		if err != nil {
			return err
		}
		names, err := sites()
		if err != nil {
			return err
		}
		return changeLogs(ctx, d, parseLogpath(res.Stdout), names)
	})
}

// parseLogpath reads the files "get <jail> logpath" lists, one per line
// after "|- " or "`- ".
func parseLogpath(b []byte) []string {
	var files []string
	for line := range strings.Lines(string(b)) {
		line = strings.TrimSpace(line)
		if f, ok := strings.CutPrefix(line, "|- "); ok {
			files = append(files, f)
		} else if f, ok := strings.CutPrefix(line, "`- "); ok {
			files = append(files, f)
		}
	}
	return files
}

// isSiteLog reports whether path is <sites log dir>/<name>/error.log.
func isSiteLog(d sysexec.Deps, path string) bool {
	rel, ok := strings.CutPrefix(path, d.Paths.SitesLogDir()+"/")
	name, file, hasFile := strings.Cut(rel, "/")
	return ok && hasFile && name != "" && file == "error.log"
}

// changeLogs removes the site logs of sites that are gone and adds the logs
// that exist, then clears an idle jail.
func changeLogs(ctx context.Context, d sysexec.Deps, watched []string, names []contract.SiteName) error {
	var errs []error
	set := func(args ...string) {
		if _, err := limited(ctx, d, sysexec.Cmd{Path: client, Args: append([]string{"set", siteAuthJail}, args...)}); err != nil {
			errs = append(errs, fmt.Errorf("fail2ban set %s: %w", strings.Join(args, " "), err))
		}
	}
	want := map[string]bool{}
	for _, n := range names {
		want[d.Paths.SiteErrorLog(n)] = true
	}
	// A log deleted while the jail still watches it counts as an error on
	// every check of fail2ban's polling backend (the one used without
	// python3-pyinotify), which drops the file only after 51. The errors of
	// several files add up (a processed log line halves the count), and at
	// 100 the jail goes idle and reads no log until it reloads (fail2ban
	// 1.1.0 did, after two watched sites were destroyed with no traffic).
	// So a log leaves the jail as soon as its site is gone.
	for _, logPath := range watched {
		if isSiteLog(d, logPath) && !want[logPath] {
			d.Logf("fail2ban: dropping %s from the jail %s", logPath, siteAuthJail)
			set("dellogpath", logPath)
		}
	}
	for _, n := range names {
		logPath := d.Paths.SiteErrorLog(n)
		if _, err := os.Stat(logPath); err != nil || slices.Contains(watched, logPath) {
			continue
		}
		d.Logf("fail2ban: adding %s to the jail %s", logPath, siteAuthJail)
		// tail: only what nginx logs from now on, never the file's old lines.
		set("addlogpath", logPath, "tail")
	}
	// A jail that went idle stays idle and reads nothing, however many
	// logs it lists; only a reload or this brings it back. Not logged: it
	// runs on every sync.
	set("idle", "off")
	return errors.Join(errs...)
}

// renderJails renders zimam.local from the parsed ignore list, never the raw
// entries.
func renderJails(p contract.Fail2banConfigParams) ([]byte, error) {
	data := templates.Fail2banJails{Jails: p.Jails}
	for _, e := range p.Ignore {
		prefix, err := contract.ParseIPEntry(e)
		if err != nil {
			return nil, err
		}
		data.Ignore = append(data.Ignore, prefix)
	}
	return templates.Render("fail2ban/zimam.local", data)
}

func sorted(s []string) []string {
	s = slices.Clone(s)
	slices.Sort(s)
	return s
}

// jailList reads "Jail list:" from fail2ban-client status.
func jailList(ctx context.Context, d sysexec.Deps) ([]string, error) {
	res, err := limited(ctx, d, sysexec.Cmd{Path: client, Args: []string{"status"}})
	if err != nil {
		return nil, err
	}
	for line := range strings.Lines(string(res.Stdout)) {
		_, list, ok := strings.Cut(line, "Jail list:")
		if !ok {
			continue
		}
		var out []string
		for name := range strings.SplitSeq(list, ",") {
			if name = strings.TrimSpace(name); name != "" {
				out = append(out, name)
			}
		}
		return out, nil
	}
	return nil, errors.New("fail2ban-client status gave no jail list")
}

// Status reports whether fail2ban is installed and running, and the
// addresses Zimam's jails ban, with when each ban ends.
func Status(ctx context.Context, d sysexec.Deps) (contract.Fail2banStatusResult, error) {
	res := contract.Fail2banStatusResult{Jails: []contract.Fail2banJailStatus{}}
	var err error
	if res.Installed, err = Installed(d); err != nil || !res.Installed {
		return res, err
	}
	res.Running = running(ctx, d)
	if !res.Running {
		return res, nil
	}
	names, err := jailList(ctx, d)
	if err != nil {
		return res, err
	}
	for _, name := range names {
		if contract.JailName(name).Validate() != nil {
			continue // a jail the owner added; not Zimam's to show
		}
		out, err := limited(ctx, d, sysexec.Cmd{Path: client, Args: []string{"get", name, "banip", "--with-time"}})
		if err != nil {
			return res, err
		}
		res.Jails = append(res.Jails, contract.Fail2banJailStatus{Name: contract.JailName(name), Banned: parseBans(out.Stdout)})
	}
	return res, nil
}

// parseBans reads "<address> \t<start> + <bantime> = <end>" lines; the times
// are the server's local time.
func parseBans(b []byte) []contract.Fail2banBan {
	bans := []contract.Fail2banBan{}
	s := bufio.NewScanner(bytes.NewReader(b))
	for s.Scan() {
		addr, rest, ok := strings.Cut(s.Text(), "\t")
		_, end, ok2 := strings.Cut(rest, "= ")
		if !ok || !ok2 {
			continue
		}
		until, err := time.ParseInLocation(time.DateTime, strings.TrimSpace(end), time.Local)
		addr = strings.TrimSpace(addr)
		if err != nil || contract.BanAddress(addr).Validate() != nil {
			continue
		}
		bans = append(bans, contract.Fail2banBan{Address: addr, Until: until.UTC()})
	}
	return bans
}

// Unban lifts a ban; fail2ban answers 1 when the address was banned there.
func Unban(ctx context.Context, d sysexec.Deps, jail contract.JailName, addr contract.BanAddress) (bool, error) {
	res, err := limited(ctx, d, sysexec.Cmd{Path: client, Args: []string{"set", string(jail), "unbanip", string(addr)}})
	if err != nil {
		return false, err
	}
	return strings.TrimSpace(string(res.Stdout)) == "1", nil
}
