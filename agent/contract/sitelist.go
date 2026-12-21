package contract

func init() {
	Register(Descriptor{
		Name:   "site.list",
		Kind:   KindRead,
		Params: func() Params { return &SiteListParams{} },
		Result: SiteListResult{},
	})
}

// SiteListParams is site.list's params: none.
type SiteListParams struct{}

func (SiteListParams) Validate() error { return nil }

// SiteListResult is every site the server has, sorted by name. It lets the
// panel bring its own records in line with the server after a restore of
// its database (v0.9.0, D9, D10).
type SiteListResult struct {
	Sites []SiteSummary `json:"sites"`
}

// SiteSummary is one site as the agent's state holds it. It carries no
// secret: no password hash, deploy key, env value or cache user hash. Slices
// are empty, never null.
type SiteSummary struct {
	Name            SiteName            `json:"name"`
	Domain          Domain              `json:"domain"`
	Aliases         Aliases             `json:"aliases"`
	RedirectAliases bool                `json:"redirect_aliases"`
	Type            SiteType            `json:"type"`
	PHPVersion      PHPVersion          `json:"php_version,omitempty"`
	HTTPS           bool                `json:"https"`
	Security        SiteSummarySecurity `json:"security"`
	Databases       []DatabaseName      `json:"databases"`
	DBUser          bool                `json:"db_user"`
	Repository      Repository          `json:"repository,omitempty"`
	Branch          Branch              `json:"branch,omitempty"`
	Workers         []WorkerSpec        `json:"workers"`
	Cron            *SiteSummaryCron    `json:"cron,omitempty"`
}

// SiteSummarySecurity is SiteSecurityParams as the agent keeps it, without
// the site name. The password users and their hashes stay on the server:
// PasswordProtection only says whether it is on.
type SiteSummarySecurity struct {
	ForceHTTPS           bool   `json:"force_https"`
	HSTS                 HSTS   `json:"hsts"`
	HeadersPreset        bool   `json:"headers_preset"`
	BlockRiskyFunctions  bool   `json:"block_risky_functions"`
	RestrictToSiteFolder bool   `json:"restrict_to_site_folder"`
	IPAllow              IPList `json:"ip_allow"`
	IPDeny               IPList `json:"ip_deny"`
	PasswordProtection   bool   `json:"password_protection"`
}

// SiteSummaryCron is SiteCronParams without the site name.
type SiteSummaryCron struct {
	Scheduler bool        `json:"scheduler"`
	Jobs      CronJobList `json:"jobs"`
}
