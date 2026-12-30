package checks

import (
	"context"
	"crypto/ecdsa"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/hex"
	"encoding/pem"
	"math/big"
	"net"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/paths"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

func writeTestCert(t *testing.T, path string, notAfter time.Time) {
	t.Helper()
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		t.Fatal(err)
	}
	tmpl := &x509.Certificate{SerialNumber: big.NewInt(1), Subject: pkix.Name{CommonName: "shop.example.com"}, NotBefore: notAfter.AddDate(0, 0, -90), NotAfter: notAfter}
	der, err := x509.CreateCertificate(rand.Reader, tmpl, tmpl, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	write(t, path, string(pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})))
}

func serverEnv(t *testing.T, scripts ...sysexec.Script) Env {
	t.Helper()
	p := paths.Paths{Root: t.TempDir()}
	return Env{D: sysexec.Deps{Paths: p, Run: sysexec.NewFakeRunner(scripts...), Logf: t.Logf, Now: func() time.Time { return testNow }}}
}

// tuple writes a user.rules line as UFW does, comment hex-encoded.
func tuple(action, proto, port, src, comment string) string {
	line := "### tuple ### " + action + " " + proto + " " + port + " 0.0.0.0/0 any " + src + " in"
	if comment != "" {
		line += " comment=" + hex.EncodeToString([]byte(comment))
	}
	return line + "\n"
}

func TestFirewallCheckListsRuleKinds(t *testing.T) {
	ufw := func(state string) sysexec.Script {
		return sysexec.Script{Path: "/usr/sbin/ufw", Args: []string{"status"}, Result: sysexec.Result{Stdout: []byte("Status: " + state + "\n")}}
	}
	e := serverEnv(t, ufw("active"))
	write(t, e.D.Paths.UFWConf(), "ENABLED=yes\n")
	write(t, e.D.Paths.UFWUserRules(), tuple("allow", "tcp", "22", "0.0.0.0/0", "zimam:ssh-22")+
		tuple("allow", "tcp", "443", "0.0.0.0/0", "zimam:https")+
		tuple("allow", "tcp", "8080", "203.0.113.0/24", "zimam:app")+
		tuple("allow", "udp", "51820", "0.0.0.0/0", ""))
	write(t, e.D.Paths.ProcNetTCP(), "  sl  local_address rem_address   st\n   0: 00000000:0016 00000000:0000 0A 0\n   1: 0100007F:0CEA 00000000:0000 0A 0\n   2: 0100007F:0050 0200007F:9999 01 0\n")
	write(t, e.D.Paths.ProcNetTCP6(), "  sl  local_address rem_address   st\n   0: 00000000000000000000000000000000:01BB 00000000000000000000000000000000:0000 0A 0\n")
	f := firewallActive(context.Background(), e)
	wantStatus(t, f, "firewall_active", contract.FindingPass)
	for _, want := range []string{"ssh-22 22/tcp", "https 443/tcp", "app 8080/tcp from 203.0.113.0/24", "allow 51820/udp from 0.0.0.0/0", "22, 443, 3306"} {
		if !strings.Contains(f.Detail, want) {
			t.Errorf("detail %q lacks %q", f.Detail, want)
		}
	}
	// ufw.conf says enabled, but UFW isn't running (an LXD container installed
	// with --skip-firewall): ufw status decides.
	e = serverEnv(t, ufw("inactive"))
	write(t, e.D.Paths.UFWConf(), "ENABLED=yes\n")
	wantStatus(t, firewallActive(context.Background(), e), "firewall_active", contract.FindingFail)
}

func TestFail2banActiveCheck(t *testing.T) {
	isActive := func(code int) sysexec.Script {
		return sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"is-active", "--quiet", "fail2ban.service"}, Result: sysexec.Result{ExitCode: code}}
	}
	e := serverEnv(t)
	wantStatus(t, fail2banActive(context.Background(), e), "fail2ban_active", contract.FindingPass)
	e = serverEnv(t, isActive(3))
	write(t, e.D.Paths.Fail2banClient(), "")
	wantStatus(t, fail2banActive(context.Background(), e), "fail2ban_active", contract.FindingWarn)
	e = serverEnv(t, isActive(0))
	write(t, e.D.Paths.Fail2banClient(), "")
	wantStatus(t, fail2banActive(context.Background(), e), "fail2ban_active", contract.FindingPass)
}

