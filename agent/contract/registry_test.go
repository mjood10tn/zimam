package contract

import (
	"errors"
	"reflect"
	"regexp"
	"slices"
	"strings"
	"testing"
)

// designCommands is the §5.3 table, then the commands the v0.2.0 plan adds:
// every command the design names, with its
// kind, job subject ("" for –; <…> stands for a value from the params) and
// whether it is audited. registered marks the commands the agent registers
// so far; the task that adds a command's descriptor sets it.
var designCommands = []struct {
	name       string
	kind       Kind
	subject    string
	audited    bool
	registered bool
}{
	{"agent.version", KindRead, "", false, true},
	{"system.status", KindRead, "", false, true},
	{"system.metrics", KindRead, "", false, true},
	{"php.install", KindJob, "php:<version>", true, true},
	{"php.uninstall", KindJob, "php:<version>", true, true},
	{"php.default", KindJob, "server", true, true},
	{"site.provision", KindJob, "site:<name>", true, true},
	{"site.php", KindJob, "site:<name>", true, true},
	{"site.security", KindJob, "site:<name>", true, true},
	{"site.destroy", KindJob, "site:<name>", true, true},
	{"cert.issue", KindJob, "site:<name>", true, true},
	{"security.check", KindJob, "server or site:<name>", true, true},
	{"logs.list", KindRead, "", false, true},
	{"logs.read", KindRead, "", false, true},
	{"logs.policy", KindJob, "server", true, true},
	{"job.status", KindRead, "", false, true},
	{"job.follow", KindRead, "", false, true},
	{"job.cancel", KindDirect, "", true, true},
	// v0.2.0's deploy commands (the plan's "New agent commands" table).
	{"site.repo", KindJob, "site:<name>", true, true},
	{"site.deploy", KindJob, "site:<name>", true, true},
	{"site.rollback", KindJob, "site:<name>", true, true},
	{"site.releases", KindRead, "", false, true},
	{"site.env.read", KindRead, "", true, true},
	{"site.env.write", KindJob, "site:<name>", true, true},
	// v0.3.0's database and cache commands.
	{"mysql.install", KindJob, "server", true, true},
	{"db.list", KindRead, "", false, true},
	{"db.create", KindJob, "site:<name>", true, true},
	{"db.drop", KindJob, "site:<name>", true, true},
	{"db.user", KindJob, "site:<name>", true, true},
	{"valkey.install", KindJob, "server", true, true},
	{"cache.user", KindJob, "site:<name>", true, true},
	// v0.4.0 worker, cron and Node commands.
	{"site.workers", KindJob, "site:<name>", true, true},
	{"site.workers.status", KindRead, "", false, true},
	{"site.workers.restart", KindJob, "site:<name>", true, true},
	{"site.cron", KindJob, "site:<name>", true, true},
	{"node.install", KindJob, "server", true, true},
	{"node.uninstall", KindJob, "server", true, true},
	// v0.5.0 backup commands (R05 plan, "New agent commands").
	{"backup.destination", KindJob, "server", true, true},
	{"backup.destination.delete", KindJob, "server", true, true},
	{"backup.destination.test", KindJob, "server", true, true},
	{"backup.destination.keys", KindRead, "", true, true},
	{"backup.plan", KindJob, "server", true, true},
	{"backup.plan.delete", KindJob, "server", true, true},
	{"backup.run", KindJob, "backup:<plan>", true, true},
	{"backup.list", KindRead, "", false, true},
	{"backup.runs", KindRead, "", false, true},
	{"backup.restore", KindJob, "site:<name>", true, true},
	// v0.6.0 server security commands (R06 plan, "New agent commands").
	{"firewall.rules", KindJob, "server", true, true},
	{"firewall.status", KindRead, "", false, true},
	{"ssh.settings", KindJob, "server", true, true},
	{"change.confirm", KindDirect, "", true, true},
	{"change.revert", KindDirect, "", true, true},
	{"fail2ban.config", KindJob, "server", true, true},
	{"fail2ban.status", KindRead, "", false, true},
	{"fail2ban.unban", KindJob, "server", true, true},
	{"cloudflare.mode", KindJob, "server", true, true},
	{"updates.auto", KindJob, "server", true, true},
	{"updates.install", KindJob, "server", true, true},
	{"system.reboot", KindJob, "server", true, true},
	{"system.reboot.cancel", KindJob, "server", true, true},
	// v0.7.0 upgrade commands (R07 plan, "New agent commands").
	{"zimam.upgrade", KindJob, "upgrade", true, true},
	{"zimam.rollback", KindJob, "upgrade", true, true},
	{"zimam.updates", KindRead, "", false, true},
	{"zimam.refresh_updates", KindJob, "server", true, true},
	{"zimam.auto_patch", KindJob, "server", true, true},
	{"zimam.channel", KindJob, "server", true, true},
	// v0.8.1: what the SSH form starts from.
	{"ssh.status", KindRead, "", false, true},
	// v0.9.0 extra domains and panel restore (D3, D9, D10).
	{"site.domains", KindJob, "site:<name>", true, true},
	{"site.list", KindRead, "", false, true},
	{"backup.plans", KindRead, "", false, true},
	{"panel.restore", KindJob, "panel", true, true},
}

