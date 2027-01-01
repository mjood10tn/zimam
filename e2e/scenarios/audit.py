"""The audit log's checks for audit.sh (done-when 11), in two halves.

    audit.py log <audit.log> <counts.json> [--marker TEXT] [--saved DIR]
    audit.py totals <lxd|vps> <counts.json>...

log checks what must hold in any one server's log, whatever ran there: each
accepted job has one outcome, no routine read is in it, every secret shows
as "[redacted]", and the installer's steps are there as cli:root. It writes
how often each command ended how to counts.json: numbers only, no params, so
e2e.yml can pass the file between jobs.

totals adds up the counts of one server, or of every part of a split run
(README.md, "The parts"), and checks that every command ran and that each
scenario and probe left what it should have. The numbers are the same either
way. An entry whose actor is "seed" (scripts/seed.sh) is in no count: a seed
only stands in for state, never for a test.
"""
import argparse
import collections
import json
import os
import sys

# Every command, with its kind and whether it is audited: the registry's own
# flags, which agent/contract/probes_test.go holds this file to (R10-D6). The
# jobs are audited at submission and outcome, the direct commands when they
# act, the routine reads never, unless refused, and the reads that return a
# secret every time.
with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "probes", "inventory.json")) as f:
    COMMANDS = json.load(f)
READS = [c for c, d in COMMANDS.items() if d["kind"] == "read" and not d["audited"]]

# The audited commands that can't end well in a target's main run, by the
# start of their names, and why. Every other one must have.
UPGRADES = {"zimam.": "v07-upgrade.sh runs it on a server of its own, and checks that server's log"}
ELSEWHERE = {
    "lxd": UPGRADES | {c: "it needs UFW, which the container goes without; a VPS run has it"
                       for c in ("firewall.", "ssh.", "change.")},
    "vps": UPGRADES | {c: "it needs the LXD host's backup sinks" for c in ("backup.", "panel.")}
    | {"site.domains": "it needs challtestsrv's answers for the extra names"},
}

failed = False


def check(ok, what):
    global failed
    print(("PASS  " if ok else "FAIL  ") + what)
    failed |= not ok