func TestCloudflareRangesFreshCheck(t *testing.T) {
	e := serverEnv(t)
	if f := cloudflareRanges(e); f != nil {
		t.Errorf("outside Cloudflare mode: %+v, want no finding", f)
	}
	write(t, e.D.Paths.NginxRealIPConf(), "")
	write(t, e.D.Paths.CloudflareRanges(), `{"v4":["173.245.48.0/20"],"v6":["2400:cb00::/32"],"refreshed_at":"`+testNow.AddDate(0, 0, -3).Format(time.RFC3339)+`"}`)
	wantStatus(t, *cloudflareRanges(e), "cloudflare_ranges_fresh", contract.FindingPass)
	write(t, e.D.Paths.CloudflareRanges(), `{"v4":["173.245.48.0/20"],"v6":["2400:cb00::/32"],"refreshed_at":"`+testNow.AddDate(0, 0, -15).Format(time.RFC3339)+`"}`)
	wantStatus(t, *cloudflareRanges(e), "cloudflare_ranges_fresh", contract.FindingWarn)
	// No fetch was ever tried on this server, so the compiled ranges' age is
	// no reason to warn.
	if err := os.Remove(e.D.Paths.CloudflareRanges()); err != nil {
		t.Fatal(err)
	}
	e.D.Now = func() time.Time { return testNow.AddDate(1, 0, 0) }
	f := *cloudflareRanges(e)
	wantStatus(t, f, "cloudflare_ranges_fresh", contract.FindingPass)
	if want := "Using the ranges built into this release (2026-11-24); maintenance fetches new ones."; f.Detail != want {
		t.Errorf("detail %q, want %q", f.Detail, want)
	}
	// It tried and failed.
	write(t, e.D.Paths.CloudflareRanges(), `{"v4":null,"v6":null,"attempted_at":"`+e.D.Now().Format(time.RFC3339)+`","error":"timeout"}`)
	wantStatus(t, *cloudflareRanges(e), "cloudflare_ranges_fresh", contract.FindingWarn)
}

func TestCloudflareRangesCheckNamesAnOpenRule(t *testing.T) {
	e := serverEnv(t)
	write(t, e.D.Paths.NginxRealIPConf(), "")
	ranges := func(days int) {
		write(t, e.D.Paths.CloudflareRanges(), `{"v4":["173.245.48.0/20"],"v6":["2400:cb00::/32"],"refreshed_at":"`+testNow.AddDate(0, 0, -days).Format(time.RFC3339)+`"}`)
	}
	ranges(3)
	open := tuple("allow", "tcp", "80,443", "0.0.0.0/0", "")

	// Without the restriction the ports are meant to be open.
	write(t, e.D.Paths.UFWUserRules(), tuple("allow", "tcp", "443", "0.0.0.0/0", "zimam:https")+open)
	wantStatus(t, *cloudflareRanges(e), "cloudflare_ranges_fresh", contract.FindingPass)

	restricted := tuple("allow", "tcp", "80", "173.245.48.0/20", "zimam:http") + tuple("allow", "tcp", "443", "173.245.48.0/20", "zimam:https")
	write(t, e.D.Paths.UFWDefaults(), "IPV6=no\n")
	write(t, e.D.Paths.UFWUserRules(), restricted)
	wantStatus(t, *cloudflareRanges(e), "cloudflare_ranges_fresh", contract.FindingPass)

	// The owner's plain rule, which a refresh of the ranges leaves in place.
	write(t, e.D.Paths.UFWUserRules(), restricted+tuple("allow", "tcp", "80", "0.0.0.0/0", ""))
	f := *cloudflareRanges(e)
	wantStatus(t, f, "cloudflare_ranges_fresh", contract.FindingWarn)
	if !strings.Contains(f.Detail, "allow 80/tcp") {
		t.Errorf("detail %q doesn't name the owner's rule", f.Detail)
	}

	// The rule matters more than the age of the ranges.
	write(t, e.D.Paths.UFWUserRules(), restricted+open)
	for _, days := range []int{3, 15} {
		ranges(days)
		f := *cloudflareRanges(e)
		wantStatus(t, f, "cloudflare_ranges_fresh", contract.FindingWarn)
		if !strings.Contains(f.Detail, "allow 80,443/tcp") {
			t.Errorf("ranges %d days old: detail %q doesn't name the rule", days, f.Detail)
		}
	}
}

