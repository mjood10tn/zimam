package contract

func init() {
	Register(Descriptor{
		Name:    "panel.restore",
		Kind:    KindJob,
		Audited: true,
		Params:  func() Params { return &PanelRestoreParams{} },
		Result:  PanelRestoreResult{},
		Subject: func(Params) string { return PanelSubject },
	})
}

// PanelSubject is the job subject of panel.restore: the panel's own
// database. It is not a site, so no site lock is taken.
const PanelSubject = "panel"

// PanelRestoreParams is panel.restore's params (v0.9.0, D9): restore the
// panel's database from a backup, or with Undo put back the database kept
// by the last restore. Undo is exclusive with Plan and Backup.
type PanelRestoreParams struct {
	Plan   PlanID   `json:"plan,omitempty"`
	Backup BackupID `json:"backup,omitempty"`
	Undo   bool     `json:"undo,omitempty"`
}

func (p *PanelRestoreParams) Validate() error {
	f := FieldErrors{}
	switch {
	case p.Undo && (p.Plan != "" || p.Backup != ""):
		f["undo"] = "is exclusive with plan and backup"
	case p.Undo:
	default:
		if p.Plan == "" {
			f["plan"] = "is required"
		} else {
			f.Check("plan", p.Plan)
		}
		if p.Backup == "" {
			f["backup"] = "is required"
		} else {
			f.Check("backup", p.Backup)
		}
	}
	return f.Err()
}

// PanelRestoreResult is what a panel restore reports: the backup it
// restored (empty for an undo) and the file, in the panel's restore folder,
// that holds the database from before.
type PanelRestoreResult struct {
	Backup BackupID `json:"backup,omitempty"`
	Kept   string   `json:"kept"`
}
