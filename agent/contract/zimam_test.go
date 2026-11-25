package contract

import (
	"strings"
	"testing"
)

func TestZimamUpgradeParams(t *testing.T) {
	for _, ok := range []string{"0.7.1", "1.0.0-rc.1", "0.7.0-e2e.2", "1.2.3+build.5"} {
		if err := (&ZimamUpgradeParams{Version: ReleaseVersion(ok)}).Validate(); err != nil {
			t.Errorf("%q: %v", ok, err)
		}
	}
	for _, bad := range []string{"", "v0.7.1", "0.7", "../0.1.0", "0.7.1/../../x", "latest", "0.7.1\n", "1.0.0-" + strings.Repeat("a", 60)} {
		err := (&ZimamUpgradeParams{Version: ReleaseVersion(bad)}).Validate()
		if fe, ok := err.(*AgentError); !ok || fe.Code != ErrValidationFailed || fe.Fields["version"] == "" {
			t.Errorf("%q: err = %v, want validation_failed on version", bad, err)
		}
	}
}
