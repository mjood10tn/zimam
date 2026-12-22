package contract

import (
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
