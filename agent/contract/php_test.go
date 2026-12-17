package contract

import (
	"os"
	"regexp"
	"testing"
)

// The installer checks --php before the agent exists, so its PHP_VERSIONS
// table must hold the same versions and end dates as PHPAllowlist. The test
// fails, never skips, when it can't find the file or the table: a moved
// installer must not switch the check off.
func TestInstallerPHPVersionsMatchTheAllowlist(t *testing.T) {
	src, err := os.ReadFile("../../installer/install.sh")
	if err != nil {
		t.Fatalf("reading installer/install.sh: %v", err)
	}
	table := regexp.MustCompile(`(?s)\nPHP_VERSIONS=\((.*?)\n\)`).FindSubmatch(src)
	if table == nil {
		t.Fatal("installer/install.sh has no PHP_VERSIONS=( ... ) table")
	}
	rows := regexp.MustCompile(`"(\d+\.\d+) (\d{4}-\d{2}-\d{2})"`).FindAllSubmatch(table[1], -1)
	if len(rows) != len(PHPAllowlist) {
		t.Fatalf("PHP_VERSIONS has %d rows, PHPAllowlist has %d", len(rows), len(PHPAllowlist))
	}
	for i, r := range PHPAllowlist {
		if got, want := string(rows[i][1])+" "+string(rows[i][2]), string(r.Version)+" "+r.SecurityEnd; got != want {
			t.Errorf("row %d of PHP_VERSIONS is %q, PHPAllowlist says %q", i, got, want)
		}
	}
}
