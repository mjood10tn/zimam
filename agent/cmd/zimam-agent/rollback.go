package main

import (
	"fmt"
	"io"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/upgrade"
)

// runRollback is `zimam-agent rollback`: the zimam.rollback job's code, run
// as root from a shell and audited as cli:root (global rule 7).
func runRollback(args []string, stdin io.Reader, stdout, stderr io.Writer) int {
	if len(args) != 0 {
		fmt.Fprintln(stderr, "usage: zimam-agent rollback")
		return exitUsage
	}
	return runCLIUpgrade("zimam.rollback", contract.ZimamRollbackParams{}, stdout, stderr, upgrade.Rollback)
}