def check_log(path, counts_path, marker, saved_dir):
    raw = open(path).read()
    entries = [json.loads(line) for line in raw.splitlines()]
    tested = [e for e in entries if e["actor"] != "seed"]
    found = collections.Counter()

    bad = [e for e in entries if e["command"] in READS and not e["outcome"].startswith("error:")]
    check(not bad, f"no successful routine read audited ({len(bad)} found)")

    # Every accepted job has exactly one outcome entry, ok or error:<code>; a
    # cancelled job's is the job.cancel that stopped it (jobs.auditOutcome).
    outcomes = {}
    for e in entries:
        if e.get("job") and e["outcome"] != "accepted" and (e["command"] != "job.cancel" or e["outcome"] == "ok"):
            outcomes.setdefault(e["job"], []).append(e)
    accepted = [e for e in entries if e["outcome"] == "accepted"]
    missing = [f'{e["command"]} {e["job"]}' for e in accepted
               if [o["command"] for o in outcomes.get(e["job"], [])] not in ([e["command"]], ["job.cancel"])]
    check(accepted and not missing, f"each of {len(accepted)} accepted jobs has one outcome entry"
          + (f"; not: {missing[:10]}" if missing else ""))
    ids = {e["job"] for e in accepted}
    orphans = [j for j in outcomes if j not in ids]
    check(not orphans, f"no outcome without its submission ({orphans[:10]})")

    # redacted checks that every value shows as "[redacted]"; the first
    # characters of one that doesn't are printed, no more: the job log is
    # public. The tested entries' values are counted.
    def redacted(name, what, values_of):
        values = [v for e in entries for v in values_of(e)]
        others = [str(v)[:4] for v in values if v != "[redacted]"]
        check(not others, f"{what} shows as \"[redacted]\" ({len(values)}; others: {others[:3]})")
        found[name] = sum(len(values_of(e)) for e in tested)

    # Secrets: every password_hash, wherever it is.
    def hashes(v):
        if isinstance(v, dict):
            return [x for k, x in v.items() if k == "password_hash"] + [h for x in v.values() for h in hashes(x)]
        if isinstance(v, list):
            return [h for x in v for h in hashes(x)]
        return []

    redacted("password_hash", "every password_hash", lambda e: hashes(e.get("params")))
    check(not any(p in raw for p in ("$2y$", "$2a$", "$2b$")), "no bcrypt hash in the audit log")
    check("/setup/" not in raw, "no setup link in the audit log")
    # The .env (R02-D10): every content, in params (site.env.write, refused or
    # not) and results (site.env.read), and the marker the browser saved in
    # the .env is nowhere.
    def fields(e, commands, parts, names):
        if e["command"] not in commands:
            return []
        dicts = [e.get(part) or {} for part in parts]
        dicts += [d["s3"] for d in dicts if d.get("s3")]
        return [d[name] for d in dicts for name in names if name in d]

    redacted("env_content", "every .env content",
             lambda e: fields(e, ("site.env.read", "site.env.write"), ("params", "result"), ("content",)))
    if marker is not None:
        check(len(marker) > 8 and marker not in raw, "the .env marker the browser saved is not in the audit log")

    # v0.3.0's passwords (db.user, cache.user): every one in params, and none
    # of the ones the browser run saved is anywhere.
    redacted("service_password", "every db.user and cache.user password",
             lambda e: fields(e, ("db.user", "cache.user"), ("params",), ("password",)))
    if saved_dir is not None:
        saved = [open(os.path.join(saved_dir, f)).read().strip() for f in os.listdir(saved_dir) if ".pw" in f]
        check(len(saved) >= 6 and all(len(x) == 43 and x not in raw for x in saved),
              f"none of the {len(saved)} passwords the browser saved is in the audit log")

    # v1.2.0's access tokens: every one in site.deploy's params, refused or not.
    redacted("access_token", "every deploy's access token",
             lambda e: fields({"command": e["command"], "access": (e.get("params") or {}).get("access")},
                              ("site.deploy",), ("access",), ("token",)))

    # v0.5.0's secrets: the destination's credentials and keys, in params and
    # in backup.destination.keys' result.
    redacted("backup_secret", "every backup credential and key",
             lambda e: fields(e, ("backup.destination", "backup.destination.keys"), ("params", "result"),
                              ("encryption_password", "encryption_salt", "access_key_id", "secret_access_key")))

    # The command line, as cli:root: the installer's steps, and the link
    # recovery.spec.ts asks for besides the installer's own.
    for step in ["agent-config", "directories", "sury-repository", "php", "nginx", "panel-release",
                 "panel-site", "panel-certificate", "units", "log-policy", "setup-link"]:
        n = sum(e["actor"] == "cli:root" and e["command"] == "bootstrap" and e["outcome"] == "ok"
                and (e.get("params") or {}).get("step") == step for e in entries)
        check(n >= 1, f"bootstrap step {step} audited as cli:root ({n})")
    root = collections.Counter(e["command"] for e in entries if e["actor"] == "cli:root" and e["outcome"] == "ok")
    n = root["panel setup-link"]
    check(n >= 2, f"each panel setup-link run audited as cli:root ({n})")
    runs = [e for e in entries if e["command"] == "maintenance"]
    idle = [e for e in runs if e["actor"] != "cli:root" or not any(
        (e.get("params") or {}).get(k) for k in ("restored_configs", "reconciled_jobs", "keyring_refreshed",
                                                 "deleted_archives", "pruned_jobs", "reloaded_php",
                                                 "rotation_timeouts"))]
    check(not idle, f"maintenance audited as cli:root only when it changed something ({len(runs)} runs, {len(idle)} not)")

    # What totals wants besides each command's outcomes.
    found["maintenance_runs"] = len(runs)
    found["maintenance_deletions"] = sum(bool((e.get("params") or {}).get("deleted_archives")) for e in runs)
    found["hook_cert_deployed"] = root["hook cert-deployed"]
    found["timer_backup_run"] = root["backup run"]
    found["forbidden_callers"] = sum(e["outcome"] == "error:forbidden" and e["peer_uid"] not in (None, 0) for e in tested)
    found["site_security_failed"] = sum(
        e["command"] == "site.security" and e["outcome"].startswith("error:") and e["outcome"] != "error:validation_failed"
        and bool(e.get("job")) for e in tested)
    found["site_deploy_failed"] = sum(
        e["command"] == "site.deploy" and e["outcome"].startswith("error:") and bool(e.get("job")) for e in tested)

    commands = {}
    for e in tested:
        # An error may carry a detail after its code. It stays here, and the
        # entry counts apart from the ones with the code alone.
        code, detail, _ = e["outcome"].partition(": ")
        outcome = code + detail.rstrip()
        by_outcome = commands.setdefault(e["command"], {})
        by_outcome[outcome] = by_outcome.get(outcome, 0) + 1
    with open(counts_path, "w") as f:
        json.dump({"commands": commands, "found": found}, f, indent=1, sort_keys=True)


