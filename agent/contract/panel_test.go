package contract

import (
	"reflect"
	"strings"
	"testing"
)

func TestPanelRestoreValidate(t *testing.T) {
	const id = BackupID("20261123T033000Z")
	for name, p := range map[string]PanelRestoreParams{
		"plan and backup": {Plan: "nightly", Backup: id},
		"undo":            {Undo: true},
	} {
		if f := fieldsOf(t, &p); f != nil {
			t.Errorf("%s: %v", name, f)
		}
	}
	for name, c := range map[string]struct {
		p     PanelRestoreParams
		field string
		want  string
	}{
		"undo with plan":   {PanelRestoreParams{Undo: true, Plan: "nightly"}, "undo", "is exclusive with plan and backup"},
		"undo with backup": {PanelRestoreParams{Undo: true, Backup: id}, "undo", "is exclusive with plan and backup"},
		"plan alone":       {PanelRestoreParams{Plan: "nightly"}, "backup", "is required"},
		"backup alone":     {PanelRestoreParams{Backup: id}, "plan", "is required"},
		"empty":            {PanelRestoreParams{}, "plan", "is required"},
		"bad backup":       {PanelRestoreParams{Plan: "nightly", Backup: "../x"}, "backup", ""},
	} {
		f := fieldsOf(t, &c.p)
		if f[c.field] == "" || (c.want != "" && f[c.field] != c.want) {
			t.Errorf("%s: fields = %v, want %s %q", name, f, c.field, c.want)
		}
	}
}

func TestBackupRestoreRefusesPanelPart(t *testing.T) {
	f := fieldsOf(t, &BackupRestoreParams{Plan: "nightly", Backup: "20261123T033000Z", Part: PanelPart, Site: "shop"})
	if got, want := f["part"], "the panel's database is restored with panel.restore"; got != want {
		t.Errorf("part = %q, want %q", got, want)
	}
}

func TestPanelRestoreSubject(t *testing.T) {
	d, ok := Lookup("panel.restore")
	if !ok {
		t.Fatal("panel.restore is not registered")
	}
	if got := d.Subject(&PanelRestoreParams{Undo: true}); got != "panel" {
		t.Errorf("subject = %q", got)
	}
}

// jsonNames collects the JSON key of every field of t and of the types it
// holds, so a secret can't slip into site.list's result unnoticed.
func jsonNames(t reflect.Type, into map[string]bool) {
	switch t.Kind() {
	case reflect.Pointer, reflect.Slice:
		jsonNames(t.Elem(), into)
	case reflect.Struct:
		for i := range t.NumField() {
			f := t.Field(i)
			into[strings.Split(f.Tag.Get("json"), ",")[0]] = true
			if f.Tag.Get("secret") != "" {
				into["secret:"+f.Name] = true
			}
			jsonNames(f.Type, into)
		}
	}
}

func TestSiteListIsAReadWithNoSecrets(t *testing.T) {
	d, ok := Lookup("site.list")
	if !ok || d.Kind != KindRead || d.Audited {
		t.Fatalf("site.list = %+v", d)
	}
	names := map[string]bool{}
	jsonNames(reflect.TypeOf(d.Result), names)
	for _, bad := range []string{"password_hash", "users", "deploy_key", "deploy_key_fingerprint", "env", "cache_user_hash"} {
		if names[bad] {
			t.Errorf("site.list's result has a %q field", bad)
		}
	}
	for n := range names {
		if strings.HasPrefix(n, "secret:") {
			t.Errorf("site.list's result has a secret field (%s)", n)
		}
	}
	if !names["workers"] || !names["aliases"] {
		t.Errorf("names = %v, want workers and aliases", names)
	}
}
