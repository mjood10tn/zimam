package jobs

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"io/fs"
	"log"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"
	"time"

	"github.com/mjood10tn/zimam/agent/contract"
)

const marker = "ghs_MARKER"

// volatileParams holds a volatile field as deep as the tag is meant to go:
// in an optional struct.
type volatileParams struct {
	Name   contract.SiteName `json:"name"`
	Access *volatileAccess   `json:"access,omitempty"`
}

type volatileAccess struct {
	Repository string `json:"repository"`
	Token      string `json:"token" secret:"true" volatile:"true"`
}

// Validate refuses an empty token, as a command with one would: the runner
// must put it back before it validates.
func (p volatileParams) Validate() error {
	if p.Access != nil && p.Access.Token == "" {
		return errors.New("access.token is required")
	}
	return nil
}

var volatileCommand = contract.Descriptor{
	Name: "site.deploy", Kind: contract.KindJob, Audited: true,
	Params:  func() contract.Params { return &volatileParams{} },
	Result:  testResult{},
	Subject: func(p contract.Params) string { return "site:" + string(p.(*volatileParams).Name) },
}

// volatileFixture is a fixture with only volatileCommand, whose handler is h.
// At the end no job may have left the marker in a file, the audit log or the
// journal.
func volatileFixture(t *testing.T, h Handler) *fixture {
	t.Helper()
	f := newFixture(t)
	f.m.Handlers = map[string]Handler{volatileCommand.Name: h}
	f.m.lookup = func(name string) (contract.Descriptor, bool) { return volatileCommand, name == volatileCommand.Name }
	var journal bytes.Buffer
	log.SetOutput(&journal)
	t.Cleanup(func() {
		log.SetOutput(os.Stderr)
		if files := f.filesWithMarker(t); len(files) > 0 {
			t.Errorf("the token was left in %q", files)
		}
		entries, err := json.Marshal(f.audit.all())
		if err != nil {
			t.Fatal(err)
		}
		if strings.Contains(string(entries), marker) || strings.Contains(journal.String(), marker) {
			t.Errorf("the token was logged: audit %s, journal %s", entries, journal.String())
		}
	})
	return f
}

func (f *fixture) submitToken(t *testing.T, site contract.SiteName, token string) contract.JobID {
	t.Helper()
	id, err := f.m.Submit(callerCtx, volatileCommand, &volatileParams{Name: site, Access: &volatileAccess{Repository: "acme/shop", Token: token}})
	if err != nil {
		t.Fatal(err)
	}
	return id
}

// filesWithMarker lists the files under the fixture's root that hold the
// marker, or are left in the folder for volatile values.
func (f *fixture) filesWithMarker(t *testing.T) []string {
	t.Helper()
	var found []string
	err := filepath.WalkDir(f.m.Paths.Root, func(path string, d fs.DirEntry, err error) error {
		if err != nil || d.IsDir() {
			return err
		}
		data, err := os.ReadFile(path)
		if bytes.Contains(data, []byte(marker)) || filepath.Dir(path) == f.m.Paths.JobSecretsDir() {
			found = append(found, path)
		}
		return err
	})
	if err != nil {
		t.Fatal(err)
	}
	return found
}

func notRun(t *testing.T) Handler {
	return func(context.Context, *Context, contract.Params) (any, error) {
		t.Error("the handler ran")
		return nil, nil
	}
}

func TestVolatileValueStaysOutOfFiles(t *testing.T) {
	var f *fixture
	var got volatileParams
	f = volatileFixture(t, func(_ context.Context, _ *Context, p contract.Params) (any, error) {
		got = *p.(*volatileParams)
		if files := f.filesWithMarker(t); len(files) > 0 {
			t.Errorf("while the job runs, the token is in %q", files)
		}
		return testResult{}, nil
	})
	p := &volatileParams{Name: "shop", Access: &volatileAccess{Repository: "acme/shop", Token: marker}}
	id, err := f.m.Submit(callerCtx, volatileCommand, p)
	if err != nil {
		t.Fatal(err)
	}
	if p.Access.Token != marker {
		t.Errorf("Submit changed the caller's params: %+v", p.Access)
	}
	if files := f.filesWithMarker(t); !slices.Equal(files, []string{f.m.Paths.JobSecrets(id)}) {
		t.Errorf("the token of a queued job is in %q, want only its own file", files)
	}
	checkFile(t, f.m.Paths.JobSecretsDir(), fs.ModeDir|0o700)
	checkFile(t, f.m.Paths.JobSecrets(id), 0o600)
	f.run(t, id)
	if st := f.state(t, id); st.Status != contract.JobSucceeded {
		t.Fatalf("state = %+v, want succeeded", st)
	}
	if got.Access == nil || *got.Access != *p.Access {
		t.Errorf("the handler got %+v, want %+v", got.Access, p.Access)
	}
	all := f.audit.all()
	if len(all) != 2 {
		t.Fatalf("%d audit entries, want accepted and the outcome", len(all))
	}
	for _, e := range all {
		if params, _ := json.Marshal(e.Params); !strings.Contains(string(params), `"token":"[redacted]"`) {
			t.Errorf("%s entry's params = %s, want the token shown as redacted", e.Outcome, params)
		}
	}
}

