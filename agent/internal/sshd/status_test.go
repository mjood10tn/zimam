package sshd

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/changes"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// liveSSHD is sshd -T on Ubuntu 26.04 (OpenSSH 10), shortened: keys in lower
// case, times in seconds, one port line per port.
const liveSSHD = `port 2222
port 22
addressfamily any
listenaddress [::]:2222
listenaddress 0.0.0.0:2222
listenaddress [::]:22
listenaddress 0.0.0.0:22
usepam yes
logingracetime 120
x11displayoffset 10
maxauthtries 6
maxsessions 10
permitrootlogin without-password
pubkeyauthentication yes
passwordauthentication no
kbdinteractiveauthentication no
`

func statusOf(t *testing.T, out string) (contract.SSHStatusResult, error) {
	t.Helper()
	d, run := newEnv(t, "", sysexec.Script{Path: sshd, Args: []string{"-T"}, Result: sysexec.Result{Stdout: []byte(out)}})
	res, err := Status(context.Background(), d)
	if got := lines(run); !reflect.DeepEqual(got, []string{"sshd -T"}) {
		t.Errorf("ran %v, want one sshd -T", got)
	}
	// sshd -T refuses to run without it.
	if _, err := os.Stat(d.Paths.SSHDRunDir()); err != nil {
		t.Errorf("Status left no %s: %v", d.Paths.SSHDRunDir(), err)
	}
	return res, err
}

// sshd's own values, whatever file set them, and also where ssh.settings
// wouldn't take them: the form must not show the owner something else.
func TestStatus(t *testing.T) {
	want := contract.SSHStatusResult{RootLogin: "prohibit-password", Ports: []contract.TCPPort{2222, 22}, MaxAuthTries: 6, LoginGraceSeconds: 120, MatchFiles: []string{}, SocketFiles: []string{}}
	mod := func(f func(*contract.SSHStatusResult)) contract.SSHStatusResult { r := want; f(&r); return r }
	for name, c := range map[string]struct {
		old, new string
		want     contract.SSHStatusResult
	}{
		"as it is":       {"", "", want},
		"passwords on":   {"passwordauthentication no", "passwordauthentication yes", mod(func(r *contract.SSHStatusResult) { r.PasswordAuth = true })},
		"root login yes": {"permitrootlogin without-password", "permitrootlogin yes", mod(func(r *contract.SSHStatusResult) { r.RootLogin = "yes" })},
	} {
		t.Run(name, func(t *testing.T) {
			got, err := statusOf(t, strings.Replace(liveSSHD, c.old, c.new, 1))
			if err != nil || !reflect.DeepEqual(got, c.want) {
				t.Errorf("Status = %+v, %v, want %+v", got, err, c.want)
			}
		})
	}
}

// ListenAddress may name its own port. sshd still prints "port 22" then,
// which nothing listens on (checked with OpenSSH 10.2 on Ubuntu 26.04).
func TestStatusPortsAreTheOnesListenedOn(t *testing.T) {
	for out, want := range map[string][]contract.TCPPort{
		"port 22\nlistenaddress 10.0.0.1:2222\n": {2222},
		"port 2200\nlistenaddress 10.0.0.1:2222\nlistenaddress 10.0.0.2:2200\nlistenaddress [::1]:2222 rdomain v\n": {2222, 2200},
		"port 22\nport 2222\n": {22, 2222},
	} {
		_, rest, _ := strings.Cut(liveSSHD, "listenaddress 0.0.0.0:22\n")
		got, err := statusOf(t, out+rest)
		if err != nil || !reflect.DeepEqual(got.Ports, want) {
			t.Errorf("%q: ports = %v, %v, want %v", out, got.Ports, err, want)
		}
	}
	if _, err := statusOf(t, strings.Replace(liveSSHD, "0.0.0.0:22\n", "0.0.0.0\n", 1)); err == nil || !strings.Contains(err.Error(), "listenaddress") {
		t.Errorf("a listenaddress without a port: %v", err)
	}
}

