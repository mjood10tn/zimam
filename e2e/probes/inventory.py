"""Checks what a run of run-all.sh sent against inventory.json (R10-D5).

    inventory.py <inventory.json> <record> <every probe> <the probes that ran>

inventory.json names, for every command, the probes of its validation and of
the links and paths in a site's home; agent/contract/probes_test.go keeps its
commands complete. Each probe adds what it sends to the record (lib.sh's
sent). A probe that ran must have sent every command the inventory names it
for, and a validation probe must have expected validation_failed. A probe of
another part of the run is that part's to check, and one that skipped itself
(lib.sh's skip) said why. A probe run-all.sh doesn't know never runs, so
naming it fails.
"""
import json
import sys

with open(sys.argv[1]) as f:
    inventory = json.load(f)
every, ran = set(sys.argv[3].split()), set(sys.argv[4].split())
sent, refused, skipped = set(), set(), set()
with open(sys.argv[2]) as f:
    for line in f:
        probe, command, *code = line.split()
        if command == "skipped":
            skipped.add(probe)
        sent.add((probe, command))
        if code == ["validation_failed"]:
            refused.add((probe, command))

checked, bad = 0, []
for command, entry in inventory.items():
    for kind, did, what in (("validation", refused, "sent no request it must refuse"), ("paths", sent, "never sent it")):
        for probe in entry.get(kind, []):
            if probe not in every:
                bad.append(f"{command}: {probe} isn't one of run-all.sh's probes")
            elif probe in ran - skipped:
                checked += 1
                if (probe, command) not in did:
                    bad.append(f"{command}: {probe} ran, but {what}")
for b in bad:
    print("FAIL  the inventory: " + b)
if not bad:
    print(f"PASS  the probes that ran sent what the inventory says ({checked} entries; skipped: {' '.join(sorted(skipped)) or 'none'})")
sys.exit(1 if bad else 0)
