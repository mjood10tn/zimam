// Package systemd installs Zimam's own units: the panel's queue worker and
// scheduler, and the maintenance timer (design §7.1, §11.3). It also names
// and removes a site's worker units (R04-D2), which siteprocs renders.
package systemd

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"regexp"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

const (
	systemctl      = "/usr/bin/systemctl"
	systemdAnalyze = "/usr/bin/systemd-analyze"
)

var (
	unitName = regexp.MustCompile(`^zimam-[a-z0-9-]+\.(service|timer)$`)
	dropIn   = regexp.MustCompile(`^(zimam-|cron|user@|php[0-9]\.[0-9]-fpm)\.service\.d/50-zimam\.conf$`)
)

// Unit is one unit file in /etc/systemd/system, or one drop-in.
type Unit struct {
	Name    string // zimam-<name>.service or .timer, or <service>.service.d/50-zimam.conf
	Content []byte
	Enable  bool // enable --now; a service its timer starts stays off
}

// zimamUnits are Zimam's own units in install order, with whether each is
// enabled: the queue worker and the two timers, which start the rest.
var zimamUnits = []struct {
	name   string
	enable bool
}{
	{"zimam-panel-queue.service", true},
	{"zimam-panel-scheduler.service", false},
	{"zimam-panel-scheduler.timer", true},
	{"zimam-maintenance.service", false},
	{"zimam-maintenance.timer", true},
	// The agent's own service, which install.sh writes too: its socket
	// starts it, and an upgrade's repair brings it R07-D13's limits.
	{"zimam-agent.service", false},
}

// sitePortServices are the services a site's code can run in, which must not
// take MySQL's or Valkey's port: Zimam's own, with the workers
// and the jobs (systemd reads zimam-.service.d for each name that starts so),
// cron, a user's own service manager, which any user starts by turning
// lingering on, and PHP-FPM of every version, installed or not.
func sitePortServices() []string {
	names := []string{"zimam-", "cron", "user@"}
	for _, r := range contract.PHPAllowlist {
		names = append(names, "php"+string(r.Version)+"-fpm")
	}
	return names
}

// ZimamUnits renders Zimam's own units for the panel's PHP version, and the
// drop-ins that keep a site's code off the two ports.
func ZimamUnits(panelPHP contract.PHPVersion) ([]Unit, error) {
	if err := panelPHP.Validate(); err != nil {
		return nil, fmt.Errorf("panel PHP %q %v", panelPHP, err)
	}
	data := templates.PanelUnits{PanelPHP: panelPHP}
	units := make([]Unit, len(zimamUnits))
	for i, u := range zimamUnits {
		content, err := templates.Render("systemd/"+u.name, data)
		if err != nil {
			return nil, err
		}
		units[i] = Unit{Name: u.name, Content: content, Enable: u.enable}
	}
	ports, err := templates.Render("systemd/site-ports.conf", nil)
	if err != nil {
		return nil, err
	}
	for _, name := range sitePortServices() {
		units = append(units, Unit{Name: name + ".service.d/50-zimam.conf", Content: ports})
	}
	return units, nil
}

// InstallUnits writes the units through configtx, tested with
// systemd-analyze verify, then reloads systemd and enables and starts each
// unit marked Enable.
func InstallUnits(ctx context.Context, d sysexec.Deps, units []Unit) error {
	var changes []configtx.Change
	verify := []string{"verify"}
	for _, u := range units {
		path := d.Paths.SystemdUnit(u.Name)
		switch {
		case unitName.MatchString(u.Name):
			verify = append(verify, path)
		case dropIn.MatchString(u.Name):
			// verify takes no drop-in; it reads zimam-.service.d with Zimam's units.
			if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
				return err
			}
			if err := os.Chmod(filepath.Dir(path), 0o755); err != nil { // whatever the umask
				return err
			}
		default:
			return fmt.Errorf("%q isn't a Zimam unit name", u.Name)
		}
		changes = append(changes, configtx.RootFile(path, u.Content, 0o644))
	}
	d.Logf("Writing %d units, then running systemd-analyze verify", len(units))
	err := configtx.Apply(ctx, changes, func(ctx context.Context) error {
		return configtx.RunTest(ctx, d.Run, sysexec.Cmd{Path: systemdAnalyze, Args: verify})
	})
	if err != nil {
		return err
	}
	if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: []string{"daemon-reload"}}); err != nil {
		return err
	}
	for _, u := range units {
		if !u.Enable {
			continue
		}
		d.Logf("Enabling and starting %s", u.Name)
		if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: []string{"enable", "--now", u.Name}}); err != nil {
			return err
		}
	}
	return nil
}
