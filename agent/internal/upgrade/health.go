package upgrade

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"time"

	"github.com/mjood10tn/zimam/agent/internal/bootstrap"
	"github.com/mjood10tn/zimam/agent/internal/jobs"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

const (
	healthWait  = 90 * time.Second // the restarted agent and panel get this long
	healthEvery = 2 * time.Second
)

// Healthy is the upgrade's health check (R07-D7 step 7), the e2e repair
// scenario's: the agent answers agent.version on its socket with the new
// version, the panel answers GET /up with 200 over 127.0.0.1 with its own
// Host, and maintenance runs.
func Healthy(d Deps) func(ctx context.Context, version string) error {
	return func(ctx context.Context, version string) error {
		if err := Retry(ctx, func() error { return agentAnswers(ctx, d, version) }); err != nil {
			return fmt.Errorf("the agent: %w", err)
		}
		if err := Retry(ctx, func() error { return bootstrap.PanelAnswers(ctx, d.Deps) }); err != nil {
			return fmt.Errorf("the panel: %w", err)
		}
		if _, err := d.Run.Run(ctx, sysexec.Cmd{Path: systemctl, Args: []string{"start", "zimam-maintenance.service"}}); err != nil {
			return fmt.Errorf("maintenance: %w", err)
		}
		return nil
	}
}

// Retry runs f every 2 s until it passes or 90 s are over; a panel restore
// waits for the panel the same way (v0.9.0 D9).
func Retry(ctx context.Context, f func() error) error {
	deadline := time.Now().Add(healthWait)
	for {
		err := f()
		if err == nil || time.Now().After(deadline) {
			return err
		}
		select {
		case <-ctx.Done():
			return errors.Join(err, ctx.Err())
		case <-time.After(healthEvery):
		}
	}
}

// agentAnswers asks the agent's socket for agent.version.
func agentAnswers(ctx context.Context, d Deps, version string) error {
	var dialer net.Dialer
	conn, err := dialer.DialContext(ctx, "unix", d.Paths.Socket())
	if err != nil {
		return err
	}
	defer conn.Close()
	conn.SetDeadline(time.Now().Add(10 * time.Second))
	req, _ := json.Marshal(map[string]any{
		"v": 1, "id": jobs.NewULID(time.Now()), "command": "agent.version", "actor": "upgrade", "params": map[string]any{},
	})
	if _, err := conn.Write(append(req, '\n')); err != nil {
		return err
	}
	line, err := bufio.NewReader(conn).ReadBytes('\n')
	if err != nil {
		return err
	}
	var resp struct {
		OK   bool `json:"ok"`
		Data struct {
			Version string `json:"version"`
		} `json:"data"`
	}
	if err := json.Unmarshal(line, &resp); err != nil || !resp.OK {
		return fmt.Errorf("agent.version answered %q", line)
	}
	if resp.Data.Version != version {
		return fmt.Errorf("agent.version is %s, not %s", resp.Data.Version, version)
	}
	return nil
}
