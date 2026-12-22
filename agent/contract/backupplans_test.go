package contract

import (
	"reflect"
	"strings"
	"testing"
)

// backup.plans gives the panel what it needs to rebuild its rows and
// nothing secret (D10): no S3 credentials and no crypt keys.
func TestBackupPlansIsAReadWithNoSecrets(t *testing.T) {
	d, ok := Lookup("backup.plans")
	if !ok || d.Kind != KindRead || d.Audited {
		t.Fatalf("backup.plans = %+v", d)
	}
	names := map[string]bool{}
	jsonNames(reflect.TypeOf(d.Result), names)
	for _, bad := range []string{"access_key_id", "secret_access_key", "encryption_password", "encryption_salt"} {
		if names[bad] {
			t.Errorf("backup.plans' result has a %q field", bad)
		}
	}
	for n := range names {
		if strings.HasPrefix(n, "secret:") {
			t.Errorf("backup.plans' result has a secret field (%s)", n)
		}
	}
	if !names["destinations"] || !names["plans"] || !names["public_key"] || !names["bucket"] {
		t.Errorf("names = %v", names)
	}
}