def check_totals(target, paths):
    commands, found = {}, collections.Counter()
    for path in paths:
        with open(path) as f:
            part = json.load(f)
        for command, by_outcome in part["commands"].items():
            commands.setdefault(command, collections.Counter()).update(by_outcome)
        found.update(part["found"])
    print(f"the counts of {len(paths)} server(s), {sum(sum(c.values()) for c in commands.values())} entries")

    def count(command, outcome):
        return commands.get(command, {}).get(outcome, 0)

    def least(n, want, what):
        check(n >= want, f"{what}: {n}, want at least {want}")

    backups = target == "lxd"
    for command, d in COMMANDS.items():
        # Refused, any command is audited; validation.sh sees to one refusal each.
        n = count(command, "error:validation_failed")
        check(n >= 1, f"{command} refused as validation_failed: {n}")
        if not d["audited"]:
            continue
        why = next((why for start, why in ELSEWHERE[target].items() if command.startswith(start)), None)
        if why:
            print(f"NOTE  {command} needn't have run: {why}")
            continue
        for outcome in ("accepted", "ok") if d["kind"] == "job" else ("ok",):
            n = count(command, outcome)
            check(n >= 1, f"{command} {outcome}: {n}")
    least(count("site.env.read", "ok"), 3, "site.env.read audited when it answered (two reveals and audit.sh's)")

    least(found["password_hash"], 1, "password hashes redacted")
    least(found["env_content"], 4, ".env contents redacted")
    least(found["service_password"], 6, "db.user and cache.user passwords redacted")
    least(found["access_token"], 12, "deploys' access tokens redacted")
    least(found["hook_cert_deployed"], 1, "hook cert-deployed audited as cli:root")
    least(found["maintenance_runs"], 1, "maintenance runs audited")
    least(found["maintenance_deletions"], 1, "maintenance's deletion of the backdated archive audited")
    if target == "lxd":
        # v12-github's: refused without a token, with one for another
        # repository and with one on a site with a deploy key, and the two jobs
        # whose fetch GitHub refused.
        least(count("site.deploy", "error:conflict"), 5, "site.deploy refused for its access (three), or failed on GitHub's refusal of the fetch (two)")
    if backups:
        least(found["timer_backup_run"], 1, "a plan's timer run audited as cli:root")
        least(found["backup_secret"], 6, "backup credentials and keys redacted")
        least(count("backup.destination.keys", "ok"), 1, "backup.destination.keys audited when it answered")

    # The probes' rejections.
    least(found["forbidden_callers"], 2, "the callers probes' rejections, error:forbidden")
    for code, want in [("invalid_request", 5), ("unsupported_protocol", 1), ("unknown_command", 1), ("validation_failed", 2)]:
        least(sum(c.get("error:" + code, 0) for c in commands.values()), want, f"the protocol probes' rejections, error:{code}")
    check(count("site.provision", "error:busy") >= 1, "site.provision refused as busy")

    # The milestone scenarios' counts: the contract suite's two sites, the
    # three browser sites and probe-static; PHP 8.4 and its default; three
    # certificates; php84 to 8.5 and back; probe-static's destroy; php84's
    # seven security changes from the browser; the server's and three sites'
    # checks; the log policy.
    # v0.2.0 (v02-deploy and deploy.sh): laravel's and probe-deploy's
    # repositories; laravel's five deploys from the browser, the webhook and the
    # deploy URL (one failed on its script) and probe-deploy's six (four
    # failed); one rollback; two .env saves, the browser's and the one that
    # replaced a planted link, both ok.
    # v0.3.0 (v03-databases): both services installed from the panel; the
    # databases of a and b and one dropped on its own; each site's MySQL and
    # Valkey user, set at least three times for a (new, rotated) and twice for b.
    for command, accepted, ok in [
            ("site.provision", 6, 6), ("php.install", 2, 2), ("php.uninstall", 1, 1), ("php.default", 1, 1),
            ("cert.issue", 3, 3), ("site.php", 2, 2), ("site.destroy", 1, 1), ("site.security", 7, 6),
            ("security.check", 4, 4), ("logs.policy", 1, 1),
            ("site.repo", 2, 2), ("site.deploy", 11, 6), ("site.rollback", 1, 1), ("site.env.write", 2, 2),
            ("mysql.install", 1, 1), ("valkey.install", 1, 1), ("db.create", 3, 3), ("db.drop", 1, 1),
            ("db.user", 3, 3), ("cache.user", 3, 3)]:
        least(count(command, "accepted"), accepted, f"{command} accepted")
        least(count(command, "ok"), ok, f"{command} ok")
    least(found["site_security_failed"], 1, "the site.security job that met the broken tls.conf audited as failed")
    least(found["site_deploy_failed"], 5, "the failing deploys audited as failed")
    check(count("e2e.sleep", "accepted") >= 1, "the e2e.sleep submission accepted")
    # v0.4.0 (v04-workers and the workers probe): Node.js installed three times
    # and uninstalled once, the workers saved at least three times (the
    # scenario's site and the probe's), restarted twice, and cron saved twice.
    for command, ok in [("node.install", 3), ("node.uninstall", 1), ("site.workers", 3), ("site.workers.restart", 2), ("site.cron", 2)]:
        least(count(command, "ok"), ok, f"{command} ok")
    # The validation probes, and the contract suite's bad site name.
    for command, want in [("site.provision", 23), ("php.install", 3), ("site.php", 3), ("site.destroy", 6), ("cert.issue", 3),
                          ("site.security", 31), ("logs.read", 7),
                          ("site.repo", 40), ("site.deploy", 35), ("site.rollback", 9), ("site.releases", 4),
                          ("site.env.read", 4), ("site.env.write", 4),
                          ("db.create", 39), ("db.drop", 39), ("db.list", 3), ("db.user", 25), ("cache.user", 25),
                          ("site.workers", 21), ("site.cron", 26), ("site.workers.restart", 2), ("site.workers.status", 1),
                          ("node.install", 4)]:
        least(count(command, "error:validation_failed"), want, f"{command} refused as validation_failed")


def main():
    parser = argparse.ArgumentParser()
    modes = parser.add_subparsers(dest="mode", required=True)
    log = modes.add_parser("log")
    log.add_argument("log")
    log.add_argument("counts")
    log.add_argument("--marker")
    log.add_argument("--saved")
    totals = modes.add_parser("totals")
    totals.add_argument("target", choices=["lxd", "vps"])
    totals.add_argument("counts", nargs="+")
    args = parser.parse_args()
    if args.mode == "log":
        check_log(args.log, args.counts, args.marker, args.saved)
    else:
        check_totals(args.target, args.counts)
    sys.exit(1 if failed else 0)


main()
