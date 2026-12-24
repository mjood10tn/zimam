// Package fail2ban runs fail2ban with Zimam's jails: SSH, the panel's
// sign-in and the sites' basic auth (R06-D5). Zimam writes only
// jail.d/zimam.local, filter.d/zimam-panel.conf and
// filter.d/zimam-site-auth.conf.
//
// Every line a jail reads comes from a writer no visitor and no site user
// can stand in for: the SSH service's and the panel user's own journal lines,
// and the auth-failures.log Nginx writes for each site.
package fail2ban

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"net/netip"
	"os"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/paths"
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
	// sites' auth-failures.log files.
	siteAuthJail = "zimam-site-auth"

	// panelUser runs the panel, so its journal lines are the panel's.
	panelUser = "zimam"

	// maxBans is how many of a jail's bans Status lists. A long attack bans
	// tens of thousands of addresses, more than one reply can hold.
	maxBans = 500

	// callTimeout bounds each fail2ban program run, reloadTimeout a reload.
	// apply and SyncSiteLogs hold the reload lock around their calls: a hung
	// fail2ban-client must not hold up every Nginx and PHP-FPM reload, and
	// the whole hold must stay under logrotate's 120 s wait. apply's is at
	// most 110 s: 70 for the new files, then 40 to go back to the old ones.
	callTimeout   = 10 * time.Second
	reloadTimeout = 30 * time.Second
)

// samples is a line each filter is for, as fail2ban hands it over. The
// config test needs the filter to match it, not just compile.
var samples = []struct {
	name, line string
	filter     func(paths.Paths) string
}{
	{"zimam-panel", "zimam-panel-auth[1]: auth failure from 192.0.2.1 kind=password", paths.Paths.Fail2banPanelFilter},
	{siteAuthJail, "2026-01-01T00:00:00+00:00 192.0.2.1 basic-auth failure", paths.Paths.Fail2banSiteFilter},
}

// Installed reports whether fail2ban's client is there.
func Installed(d sysexec.Deps) (bool, error) {
	_, err := os.Stat(d.Paths.Fail2banClient())
	if errors.Is(err, fs.ErrNotExist) {
		return false, nil
	}
	return err == nil, err
}

