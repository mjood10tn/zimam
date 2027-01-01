"""github.com and api.github.com over HTTPS, as far as a deploy with an
access token and the panel's GitHub page ask them. server.sh runs it in the
Git host as root.

    github.py <certificate> <key> <repositories> <tokens> <log>

github.com serves <repositories>/<owner>/<name>.git, read only, through git's
own http-backend, to a token in the file <tokens> (one a line) sent as the
password of x-access-token. It answers 401 without a valid one, and 404 for a
repository it lacks. On api.github.com, DELETE /installation/token takes the
token it carries out of the file. The rest, on both names, is a GitHub App's:
github_app.py, beside this file, which puts the tokens it makes in <tokens>.
Those stay in the file "made" beside <tokens>, for a search of what kept one.
While a file "fail-once" is there, the next request for a token gets 503 and
takes the file away.
Every request leaves "<status> <method> <host><path>" in <log>, never a
credential.
"""
import base64
import http.server
import os
import re
import ssl
import subprocess
import sys
import threading
import urllib.parse

# python3 -I leaves the script's own folder out.
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from github_app import GithubApp  # noqa: E402

CERTIFICATE, KEY, REPOSITORIES, TOKENS, LOG = sys.argv[1:]
BACKEND = subprocess.check_output(["git", "--exec-path"], text=True).strip() + "/git-http-backend"
lock = threading.Lock()


def beside(name):
    return os.path.join(os.path.dirname(TOKENS), name)


def grant(token):
    with lock:
        for path in (TOKENS, beside("made")):
            with open(path, "a") as f:
                print(token, file=f)


def fails():
    """Whether server.sh fail-once asked for a 503, which it gets once."""
    try:
        os.remove(beside("fail-once"))
        return True
    except FileNotFoundError:
        return False


def valid(token):
    with lock, open(TOKENS) as f:
        return token in f.read().split()


def revoke(token):
    """Take the token out of the file; False when it wasn't there."""
    with lock:
        with open(TOKENS) as f:
            tokens = f.read().split()
        with open(TOKENS, "w") as f:
            f.writelines(t + "\n" for t in tokens if t != token)
        return token in tokens


app = GithubApp(REPOSITORIES, grant, valid, revoke)


class Handler(http.server.BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *args):
        pass

    def answer(self, status, headers=(), body=b""):
        # The code in this path stands for an app's key.
        path = re.sub(r"^/app-manifests/[^/]+", "/app-manifests/<code>", self.path.split("?")[0])
        with lock, open(LOG, "a") as f:
            print(status, self.command, self.headers.get("Host", "") + path, file=f)
        self.send_response(status)
        for name, value in headers:
            self.send_header(name, value)
        if status != 204:
            self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def handle_any(self):
        body = self.rfile.read(int(self.headers.get("Content-Length") or 0))
        scheme, _, credentials = self.headers.get("Authorization", "").partition(" ")
        url = urllib.parse.urlsplit(self.path)
        if self.headers.get("Host") == "api.github.com":
            bearer = credentials if scheme == "Bearer" else ""
            if (self.command, self.path) == ("DELETE", "/installation/token"):
                return self.answer(204 if bearer and revoke(bearer) else 401)
            if self.path.endswith("/access_tokens") and fails():
                return self.answer(503)
            return self.answer(*app.api(self.command, url, body, bearer))
        page = app.website(self.command, url, body)
        if page is not None:
            return self.answer(*page)
        user = token = ""
        if scheme == "Basic":
            user, _, token = base64.b64decode(credentials).decode().partition(":")
        if user != "x-access-token" or not valid(token):
            return self.answer(401, [("WWW-Authenticate", 'Basic realm="GitHub"')])
        parts = url.path.split("/")
        if len(parts) < 4 or ".." in parts or not os.path.isdir(os.path.join(REPOSITORIES, parts[1], parts[2])):
            return self.answer(404)
        done = subprocess.run([BACKEND], input=body, stdout=subprocess.PIPE, user="git", group="git", extra_groups=[], env={
            "PATH": "/usr/bin:/bin",
            "GIT_PROJECT_ROOT": REPOSITORIES,
            "GIT_HTTP_EXPORT_ALL": "1",
            "GIT_PROTOCOL": self.headers.get("Git-Protocol", ""),
            "HTTP_CONTENT_ENCODING": self.headers.get("Content-Encoding", ""),
            "CONTENT_TYPE": self.headers.get("Content-Type", ""),
            "CONTENT_LENGTH": str(len(body)),
            "PATH_INFO": url.path,
            "QUERY_STRING": url.query,
            "REMOTE_ADDR": self.client_address[0],
            "REQUEST_METHOD": self.command,
        })
        head, _, out = done.stdout.partition(b"\r\n\r\n")
        headers = [tuple(line.split(": ", 1)) for line in head.decode().split("\r\n") if line]
        status = next((int(value.split()[0]) for name, value in headers if name == "Status"), 200 if headers else 500)
        self.answer(status, [h for h in headers if h[0] not in ("Status", "Content-Length")], out)

    do_GET = do_POST = do_PATCH = do_DELETE = handle_any


context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(CERTIFICATE, KEY)
server = http.server.ThreadingHTTPServer(("", 443), Handler)
server.socket = context.wrap_socket(server.socket, server_side=True)
server.serve_forever()