// The form can't show what applies only to some connections, or a port that
// only the socket has, so Status names the files to look in.
func TestStatusNamesTheFilesTheFormCannotShow(t *testing.T) {
	d, _ := newEnv(t, "# Match\nPasswordAuthentication no\n", sysexec.Script{Path: sshd, Args: []string{"-T"}, Result: sysexec.Result{Stdout: []byte(liveSSHD)}})
	root := d.Paths.Root
	write := func(path, content string) {
		t.Helper()
		path = filepath.Join(root, path)
		if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(path, []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	check := func(match, socket []string) {
		t.Helper()
		for _, files := range [][]string{match, socket} {
			for i := range files {
				files[i] = filepath.Join(root, files[i])
			}
		}
		got, err := Status(context.Background(), d)
		if err != nil || !reflect.DeepEqual(got.MatchFiles, match) || !reflect.DeepEqual(got.SocketFiles, socket) {
			t.Errorf("Status = %v, %v, %v, want %v, %v", got.MatchFiles, got.SocketFiles, err, match, socket)
		}
	}
	const conf, sock = "etc/ssh/sshd_config.d/", "etc/systemd/system/ssh.socket.d/"

	write("etc/ssh/sshd_config", "#Match User anoncvs\n# Match\nMatchFoo yes\nBanner match\n")
	write(conf+"30-match.txt", "Match all\n")
	write(conf+".30-match.conf", "Match all\n")
	write(sock+"clear.conf", "[Socket]\nListenStream=\n#ListenStream=2222\n; ListenStream=2222\nBindIPv6Only=both\n")
	check([]string{}, []string{})

	write("etc/ssh/sshd_config", "Port 22\nMatch Address 10.0.0.0/8\n")
	write(conf+"20-bob.conf", "\t match user bob\n")
	write(conf+"30-equals.conf", "MATCH=User bob\r\n")
	write(conf+"40-quoted.conf", "\"Match\" User bob\n")
	write(sock+"port.conf", "[Socket]\nListenStream=\n ListenStream = 2222\n")
	// An owner's link to a file that is gone holds no settings.
	if err := os.Symlink("gone", filepath.Join(root, sock+"gone.conf")); err != nil {
		t.Fatal(err)
	}
	check([]string{"etc/ssh/sshd_config", conf + "20-bob.conf", conf + "30-equals.conf", conf + "40-quoted.conf"}, []string{sock + "port.conf"})

	write("etc/ssh/sshd_config", "")
	write(conf+"10-zimam.conf", "Match all\n")
	check([]string{conf + "10-zimam.conf", conf + "20-bob.conf", conf + "30-equals.conf", conf + "40-quoted.conf"}, []string{sock + "port.conf"})

	for _, dir := range []string{conf, sock} {
		odd := filepath.Join(root, dir, "60-odd.conf")
		if err := os.Mkdir(odd, 0o755); err != nil {
			t.Fatal(err)
		}
		if _, err := Status(context.Background(), d); err == nil || !strings.Contains(err.Error(), odd) {
			t.Errorf("with %s unreadable: %v", odd, err)
		}
		if err := os.Remove(odd); err != nil {
			t.Fatal(err)
		}
	}
}

// Until an SSH change is kept or reverted, sshd runs on values its timer may
// take back, so Status doesn't give them out as the server's.
func TestStatusIsBusyWhileAnSSHChangeWaits(t *testing.T) {
	d, run := newEnv(t, "", sysexec.Script{Path: sshd, Args: []string{"-T"}, Result: sysexec.Result{Stdout: []byte(liveSSHD)}})
	ctx := context.Background()
	id, _, err := changes.Begin(ctx, d, changes.SSH, []byte("{}"), Window)
	if err != nil {
		t.Fatal(err)
	}
	var ae *contract.AgentError
	if _, err := Status(ctx, d); !errors.As(err, &ae) || ae.Code != contract.ErrBusy {
		t.Errorf("Status = %v, want busy", err)
	}
	if got := lines(run); len(got) != 0 {
		t.Errorf("ran %v", got)
	}
	// The change over, its record is gone.
	if err := os.Remove(d.Paths.ChangeRecord(id)); err != nil {
		t.Fatal(err)
	}
	if _, _, err := changes.Begin(ctx, d, changes.Firewall, []byte("{}"), Window); err != nil {
		t.Fatal(err)
	}
	if _, err := Status(ctx, d); err != nil {
		t.Errorf("Status while a firewall change waits: %v", err)
	}
}

// A value Status can't read is an error that names it, never a guess.
func TestStatusNamesWhatItCannotRead(t *testing.T) {
	for _, key := range []string{"port", "passwordauthentication", "permitrootlogin", "maxauthtries", "logingracetime"} {
		missing := ""
		for line := range strings.Lines(liveSSHD) {
			if !strings.HasPrefix(line, key+" ") {
				missing += line
			}
		}
		if _, err := statusOf(t, missing); err == nil || !strings.Contains(err.Error(), key) {
			t.Errorf("without %s: %v", key, err)
		}
	}
	for old, odd := range map[string]string{
		"passwordauthentication no": "passwordauthentication maybe",
		"maxauthtries 6":            "maxauthtries many",
		"logingracetime 120":        "logingracetime 2m",
	} {
		if _, err := statusOf(t, strings.Replace(liveSSHD, old, odd, 1)); err == nil || !strings.Contains(err.Error(), strings.Fields(odd)[0]) {
			t.Errorf("%s: %v", odd, err)
		}
	}
}
