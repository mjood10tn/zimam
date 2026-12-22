package contract

import (
	"errors"
	"fmt"
	"slices"
	"time"
)

func init() {
	Register(Descriptor{
		Name:    "site.provision",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &SiteProvisionParams{} },
		Result:  SiteProvisionResult{},
		Subject: func(p Params) string { return "site:" + string(p.(*SiteProvisionParams).Name) },
	})
	Register(Descriptor{
		Name:    "site.php",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &SitePHPParams{} },
		Result:  SitePHPResult{},
		Subject: func(p Params) string { return "site:" + string(p.(*SitePHPParams).Name) },
	})
	Register(Descriptor{
		Name:    "site.destroy",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &SiteDestroyParams{} },
		Result:  SiteDestroyResult{},
		Subject: func(p Params) string { return "site:" + string(p.(*SiteDestroyParams).Name) },
	})
	Register(Descriptor{
		Name:    "site.domains",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &SiteDomainsParams{} },
		Result:  SiteDomainsResult{},
		Subject: func(p Params) string { return "site:" + string(p.(*SiteDomainsParams).Name) },
	})
	Register(Descriptor{
		Name:    "cert.issue",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &SiteNameParams{} },
		Result:  CertIssueResult{},
		Subject: siteNameSubject,
	})
}

// SiteType is what a site serves (§9.2).
type SiteType string

// A Laravel site is a PHP site with a shared .env and storage/ (R02-D8).
const (
	SiteStatic  SiteType = "static"
	SitePHP     SiteType = "php"
	SiteLaravel SiteType = "laravel"
)

var siteTypes = []SiteType{SiteStatic, SitePHP, SiteLaravel}

func (t SiteType) Validate() error {
	if !slices.Contains(siteTypes, t) {
		return errors.New("must be static, php or laravel")
	}
	return nil
}

// RunsPHP reports whether the site has a PHP version and a PHP-FPM pool.
func (t SiteType) RunsPHP() bool { return t == SitePHP || t == SiteLaravel }

func (SiteType) JSONSchema() Schema {
	return Schema{"type": "string", "enum": siteTypes}
}

// SiteProvisionParams is site.provision's params (§5.3). A PHP or Laravel
// site needs a PHP version; a static site has none, so the key is left out.
//
// Aliases are the site's extra names (v0.9.0), at most MaxSiteAliases;
// RedirectAliases says they redirect to Domain instead of serving the site.
type SiteProvisionParams struct {
	Name            SiteName   `json:"name"`
	Domain          Domain     `json:"domain"`
	Type            SiteType   `json:"type"`
	PHPVersion      PHPVersion `json:"php_version,omitempty"`
	Aliases         Aliases    `json:"aliases,omitempty"`
	RedirectAliases bool       `json:"redirect_aliases,omitempty"`
}

func (p *SiteProvisionParams) Validate() error {
	f := FieldErrors{}
	f.Check("name", p.Name)
	f.Check("domain", p.Domain)
	f.Check("type", p.Type)
	f.Check("aliases", p.Aliases)
	if f["aliases"] == "" && slices.Contains(p.Aliases, p.Domain) {
		f["aliases"] = "must not repeat the main domain"
	}
	switch {
	case p.Type.RunsPHP() && p.PHPVersion == "":
		f["php_version"] = "is required for a PHP site"
	case p.Type.RunsPHP():
		f.Check("php_version", p.PHPVersion)
	case p.PHPVersion != "":
		f["php_version"] = "must be left out for a static site"
	}
	return f.Err()
}

// SiteProvisionResult is what a provisioned site reports: the template set
// its files were rendered from (§5.5).
type SiteProvisionResult struct {
	Name            SiteName `json:"name"`
	TemplateVersion int      `json:"template_version"`
}

// SitePHPParams is site.php's params (§5.3): the site and the PHP version
// it moves to.
type SitePHPParams struct {
	Name       SiteName   `json:"name"`
	PHPVersion PHPVersion `json:"php_version"`
}

func (p *SitePHPParams) Validate() error {
	f := FieldErrors{}
	f.Check("name", p.Name)
	f.Check("php_version", p.PHPVersion)
	return f.Err()
}

// SitePHPResult is what a switched site reports: the version it now runs.
type SitePHPResult struct {
	Name       SiteName   `json:"name"`
	PHPVersion PHPVersion `json:"php_version"`
}

