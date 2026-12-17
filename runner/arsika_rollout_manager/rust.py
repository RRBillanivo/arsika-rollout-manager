"""The .env of a Laravel Rust site (preset laravel-rust), edited in the dashboard, so the site needs no terminal.

The program reads shared/.env (linked into the release that runs). Before there is one the editor gets a template: the
.env.example of the newest GitHub release's tag, or a short one, with production values, a new APP_KEY, the site's
domain and a free port. Saving it for a site that is live restarts the program (job "restart", see worker.py)."""
import base64
import http.client
import os
import re
import secrets
import socket

from .deploy import DeployError
from .github import GitHubError
from .hosting import ENV_LIMIT, set_env
from .sites import layout, release_pattern, site_url
from .system import local_get
from .util import chown_tree, ensure_dir, parse_env, write_private

PORTS = range(8001, 9000)
DEFAULT_PORT = "8000"                      # of the framework, without SERVER_PORT
TEMPLATE = """APP_NAME=Laravel
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=

SERVER_HOST=127.0.0.1
SERVER_PORT=

LOG_CHANNEL=stderr

# mariadb://, mysql:// or postgres://, or a file: sqlite://storage/app/database.sqlite?mode=rwc
DB_CONNECTION=mariadb
DATABASE_URL=mariadb://127.0.0.1:3306/DATABASE

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=sync
"""
LOGIN = re.compile(r"^(\"?(?:mariadb|mysql|postgres(?:ql)?)://)(?:[^@/]*@)?")


def env_path(site):
    return os.path.join(layout(site)["shared"], ".env")


def env_text(site):
    """The file's text, or None. A link is refused: the web server user must not choose what root reads or writes."""
    path = env_path(site)
    if os.path.islink(path):
        raise DeployError("%s is a link; edit the file it points to on the server" % path)
    if not os.path.isfile(path):
        return None
    with open(path, encoding="utf-8", errors="replace") as f:
        return f.read()


def env_info(site):
    """For the site page: is there a .env, and which port does the web server have to forward the domain to?"""
    try:
        text = env_text(site)
    except (DeployError, OSError):
        return {"file": ".env", "on_server": True, "port": ""}
    return {"file": ".env", "on_server": text is not None,
            "port": "" if text is None else parse_env(text).get("SERVER_PORT") or DEFAULT_PORT}


def free_port(sites):
    """The first port that no other Laravel Rust site has in its .env and nothing on this server listens on."""
    taken = {env_info(site)["port"] for site in sites}
    for port in PORTS:
        if str(port) in taken:
            continue
        with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as probe:
            try:
                probe.bind(("127.0.0.1", port))
            except OSError:
                continue
        return port
    return PORTS[0]


def env_template(site, sites, github):
    """``sites``: the other Laravel Rust sites of this server, or None on a hosting (its agent chooses the port)."""
    text = ""
    if site.get("source") != "upload":
        try:
            releases = github.releases(site["repo"], release_pattern(site))
            text = github.text_file(site["repo"], ".env.example", releases[0]["tag"]) if releases else ""
        except GitHubError:                # no .env.example, or GitHub does not answer: the short template
            pass
    text = text.replace("\r\n", "\n") if text.strip() else TEMPLATE
    values = {"APP_ENV": "production", "APP_DEBUG": "false", "APP_KEY": '"base64:%s"' % base64.b64encode(os.urandom(32)).decode()}
    if sites is None:
        text = re.sub(r"^(# .*port.*\n)?SERVER_(HOST|PORT)=.*\n", "", text, flags=re.M | re.I)
    else:
        values["SERVER_PORT"] = str(free_port(sites))
    address = site_url(site) or ("https://" + site["domain"] if site.get("domain") else "")
    if address:
        values["APP_URL"] = address
    url = re.search(r"^DATABASE_URL=(.*)$", text, re.M)
    if url and LOGIN.match(url.group(1)):
        values["DATABASE_URL"] = LOGIN.sub(r"\1USER:PASSWORD@", url.group(1))
    return set_env(text, values)


def env_read(site, sites, github):
    text = env_text(site)
    result = {"exists": text is not None, "content": text or "", "where": "server", "file": ".env", "rust": True}
    if text is None:
        result["template"] = env_template(site, sites, github)
    return result


def public(site):
    """Can a visitor open a file of shared/ (a new site in a panel, before its reverse proxy is set)?"""
    name = "rollout-%s.txt" % secrets.token_hex(8)
    probe = os.path.join(layout(site)["shared"], name)
    with open(probe, "w") as f:
        f.write(name)
    try:
        for scheme in ("http", "https"):
            try:
                if name in local_get("%s://%s/shared/%s" % (scheme, site["domain"], name), timeout=3)[1]:
                    return True
            except (OSError, http.client.HTTPException):             # no web server on this port
                pass
        return False
    finally:
        os.unlink(probe)


def env_write(site, content):
    content = str(content or "").replace("\r\n", "\n")
    if len(content.encode("utf-8")) > ENV_LIMIT or "\x00" in content:
        raise DeployError("the .env is too large or not a text file")
    env_text(site)                                                   # refuses a link
    path = env_path(site)
    ensure_dir(os.path.dirname(path))                                # also the site folder, when the panel has not made it
    if site.get("domain") and public(site):
        raise DeployError("the .env was not saved: the website hands out the files of its folder, so everyone could read it. "
                          "First set the website's reverse proxy to http://127.0.0.1:%s (aaPanel: Site, Reverse proxy), then save "
                          "again" % (parse_env(content).get("SERVER_PORT") or DEFAULT_PORT))
    write_private(path, content if content.endswith("\n") else content + "\n")
    chown_tree(path, site.get("web_user"))                           # the program runs as this user
