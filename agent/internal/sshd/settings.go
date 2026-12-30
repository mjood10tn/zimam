// Package sshd writes Zimam's sshd settings as a guarded change (R06-D4):
// one drop-in, tested with sshd -t, with the firewall opened for a new port
// first and closed on the old one only after the owner confirms.
package sshd

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"slices"
	"strconv"
	"strings"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/changes"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/firewall"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/systemd"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

// Window is how long the owner has to confirm an SSH change: long enough to
// open a new SSH connection first (R06-D2, OQ2).
const Window = 300 * time.Second

const sshd = "/usr/sbin/sshd"

func init() {
	changes.Register(changes.SSH, changes.Hooks{Revert: revert, Confirm: confirm})
}

// Render is the drop-in for validated settings. PermitRootLogin yes can't
// reach it: Validate refuses it first.
func Render(p contract.SSHSettingsParams) ([]byte, error) {
	if err := p.Validate(); err != nil {
		return nil, err
	}
	return templates.Render("ssh/10-zimam.conf", templates.SSHSettings{
		PasswordAuth: p.PasswordAuth, RootLogin: p.RootLogin, Ports: p.Ports,
		MaxAuthTries: p.MaxAuthTries, LoginGraceSeconds: p.LoginGraceSeconds,
	})
}

// previous is what a revert puts back: the drop-in as it was (or none) and
// UFW's rules before the new ports' rules were added.
type previous struct {
	DropIn   []byte             `json:"drop_in"`
	Missing  bool               `json:"missing,omitempty"`
	Firewall json.RawMessage    `json:"firewall"`
	Ports    []contract.TCPPort `json:"ports"`
}

// CheckPorts returns the ports sshd listens on now, and refuses a move to a
// port UFW closes.
func CheckPorts(ctx context.Context, d sysexec.Deps, ports []contract.TCPPort) ([]contract.TCPPort, error) {
	current, err := firewall.SSHPorts(ctx, d)
	if err != nil {
		return nil, err
	}
	return current, firewall.CheckNewSSHPorts(d, current, ports)
}

// Apply writes the settings as a guarded change.
func Apply(ctx context.Context, d sysexec.Deps, p contract.SSHSettingsParams) (contract.ChangeID, time.Time, error) {
	content, err := Render(p)
	if err != nil {
		return "", time.Time{}, err
	}
	ports, err := CheckPorts(ctx, d, p.Ports)
	if err != nil {
		return "", time.Time{}, err
	}
	prev := previous{Ports: ports}
	prev.DropIn, err = os.ReadFile(d.Paths.SSHDropIn())
	switch {
	case errors.Is(err, fs.ErrNotExist):
		prev.Missing = true
	case err != nil:
		return "", time.Time{}, err
	}
	if prev.Firewall, err = firewall.Snapshot(d); err != nil {
		return "", time.Time{}, err
	}
	b, err := json.Marshal(prev)
	if err != nil {
		return "", time.Time{}, err
	}
	id, deadline, err := changes.Begin(ctx, d, changes.SSH, b, Window)
	if err != nil {
		return "", time.Time{}, err
	}
	portsChanged := !sameSet(ports, p.Ports)
	err = func() error {
		// The new ports' rules first: sshd must never listen where the
		// firewall drops.
		if err := firewall.AddSSHRules(ctx, d, p.Ports); err != nil {
			return err
		}
		if err := configtx.Apply(ctx, []configtx.Change{configtx.RootFile(d.Paths.SSHDropIn(), content, 0o644)}, testWrite(d, p.Ports)); err != nil {
			return err
		}
		return reload(ctx, d, portsChanged)
	}()
	if err != nil {
		return "", time.Time{}, errors.Join(err, changes.Revert(ctx, d, id))
	}
	return id, deadline, nil
}

func test(d sysexec.Deps) func(context.Context) error {
	return func(ctx context.Context) error {
		if err := firewall.PrepareSSHD(d); err != nil {
			return err
		}
		return configtx.RunTest(ctx, d.Run, sysexec.Cmd{Path: sshd, Args: []string{"-t"}})
	}
}