func TestJobWithoutItsVolatileStruct(t *testing.T) {
	ran := false
	f := volatileFixture(t, func(_ context.Context, _ *Context, p contract.Params) (any, error) {
		ran = p.(*volatileParams).Access == nil
		return testResult{}, nil
	})
	id, err := f.m.Submit(callerCtx, volatileCommand, &volatileParams{Name: "shop"})
	if err != nil {
		t.Fatal(err)
	}
	if exists(f.m.Paths.JobSecrets(id)) {
		t.Error("a job without volatile values has a file for them")
	}
	f.run(t, id)
	if st := f.state(t, id); !ran || st.Status != contract.JobSucceeded {
		t.Errorf("ran %t, state %+v; want a job that ran as before", ran, st)
	}
}

// Every way a job can end before its runner took the values deletes them.
// The fixture checks that at the end of each test.
func TestVolatileValuesDontOutliveAJobThatNeverRan(t *testing.T) {
	t.Run("failed start", func(t *testing.T) {
		f := volatileFixture(t, notRun(t))
		f.sd.startErr = errors.New("no systemd")
		if _, err := f.m.Submit(callerCtx, volatileCommand, &volatileParams{Name: "shop", Access: &volatileAccess{Token: marker}}); err == nil {
			t.Error("Submit = nil error")
		}
	})
	t.Run("cancelled while queued", func(t *testing.T) {
		f := volatileFixture(t, notRun(t))
		id := f.submitToken(t, "shop", marker)
		if _, err := f.m.Cancel(callerCtx, id); err != nil {
			t.Fatal(err)
		}
		f.run(t, id) // a runner that comes late finds nothing to do
	})
	// The agent died after it wrote the values and before it started the
	// unit, or the server rebooted.
	t.Run("never started", func(t *testing.T) {
		f := volatileFixture(t, notRun(t))
		id := f.submitToken(t, "shop", marker)
		f.sd.setUnit(unitName(id), UnitState{})
		f.advance(neverStartedAfter + time.Second)
		if n, err := f.m.Reconcile(context.Background()); n != 1 || err != nil {
			t.Fatalf("Reconcile = %d, %v; want 1", n, err)
		}
	})
	t.Run("runner killed before it took them", func(t *testing.T) {
		f := volatileFixture(t, notRun(t))
		id := f.submitToken(t, "shop", marker)
		f.sd.setUnit(unitName(id), UnitState{LoadState: "loaded", ActiveState: "failed", Result: "oom-kill"})
		if n, err := f.m.Reconcile(context.Background()); n != 1 || err != nil {
			t.Fatalf("Reconcile = %d, %v; want 1", n, err)
		}
	})
}

// A job that ended before Submit got to its values gets no file: nothing
// would delete it.
func TestVolatileValuesOfAnEndedJobArentStored(t *testing.T) {
	f := volatileFixture(t, notRun(t))
	id := f.submitToken(t, "shop", marker)
	if _, err := f.m.Cancel(callerCtx, id); err != nil {
		t.Fatal(err)
	}
	if err := f.m.storeVolatile(context.Background(), id, []string{marker}); err == nil {
		t.Error("storeVolatile = nil error for a cancelled job")
	}
}

func TestSubmitFailsWhenVolatileValuesCantBeStored(t *testing.T) {
	f := volatileFixture(t, notRun(t))
	if err := os.WriteFile(f.m.Paths.JobSecretsDir(), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	id, err := f.m.Submit(callerCtx, volatileCommand, &volatileParams{Name: "shop", Access: &volatileAccess{Token: marker}})
	if err == nil || strings.Contains(err.Error(), marker) {
		t.Errorf("Submit = %v, want an error without the token", err)
	}
	if st := f.state(t, id); st.Status != contract.JobFailed || strings.Contains(st.Message, marker) {
		t.Errorf("state = %+v, want failed, so the site isn't busy", st)
	}
	if len(f.sd.started) != 0 {
		t.Error("the unit was started without its values")
	}
}

func TestJobWithoutItsVolatileValuesFails(t *testing.T) {
	for name, change := range map[string]func(path string) error{
		"missing":   os.Remove,
		"cut short": func(path string) error { return os.WriteFile(path, []byte(`["`+marker), 0o600) },
		"too few":   func(path string) error { return os.WriteFile(path, []byte(`[]`), 0o600) },
	} {
		t.Run(name, func(t *testing.T) {
			f := volatileFixture(t, notRun(t))
			id := f.submitToken(t, "shop", marker)
			if err := change(f.m.Paths.JobSecrets(id)); err != nil {
				t.Fatal(err)
			}
			f.run(t, id)
			if st := f.state(t, id); st.Status != contract.JobFailed || st.Message != "The access token is gone. Deploy again." {
				t.Errorf("state = %+v, want failed with what to do", st)
			}
		})
	}
}