// Maintenance only logs that it couldn't update the rules, so the check says it.
func TestCloudflareRangesCheckWarnsOfRulesBehindTheRanges(t *testing.T) {
	e := serverEnv(t)
	write(t, e.D.Paths.NginxRealIPConf(), "")
	write(t, e.D.Paths.UFWDefaults(), "IPV6=no\n")
	write(t, e.D.Paths.CloudflareRanges(), `{"v4":["173.245.48.0/20","198.18.3.0/24"],"v6":["2400:cb00::/32"],"refreshed_at":"`+testNow.Format(time.RFC3339)+`"}`)
	old := tuple("allow", "tcp", "80", "173.245.48.0/20", "zimam:http") + tuple("allow", "tcp", "443", "173.245.48.0/20", "zimam:https")
	for name, tc := range map[string]struct{ rules, want string }{
		"a range is missing":        {old, "don't match Cloudflare's ranges"},
		"the owner's rule is there": {old + tuple("limit", "tcp", "443", "198.18.3.0/24", ""), "Remove that rule first."},
	} {
		write(t, e.D.Paths.UFWUserRules(), tc.rules)
		f := *cloudflareRanges(e)
		wantStatus(t, f, "cloudflare_ranges_fresh", contract.FindingWarn)
		if !strings.Contains(f.Detail, tc.want) {
			t.Errorf("%s: detail %q, want %q in it", name, f.Detail, tc.want)
		}
	}
}

func TestSshChecks(t *testing.T) {
	sshd := func(out string) sysexec.Script {
		return sysexec.Script{Path: "/usr/sbin/sshd", Args: []string{"-T"}, Result: sysexec.Result{Stdout: []byte(out)}}
	}
	e := serverEnv(t, sshd("port 22\n"))
	sshChecks(context.Background(), e)
	if _, err := os.Stat(e.D.Paths.SSHDRunDir()); err != nil {
		t.Errorf("sshChecks left no %s: %v", e.D.Paths.SSHDRunDir(), err)
	}
	for _, tc := range []struct {
		out            string
		password, root contract.FindingStatus
	}{
		{"port 22\npasswordauthentication no\npermitrootlogin prohibit-password\n", contract.FindingPass, contract.FindingPass},
		{"passwordauthentication yes\npermitrootlogin yes\n", contract.FindingWarn, contract.FindingWarn},
		{"passwordauthentication no\npermitrootlogin no\n", contract.FindingPass, contract.FindingPass},
		{"permitrootlogin without-password\n", contract.FindingWarn, contract.FindingPass},
	} {
		got := sshChecks(context.Background(), serverEnv(t, sshd(tc.out)))
		wantStatus(t, got[0], "ssh_password_login", tc.password)
		wantStatus(t, got[1], "ssh_root_login", tc.root)
	}
	failing := sysexec.Script{Path: "/usr/sbin/sshd", Args: []string{"-T"}, Result: sysexec.Result{ExitCode: 255}}
	got := sshChecks(context.Background(), serverEnv(t, failing))
	wantStatus(t, got[0], "ssh_password_login", contract.FindingInconclusive)
	wantStatus(t, got[1], "ssh_root_login", contract.FindingInconclusive)
}

func TestUpdatesAndReboot(t *testing.T) {
	e := serverEnv(t)
	wantStatus(t, securityUpdates(e), "security_updates_pending", contract.FindingInconclusive)
	write(t, e.D.Paths.UpdatesCache(), `{"total":4,"security":2,"checked_at":"2026-11-03T08:00:00Z"}`)
	wantStatus(t, securityUpdates(e), "security_updates_pending", contract.FindingWarn)
	write(t, e.D.Paths.UpdatesCache(), `{"total":4,"security":0,"checked_at":"2026-11-03T08:00:00Z"}`)
	wantStatus(t, securityUpdates(e), "security_updates_pending", contract.FindingPass)

	wantStatus(t, rebootRequired(e), "reboot_required", contract.FindingPass)
	write(t, e.D.Paths.RebootRequired(), "*** System restart required ***\n")
	wantStatus(t, rebootRequired(e), "reboot_required", contract.FindingWarn)
}