// testWrite is test for new settings: sshd must also listen on every port they
// ask for. A ListenAddress line of the owner's own with a port overrides Port,
// so sshd could stay where it was. Port lines add up, so a port beyond the
// wanted ones is fine: SSH answers on the wanted ones too.
func testWrite(d sysexec.Deps, want []contract.TCPPort) func(context.Context) error {
	first := true
	return func(ctx context.Context) error {
		// After a failure the old file is back, and it has its own ports.
		checkPorts := first
		first = false
		if err := test(d)(ctx); err != nil || !checkPorts {
			return err
		}
		got, err := firewall.SSHPorts(ctx, d)
		if err != nil {
			return err
		}
		missing := slices.DeleteFunc(slices.Clone(want), func(p contract.TCPPort) bool { return slices.Contains(got, p) })
		if len(missing) > 0 {
			return &configtx.TestFailed{Output: fmt.Sprintf(
				"sshd would still listen on port %s, not %s: a ListenAddress line in your own configuration sets the port. Change it there first.", portList(got), portList(missing))}
		}
		return nil
	}
}

// portList writes ports as "22, 2222".
func portList(ports []contract.TCPPort) string {
	var s []string
	for _, p := range ports {
		s = append(s, strconv.Itoa(int(p)))
	}
	return strings.Join(s, ", ")
}

// reload makes sshd read its settings. With ssh.socket active (Ubuntu's
// default), a port change needs daemon-reload, so sshd-socket-generator
// rewrites the socket's ListenStreams, then a socket restart; open sessions
// survive both (spike). Otherwise ssh.service reloads if it runs: the socket
// starts it at the first login, and it reads the new settings then.
func reload(ctx context.Context, d sysexec.Deps, portsChanged bool) error {
	if portsChanged && systemd.Systemctl(ctx, d, "is-active", "--quiet", "ssh.socket") == nil {
		if err := systemd.Systemctl(ctx, d, "daemon-reload"); err != nil {
			return err
		}
		return systemd.Systemctl(ctx, d, "restart", "ssh.socket")
	}
	return systemd.Systemctl(ctx, d, "try-reload-or-restart", "ssh.service")
}

// revert puts the drop-in and the firewall back.
func revert(ctx context.Context, d sysexec.Deps, b []byte) error {
	var prev previous
	if err := json.Unmarshal(b, &prev); err != nil {
		return fmt.Errorf("ssh change record: %w", err)
	}
	c := configtx.RootFile(d.Paths.SSHDropIn(), prev.DropIn, 0o644)
	c.Remove = prev.Missing
	if err := configtx.Apply(ctx, []configtx.Change{c}, test(d)); err != nil {
		return err
	}
	if err := restore(ctx, d); err != nil {
		return err
	}
	return firewall.Restore(ctx, d, prev.Firewall)
}

// restore brings sshd back on the restored settings whatever state the
// change left it in. A socket restart that failed (a new port someone else
// holds) leaves ssh.socket failed and ssh.service stopped, so a reload
// would leave SSH down: the socket is restarted whenever it's in use.
func restore(ctx context.Context, d sysexec.Deps) error {
	if systemd.Systemctl(ctx, d, "is-active", "--quiet", "ssh.socket") == nil ||
		systemd.Systemctl(ctx, d, "is-failed", "--quiet", "ssh.socket") == nil {
		if err := systemd.Systemctl(ctx, d, "daemon-reload"); err != nil {
			return err
		}
		return systemd.Systemctl(ctx, d, "restart", "ssh.socket")
	}
	return systemd.Systemctl(ctx, d, "reload-or-restart", "ssh.service")
}

// confirm closes the firewall on ports sshd left.
func confirm(ctx context.Context, d sysexec.Deps, _ []byte) error {
	return firewall.RemoveStaleSSHRules(ctx, d)
}

func sameSet(a, b []contract.TCPPort) bool {
	a, b = slices.Clone(a), slices.Clone(b)
	slices.Sort(a)
	slices.Sort(b)
	return slices.Equal(a, b)
}
