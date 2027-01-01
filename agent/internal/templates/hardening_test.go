package templates

import (
	"fmt"
	"regexp"
	"slices"
	"strings"
	"testing"

	"github.com/mjood10tn/zimam/agent/contract"
)

// R07-D14: these are template version 4's security fixes, which `bootstrap
// --repair` brings to existing sites (R07-D12).

func renderS(t *testing.T, tmpl string, data any) string {
	t.Helper()
	out, err := Render(tmpl, data)
	if err != nil {
		t.Fatal(err)
	}
	return string(out)
}

// servers splits a vhost into its server blocks, the HTTP one first.
func servers(t *testing.T, vhost string) []string {
	t.Helper()
	s := strings.Split(vhost, "server {")[1:]
	if len(s) == 0 {
		t.Fatalf("no server in:\n%s", vhost)
	}
	return s
}

// A request for a .php file that doesn't exist gets 404 from Nginx instead
// of reaching PHP-FPM with a path it might resolve otherwise.
func TestPHPLocationTriesFile(t *testing.T) {
	vhost := renderS(t, "nginx/site.conf", SiteVhost{Name: "shop", Domain: "shop.example.com", PHPVersion: "8.4", HTTPS: true})
	for i, s := range servers(t, vhost) {
		loc := s[strings.Index(s, `location ~ \.php$ {`):]
		loc = loc[:strings.Index(loc, "}")]
		if !strings.Contains(loc, "try_files $uri =404;") || strings.Index(loc, "try_files") > strings.Index(loc, "fastcgi_pass") {
			t.Errorf("server %d's PHP location doesn't try the file first:\n%s", i+1, loc)
		}
	}
}

// Only .php runs, and the pool's socket belongs to root with Nginx's group,
// so the site's own code can't connect to it and set PHP_ADMIN_VALUE.
func TestPoolLimitsExtensionsAndRootOwnsSocket(t *testing.T) {
	pool := renderS(t, "php/site-pool.conf", SitePool{Name: "shop", PHPVersion: "8.4"})
	for _, line := range []string{"listen.owner = root", "listen.group = www-data", "listen.mode = 0660", "security.limit_extensions = .php"} {
		if !strings.Contains(pool, "\n"+line+"\n") {
			t.Errorf("pool lacks %q:\n%s", line, pool)
		}
	}
	if strings.Contains(pool, "listen.owner = s_shop") {
		t.Errorf("the site user still owns its socket:\n%s", pool)
	}
}

// A pool always keeps a worker. With ondemand, a request that arrives as the
// last idle worker stops hangs until the next request.
func TestPoolsKeepAWorker(t *testing.T) {
	for name, pool := range map[string]string{
		"site":  renderS(t, "php/site-pool.conf", SitePool{Name: "shop", PHPVersion: "8.4"}),
		"panel": renderS(t, "php/panel-pool.conf", nil),
	} {
		for _, line := range []string{"pm = dynamic", "pm.start_servers = 1", "pm.min_spare_servers = 1", "pm.max_spare_servers = 2"} {
			if !strings.Contains(pool, "\n"+line+"\n") {
				t.Errorf("the %s pool lacks %q:\n%s", name, line, pool)
			}
		}
	}
}

// HSTS goes out only over HTTPS, where browsers heed it. With a certificate,
// a password-protected site's HTTP server redirects rather than ask for the
// password in clear; without one, HTTP is all it has.
func TestHSTSAndBasicAuthOnlyOverHTTPS(t *testing.T) {
	sec := renderS(t, "nginx/security.conf", SiteSecurity{Name: "shop", HeadersPreset: true, PasswordProtection: true})
	if strings.Contains(sec, "Strict-Transport-Security") {
		t.Errorf("security.conf, included over HTTP too, carries HSTS:\n%s", sec)
	}
	v := SiteVhost{Name: "shop", Domain: "shop.example.com", PHPVersion: "8.4", HTTPS: true, HSTSMaxAge: 31536000, HSTSIncludeSubdomains: true, PasswordProtection: true}
	s := servers(t, renderS(t, "nginx/site.conf", v))
	if len(s) != 2 {
		t.Fatalf("%d servers, want HTTP and HTTPS", len(s))
	}
	if strings.Contains(s[0], "Strict-Transport-Security") || strings.Contains(s[0], "security.conf") || !strings.Contains(s[0], "return 301 https://") {
		t.Errorf("the HTTP server of a protected site with a certificate doesn't only redirect:\n%s", s[0])
	}
	if !strings.Contains(s[1], `add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;`) {
		t.Errorf("the HTTPS server lacks HSTS:\n%s", s[1])
	}
	v.HTTPS, v.PasswordProtection = false, true
	s = servers(t, renderS(t, "nginx/site.conf", v))
	if len(s) != 1 || !strings.Contains(s[0], "security.conf") || strings.Contains(s[0], "Strict-Transport-Security") {
		t.Errorf("a site without a certificate must serve over HTTP with its security.conf and no HSTS:\n%s", s[0])
	}
	v = SiteVhost{Name: "shop", Domain: "shop.example.com", HTTPS: true}
	if s = servers(t, renderS(t, "nginx/site.conf", v)); !strings.Contains(s[0], "security.conf") {
		t.Errorf("an unprotected site without the redirect still serves over HTTP:\n%s", s[0])
	}
}

