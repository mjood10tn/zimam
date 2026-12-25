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

func TestAutoPatchValidate(t *testing.T) {
	for _, ok := range []AutoPatch{DefaultAutoPatch, {Enabled: true, WindowStart: "23:30", WindowHours: 12}, {WindowStart: "00:00", WindowHours: 1}} {
		if err := ok.Validate(); err != nil {
			t.Errorf("%+v: %v", ok, err)
		}
	}
	for _, bad := range []AutoPatch{{WindowStart: "24:00", WindowHours: 2}, {WindowStart: "3:00", WindowHours: 2}, {WindowStart: "03:00"}, {WindowStart: "03:00", WindowHours: 13}, {Enabled: true}} {
		if err := bad.Validate(); err == nil {
			t.Errorf("%+v passed", bad)
		}
	}
}

// R10-D9: a server follows stable or pre-release, and nothing else.
func TestZimamChannelParams(t *testing.T) {
	for _, ok := range []ReleaseChannel{ChannelStable, ChannelPreRelease} {
		if err := (&ZimamChannelParams{Channel: ok}).Validate(); err != nil {
			t.Errorf("%q: %v", ok, err)
		}
	}
	for _, bad := range []ReleaseChannel{"", "beta", "Stable", "stable\n", "../stable"} {
		err := (&ZimamChannelParams{Channel: bad}).Validate()
		if fe, ok := err.(*AgentError); !ok || fe.Code != ErrValidationFailed || fe.Fields["channel"] == "" {
			t.Errorf("%q: err = %v, want validation_failed on channel", bad, err)
		}
	}
}