// SiteNameParams is the params of cert.issue (§5.3): the site alone.
type SiteNameParams struct {
	Name SiteName `json:"name"`
}

func (p *SiteNameParams) Validate() error {
	f := FieldErrors{}
	f.Check("name", p.Name)
	return f.Err()
}

// SiteNameResult is what a command that only names its site answers.
type SiteNameResult struct {
	Name SiteName `json:"name"`
}

func siteNameSubject(p Params) string { return "site:" + string(p.(*SiteNameParams).Name) }

// CertIssueResult is what cert.issue answers: when the site's new
// certificate expires (§10).
type CertIssueResult struct {
	ExpiresAt time.Time `json:"expires_at"`
}

// SiteDestroyParams is site.destroy's params. The site's databases are
// dropped only when DropDatabases is set; without it a site that still has
// databases is refused.
type SiteDestroyParams struct {
	Name          SiteName `json:"name"`
	DropDatabases bool     `json:"drop_databases,omitempty"`
}

func (p *SiteDestroyParams) Validate() error {
	f := FieldErrors{}
	f.Check("name", p.Name)
	return f.Err()
}

// SiteDestroyResult is what site.destroy answers. A destroy that fails after
// it began still answers, with Removed set, so the panel knows which service
// users are gone. A successful destroy and an agent from before the field
// leave Removed out.
type SiteDestroyResult struct {
	Name    SiteName            `json:"name"`
	Removed *SiteDestroyRemoved `json:"removed,omitempty"`
}

// SiteDestroyRemoved says, for a destroy that failed, whether each of the
// site's service users is no longer on the server: removed by the destroy,
// or never there. A user that is still there, or whose removal is not
// finished, is false: running the destroy again deals with it.
type SiteDestroyRemoved struct {
	MySQLUser  bool `json:"mysql_user"`
	ValkeyUser bool `json:"valkey_user"`
}

// MaxSiteAliases is how many extra names one site may answer on.
const MaxSiteAliases = 20

// Aliases is a site's list of extra domains: at most MaxSiteAliases, sorted,
// without duplicates, each a valid Domain. The sorted order makes the list
// canonical, so the same set always renders the same Nginx file.
type Aliases []Domain

func (a Aliases) Validate() error {
	if len(a) > MaxSiteAliases {
		return fmt.Errorf("must have at most %d names", MaxSiteAliases)
	}
	for i, d := range a {
		if err := d.Validate(); err != nil {
			return fmt.Errorf("entry %d %v", i+1, err)
		}
		if i == 0 {
			continue
		}
		switch {
		case d == a[i-1]:
			return fmt.Errorf("entry %d repeats %s", i+1, d)
		case d < a[i-1]:
			return fmt.Errorf("entry %d is out of order; the list must be sorted", i+1)
		}
	}
	return nil
}

func (Aliases) JSONSchema() Schema {
	return Schema{
		"type":     "array",
		"maxItems": MaxSiteAliases,
		"items":    Domain("").JSONSchema(),
	}
}

// SiteDomainsParams is site.domains' params (v0.9.0, D3): the site's whole
// new list of extra names, sorted and possibly empty, and whether they
// redirect to the main domain. The panel always sends the whole list, so a
// re-run converges.
type SiteDomainsParams struct {
	Name     SiteName `json:"name"`
	Aliases  Aliases  `json:"aliases"`
	Redirect bool     `json:"redirect"`
}

func (p *SiteDomainsParams) Validate() error {
	f := FieldErrors{}
	f.Check("name", p.Name)
	if p.Aliases == nil {
		f["aliases"] = "is required (an empty list for none)"
	} else {
		f.Check("aliases", p.Aliases)
	}
	return f.Err()
}

// SiteDomainsResult is what the site answers on afterwards. The panel
// stores this list, not the one it asked for. CertificateExpires is the
// certificate's own expiry, set whenever the site has HTTPS and the expiry
// can be read, reissued or not.
type SiteDomainsResult struct {
	Name               SiteName   `json:"name"`
	Aliases            Aliases    `json:"aliases"`
	Redirect           bool       `json:"redirect"`
	CertificateExpires *time.Time `json:"certificate_expires,omitempty"`
}
