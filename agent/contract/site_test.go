package contract

import (
	"errors"
	"fmt"
	"testing"
)

func provisionFields(t *testing.T, p SiteProvisionParams) FieldErrors {
	t.Helper()
	err := p.Validate()
	if err == nil {
		return nil
	}
	var ae *AgentError
	if !errors.As(err, &ae) || ae.Code != ErrValidationFailed {
		t.Fatalf("Validate = %v, want validation_failed", err)
	}
	return ae.Fields
}

func TestStaticRejectsPHPVersion(t *testing.T) {
	ok := SiteProvisionParams{Name: "shop", Domain: "shop.example.com", Type: SiteStatic}
	if f := provisionFields(t, ok); f != nil {
		t.Errorf("a static site without a PHP version: %v", f)
	}
	ok.PHPVersion = "8.4"
	if f := provisionFields(t, ok); f["php_version"] == "" {
		t.Errorf("fields = %v, want php_version refused for a static site", f)
	}
}

func TestPHPRequiresVersion(t *testing.T) {
	p := SiteProvisionParams{Name: "shop", Domain: "shop.example.com", Type: SitePHP}
	if f := provisionFields(t, p); f["php_version"] == "" {
		t.Errorf("fields = %v, want php_version required for a PHP site", f)
	}
	p.PHPVersion = "7.4"
	if f := provisionFields(t, p); f["php_version"] == "" {
		t.Errorf("fields = %v, want 7.4 refused", f)
	}
	p.PHPVersion = "8.4"
	if f := provisionFields(t, p); f != nil {
		t.Errorf("a PHP 8.4 site: %v", f)
	}
}

// A Laravel site is a PHP site (R02-D8): it needs a PHP version too.
func TestLaravelRequiresVersion(t *testing.T) {
	p := SiteProvisionParams{Name: "shop", Domain: "shop.example.com", Type: SiteLaravel}
	if f := provisionFields(t, p); f["php_version"] == "" {
		t.Errorf("fields = %v, want php_version required for a Laravel site", f)
	}
	p.PHPVersion = "7.4"
	if f := provisionFields(t, p); f["php_version"] == "" {
		t.Errorf("fields = %v, want 7.4 refused", f)
	}
	p.PHPVersion = "8.4"
	if f := provisionFields(t, p); f != nil {
		t.Errorf("a Laravel site on PHP 8.4: %v", f)
	}
}

func TestSiteType(t *testing.T) {
	checkValues(t,
		[]SiteType{SiteStatic, SitePHP, SiteLaravel},
		[]SiteType{"", "wordpress", "Laravel", "laravel\n"})
	for typ, want := range map[SiteType]bool{SiteStatic: false, SitePHP: true, SiteLaravel: true} {
		if typ.RunsPHP() != want {
			t.Errorf("%s: RunsPHP = %v, want %v", typ, !want, want)
		}
	}
}

func TestProvisionParamsCheckEveryField(t *testing.T) {
	f := provisionFields(t, SiteProvisionParams{Name: "Shop", Domain: "shop", Type: "wordpress"})
	for _, field := range []string{"name", "domain", "type"} {
		if f[field] == "" {
			t.Errorf("fields = %v, want %s refused", f, field)
		}
	}
}

func TestSitePHPParamsCheckEveryField(t *testing.T) {
	ok := SitePHPParams{Name: "shop", PHPVersion: "8.5"}
	if err := ok.Validate(); err != nil {
		t.Errorf("a valid switch: %v", err)
	}
	var ae *AgentError
	err := (&SitePHPParams{Name: "Shop", PHPVersion: "8.5; rm -rf /"}).Validate()
	if !errors.As(err, &ae) || ae.Fields["name"] == "" || ae.Fields["php_version"] == "" {
		t.Errorf("Validate = %v, want name and php_version refused", err)
	}
	if err := (&SitePHPParams{Name: "shop"}).Validate(); !errors.As(err, &ae) || ae.Fields["php_version"] == "" {
		t.Errorf("Validate = %v, want php_version required", err)
	}
}

func TestSiteNameParams(t *testing.T) {
	if err := (&SiteNameParams{Name: "shop"}).Validate(); err != nil {
		t.Errorf("shop: %v", err)
	}
	for _, name := range []SiteName{"", "Shop", "../shop", "zimam", "shop.example"} {
		var ae *AgentError
		if err := (&SiteNameParams{Name: name}).Validate(); !errors.As(err, &ae) || ae.Fields["name"] == "" {
			t.Errorf("%q: Validate = %v, want name refused", name, err)
		}
	}
}