// subjectPattern turns a §5.3 subject such as "site:<name>" or
// "server or site:<name>" into a regexp in which <…> matches any value.
func subjectPattern(s string) *regexp.Regexp {
	alts := strings.Split(s, " or ")
	for i, a := range alts {
		alts[i] = regexp.MustCompile(`<[a-z_]+>`).ReplaceAllString(regexp.QuoteMeta(a), `[^:]*`)
	}
	return regexp.MustCompile(`^(` + strings.Join(alts, "|") + `)$`)
}

func TestDescriptorsMatchDesign(t *testing.T) {
	if len(designCommands) != 71 {
		t.Fatalf("the table has %d rows, want all 18 of §5.3, v0.2.0's 6, v0.3.0's 7, v0.4.0's 6, v0.5.0's 10, v0.6.0's 13, v0.7.0's 5, v0.8.1's 1, v0.9.0's 4 and v1.0.0's 1", len(designCommands))
	}
	rows := map[string]int{}
	for i, row := range designCommands {
		rows[row.name] = i
	}
	registered := map[string]bool{}
	for _, d := range All() {
		registered[d.Name] = true
		i, ok := rows[d.Name]
		if !ok {
			t.Errorf("%s is registered but isn't in §5.3", d.Name)
			continue
		}
		row := designCommands[i]
		if d.Kind != row.kind {
			t.Errorf("%s: kind %q, want %q", d.Name, d.Kind, row.kind)
		}
		if d.Audited != row.audited {
			t.Errorf("%s: audited %v, want %v", d.Name, d.Audited, row.audited)
		}
		if d.E2EOnly {
			t.Errorf("%s: a §5.3 command is E2EOnly", d.Name)
		}
		switch {
		case row.subject == "" && d.Subject != nil:
			t.Errorf("%s: has a Subject, but §5.3 gives it none", d.Name)
		case row.subject != "" && d.Subject == nil:
			t.Errorf("%s: has no Subject, want %q", d.Name, row.subject)
		case row.subject != "":
			if got := d.Subject(d.Params()); !subjectPattern(row.subject).MatchString(got) {
				t.Errorf("%s: subject %q doesn't match %q", d.Name, got, row.subject)
			}
		}
	}
	for _, row := range designCommands {
		if registered[row.name] != row.registered {
			t.Errorf("%s: registered = %v, want %v", row.name, registered[row.name], row.registered)
		}
	}
}

func TestSubjectPattern(t *testing.T) {
	re := subjectPattern("server or site:<name>")
	for s, want := range map[string]bool{"server": true, "site:shop": true, "site:": true, "php:8.4": false, "site:a:b": false, "servers": false} {
		if re.MatchString(s) != want {
			t.Errorf("%q: match = %v, want %v", s, !want, want)
		}
	}
}

func TestLookupAndAll(t *testing.T) {
	if d, ok := Lookup("job.status"); !ok || d.Name != "job.status" {
		t.Errorf(`Lookup("job.status") = %q, %v`, d.Name, ok)
	}
	if _, ok := Lookup("job.unknown"); ok {
		t.Error(`Lookup("job.unknown") found a command`)
	}
	all := All()
	if !slices.IsSortedFunc(all, func(a, b Descriptor) int { return strings.Compare(a.Name, b.Name) }) {
		t.Error("All() is not sorted by name")
	}
}

func TestRegisterRejectsBadDescriptors(t *testing.T) {
	params := func() Params { return &JobStatusParams{} }
	subject := func(Params) string { return "server" }
	cases := map[string]Descriptor{
		"duplicate name": {Name: "job.status", Kind: KindRead, Params: params, Result: JobStatusResult{}},
		"empty name":     {Kind: KindRead, Params: params, Result: JobStatusResult{}},
		"bad name":       {Name: "../job.status", Kind: KindRead, Params: params, Result: JobStatusResult{}},
		"params value":   {Name: "test.value", Kind: KindRead, Params: func() Params { return JobStatusParams{} }, Result: JobStatusResult{}},
		"unknown kind":   {Name: "test.kind", Kind: "write", Params: params, Result: JobStatusResult{}},
		"no params":      {Name: "test.params", Kind: KindRead, Result: JobStatusResult{}},
		"no result":      {Name: "test.result", Kind: KindRead, Params: params},
		"job no subject": {Name: "test.job", Kind: KindJob, Params: params, Result: JobStatusResult{}},
		"read subject":   {Name: "test.read", Kind: KindRead, Params: params, Result: JobStatusResult{}, Subject: subject},
	}
	before := len(All())
	for name, d := range cases {
		t.Run(name, func(t *testing.T) {
			defer func() {
				if recover() == nil {
					t.Error("Register accepted it")
				}
			}()
			Register(d)
		})
	}
	if after := len(All()); after != before {
		t.Errorf("rejected descriptors were registered: %d commands, want %d", after, before)
	}
}

