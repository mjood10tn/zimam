package sshd

import (
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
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
	values := map[string]string{}
	for line := range strings.Lines(string(out.Stdout)) {
		key, value, _ := strings.Cut(strings.TrimSpace(line), " ")
		values[key] = value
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
	if res.MatchFiles, err = filesWith(isMatch, d.Paths.SSHDConfig(), d.Paths.SSHDropIns()); err != nil {
		return none, err
	}
	if res.SocketFiles, err = filesWith(setsListenStream, d.Paths.SSHSocketDropIns()); err != nil {
		return none, err
	}
	return res, nil
}

// filesWith names the files the globs find that have a line such as has says.
func filesWith(has func(line string) bool, globs ...string) ([]string, error) {
	with := []string{} // never null in JSON
	for _, glob := range globs {
		files, err := filepath.Glob(glob)
		if err != nil {
			return nil, err
		}
		for _, file := range files {
			b, err := os.ReadFile(file)
			if errors.Is(err, fs.ErrNotExist) {
				continue // a link to nothing, or removed since
			}
			if err != nil {
				return nil, err
			}
			if slices.ContainsFunc(strings.Split(string(b), "\n"), has) {
				with = append(with, file)
			}
		}
	}
	return with, nil
}

// isMatch reports a line that starts a Match block. sshd takes the keyword in
// any case, in quotes, and with "=" after it.
func isMatch(line string) bool {
	words := strings.FieldsFunc(line, func(r rune) bool { return strings.ContainsRune(" \t\r\"=", r) })
	return len(words) > 0 && strings.EqualFold(words[0], "Match")
}

// setsListenStream reports a line that adds an address or port to a systemd
// socket. One without a value only clears those set before it.
func setsListenStream(line string) bool {
	key, value, _ := strings.Cut(line, "=")
	return strings.TrimSpace(key) == "ListenStream" && strings.TrimSpace(value) != ""
}
