package bootstrap

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"slices"
	"syscall"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/php"
	"github.com/mjood10tn/zimam/agent/internal/sites"
)

// Step: pool sockets. PHP-FPM keeps its open sockets across a reload and sets
// a socket's owner only when it makes it. So a site whose pool changed to
// listen.owner = root still has a socket its own user owns, until PHP-FPM
// starts again. The socket's owner on disk decides, not the site's template
// version: a site an earlier release re-rendered needs this too.

// staleSockets lists the PHP versions with a site socket that isn't root's
// although the site's pool says it is.
func (r *run) staleSockets() ([]contract.PHPVersion, error) {
	all, err := sites.All(r.Deps.Paths)
	if err != nil {
		return nil, err
	}
	var stale []contract.PHPVersion
	for _, st := range all {
		if !st.Type.RunsPHP() || slices.Contains(stale, st.PHPVersion) {
			continue
		}
		fi, err := os.Lstat(r.Deps.Paths.PHPSocket(st.Name, st.PHPVersion))
		if errors.Is(err, fs.ErrNotExist) {
			continue // PHP-FPM isn't running, and makes the socket when it starts
		}
		if err != nil {
			return nil, err
		}
		if int(fi.Sys().(*syscall.Stat_t).Uid) == r.IDs.RootUID {
			continue
		}
		pool, err := os.ReadFile(r.Deps.Paths.PHPPool(st.PHPVersion, st.Name))
		if err != nil && !errors.Is(err, fs.ErrNotExist) {
			return nil, err
		}
		if bytes.Contains(pool, []byte("\nlisten.owner = root\n")) {
			stale = append(stale, st.PHPVersion)
		}
	}
	return stale, nil
}

func (r *run) poolSocketsDone(context.Context) (bool, error) {
	stale, err := r.staleSockets()
	return len(stale) == 0, err
}

// poolSocketsApply restarts each such version's PHP-FPM once, which makes its
// sockets again. A config that fails its test leaves that PHP-FPM running as
// it is, for the next repair: one site can't fail an upgrade.
func (r *run) poolSocketsApply(ctx context.Context) error {
	stale, err := r.staleSockets()
	if err != nil {
		return err
	}
	for _, v := range stale {
		err := php.RestartFPM(ctx, r.deps(), v)
		if errors.As(err, new(*configtx.TestFailed)) {
			r.Deps.Logf("PHP %s's config failed its test, so its PHP-FPM keeps running with its old sockets until the next repair: %v", v, err)
			continue
		}
		if err != nil {
			return fmt.Errorf("restarting PHP %s's FPM: %w", v, err)
		}
	}
	return nil
}
