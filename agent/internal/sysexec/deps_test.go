package sysexec

import (
	"context"
	"net"
	"net/http"
	"net/http/httptest"
	"testing"
)

func TestDepsHTTPClient(t *testing.T) {
	c := &http.Client{}
	if got := (Deps{HTTP: c}).HTTPClient(); got == nil || got.Timeout != c.Timeout || got.Transport != c.Transport {
		t.Errorf("HTTPClient doesn't keep Deps.HTTP's settings: %+v", got)
	}
	if def := (Deps{}).HTTPClient(); def == nil || def.Timeout <= 0 {
		t.Errorf("the default client has no timeout: %+v", def)
	}
}

func TestDepsDNSResolver(t *testing.T) {
	var r fakeResolver
	if got := (Deps{DNS: r}).DNSResolver(); got != r {
		t.Error("DNSResolver doesn't return Deps.DNS")
	}
	if got := (Deps{}).DNSResolver(); got != net.DefaultResolver {
		t.Errorf("the default resolver is %v, want net.DefaultResolver", got)
	}
}

type fakeResolver struct{}

func (fakeResolver) LookupIPAddr(context.Context, string) ([]net.IPAddr, error) { return nil, nil }

// A download never follows a redirect to plain http, whichever client the
// caller was given; a redirect to https still works.
func TestDepsHTTPClientRefusesHTTPRedirect(t *testing.T) {
	plainHits := 0
	plain := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { plainHits++ }))
	t.Cleanup(plain.Close)
	mux := http.NewServeMux()
	mux.Handle("/insecure", http.RedirectHandler(plain.URL, http.StatusFound))
	mux.Handle("/old", http.RedirectHandler("/new", http.StatusFound))
	mux.HandleFunc("/new", func(w http.ResponseWriter, r *http.Request) { w.Write([]byte("ok")) })
	srv := httptest.NewTLSServer(mux)
	t.Cleanup(srv.Close)
	c := (Deps{HTTP: srv.Client()}).HTTPClient()
	if resp, err := c.Get(srv.URL + "/insecure"); err == nil {
		resp.Body.Close()
		t.Fatal("followed a redirect to http")
	}
	if plainHits != 0 {
		t.Errorf("the http server was asked %d times", plainHits)
	}
	resp, err := c.Get(srv.URL + "/old")
	if err != nil {
		t.Fatalf("an https redirect failed: %v", err)
	}
	resp.Body.Close()
}