// sury's own packages other than php* (libgd3, libpcre3 and the like) never
// replace Ubuntu's: they get priority 100, under the default 500. The one
// exception is the libpcre2 family, which sury's PHP needs newer than
// Ubuntu's: priority 600, above 500.
func TestSuryPinNarrowed(t *testing.T) {
	pin := renderS(t, "apt/zimam-sury.pref", SuryRepo{URL: "https://packages.sury.org/php/", Host: "packages.sury.org"})
	for _, stanza := range []string{
		"Package: php*\nPin: origin \"packages.sury.org\"\nPin-Priority: 900\n",
		"Package: libpcre2-*\nPin: origin \"packages.sury.org\"\nPin-Priority: 600\n",
		"Package: *\nPin: origin \"packages.sury.org\"\nPin-Priority: 100\n",
	} {
		if !strings.Contains(pin, stanza) {
			t.Errorf("pin lacks\n%s\nin\n%s", stanza, pin)
		}
	}
}

// History lists every version once, in order, ending at Version, and
// SecurityVersion is its newest security entry.
func TestHistoryMatchesVersions(t *testing.T) {
	if len(History) != Version || History[len(History)-1].Version != Version {
		t.Fatalf("History has %d entries ending at %d, want one per version up to %d", len(History), History[len(History)-1].Version, Version)
	}
	newest := 0
	for i, h := range History {
		if h.Version != i+1 || h.Reason == "" {
			t.Errorf("entry %d = %+v", i, h)
		}
		if h.Security {
			newest = h.Version
		}
	}
	if newest != SecurityVersion || SecurityVersion != 6 {
		t.Errorf("SecurityVersion = %d, newest security entry %d; want both 6", SecurityVersion, newest)
	}
}

// What fail2ban reads decides who is banned, so no visitor and no site may
// choose any of it. configcheck shows the same with real programs.
func TestJailsReadNothingAVisitorOrASiteChose(t *testing.T) {
	conf := renderS(t, "nginx/zimam-auth-log.conf", nil)
	_, format, _ := strings.Cut(conf, "\nlog_format ")
	if vars := regexp.MustCompile(`\$\w+`).FindAllString(format, -1); !slices.Equal(vars, []string{"$time_iso8601", "$remote_addr"}) {
		t.Errorf("auth-failures.log holds %v, want only the time and the address", vars)
	}
	jails := renderS(t, "fail2ban/zimam.local", Fail2banJails{Jails: []contract.Fail2banJail{{Name: "sshd"}, {Name: "zimam-panel"}, {Name: "zimam-site-auth"}}})
	if strings.Contains(jails, "error.log") || strings.Contains(jails, "nginx-http-auth") {
		t.Errorf("a jail reads an error.log, where visitors and sites can write lines of their own:\n%s", jails)
	}
	// The trusted fields, which journald sets itself.
	if !strings.Contains(jails, "\njournalmatch = _SYSTEMD_UNIT=ssh.service\n") {
		t.Errorf("the sshd jail doesn't read the SSH service's own lines only:\n%s", jails)
	}
	if f := renderS(t, "fail2ban/zimam-panel.conf", Fail2banPanelFilter{UID: 997}); !strings.Contains(f, "\njournalmatch = SYSLOG_IDENTIFIER=zimam-panel-auth _UID=997\n") {
		t.Errorf("the panel's jail doesn't match the panel's user:\n%s", f)
	}
}

// A ban on SSH covers every port sshd may listen on, whatever ssh.settings
// chose or is changing, and leaves Nginx's ports open.
func TestSSHJailCoversEveryPortSSHCanHave(t *testing.T) {
	jails := renderS(t, "fail2ban/zimam.local", Fail2banJails{Jails: []contract.Fail2banJail{{Name: "sshd"}}})
	_, ports, _ := strings.Cut(jails, "\nport = ")
	ports, _, _ = strings.Cut(ports, "\n")
	covered := map[int]bool{}
	for r := range strings.SplitSeq(ports, ",") {
		var from, to int
		if _, err := fmt.Sscanf(r, "%d:%d", &from, &to); err != nil {
			t.Fatalf("port = %q: %v", ports, err)
		}
		for p := from; p <= to; p++ {
			covered[p] = true
		}
	}
	for p := 1; p <= 65535; p++ {
		if want := p != 80 && p != 443; covered[p] != want {
			t.Fatalf("port = %s covers %d: %v, want %v", ports, p, covered[p], want)
		}
	}
}

