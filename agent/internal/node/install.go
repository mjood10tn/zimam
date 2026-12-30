package node

import (
	"context"
	"fmt"
	"slices"
	"strings"

	"github.com/mjood10tn/zimam/agent/contract"
	"github.com/mjood10tn/zimam/agent/internal/configtx"
	"github.com/mjood10tn/zimam/agent/internal/php"
	"github.com/mjood10tn/zimam/agent/internal/sysexec"
)

// Install installs Node.js from NodeSource's major (R04-D6, D19). A
// different installed major is purged first, since going from 26 to 24 would
// be a downgrade, but only once the new repository is set up and the new
// packages are downloaded, so a network or key failure leaves the old one
// working and followed. The same major is upgraded in place,
// which is what its Update does. Afterwards the version is checked: the pin
// forbids Ubuntu's own nodejs, but a wrong package never passes as installed.
func Install(ctx context.Context, d sysexec.Deps, major contract.NodeMajor) (contract.NodeInstallResult, error) {
	if err := major.Validate(); err != nil {
		return contract.NodeInstallResult{}, fmt.Errorf("Node %q %v", major, err)
	}
	have, err := Installed(ctx, d)
	if err != nil {
		return contract.NodeInstallResult{}, err
	}
	changing := have != "" && MajorOf(have) != major
	var fetch func(context.Context) error
	if changing {
		fetch = func(ctx context.Context) error { return download(ctx, d, major) }
	}
	if err := ensureRepo(ctx, d, major, fetch); err != nil {
		return contract.NodeInstallResult{}, err
	}
	if changing {
		d.Logf("Purging Node.js %s before installing %s", have, major)
		if err := purge(ctx, d); err != nil {
			return contract.NodeInstallResult{}, err
		}
	}
	d.Logf("Installing Node.js %s", major)
	// Never stop at a dpkg question about a changed config file.
	args := append(slices.Clone(php.AptLockWait), "-o", "Dpkg::Options::=--force-confdef", "-o", "Dpkg::Options::=--force-confold",
		"install", "-y", "--no-install-recommends", "nodejs")
	if err := php.AptGetRepairing(ctx, d, args); err != nil {
		return contract.NodeInstallResult{}, err
	}
	version, err := Installed(ctx, d)
	if err != nil {
		return contract.NodeInstallResult{}, err
	}
	if !strings.HasPrefix(version, string(major)+".") || !strings.Contains(version, "nodesource") {
		return contract.NodeInstallResult{}, fmt.Errorf("apt installed nodejs %q, not a NodeSource %s.x package", version, major)
	}
	return contract.NodeInstallResult{Major: major, Version: version}, nil
}

// download puts NodeSource's nodejs of major, and what it needs, in APT's
// cache. The pin's priority doesn't make APT pick an older major by itself, so
// the version is named, with a pattern Ubuntu's own nodejs doesn't match. It
// must not end in "*": apt then reads it as a plain prefix, and nothing matches.
func download(ctx context.Context, d sysexec.Deps, major contract.NodeMajor) error {
	d.Logf("Downloading Node.js %s", major)
	return php.AptGetRepairing(ctx, d, append(slices.Clone(php.AptLockWait),
		"install", "--download-only", "-y", "--no-install-recommends", "--allow-downgrades", "nodejs="+string(major)+".*nodesource?"))
}

func purge(ctx context.Context, d sysexec.Deps) error {
	return php.AptGetRepairing(ctx, d, append(slices.Clone(php.AptLockWait), "purge", "-y", "nodejs"))
}

// Uninstall purges nodejs and removes the repository's source, pin and
// keyring. The caller checks first that nothing is using Node.
func Uninstall(ctx context.Context, d sysexec.Deps) error {
	d.Logf("Purging nodejs")
	if err := purge(ctx, d); err != nil {
		return err
	}
	unlock, err := sysexec.Lock(ctx, d.Paths.AptRepoLock())
	if err != nil {
		return err
	}
	defer unlock()
	d.Logf("Removing the NodeSource keyring, source and pin")
	return configtx.Apply(ctx, []configtx.Change{
		{Path: d.Paths.NodeSources(), Remove: true},
		{Path: d.Paths.NodePin(), Remove: true},
		{Path: d.Paths.NodeKeyring(), Remove: true},
	}, func(context.Context) error { return nil })
}
