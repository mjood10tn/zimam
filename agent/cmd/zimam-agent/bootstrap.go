package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"os"
	"os/signal"
	"os/user"
	"strconv"
	"syscall"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/audit"
	"github.com/mjood10tn/zimam/agent/internal/backup"
	"github.com/mjood10tn/zimam/agent/internal/bootstrap"
	"github.com/mjood10tn/zimam/agent/internal/helper"
	"github.com/mjood10tn/zimam/agent/internal/release"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const bootstrapUsage = "usage: zimam-agent bootstrap --panel-domain <fqdn> [--email <address>] [--php <x.y>] [--version <x.y.z>] [--acme-server <url>] [--acme-ca-bundle <path>] [--yes]\n" +
	"       zimam-agent bootstrap --repair"

// runBootstrap is `zimam-agent bootstrap` (design §4), which install.sh
// runs last. Progress goes to stderr; stdout gets only the setup link, so
// it is the installer's last line.
func runBootstrap(args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	o, ok := bootstrapOptions(args, stderr)
	if !ok {
		fmt.Fprintln(stderr, bootstrapUsage)
		return exitUsage
	}
	fail := func(err error) int {
		fmt.Fprintf(stderr, "zimam-agent bootstrap: %v\n", err)
		return 1
	}
	if os.Geteuid() != 0 {
		return fail(errors.New("must run as root"))
	}
	keys, err := release.BuildKeys()
	if err != nil {
		return fail(err)
	}
	zimam, err := helper.LookupAccount("zimam")
	if err != nil {
		return fail(fmt.Errorf("%w (install.sh creates the zimam user)", err))
	}
	agentGID, err := groupID("zimam-agent")
	if err != nil {
		return fail(err)
	}
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, os.Interrupt)
	defer stop()
	p := systemPaths()
	b := &bootstrap.Bootstrap{
		Deps: sysexec.Deps{
			Paths: p,
			Run:   sysexec.ExecRunner{},
			Logf:  func(format string, args ...any) { fmt.Fprintf(stderr, format+"\n", args...) },
			Now:   time.Now,
		},
		Helper:       &helper.Client{AgentBinary: p.AgentBinary()},
		Audit:        audit.Writer{Paths: p},
		Zimam:        zimam,
		IDs:          bootstrap.IDs{RootUID: 0, RootGID: 0, AgentGID: agentGID},
		Keys:         keys,
		BaseURL:      release.BaseURL,
		AgentVersion: release.Version,
	}
	link, err := runAfterPanelRestore(ctx, b, o)
	if err != nil {
		fmt.Fprintf(stderr, "zimam-agent bootstrap: %v\n", err)
		if se := (*bootstrap.StepError)(nil); errors.As(err, &se) && se.Hint != "" {
			fmt.Fprintf(stderr, "Hint: %s\n", se.Hint)
		}
		return 1
	}
	if !o.Repair {
		fmt.Fprintln(stdout, link)
	}
	return 0
}

// runAfterPanelRestore runs b once no panel restore is running, and holds
// the restore's lock until it returns: every run migrates the panel's database
// and starts its units (v0.9.0 D9). An upgrade's repair never meets one, since
// the restore holds the upgrade lock. It refuses while a restore is
// unfinished: the swap has to be undone before the database is migrated.
func runAfterPanelRestore(ctx context.Context, b *bootstrap.Bootstrap, o bootstrap.Options) (string, error) {
	// A first install has no locks folder yet; the directories step sets the
	// modes of the folder above it.
	if err := os.MkdirAll(b.Deps.Paths.LocksDir(), 0o700); err != nil {
		return "", err
	}
	unlock, err := backup.WaitPanelRestore(ctx, b.Deps)
	if err != nil {
		return "", err
	}
	defer unlock()
	if err := backup.CheckPanelRestoreFinished(b.Deps.Paths); err != nil {
		return "", err
	}
	if o.Repair {
		// Not a step: a plan that keeps its old units still runs, and must
		// not fail the upgrade that asked for the repair.
		if err := backup.RefreshUnits(ctx, b.Deps); err != nil {
			b.Deps.Logf("Bringing the backup plans' units up to date failed; the next repair tries again: %v", err)
		}
	}
	return b.Run(ctx, o)
}

// bootstrapOptions parses and checks the flags. --version defaults to this
// agent's own release, so the agent and the panel come from one release.
func bootstrapOptions(args []string, stderr io.Writer) (bootstrap.Options, bool) {
	fs := flag.NewFlagSet("bootstrap", flag.ContinueOnError)
	fs.SetOutput(io.Discard)
	domain := fs.String("panel-domain", "", "")
	email := fs.String("email", "", "")
	php := fs.String("php", "", "")
	version := fs.String("version", release.Version, "")
	acmeServer := fs.String("acme-server", "", "")
	caBundle := fs.String("acme-ca-bundle", "", "")
	fs.Bool("yes", false, "") // bootstrap never prompts
	repair := fs.Bool("repair", false, "")
	if err := fs.Parse(args); err != nil {
		fmt.Fprintf(stderr, "zimam-agent bootstrap: %v\n", err)
		return bootstrap.Options{}, false
	}
	// --repair (R07-D7) converges an installed server from agent.json: the
	// install flags have nothing to say.
	if *repair {
		if len(args) != 1 {
			fmt.Fprintln(stderr, "zimam-agent bootstrap: --repair takes no other flags or arguments")
			return bootstrap.Options{}, false
		}
		return bootstrap.Options{Repair: true, Version: release.Version}, true
	}
	o := bootstrap.Options{
		PanelDomain:  contract.Domain(*domain),
		Email:        *email,
		PHP:          contract.PHPVersion(*php),
		Version:      *version,
		ACMEServer:   *acmeServer,
		ACMECABundle: *caBundle,
	}
	var problems []string
	if fs.NArg() != 0 {
		problems = append(problems, fmt.Sprintf("unexpected argument %q", fs.Arg(0)))
	}
	if err := o.PanelDomain.Validate(); err != nil {
		problems = append(problems, fmt.Sprintf("--panel-domain %q %v", *domain, err))
	}
	if *php != "" {
		if err := o.PHP.Validate(); err != nil {
			problems = append(problems, fmt.Sprintf("--php %q %v", *php, err))
		}
	}
	if !release.ValidVersion(o.Version) {
		problems = append(problems, fmt.Sprintf("--version %q isn't a SemVer version", o.Version))
	}
	for _, p := range problems {
		fmt.Fprintf(stderr, "zimam-agent bootstrap: %s\n", p)
	}
	return o, len(problems) == 0
}

func groupID(name string) (int, error) {
	g, err := user.LookupGroup(name)
	if err != nil {
		return 0, fmt.Errorf("%w (install.sh creates the %s group)", err, name)
	}
	return strconv.Atoi(g.Gid)
}
