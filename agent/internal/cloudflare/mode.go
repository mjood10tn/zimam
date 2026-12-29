package cloudflare

import (
	"bytes"
	"context"
	"fmt"
	"os"
	"strings"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/fail2ban"
	"github.com/mjood10tn/zimam/agent/internal/firewall"
	"github.com/mjood10tn/zimam/agent/internal/nginx"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
	"github.com/mjood10tn/zimam/agent/internal/templates"
)

// Mode turns Cloudflare mode on or off. The realip file is a plain tested
// change, and fail2ban's jails follow it: they never ban Cloudflare's own
// addresses while the mode is on. Turning the origin restriction on or off is
// a guarded firewall change the owner confirms (R06-D1, D9), so the result
// names it. It refuses to turn the restriction on beside a rule that would
// keep the ports open to everyone.
func Mode(ctx context.Context, d sysexec.Deps, p contract.CloudflareModeParams) (contract.CloudflareModeResult, error) {
	res := contract.CloudflareModeResult{Enabled: p.Enabled, RestrictOrigin: p.RestrictOrigin}
	r, _, err := Current(d.Paths)
	if err != nil {
		return res, err
	}
	was, err := firewall.WebRestricted(d)
	if err != nil {
		return res, err
	}
	if p.RestrictOrigin && !was {
		open, err := firewall.OpenWebRules(d.Paths)
		if err != nil {
			return res, err
		}
		if len(open) > 0 {
			return res, &contract.AgentError{Code: contract.ErrConflict, Message: fmt.Sprintf(
				"UFW rules that Zimam didn't set for the sites keep ports 80 and 443 open to everyone: %s. Remove them first, then turn this on.", strings.Join(open, ", "))}
		}
	}
	if err := writeRealIP(ctx, d, p.Enabled, r); err != nil {
		return res, err
	}
	if err := RenewJails(ctx, d); err != nil {
		d.Logf("%v", err)
	}
	if p.RestrictOrigin == was {
		return res, nil
	}
	from := contract.IPList{}
	if p.RestrictOrigin {
		from = r.All()
	}
	id, deadline, err := firewall.Guarded(ctx, d, func() error { return firewall.WebSources(ctx, d, from) })
	if err != nil {
		return res, err
	}
	res.Change, res.Deadline = &id, &deadline
	return res, nil
}

// RenewJails is fail2ban.Renew with the ranges in use. Its callers log a
// failure and go on, since the earlier jails stay. Maintenance tries again on
// every run, which doesn't help when zimam.local is refused: the owner must
// save the form then, as the error says.
func RenewJails(ctx context.Context, d sysexec.Deps) error {
	ranges, err := InUse(d.Paths)
	if err == nil {
		err = fail2ban.Renew(ctx, d, ranges)
	}
	if err != nil {
		return fmt.Errorf("fail2ban's jails could not be renewed, so the earlier ones stay: %w", err)
	}
	return nil
}

// writeRealIP writes zimam-realip.conf, or removes it when off, tested with
// nginx -t, and reloads Nginx. A file already as wanted changes nothing.
func writeRealIP(ctx context.Context, d sysexec.Deps, on bool, r Ranges) error {
	path := d.Paths.NginxRealIPConf()
	old, err := os.ReadFile(path)
	exists := err == nil
	if !on {
		if !exists {
			return nil
		}
		return nginx.ApplySite(ctx, d, []configtx.Change{{Path: path, Remove: true}}, nginx.Link{})
	}
	conf, err := templates.Render("nginx/zimam-realip.conf", templates.CloudflareRealIP{Ranges: r.prefixes()})
	if err != nil {
		return err
	}
	if exists && bytes.Equal(old, conf) {
		return nil
	}
	return nginx.ApplySite(ctx, d, []configtx.Change{configtx.RootFile(path, conf, 0o644)}, nginx.Link{})
}
