"""The .env of a Laravel Rust site (preset laravel-rust), edited in the dashboard, so the site needs no terminal.

The program reads shared/.env (linked into the release that runs). Before there is one the editor gets a template: the
.env.example of the newest GitHub release's tag, or a short one, with production values, a new APP_KEY, the site's
domain and a free port. Saving it for a site that is live restarts the program (job "restart", see worker.py).

Laravel Rust reads its database from DATABASE_URL only. The editor shows the lines of Laravel PHP instead (DB_HOST,
DB_DATABASE ...), with the password as it is: split_url() on the way to the editor, join_url() when it is saved."""
import base64
import http.client
import os
import re
import secrets
import socket
from urllib.parse import quote, unquote, urlsplit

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

DB_CONNECTION=mariadb
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=
DB_USERNAME=
DB_PASSWORD=

SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=sync
"""
DB_KEYS = ("DB_HOST", "DB_PORT", "DB_DATABASE", "DB_USERNAME", "DB_PASSWORD")
DRIVERS = {"mysql": ("mysql", "3306"), "mariadb": ("mariadb", "3306"), "postgres": ("postgres", "5432"),
           "postgresql": ("postgres", "5432"), "pgsql": ("postgres", "5432")}       # DB_CONNECTION -> URL scheme, port
DB_HOST = re.compile(r"^(?:[A-Za-z0-9._-]+|[0-9A-Fa-f]*:[0-9A-Fa-f]*:[0-9A-Fa-f:.]*)$")


def _replace(text, keys, block):
    """The text with the lines of ``keys`` replaced by the lines ``block``, where the first of them was."""
    out, done = [], False
    for line in text.split("\n"):
        if any(key in keys for key in parse_env(line)):
            out += [] if done else block
            done = True
        else:
            out.append(line)
    return "\n".join(out if done else block + out)


def _value(value):
    plain = parse_env("A=" + value).get("A") == value
    return value if plain else '"%s"' % value.replace("\\", "\\\\").replace('"', '\\"').replace("\n", "\\n")


def split_url(text):
    """DATABASE_URL as the DB_ lines of Laravel PHP. A URL that they cannot express (SQLite, with options, another
    DB_CONNECTION) stays as it is."""
    env = parse_env(text)
    url = env.get("DATABASE_URL", "")
    try:
        parts = urlsplit(url)
        port = parts.port
    except ValueError:
        return text
    driver = DRIVERS.get(parts.scheme)
    if not driver or not parts.hostname or parts.query or parts.fragment or "${" in url \
            or DRIVERS.get((env.get("DB_CONNECTION") or parts.scheme).lower()) != driver:
        return text
    values = (parts.hostname, str(port or driver[1]), unquote(parts.path[1:]), unquote(parts.username or ""), unquote(parts.password or ""))
    block = [] if env.get("DB_CONNECTION") else ["DB_CONNECTION=" + parts.scheme]
    text = _replace(text, ("DATABASE_URL",), block + ["%s=%s" % (key, _value(value)) for key, value in zip(DB_KEYS, values)]) \
        if not any(key in env for key in DB_KEYS) else split_url(_replace(text, DB_KEYS, []))
    return re.sub(r"^#[^=\n]*(?:mariadb|mysql|postgres)://[^=\n]*\n", "", text, flags=re.M)      # how to write the URL


def join_url(text):
    """The .env that the program reads: the DB_ lines of Laravel PHP as one DATABASE_URL (nothing to do without them)."""
    text = str(text or "").replace("\r\n", "\n")
    env = parse_env(text)
    if not env.get("DB_DATABASE"):
        return text
    if env.get("DATABASE_URL"):
        raise DeployError("the .env has DATABASE_URL and the lines DB_HOST, DB_DATABASE ...: keep one of the two")
    driver = DRIVERS.get(env.get("DB_CONNECTION", "").lower())
    if not driver:
        raise DeployError("DB_CONNECTION must be mariadb, mysql or postgres (for another database write its DATABASE_URL "
                          "instead of the lines DB_HOST, DB_DATABASE ...)")
    host, port = env.get("DB_HOST") or "127.0.0.1", env.get("DB_PORT") or driver[1]
    if not DB_HOST.match(host) or not (port.isdigit() and 0 < int(port) < 65536):
        raise DeployError("DB_HOST must be a host name or an IP address and DB_PORT a number")
    login = quote(env.get("DB_USERNAME", ""), safe="")
    if env.get("DB_PASSWORD"):
        login += ":" + quote(env["DB_PASSWORD"], safe="")
    url = "%s://%s%s:%s/%s" % (driver[0], login + "@" if login else "", "[%s]" % host if ":" in host else host, port,
                               quote(env["DB_DATABASE"], safe=""))
    return _replace(_replace(text, ("DATABASE_URL",), []), DB_KEYS, ["DATABASE_URL=" + url])


def new_key():
    return '"base64:%s"' % base64.b64encode(os.urandom(32)).decode()


def file_text(text):
    """What is saved: the database as DATABASE_URL, and an APP_KEY when there is none (without it every page is an error)."""
    text = join_url(text)
    return text if parse_env(text).get("APP_KEY") else set_env(text, {"APP_KEY": new_key()})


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
    values = {"APP_ENV": "production", "APP_DEBUG": "false", "APP_KEY": new_key()}
    if sites is None:
        text = re.sub(r"^(# .*port.*\n)?SERVER_(HOST|PORT)=.*\n", "", text, flags=re.M | re.I)
    else:
        values["SERVER_PORT"] = str(free_port(sites))
    address = site_url(site) or ("https://" + site["domain"] if site.get("domain") else "")
    if address:
        values["APP_URL"] = address
    text = split_url(text)
    if "DB_DATABASE" in parse_env(text):
        values.update(DB_USERNAME="", DB_PASSWORD="")                # the example's login is the developer's
    return set_env(text, values)


def env_read(site, sites, github):
    text = env_text(site)
    result = {"exists": text is not None, "content": split_url(text or ""), "where": "server", "file": ".env", "rust": True}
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
    content = file_text(content)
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