func TestStockPoolsRemoved(t *testing.T) {
	e := serverEnv(t)
	for _, v := range []contract.PHPVersion{"8.4", "8.5"} {
		write(t, e.D.Paths.PHPFPMBinary(v), "")
	}
	write(t, e.D.Paths.PanelPool("8.5"), "")
	wantStatus(t, stockPools(e), "stock_www_pools_removed", contract.FindingPass)
	write(t, e.D.Paths.PHPWwwPool("8.4"), "[www]\n")
	f := stockPools(e)
	wantStatus(t, f, "stock_www_pools_removed", contract.FindingFail)
	if !strings.Contains(f.Detail, "8.4") || strings.Contains(f.Detail, "8.5") {
		t.Errorf("detail = %q", f.Detail)
	}
}

// The socket is root:zimam-agent 0660 and zimam-agent has no member but
// zimam (§5.1, §9.7). An extra member fails.
func TestAgentSocketPermissions(t *testing.T) {
	e := serverEnv(t)
	gid := os.Getgid()
	sock := e.D.Paths.Socket()
	if err := os.MkdirAll(filepath.Dir(sock), 0o755); err != nil {
		t.Fatal(err)
	}
	ln, err := net.Listen("unix", sock)
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	os.Chmod(sock, 0o660)
	group := func(members string) {
		write(t, e.D.Paths.EtcGroup(), "root:x:0:\nzimam-agent:x:"+itoa(gid)+":"+members+"\nzimam:x:999:www-data\n")
	}
	// Unit tests don't run as root, so the owner they expect is their own.
	socketOwner = os.Getuid()
	t.Cleanup(func() { socketOwner = 0 })

	group("zimam")
	wantStatus(t, socketPermissions(e), "agent_socket_permissions", contract.FindingPass)
	group("zimam,mallory")
	f := socketPermissions(e)
	wantStatus(t, f, "agent_socket_permissions", contract.FindingFail)
	if !strings.Contains(f.Detail, "mallory") {
		t.Errorf("detail = %q", f.Detail)
	}
	group("zimam")
	os.Chmod(sock, 0o666)
	wantStatus(t, socketPermissions(e), "agent_socket_permissions", contract.FindingFail)
}

func itoa(n int) string {
	return strings.TrimSpace(strings.Repeat(" ", 0) + big.NewInt(int64(n)).String())
}

func TestAutomaticSecurityUpdatesCheck(t *testing.T) {
	dump := func(on string) sysexec.Script {
		return sysexec.Script{Path: "/usr/bin/apt-config", Args: []string{"dump"}, Result: sysexec.Result{Stdout: []byte(
			"APT::Periodic::Update-Package-Lists \"" + on + "\";\nAPT::Periodic::Unattended-Upgrade \"" + on + "\";\n")}}
	}
	timer := func(code int) sysexec.Script {
		return sysexec.Script{Path: "/usr/bin/systemctl", Args: []string{"is-active", "--quiet", "apt-daily-upgrade.timer"}, Result: sysexec.Result{ExitCode: code}}
	}
	wantStatus(t, automaticSecurityUpdates(context.Background(), serverEnv(t, dump("1"), timer(0))), "automatic_security_updates", contract.FindingPass)
	wantStatus(t, automaticSecurityUpdates(context.Background(), serverEnv(t, dump("0"), timer(0))), "automatic_security_updates", contract.FindingWarn)
	wantStatus(t, automaticSecurityUpdates(context.Background(), serverEnv(t, dump("1"), timer(3))), "automatic_security_updates", contract.FindingWarn)
	wantStatus(t, automaticSecurityUpdates(context.Background(), serverEnv(t)), "automatic_security_updates", contract.FindingInconclusive)
}