// Configure installs fail2ban on first use and applies the jails. cloudflare
// is cloudflare.InUse, the ranges no jail bans either. Its result lists the
// jails without their bans, which only Status reads: a jail with too many of
// them must not fail a change of the settings.
func Configure(ctx context.Context, d sysexec.Deps, p contract.Fail2banConfigParams, cloudflare []netip.Prefix) (contract.Fail2banStatusResult, error) {
	if _, err := render(d, p, cloudflare); err != nil {
		return contract.Fail2banStatusResult{}, err // before anything is installed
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
	// Under the reload lock, so SyncSiteLogs never adds a log between the
	// jail's glob being read and the reload taking effect, where it would
	// be lost.
	err := configtx.WithReloadLock(ctx, d.Paths, func() error { return apply(ctx, d, p, cloudflare, true) })
	if err != nil {
		return contract.Fail2banStatusResult{}, err
	}
	res := contract.Fail2banStatusResult{Installed: true, Running: true, Jails: []contract.Fail2banJailStatus{}}
	for _, name := range enabled(p) {
		res.Jails = append(res.Jails, contract.Fail2banJailStatus{Name: contract.JailName(name), Banned: []contract.Fail2banBan{}})
	}
	return res, nil
}

// Renew brings the jails and filters up to this release's and to the
// Cloudflare ranges given, and keeps the owner's settings, which it reads
// back from zimam.local. A server without that file, or without fail2ban, has
// nothing to renew. It never starts fail2ban: files for a stopped one are
// only tested. When they fail, the old ones are back in place and loaded.
func Renew(ctx context.Context, d sysexec.Deps, cloudflare []netip.Prefix) error {
	if ok, err := Current(d, cloudflare); err != nil || ok {
		return err
	}
	active := running(ctx, d)
	return configtx.WithReloadLock(ctx, d.Paths, func() error {
		// Read under the lock, so a fail2ban.config that just ran isn't undone.
		p, ok, err := settings(d.Paths)
		if err != nil || !ok {
			return err
		}
		d.Logf("fail2ban: renewing the jails and filters")
		return apply(ctx, d, p, cloudflare, active)
	})
}

// Current reports whether Renew has nothing to do.
func Current(d sysexec.Deps, cloudflare []netip.Prefix) (bool, error) {
	if ok, err := Installed(d); err != nil || !ok {
		return !ok, err
	}
	p, ok, err := settings(d.Paths)
	if err != nil || !ok {
		return !ok, err
	}
	files, err := render(d, p, cloudflare)
	if err != nil {
		return false, err
	}
	for _, f := range files {
		if b, err := os.ReadFile(f.Path); err != nil || !bytes.Equal(b, f.Content) {
			return false, nil // Renew's own write reports a file that can't be read
		}
	}
	return true, nil
}

// settings reads the owner's settings back from zimam.local. ok is false when
// there is no such file. One that parse refuses is an error, and it is left as
// it is.
func settings(ps paths.Paths) (p contract.Fail2banConfigParams, ok bool, err error) {
	b, err := os.ReadFile(ps.Fail2banJails())
	if errors.Is(err, fs.ErrNotExist) {
		return p, false, nil
	}
	if err != nil {
		return p, false, err
	}
	if p, err = parse(string(b)); err != nil {
		return p, false, fmt.Errorf("%s doesn't hold settings Zimam wrote, so it is left as it is; saving the fail2ban form writes it again: %w", ps.Fail2banJails(), err)
	}
	return p, true, nil
}

// parse reads the settings from a file the template wrote: "name = value"
// lines below each jail's header. fail2ban takes the same settings written in
// other ways too, such as enabled=yes. Those are refused, since a wrong guess
// would turn a jail off or drop an address the owner excepted.
func parse(text string) (p contract.Fail2banConfigParams, err error) {
	errEnabled := errors.New("a jail doesn't have one enabled line")
	enabledLines := 0
	rangesNext := false // the next indented line is Cloudflare's ranges
	for line := range strings.Lines(text) {
		line = strings.TrimSuffix(line, "\n")
		if name, ok := strings.CutPrefix(line, "["); ok && name != "DEFAULT]" {
			if enabledLines != len(p.Jails) {
				return p, errEnabled
			}
			p.Jails = append(p.Jails, contract.Fail2banJail{Name: contract.JailName(strings.TrimSuffix(name, "]"))})
			continue
		}
		if len(p.Jails) == 0 {
			// Without this line Ignore stays nil, which Validate refuses.
			if own, ok := strings.CutPrefix(line, "ignoreip = 127.0.0.1/8 ::1"); ok {
				p.Ignore = strings.Fields(own)
			}
			rangesNext = rangesNext || strings.HasPrefix(line, "# The second line is Cloudflare's own ranges")
			// An indented line belongs to the value above it.
			if strings.TrimSpace(line) != "" && strings.TrimLeft(line, " \t") != line {
				if !rangesNext {
					return p, fmt.Errorf("ignoreip has another line, %q", line)
				}
				rangesNext = false
			}
			continue
		}
		jail := &p.Jails[len(p.Jails)-1]
		if strings.HasPrefix(line, "ignoreip") {
			return p, fmt.Errorf("%s has an ignoreip of its own", jail.Name)
		}
		key, value, _ := strings.Cut(line, " = ")
		n, _ := strconv.Atoi(value) // Validate refuses the 0 of a missing value or one that isn't a number
		switch key {
		case "enabled":
			if value != "true" && value != "false" {
				return p, fmt.Errorf("%s has enabled = %q, not true or false", jail.Name, value)
			}
			jail.Enabled = value == "true"
			enabledLines++
		case "maxretry":
			jail.MaxRetry = contract.JailMaxRetry(n)
		case "findtime":
			jail.FindTime = contract.JailFindTime(n)
		case "bantime":
			jail.BanTime = contract.JailBanTime(n)
		}
	}
	if enabledLines != len(p.Jails) {
		return p, errEnabled
	}
	return p, p.Validate()
}

// apply writes the jails and filters for p and tests them; the caller holds
// the reload lock. When fail2ban is active, the test loads the new files and
// checks that of Zimam's jails it runs exactly the enabled ones; other jails
// are the owner's own. When the test fails, configtx puts the old files back
// and the same test loads those.
func apply(ctx context.Context, d sysexec.Deps, p contract.Fail2banConfigParams, cloudflare []netip.Prefix, active bool) error {
	files, err := render(d, p, cloudflare)
	if err != nil {
		return err
	}
	first := true
	return configtx.Apply(ctx, files, func(ctx context.Context) error {
		// Only the new files must match the samples and run these jails; the
		// old ones, put back after a failure, just have to load.
		isNew := first
		first = false
		if isNew {
			if err := matchSamples(ctx, d); err != nil {
				return err
			}
		}
		if err := runTest(ctx, d, callTimeout, "-t"); err != nil || !active {
			return err
		}
		// --restart, because a plain reload leaves the firewall rules a jail
		// already made as they are: they would keep its old ports. Running
		// bans stay, except on addresses that are ignored now.
		if err := runTest(ctx, d, reloadTimeout, "reload", "--restart"); err != nil || !isNew {
			return err
		}
		loaded, err := jailList(ctx, d)
		if err != nil {
			return &configtx.TestFailed{Output: err.Error()}
		}
		for _, j := range p.Jails {
			if slices.Contains(loaded, string(j.Name)) != j.Enabled {
				return &configtx.TestFailed{Output: fmt.Sprintf("fail2ban runs the jails %v; of Zimam's it should run %v", sorted(loaded), enabled(p))}
			}
		}
		return nil
	})
}

// matchSamples runs each filter on the line it is for: fail2ban-client -t
// accepts a broken regex (spike).
func matchSamples(ctx context.Context, d sysexec.Deps) error {
	for _, s := range samples {
		res, err := limited(ctx, d, sysexec.Cmd{Path: regex, Args: []string{s.line, s.filter(d.Paths)}})
		if err != nil {
			return &configtx.TestFailed{Output: err.Error()}
		}
		if !bytes.Contains(res.Stdout, []byte("1 matched")) {
			return &configtx.TestFailed{Output: "the " + s.name + " filter doesn't match a failed sign-in:\n" + string(res.Stdout)}
		}
	}
	return nil
}

func enabled(p contract.Fail2banConfigParams) []string {
	var names []string
	for _, j := range p.Jails {
		if j.Enabled {
			names = append(names, string(j.Name))
		}
	}
	return names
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
func runTest(ctx context.Context, d sysexec.Deps, limit time.Duration, args ...string) error {
	ctx, cancel := context.WithTimeout(ctx, limit)
	defer cancel()
	return configtx.RunTest(ctx, d.Run, sysexec.Cmd{Path: client, Args: args})
}

// running reports whether fail2ban's service is active.
func running(ctx context.Context, d sysexec.Deps) bool {
	ctx, cancel := context.WithTimeout(ctx, callTimeout)
	defer cancel()
	return systemd.Systemctl(ctx, d, "is-active", "--quiet", unit) == nil
}

// SyncSiteLogs makes the running zimam-site-auth jail watch the
// auth-failures.log of every site that has one and nothing else in the sites'
// log directory, and clears an idle jail. It adds and removes single files,
// which touches no ban, and never touches a path outside that directory (the
// jail's own filter file stays, so it always has one to load). From the jail of
// an earlier release it only removes the logs of sites that are gone. It does
// nothing when fail2ban isn't installed or running or the jail isn't loaded.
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

// changeLogs removes the logs of sites that are gone, and any other file of
// the sites' log directory, and adds the logs that exist, then clears an idle
// jail.
func changeLogs(ctx context.Context, d sysexec.Deps, watched []string, names []contract.SiteName) error {
	var errs []error
	set := func(args ...string) {
		if _, err := limited(ctx, d, sysexec.Cmd{Path: client, Args: append([]string{"set", siteAuthJail}, args...)}); err != nil {
			errs = append(errs, fmt.Errorf("fail2ban set %s: %w", strings.Join(args, " "), err))
		}
	}
	// The jail reads its own filter file, by the path the template has. One
	// that doesn't is an earlier release's, still running because its files
	// couldn't be renewed. Its filter knows only the lines of error.log, so it
	// keeps those logs and gets no others.
	current := slices.Contains(watched, paths.Paths{}.Fail2banSiteFilter())
	want := map[string]bool{}
	for _, n := range names {
		want[d.Paths.SiteAuthFailuresLog(n)] = true
		want[d.Paths.SiteErrorLog(n)] = !current
	}
	// A log deleted while the jail still watches it counts as an error on
	// every check of fail2ban's polling backend (the one used without
	// python3-pyinotify), which drops the file only after 51. The errors of
	// several files add up (a processed log line halves the count), and at
	// 100 the jail goes idle and reads no log until it reloads (fail2ban
	// 1.1.0 did, after two watched sites were destroyed with no traffic).
	// So a log leaves the jail as soon as its site is gone.
	for _, logPath := range watched {
		if strings.HasPrefix(logPath, d.Paths.SitesLogDir()+"/") && !want[logPath] {
			d.Logf("fail2ban: dropping %s from the jail %s", logPath, siteAuthJail)
			set("dellogpath", logPath)
		}
	}
	for _, n := range names {
		logPath := d.Paths.SiteAuthFailuresLog(n)
		if _, err := os.Stat(logPath); err != nil || !current || slices.Contains(watched, logPath) {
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

// render gives the three files for p: the ignore list from its parsed
// entries, never the raw ones.
func render(d sysexec.Deps, p contract.Fail2banConfigParams, cloudflare []netip.Prefix) ([]configtx.Change, error) {
	data := templates.Fail2banJails{Cloudflare: cloudflare, Jails: p.Jails}
	for _, e := range p.Ignore {
		prefix, err := contract.ParseIPEntry(e)
		if err != nil {
			return nil, err
		}
		data.Ignore = append(data.Ignore, prefix)
	}
	uid, err := uidOf(d.Paths.EtcPasswd(), panelUser)
	if err != nil {
		return nil, err
	}
	var files []configtx.Change
	for _, f := range []struct {
		path, tmpl string
		data       any
	}{
		{d.Paths.Fail2banPanelFilter(), "fail2ban/zimam-panel.conf", templates.Fail2banPanelFilter{UID: uid}},
		{d.Paths.Fail2banSiteFilter(), "fail2ban/zimam-site-auth.conf", nil},
		{d.Paths.Fail2banJails(), "fail2ban/zimam.local", data},
	} {
		b, err := templates.Render(f.tmpl, f.data)
		if err != nil {
			return nil, err
		}
		files = append(files, configtx.RootFile(f.path, b, 0o644))
	}
	return files, nil
}

// uidOf reads a user's uid from a passwd file.
func uidOf(path, name string) (int, error) {
	b, err := os.ReadFile(path)
	if err != nil {
		return 0, err
	}
	for line := range strings.Lines(string(b)) {
		if f := strings.Split(line, ":"); len(f) >= 3 && f[0] == name {
			return strconv.Atoi(f[2])
		}
	}
	return 0, fmt.Errorf("%s has no user %s", path, name)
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

// Status reports whether fail2ban is installed and running, and for each of
// Zimam's jails how many addresses it bans and the newest maxBans of them,
// newest first, with when each ban ends.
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
		bans := parseBans(out.Stdout)
		res.Jails = append(res.Jails, contract.Fail2banJailStatus{Name: contract.JailName(name), Banned: bans[:min(len(bans), maxBans)], Total: len(bans)})
	}
	return res, nil
}

// parseBans reads "<address> \t<start> + <bantime> = <end>" lines, newest ban
// first; the times are the server's local time.
func parseBans(b []byte) []contract.Fail2banBan {
	type ban struct {
		start string // YYYY-MM-DD HH:MM:SS, which sorts as text
		contract.Fail2banBan
	}
	var bans []ban
	s := bufio.NewScanner(bytes.NewReader(b))
	for s.Scan() {
		addr, rest, ok := strings.Cut(s.Text(), "\t")
		start, _, ok2 := strings.Cut(rest, " + ")
		_, end, ok3 := strings.Cut(rest, "= ")
		if !ok || !ok2 || !ok3 {
			continue
		}
		until, err := time.ParseInLocation(time.DateTime, strings.TrimSpace(end), time.Local)
		addr = strings.TrimSpace(addr)
		if err != nil || contract.BanAddress(addr).Validate() != nil {
			continue
		}
		bans = append(bans, ban{start, contract.Fail2banBan{Address: addr, Until: until.UTC()}})
	}
	slices.SortStableFunc(bans, func(a, b ban) int { return strings.Compare(b.start, a.start) })
	out := make([]contract.Fail2banBan, len(bans))
	for i, b := range bans {
		out[i] = b.Fail2banBan
	}
	return out
}

// Unban lifts a ban; fail2ban answers 1 when the address was banned there.
func Unban(ctx context.Context, d sysexec.Deps, jail contract.JailName, addr contract.BanAddress) (bool, error) {
	res, err := limited(ctx, d, sysexec.Cmd{Path: client, Args: []string{"set", string(jail), "unbanip", string(addr)}})
	if err != nil {
		return false, err
	}
	return strings.TrimSpace(string(res.Stdout)) == "1", nil
}
