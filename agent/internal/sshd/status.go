package sshd

import (
	"context"
	"fmt"
	"slices"
	"strconv"
	"strings"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/changes"
	"github.com/mjood10tn/zimam/agent/internal/firewall"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// Status reads what sshd uses from sshd -T, the effective configuration
// whichever file set it. A value it can't read is an error, never a default:
// the panel's form saves what this answers. For the same reason it is busy
// until an SSH change is kept or reverted.
func Status(ctx context.Context, d sysexec.Deps) (res contract.SSHStatusResult, err error) {
	err = changes.WhileSettled(ctx, d, changes.SSH, func() error {
		res, err = status(ctx, d)
		return err
	})
	return res, err
}

func status(ctx context.Context, d sysexec.Deps) (contract.SSHStatusResult, error) {
	none := contract.SSHStatusResult{}
	if err := firewall.PrepareSSHD(d); err != nil {
		return none, err
	}
	out, err := d.Run.Run(ctx, sysexec.Cmd{Path: sshd, Args: []string{"-T"}})
	if err != nil {
		return none, fmt.Errorf("reading sshd's settings: %w", err)
	}
	ports, err := firewall.ParseSSHPorts(out.Stdout)
	if err != nil {
		return none, err
	}
	// A ListenAddress with a port of its own overrides Port, and sshd -T prints
	// every address it listens on with its port.
	var listen []contract.TCPPort
	values := map[string]string{}
	for line := range strings.Lines(string(out.Stdout)) {
		key, value, _ := strings.Cut(strings.TrimSpace(line), " ")
		values[key] = value
		if key != "listenaddress" {
			continue
		}
		addr, _, _ := strings.Cut(value, " ") // "[::]:22 rdomain x"
		n, err := strconv.Atoi(addr[strings.LastIndex(addr, ":")+1:])
		if err != nil || contract.TCPPort(n).Validate() != nil {
			return none, fmt.Errorf("sshd -T gave listenaddress %q", value)
		}
		if !slices.Contains(listen, contract.TCPPort(n)) {
			listen = append(listen, contract.TCPPort(n))
		}
	}
	if len(listen) > 0 {
		ports = listen
	}
	for _, key := range []string{"passwordauthentication", "permitrootlogin", "maxauthtries", "logingracetime"} {
		if values[key] == "" {
			return none, fmt.Errorf("sshd -T gave no %s", key)
		}
	}
	res := contract.SSHStatusResult{Ports: ports, RootLogin: values["permitrootlogin"]}
	// sshd -T's older name for the same setting.
	if res.RootLogin == "without-password" {
		res.RootLogin = "prohibit-password"
	}
	switch v := values["passwordauthentication"]; v {
	case "yes":
		res.PasswordAuth = true
	case "no":
	default:
		return none, fmt.Errorf("sshd -T gave passwordauthentication %q", v)
	}
	if res.MaxAuthTries, err = strconv.Atoi(values["maxauthtries"]); err != nil {
		return none, fmt.Errorf("sshd -T gave maxauthtries %q", values["maxauthtries"])
	}
	if res.LoginGraceSeconds, err = strconv.Atoi(values["logingracetime"]); err != nil {
		return none, fmt.Errorf("sshd -T gave logingracetime %q", values["logingracetime"])
	}
	return res, nil
}
