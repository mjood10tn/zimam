package commands_test

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/commands"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// UFW's own rules refuse a change at submit, so the form says so at once
// instead of a job that fails later.
func TestFirewallConflictsRefusedAtSubmit(t *testing.T) {
	p := paths.Paths{Root: t.TempDir()}
	if err := os.MkdirAll(filepath.Dir(p.UFWUserRules()), 0o755); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(p.UFWUserRules(), []byte("### tuple ### deny tcp 2000:4000 0.0.0.0/0 any 0.0.0.0/0 in\n"), 0o640); err != nil {
		t.Fatal(err)
	}
	run := sysexec.NewFakeRunner(sysexec.Script{Path: "/usr/sbin/sshd", Args: []string{"-T"}, Result: sysexec.Result{Stdout: []byte("port 22\n")}})
	pre := commands.Prechecks(sysexec.Deps{Paths: p, Run: run, Logf: t.Logf})
	ssh := contract.SSHSettingsParams{RootLogin: "no", Ports: []contract.TCPPort{2222}, MaxAuthTries: 6, LoginGraceSeconds: 120}
	rule := contract.FirewallRule{ID: "db", Action: "allow", Proto: "tcp", PortFrom: 3306, PortTo: 3306, From: contract.IPList{"203.0.113.4"}}
	for name, params := range map[string]contract.Params{
		"ssh.settings":   &ssh,
		"firewall.rules": &contract.FirewallRulesParams{Rules: []contract.FirewallRule{rule}},
	} {
		if pre[name] == nil {
			t.Errorf("%s has no precheck", name)
			continue
		}
		var ae *contract.AgentError
		if err := pre[name](context.Background(), params); !errors.As(err, &ae) || ae.Code != contract.ErrConflict {
			t.Errorf("%s: %v, want a conflict", name, err)
		}
	}
	ssh.Ports = []contract.TCPPort{22}
	if f := pre["ssh.settings"]; f != nil {
		if err := f(context.Background(), &ssh); err != nil {
			t.Errorf("keeping the port: %v", err)
		}
	}
	for _, c := range run.Calls() {
		if c.Path != "/usr/sbin/sshd" {
			t.Errorf("a precheck ran %s %q", c.Path, c.Args)
		}
	}
}