func TestSiteSecurityParamsValidate(t *testing.T) {
	age := HSTSMaxAge(86400)
	bad := HSTSMaxAge(60)
	hash := "$2y$12$Mda0LhSrcwEX8fAIrkvr/eP5OR7zhBWHVUNmE9n4xm8B76JOYiAI."
	ok := func() SiteSecurityParams {
		return SiteSecurityParams{Name: "shop", HSTS: HSTS{MaxAge: &age}, IPAllow: IPList{}, IPDeny: IPList{"10.0.0.0/8"}, PasswordProtection: PasswordProtection{Users: BasicAuthUsers{}}}
	}
	p := ok()
	if err := p.Validate(); err != nil {
		t.Fatalf("valid params: %v", err)
	}
	for field, change := range map[string]func(*SiteSecurityParams){
		"name":         func(p *SiteSecurityParams) { p.Name = "Shop" },
		"hsts.max_age": func(p *SiteSecurityParams) { p.HSTS.MaxAge = &bad },
		"ip_allow":     func(p *SiteSecurityParams) { p.IPAllow = IPList{"10.0.0.1/8"} },
		"ip_deny":      func(p *SiteSecurityParams) { p.IPDeny = nil },
		"password_protection.users": func(p *SiteSecurityParams) {
			p.PasswordProtection = PasswordProtection{Enabled: true, Users: BasicAuthUsers{}}
		},
	} {
		p := ok()
		change(&p)
		err := p.Validate()
		var ae *AgentError
		if !errors.As(err, &ae) || ae.Fields[field] == "" {
			t.Errorf("%s: Validate = %v, want a message for %s", field, err, field)
		}
	}
	// Users that break the rules are refused even while protection is off.
	p = ok()
	p.PasswordProtection.Users = BasicAuthUsers{{Username: "a:b", PasswordHash: hash}}
	if p.Validate() == nil {
		t.Error("a username with a colon passed")
	}
	p.PasswordProtection = PasswordProtection{Enabled: true, Users: BasicAuthUsers{{Username: "alice", PasswordHash: hash}}}
	if err := p.Validate(); err != nil {
		t.Errorf("one valid user: %v", err)
	}
}

func TestSecurityCheckParamsValidate(t *testing.T) {
	for p, ok := range map[SecurityCheckParams]bool{
		{Scope: "server"}:               true,
		{Scope: "site", Name: "shop"}:   true,
		{Scope: "site"}:                 false,
		{Scope: "server", Name: "shop"}: false,
		{Scope: "site", Name: "Shop"}:   false,
		{Scope: "everything"}:           false,
	} {
		if err := p.Validate(); (err == nil) != ok {
			t.Errorf("%+v: Validate = %v", p, err)
		}
	}
}

func fieldsOf(t *testing.T, v interface{ Validate() error }) FieldErrors {
	t.Helper()
	err := v.Validate()
	if err == nil {
		return nil
	}
	var ae *AgentError
	if !errors.As(err, &ae) || ae.Code != ErrValidationFailed {
		t.Fatalf("Validate = %v, want validation_failed", err)
	}
	return ae.Fields
}

func aliasList(n int) Aliases {
	a := Aliases{}
	for i := 0; i < n; i++ {
		a = append(a, Domain(fmt.Sprintf("shop%02d.example.com", i)))
	}
	return a
}

func TestSiteDomainsValidate(t *testing.T) {
	ok := func(a Aliases) *SiteDomainsParams {
		return &SiteDomainsParams{Name: "shop", Aliases: a, Redirect: true}
	}
	for name, a := range map[string]Aliases{
		"none":      {},
		"one":       {"www.shop.com"},
		"twenty":    aliasList(MaxSiteAliases),
		"sorted":    {"a.example.com", "b.example.com"},
		"punycode":  {"xn--bcher-kva.example"},
		"redirect2": {"shop.net", "shop.org"},
	} {
		if f := fieldsOf(t, ok(a)); f != nil {
			t.Errorf("%s: %v", name, f)
		}
	}
	for name, a := range map[string]Aliases{
		"twenty-one": aliasList(MaxSiteAliases + 1),
		"duplicate":  {"a.example.com", "a.example.com"},
		"unsorted":   {"b.example.com", "a.example.com"},
		"bad name":   {"Shop.com"},
		"wildcard":   {"*.shop.com"},
		"one label":  {"localhost"},
	} {
		if f := fieldsOf(t, ok(a)); f["aliases"] == "" {
			t.Errorf("%s: fields = %v, want aliases refused", name, f)
		}
	}
	// A list the JSON leaves out is not the same as an empty one.
	if f := fieldsOf(t, ok(nil)); f["aliases"] == "" {
		t.Errorf("a missing list: fields = %v", f)
	}
	if f := fieldsOf(t, &SiteDomainsParams{Name: "Bad", Aliases: Aliases{}}); f["name"] == "" {
		t.Errorf("a bad name: fields = %v", f)
	}
}

func TestProvisionAliases(t *testing.T) {
	p := SiteProvisionParams{Name: "shop", Domain: "shop.com", Type: SiteStatic, Aliases: Aliases{"www.shop.com"}, RedirectAliases: true}
	if f := provisionFields(t, p); f != nil {
		t.Errorf("one alias: %v", f)
	}
	p.Aliases = Aliases{"shop.com"}
	if f := provisionFields(t, p); f["aliases"] == "" {
		t.Errorf("fields = %v, want an alias equal to the main domain refused", f)
	}
	p.Aliases = aliasList(MaxSiteAliases + 1)
	if f := provisionFields(t, p); f["aliases"] == "" {
		t.Errorf("fields = %v, want 21 aliases refused", f)
	}
}
