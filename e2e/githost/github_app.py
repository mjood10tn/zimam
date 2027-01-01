"""GitHub's side of a GitHub App for github.py, as far as the panel uses it:
the app is made from a manifest, its key fetched once with a code, and the app
installed on the organization. Then it makes access tokens, and lists the
repositories and branches they see. Those are the ones on disk, so a token
from here fetches what the lists name. It also signs a push event as GitHub
does, with the app's webhook secret, for whoever sends it to the panel: the
secret itself never leaves this process, but for the panel's own copy.

A page's button stands for what the owner confirms on github.com. Everything
is in memory: a restart forgets the apps.
"""
import base64
import hashlib
import hmac
import html
import json
import os
import re
import secrets
import subprocess
import tempfile
import time
import urllib.parse
import uuid

# The numbers that e2e/scenarios/v12-github.sh connects its site by.
ACCOUNT_ID = 11
FIRST_REPOSITORY_ID = 22
PERMISSIONS = {"contents": "read", "metadata": "read"}
MAX_NAME_LENGTH = 34


def run(*args, stdin=None, **options):
    return subprocess.run(args, input=stdin, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, check=True, **options).stdout


def git(directory, *args):
    return run("git", "-C", directory, *args, user="git", group="git", extra_groups=[], env={"PATH": "/usr/bin:/bin", "HOME": "/home/git"}).decode()


def decoded(part):
    return base64.urlsafe_b64decode(part + "=" * (-len(part) % 4))


def answer(status, value=None):
    if value is None:
        return status, [], b""
    return status, [("Content-Type", "application/json; charset=utf-8")], json.dumps(value).encode()


def page(title, action, button, fields=()):
    """A page with one button, which posts the fields to action."""
    hidden = "".join(f'<input type="hidden" name="{html.escape(name)}" value="{html.escape(value)}">' for name, value in fields)
    text = f'<!DOCTYPE html><html lang="en"><title>{html.escape(title)}</title><h1>{html.escape(title)}</h1>' \
        f'<form method="post" action="{html.escape(action)}">{hidden}<button>{html.escape(button)}</button></form></html>'
    return 200, [("Content-Type", "text/html; charset=utf-8")], text.encode()


def redirect(address, **query):
    return 302, [("Location", f"{address}?{urllib.parse.urlencode(query)}")], b""