// mapOrInterface returns the path of the first map or interface inside t, or "".
func mapOrInterface(t reflect.Type, path string, seen map[reflect.Type]bool) string {
	if seen[t] {
		return ""
	}
	seen[t] = true
	switch t.Kind() {
	case reflect.Map, reflect.Interface:
		return path
	case reflect.Pointer, reflect.Slice, reflect.Array:
		return mapOrInterface(t.Elem(), path+"[]", seen)
	case reflect.Struct:
		for i := range t.NumField() {
			f := t.Field(i)
			if p := mapOrInterface(f.Type, path+"."+f.Name, seen); p != "" {
				return p
			}
		}
	}
	return ""
}

func TestParamsHaveNoMaps(t *testing.T) {
	type hidden struct {
		Users []struct{ Env map[string]string }
	}
	if p := mapOrInterface(reflect.TypeFor[hidden](), "hidden", map[reflect.Type]bool{}); p != "hidden.Users[].Env" {
		t.Fatalf("mapOrInterface missed a nested map: %q", p)
	}
	for _, d := range All() {
		if p := mapOrInterface(reflect.TypeOf(d.Params()), d.Name, map[reflect.Type]bool{}); p != "" {
			t.Errorf("%s params hold a map or interface at %s", d.Name, p)
		}
	}
}

// volatileProblems lists the fields in t tagged volatile that would reach the
// audit log (they aren't secret) or a job's spec.json: the jobs package cuts
// only strings, in structs and pointers to them, from a job's params. cut says
// whether it does so for t.
func volatileProblems(t reflect.Type, path string, cut bool) []string {
	switch t.Kind() {
	case reflect.Pointer:
		return volatileProblems(t.Elem(), path, cut)
	case reflect.Slice, reflect.Array, reflect.Map:
		return volatileProblems(t.Elem(), path+"[]", false)
	case reflect.Struct:
		var problems []string
		for i := range t.NumField() {
			f := t.Field(i)
			at := path + "." + f.Name
			if tag, ok := f.Tag.Lookup("volatile"); ok &&
				(tag != "true" || f.Tag.Get("secret") != "true" || !cut || f.Type.Kind() != reflect.String || !f.IsExported()) {
				problems = append(problems, at)
			}
			problems = append(problems, volatileProblems(f.Type, at, cut)...)
		}
		return problems
	}
	return nil
}

func TestVolatileFields(t *testing.T) {
	type access struct {
		Good      string `secret:"true" volatile:"true"`
		NotSecret string `volatile:"true"`
		NotString []byte `secret:"true" volatile:"true"`
		Typo      string `secret:"true" volatile:"yes"`
		hidden    string `secret:"true" volatile:"true"`
	}
	type params struct {
		Access *access
		Many   []struct {
			Token string `secret:"true" volatile:"true"`
		}
	}
	want := []string{"p.Access.NotSecret", "p.Access.NotString", "p.Access.Typo", "p.Access.hidden", "p.Many[].Token"}
	if got := volatileProblems(reflect.TypeFor[params](), "p", true); !slices.Equal(got, want) {
		t.Fatalf("volatileProblems = %q, want %q", got, want)
	}
	for _, d := range All() {
		problems := volatileProblems(reflect.TypeOf(d.Params()), d.Name+" params", d.Kind == KindJob)
		problems = append(problems, volatileProblems(reflect.TypeOf(d.Result), d.Name+" result", false)...)
		for _, p := range problems {
			t.Errorf("%s: a volatile field must be a string that is also secret, in a job's params and in no list", p)
		}
	}
}

func TestEveryParamsValidates(t *testing.T) {
	for _, d := range All() {
		t.Run(d.Name, func(t *testing.T) {
			defer func() {
				if r := recover(); r != nil {
					t.Fatalf("Validate on zero params panicked: %v", r)
				}
			}()
			err := d.Params().Validate()
			if err == nil {
				return
			}
			var ae *AgentError
			if !errors.As(err, &ae) || ae.Code != ErrValidationFailed || len(ae.Fields) == 0 {
				t.Errorf("zero params: Validate() = %v, want nil or a FieldErrors error", err)
			}
		})
	}
}
