package contract

func init() {
	Register(Descriptor{
		Name:   "backup.plans",
		Kind:   KindRead,
		Params: func() Params { return &BackupPlansParams{} },
		Result: BackupPlansResult{},
	})
}

// BackupPlansParams is backup.plans' params: none.
type BackupPlansParams struct{}

func (BackupPlansParams) Validate() error { return nil }

// BackupPlansResult is every backup destination and plan the server has,
// as backup.destination and backup.plan left them. It lets the panel bring
// its own rows in line with the server after a restore of its database
// (v0.9.0, D10). It carries no secret: no S3 credentials, no crypt keys and
// no private key.
type BackupPlansResult struct {
	Destinations []BackupDestinationSummary `json:"destinations"`
	Plans        []BackupPlanParams         `json:"plans"`
}

// BackupDestinationSummary is one destination without its secrets. SFTP's
// host_key_fingerprint is the key the first passed test pinned, or before
// that the owner's, when given; public_key is the half of the SFTP key pair
// the owner installs on the SFTP server (R05-D2).
type BackupDestinationSummary struct {
	ID        DestinationID   `json:"id"`
	Type      DestinationType `json:"type"`
	S3        *S3Location     `json:"s3,omitempty"`
	SFTP      *SFTPSettings   `json:"sftp,omitempty"`
	PublicKey string          `json:"public_key,omitempty"`
}

// S3Location is S3Settings without the credentials.
type S3Location struct {
	Endpoint S3Endpoint `json:"endpoint"`
	Region   S3Region   `json:"region"`
	Bucket   S3Bucket   `json:"bucket"`
	Prefix   BackupPath `json:"prefix,omitempty"`
}