// The setup link's token never reaches Nginx's access log: the panel's
// servers log through a format whose request line and referrer have
// /setup/<token> replaced (R07-D15). Pages the setup page loads send it as
// their referrer.
func TestPanelLogRedactsSetupPath(t *testing.T) {
	for _, https := range []bool{false, true} {
		vhost := renderS(t, "nginx/panel.conf", PanelVhost{Domain: "panel.example.com", HTTPS: https})
		for _, want := range []string{
			"map $request $zimam_panel_request {",
			"map $http_referer $zimam_panel_referer {",
			"log_format zimam_panel ",
		} {
			if !strings.Contains(vhost, want) {
				t.Errorf("https=%t: no %q in\n%s", https, want, vhost)
			}
		}
		for i, s := range servers(t, vhost) {
			if !strings.Contains(s, "access_log /var/log/nginx/access.log zimam_panel;") {
				t.Errorf("https=%t: server %d logs in the default format:\n%s", https, i+1, s)
			}
		}
	}
}

// The deploy URL's token and the code GitHub sends back when an app is made
// never reach the access log either. The test reads
// the map's entries out of the rendered vhost and tries them in order, as
// Nginx does, so it checks the pattern that ships.
// It runs Go's regexp engine, not Nginx's PCRE, so a pattern must stay within
// what both support.
func TestPanelLogRedactsDeployTokenAndGithubCode(t *testing.T) {
	vhost := renderS(t, "nginx/panel.conf", PanelVhost{Domain: "panel.example.com"})
	// logged is what the map that starts with head makes of value.
	logged := func(head, value string) string {
		block := vhost[strings.Index(vhost, head):]
		block = block[:strings.Index(block, "\n}")]
		for _, m := range regexp.MustCompile(`(?m)^\s*"~(.+)" "(.+)";$`).FindAllStringSubmatch(block, -1) {
			re := regexp.MustCompile(m[1])
			if found := re.FindStringSubmatchIndex(value); found != nil {
				return string(re.ExpandString(nil, m[2], value, found))
			}
		}
		return value
	}
	const (
		tok     = "s3cr3tT0ken"
		request = "map $request $zimam_panel_request {"
		referer = "map $http_referer $zimam_panel_referer {"
		origin  = "https://panel.example.com"
	)
	for _, c := range []struct{ value, want string }{
		{origin + "/setup/" + tok, origin + "/setup/[redacted]"},
		{origin + "/github/callback?code=" + tok + "&state=abc", origin + "/github/callback?[redacted]"},
		{origin + ":8443//github/callback/?state=a?b&code=" + tok, origin + ":8443//github/callback/?[redacted]"},
		{origin + "/github/installed?installation_id=1", origin + "/github/installed?installation_id=1"},
		{origin + "/admin/sites?tab=x", origin + "/admin/sites?tab=x"},
		{"https://github.com/", "https://github.com/"},
	} {
		got := logged(referer, c.value)
		if got != c.want || strings.Contains(got, tok) {
			t.Errorf("the referrer %q is logged as %q, want %q", c.value, got, c.want)
		}
	}
	for _, c := range []struct{ line, want string }{
		{"POST /hooks/deploy/laravel/" + tok + " HTTP/2.0", "POST /hooks/deploy/laravel/[redacted] HTTP/2.0"},
		{"POST /hooks/deploy/laravel/" + tok + "?a=b HTTP/1.1", "POST /hooks/deploy/laravel/[redacted]?a=b HTTP/1.1"},
		{"POST /hooks/deploy/nosuch/" + tok + " HTTP/2.0", "POST /hooks/deploy/nosuch/[redacted] HTTP/2.0"},
		{"POST /hooks/deploy/laravel/" + tok + "/more/path HTTP/2.0", "POST /hooks/deploy/laravel/[redacted] HTTP/2.0"},
		{"POST /hooks/deploy/laravel/ HTTP/2.0", "POST /hooks/deploy/laravel/[redacted] HTTP/2.0"},
		{"POST //hooks/deploy/laravel/" + tok + " HTTP/2.0", "POST /hooks/deploy/laravel/[redacted] HTTP/2.0"},
		{"POST /hooks/deploy/laravel/%41%42" + tok + " HTTP/2.0", "POST /hooks/deploy/laravel/[redacted] HTTP/2.0"},
		{"POST /hooks/deploy/laravel/" + tok, "POST /hooks/deploy/laravel/[redacted]"},
		{"POST /setup/" + tok + "?x=1 HTTP/2.0", "POST /setup/[redacted]?x=1 HTTP/2.0"},
		{"GET /github/callback?code=" + tok + "&state=abc HTTP/2.0", "GET /github/callback?[redacted] HTTP/2.0"},
		{"GET //github/callback/?state=abc&code=" + tok + " HTTP/1.1", "GET //github/callback/?[redacted] HTTP/1.1"},
		{"GET /github/callback?a b HTTP/1.1?code=" + tok + " HTTP/1.1", "GET /github/callback?[redacted] HTTP/1.1"},
		{"GET /github/callback?code=" + tok, "GET /github/callback?[redacted]"},
		{"GET /github/callback HTTP/2.0", "GET /github/callback HTTP/2.0"},
		{"GET /github/installed?installation_id=1 HTTP/2.0", "GET /github/installed?installation_id=1 HTTP/2.0"},
		{"GET /admin HTTP/2.0", "GET /admin HTTP/2.0"},
	} {
		got := logged(request, c.line)
		if got != c.want || strings.Contains(got, tok) {
			t.Errorf("%q is logged as %q, want %q", c.line, got, c.want)
		}
	}
}
