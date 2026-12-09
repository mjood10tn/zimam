//go:build !e2e

package release

import "github.com/mjood10tn/zimam/agent/contract"

// Flavor is the build flavour agent.version reports.
const Flavor = contract.BuildRelease