class GithubApp:
    def __init__(self, repositories, grant, valid, revoke):
        """grant, valid and revoke are github.py's: which tokens git accepts."""
        self.directory, self.grant, self.valid, self.revoke = repositories, grant, valid, revoke
        self.apps = []
        self.tokens = {}

    def repositories(self, organization):
        folder = os.path.join(self.directory, organization)
        names = sorted(name.removesuffix(".git") for name in os.listdir(folder) if name.endswith(".git")) if os.path.isdir(folder) else []
        return [
            {
                "id": FIRST_REPOSITORY_ID + i,
                "name": name,
                "full_name": f"{organization}/{name}",
                "private": True,
                "default_branch": git(os.path.join(folder, name + ".git"), "symbolic-ref", "--short", "HEAD").strip(),
            }
            for i, name in enumerate(names)
        ]

    # github.com, in the owner's browser

    def website(self, method, url, body):
        """The answer of a page, or None for an address that is git's."""
        path = urllib.parse.unquote(url.path)
        if ".git/" in path:
            return None
        form = {name: values[0] for name, values in urllib.parse.parse_qs(body.decode()).items()} if method == "POST" else {}
        query = urllib.parse.parse_qs(url.query)
        if (method, path) == ("POST", "/e2e/push"):
            return self.push(form["commit"])
        if found := re.fullmatch(r"/organizations/([A-Za-z0-9-]+)/settings/apps(/new)?", path):
            organization = found[1]
            if method != "POST" or not self.repositories(organization):
                return answer(404)
            if found[2]:
                fields = {"manifest": form.get("manifest", ""), "state": query.get("state", [""])[0]}
                return page("Create GitHub App", f"/organizations/{organization}/settings/apps", f"Create GitHub App for {organization}", fields.items())
            return self.create(organization, form)
        if found := re.fullmatch(r"/apps/([a-z0-9-]+)/installations(/new)?", path):
            app = next((app for app in self.apps if app["slug"] == found[1]), None)
            if app is None:
                return answer(404)
            if found[2]:
                return page(f"Install {app['name']}", f"/apps/{app['slug']}/installations", "Install")
            if method != "POST":
                return answer(404)
            app["installation"] = 33000 + secrets.randbelow(1000)
            return redirect(app["manifest"]["setup_url"], installation_id=app["installation"], setup_action="install")
        return answer(404)

    def create(self, organization, form):
        manifest = json.loads(form["manifest"])
        if len(manifest["name"]) > MAX_NAME_LENGTH or manifest["default_permissions"] != PERMISSIONS or manifest["public"]:
            return answer(422, {"message": "Invalid GitHub App configuration"})
        slug = re.sub(r"[^a-z0-9]+", "-", manifest["name"].lower()).strip("-")
        app = {
            "id": 5000 + len(self.apps),
            "client_id": "Iv23li" + secrets.token_hex(7),
            "slug": slug,
            "name": manifest["name"],
            "organization": organization,
            "manifest": manifest,
            "code": secrets.token_hex(20),
            # GitHub's form: PKCS#1, "BEGIN RSA PRIVATE KEY".
            "pem": run("openssl", "genrsa", "-traditional", "2048").decode(),
            "webhook_secret": secrets.token_hex(20),
            "installation": None,
        }
        self.apps.append(app)
        return redirect(manifest["redirect_url"], code=app["code"], state=form["state"])

    def push(self, commit):
        """The delivery GitHub would send for a push of the commit to main: its address, headers and body. Not GitHub's; server.sh push asks for it."""
        app = next((app for app in self.apps if app["installation"] is not None), None)
        if app is None:
            return answer(404)
        body = json.dumps({
            "ref": "refs/heads/main",
            "before": "0" * 40,
            "after": commit,
            "created": False,
            "deleted": False,
            "forced": False,
            "repository": self.repositories(app["organization"])[0],
            "installation": {"id": app["installation"]},
            "pusher": {"name": "e2e"},
            "commits": [{"id": commit, "message": "e2e"}],
            "head_commit": {"id": commit},
        })
        return answer(200, {
            "url": app["manifest"]["hook_attributes"]["url"],
            "headers": {
                "Content-Type": "application/json",
                "User-Agent": "GitHub-Hookshot/e2e",
                "X-GitHub-Event": "push",
                "X-GitHub-Delivery": str(uuid.uuid4()),
                "X-GitHub-Hook-Installation-Target-ID": str(app["id"]),
                "X-GitHub-Hook-Installation-Target-Type": "integration",
                "X-Hub-Signature-256": "sha256=" + hmac.new(app["webhook_secret"].encode(), body.encode(), hashlib.sha256).hexdigest(),
            },
            "body": body,
        })

    # api.github.com

    def api(self, method, url, body, bearer):
        path, query = url.path, {name: values[0] for name, values in urllib.parse.parse_qs(url.query).items()}
        data = json.loads(body) if body else {}
        if method == "POST" and (found := re.fullmatch(r"/app-manifests/([0-9a-f]+)/conversions", path)):
            return self.convert(found[1])
        if path == "/app" or path.startswith("/app/"):
            app = self.signer(bearer)
            return answer(401, {"message": "A JSON web token could not be decoded"}) if app is None else self.as_app(app, method, path, data)
        token = self.tokens.get(bearer)
        if token is None or not self.valid(bearer):
            return answer(401, {"message": "Bad credentials"})
        if method == "GET" and path == "/installation/repositories":
            return answer(200, {"total_count": len(token), "repository_selection": "selected", "repositories": self.part(token, query)})
        if method == "GET" and (found := re.fullmatch(r"/repos/([^/]+/[^/]+)/branches", path)):
            if found[1] not in [repository["full_name"] for repository in token]:
                return answer(404, {"message": "Not Found"})
            lines = git(os.path.join(self.directory, found[1] + ".git"), "for-each-ref", "--format=%(objectname) %(refname:lstrip=2)", "refs/heads")
            branches = [line.split(" ", 1) for line in lines.splitlines()]
            return answer(200, self.part([{"name": name, "commit": {"sha": commit}, "protected": False} for commit, name in branches], query))
        if method == "GET" and (found := re.fullmatch(r"/repos/([^/]+/[^/]+)", path)):
            # A name in any case, as GitHub takes it.
            repository = next((repository for repository in token if repository["full_name"].lower() == found[1].lower()), None)
            return answer(404, {"message": "Not Found"}) if repository is None else answer(200, repository)
        return answer(404, {"message": "Not Found"})

    @staticmethod
    def part(entries, query):
        size = min(int(query.get("per_page", 30)), 100)
        start = (int(query.get("page", 1)) - 1) * size
        return entries[start:start + size]

    def convert(self, code):
        """The app's secrets, once."""
        app = next((app for app in self.apps if app["code"] == code), None)
        if app is None:
            return answer(404, {"message": "Not Found"})
        app["code"] = None
        return answer(201, {
            "id": app["id"],
            "client_id": app["client_id"],
            "slug": app["slug"],
            "name": app["name"],
            "html_url": f"https://github.com/apps/{app['slug']}",
            "owner": {"id": ACCOUNT_ID, "login": app["organization"], "type": "Organization"},
            "permissions": PERMISSIONS,
            "events": app["manifest"]["default_events"],
            "pem": app["pem"],
            "webhook_secret": app["webhook_secret"],
            "client_secret": secrets.token_hex(20),
        })

    def signer(self, bearer):
        """The app whose key signed the JWT, or None. GitHub allows it 10 minutes at most."""
        try:
            head, claims, signature = bearer.split(".")
            told = json.loads(decoded(claims))
            app = next(app for app in self.apps if app["client_id"] == told["iss"])
            now = time.time()
            if json.loads(decoded(head))["alg"] != "RS256" or told["iat"] > now or not now < told["exp"] <= now + 600:
                return None
            with tempfile.TemporaryDirectory() as folder:
                key, signed = os.path.join(folder, "key.pem"), os.path.join(folder, "signature")
                with open(key, "w") as f:
                    f.write(app["pem"])
                with open(signed, "wb") as f:
                    f.write(decoded(signature))
                run("openssl", "dgst", "-sha256", "-prverify", key, "-signature", signed, stdin=f"{head}.{claims}".encode())
            return app
        except (KeyError, StopIteration, ValueError, subprocess.CalledProcessError):
            return None

    def as_app(self, app, method, path, data):
        if (method, path) == ("PATCH", "/app/hook/config"):
            return answer(200, {"content_type": data["content_type"], "insecure_ssl": "0", "url": app["manifest"]["hook_attributes"]["url"]})
        installation = {
            "id": app["installation"],
            "account": {"id": ACCOUNT_ID, "login": app["organization"], "type": "Organization"},
            "repository_selection": "selected",
            "permissions": PERMISSIONS,
            "suspended_at": None,
        }
        if (method, path) == ("GET", "/app/installations"):
            return answer(200, [] if app["installation"] is None else [installation])
        if app["installation"] is None or not path.startswith(f"/app/installations/{app['installation']}"):
            return answer(404, {"message": "Not Found"})
        rest = path.removeprefix(f"/app/installations/{app['installation']}")
        if (method, rest) == ("GET", ""):
            return answer(200, installation)
        if (method, rest) == ("DELETE", ""):
            app["installation"] = None
            # Its tokens end with it.
            for token in self.tokens:
                self.revoke(token)
            return answer(202)
        if (method, rest) == ("POST", "/access_tokens"):
            return self.create_token(app, data)
        return answer(404, {"message": "Not Found"})

    def create_token(self, app, data):
        """For the repositories asked for, or for all the owner allowed."""
        allowed = self.repositories(app["organization"])
        wanted = data.get("repository_ids")
        seen = allowed if wanted is None else [repository for repository in allowed if repository["id"] in wanted]
        permissions = data.get("permissions", PERMISSIONS)
        if (wanted is not None and len(seen) != len(wanted)) or not permissions.items() <= PERMISSIONS.items():
            return answer(422, {"message": "There is at least one repository or permission that is not accessible"})
        # As long as GitHub's.
        token = "ghs_" + secrets.token_hex(258)
        self.tokens[token] = seen
        self.grant(token)
        made = {"token": token, "expires_at": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime(time.time() + 3600)), "permissions": permissions, "repository_selection": "selected"}
        return answer(201, made if wanted is None else made | {"repositories": seen})
