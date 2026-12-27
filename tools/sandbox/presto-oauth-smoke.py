"""Exercise the real Core and Presto OAuth code over loopback TLS.

Creates disposable SQLite databases, keys and sessions. No .env or external
identity provider is used. Neither URLs nor response bodies are logged.
"""

import argparse
import base64
from contextlib import ExitStack
import http.client
import http.cookiejar
import http.server
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import ssl
import subprocess
import sys
import tempfile
import threading
import time
import urllib.error
import urllib.parse
import urllib.request


def free_port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


def stop_child(child):
    if child.poll() is None:
        child.terminate()
    try:
        child.wait(timeout=10)
    except subprocess.TimeoutExpired:
        child.kill()
        child.wait(timeout=10)


def stop_server(server):
    server.shutdown()
    server.server_close()


class Proxy(http.server.BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def forward(self):
        conn = http.client.HTTPConnection("127.0.0.1", self.server.backend, timeout=30)
        try:
            body = self.rfile.read(int(self.headers.get("Content-Length", "0")))
            headers = {k: v for k, v in self.headers.items()
                       if k.lower() not in ("connection", "transfer-encoding")}
            conn.request(self.command, self.path, body=body, headers=headers)
            result = conn.getresponse()
            data = result.read()
            self.send_response(result.status)
            for key, value in result.getheaders():
                if key.lower() not in ("connection", "transfer-encoding", "content-length", "server", "date"):
                    self.send_header(key, value)
            self.send_header("Content-Length", str(len(data)))
            self.end_headers()
            self.wfile.write(data)
        finally:
            conn.close()

    do_GET = do_POST = do_DELETE = do_PATCH = do_PUT = forward


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *_):
        return None


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--core-path", required=True, type=Path)
    parser.add_argument("--presto-path", type=Path, default=Path(__file__).resolve().parents[2])
    args = parser.parse_args()
    roots = {"core": args.core_path.resolve(), "presto": args.presto_path.resolve()}
    php = shutil.which("php")
    if not php or any(not (r / "artisan").is_file() or not (r / "vendor/autoload.php").is_file() for r in roots.values()):
        sys.exit("Faltan PHP o las dependencias de Core y Presto.")
    here = Path(__file__).resolve().parent
    ports = {k: (free_port(), free_port()) for k in roots}
    origin = {"core": f"https://localhost:{ports['core'][0]}",
              "presto": f"https://127.0.0.1:{ports['presto'][0]}"}
    callback = origin["presto"] + "/auth/caona/callback"
    password = secrets.token_urlsafe(32)
    client_secret = secrets.token_urlsafe(32)
    children, servers = [], []
    stage = "preparación"
    try:
        with tempfile.TemporaryDirectory(prefix="presto-oauth-smoke-") as temp, ExitStack() as resources:
            directory = Path(temp)
            (directory / "empty-env").mkdir()
            (directory / "vite-hot").write_text("http://127.0.0.1:9", encoding="ascii")
            (directory / "openssl.cnf").write_text(
                "[req]\ndistinguished_name=dn\n[dn]\n[v3_req]\n"
                "subjectAltName=@alt\n[alt]\nDNS.1=localhost\nIP.1=127.0.0.1\n",
                encoding="ascii")
            for kind in roots:
                storage = directory / kind / "storage"
                for sub in ("app", "logs", "framework/cache/data", "framework/sessions", "framework/views"):
                    (storage / sub).mkdir(parents=True, exist_ok=True)
                (directory / f"{kind}.sqlite").touch()
            inherited = {key: os.environ[key] for key in
                         ("SystemRoot", "PATH", "TEMP", "TMP", "USERPROFILE") if key in os.environ}
            common = dict(inherited, APP_ENV="local", APP_DEBUG="false",
                          SMOKE_DIR=str(directory), SMOKE_PASSWORD=password,
                          SMOKE_OAUTH_SECRET=client_secret, SMOKE_CALLBACK=callback,
                          OPENSSL_CONF=str(directory / "openssl.cnf"),
                          SESSION_DRIVER="file", SESSION_SECURE_COOKIE="true",
                          CACHE_STORE="file", QUEUE_CONNECTION="sync",
                          MAIL_MAILER="array", LOG_CHANNEL="stderr")
            envs = {}
            for kind, root in roots.items():
                envs[kind] = dict(common, SMOKE_ROOT=str(root), SMOKE_KIND=kind,
                    APP_URL=origin[kind], APP_KEY="base64:" + base64.b64encode(secrets.token_bytes(32)).decode(),
                    APP_CONFIG_CACHE=str(directory / f"{kind}-config.php"),
                    APP_SERVICES_CACHE=str(directory / f"{kind}-services.php"),
                    APP_PACKAGES_CACHE=str(directory / f"{kind}-packages.php"),
                    DB_CONNECTION="sqlite", DB_DATABASE=str(directory / f"{kind}.sqlite"),
                    SESSION_COOKIE=f"{kind}_smoke_session")
            envs["core"].update(ADMIN_DOMAIN="localhost", ADMIN_URL=origin["core"],
                PUBLIC_DOMAIN="public.invalid", CORE_INTERNAL_IDENTITY_ENABLED="true",
                CORE_INTERNAL_OAUTH_ENABLED="true", CORE_INTERNAL_SIGNUP_ENABLED="true",
                CORE_INTERNAL_OAUTH_ENVIRONMENT="development", CAONA_APP_ENVIRONMENT="development",
                SYSTEM_ONBOARDING_ENABLED="false")
            envs["presto"].update(PRESTO_CAONA_ENABLED="true", PRESTO_CAONA_ORIGIN=origin["core"],
                PRESTO_CAONA_CALLBACK=callback, PRESTO_CAONA_CLIENT_SECRET=client_secret,
                PRESTO_COMMERCIAL_ENABLED="false", LABSMOBILE_ENABLED="false", TENANCY_ENABLED="true")
            quiet = {"stdout": subprocess.DEVNULL, "stderr": subprocess.DEVNULL}
            flags = subprocess.CREATE_NO_WINDOW if os.name == "nt" else 0
            def fixture(kind, mode, capture=False):
                result = subprocess.run([php, "-d", "display_errors=0", "-d", "log_errors=0",
                                         str(here / "oauth-fixture.php"), mode],
                    cwd=directory, env=envs[kind], stdout=subprocess.PIPE if capture else subprocess.DEVNULL,
                    stderr=subprocess.PIPE, creationflags=flags, timeout=180)
                if result.returncode:
                    marker = re.search(rb'fixture-error:([A-Za-z\\]+):([0-9]+):([A-Za-z0-9_.-]+)(?::([a-z_]+))?', result.stderr)
                    if marker:
                        print("Error de fixture sintético", *(part.decode() for part in marker.groups() if part))
                    raise RuntimeError("fixture")
                return result.stdout
            fixture("core", "crypto")
            stage = "migraciones SQLite sintéticas"
            fixture("core", "migrate")
            fixture("presto", "migrate")
            stage = "registro OAuth sintético"
            seed_output = fixture("core", "seed", True)
            match = re.search(rb'\{"client_id":"([0-9a-fA-F-]{36})"\}\s*$', seed_output)
            if not match:
                raise RuntimeError("seed output")
            client_id = match.group(1).decode("ascii")
            envs["presto"]["PRESTO_CAONA_CLIENT_ID"] = client_id
            tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
            tls.load_cert_chain(str(directory / "tls.crt"), str(directory / "tls.key"))
            for kind in roots:
                front, back = ports[kind]
                children.append(subprocess.Popen([php, "-d", "display_errors=0", "-d", "log_errors=0",
                    "-d", "curl.cainfo=" + str(directory / "tls.crt"),
                    "-d", "openssl.cafile=" + str(directory / "tls.crt"),
                    "-S", f"127.0.0.1:{back}", str(here / "oauth-router.php")],
                    cwd=directory, env=envs[kind], creationflags=flags, **quiet))
                resources.callback(stop_child, children[-1])
                for _ in range(100):
                    try:
                        with socket.create_connection(("127.0.0.1", back), timeout=0.1):
                            break
                    except OSError:
                        if children[-1].poll() is not None:
                            raise RuntimeError("server")
                        time.sleep(0.1)
                server = http.server.ThreadingHTTPServer(("127.0.0.1", front), Proxy)
                server.backend = back
                server.socket = tls.wrap_socket(server.socket, server_side=True)
                servers.append(server)
                threading.Thread(target=server.serve_forever, daemon=True).start()
                resources.callback(stop_server, server)
            jar = http.cookiejar.CookieJar()
            context = ssl.create_default_context(cafile=str(directory / "tls.crt"))
            opener = urllib.request.build_opener(urllib.request.ProxyHandler({}),
                urllib.request.HTTPCookieProcessor(jar), urllib.request.HTTPSHandler(context=context), NoRedirect)
            allowed = {urllib.parse.urlsplit(url).netloc for url in origin.values()}
            def request(url, form=None, inertia=False):
                parsed = urllib.parse.urlsplit(url)
                if parsed.scheme != "https" or parsed.netloc not in allowed:
                    raise RuntimeError("non-loopback")
                headers = {"Accept": "text/html, application/xhtml+xml"}
                data = None
                if form is not None:
                    data = urllib.parse.urlencode(form).encode()
                    headers["Content-Type"] = "application/x-www-form-urlencoded"
                    xsrf = [c.value for c in jar if c.name == "XSRF-TOKEN" and
                            (parsed.hostname == c.domain.lstrip(".") or
                             (parsed.hostname == "localhost" and c.domain == "localhost.local"))]
                    if xsrf:
                        headers["X-XSRF-TOKEN"] = urllib.parse.unquote(xsrf[-1])
                if inertia:
                    headers["X-Inertia"] = "true"
                try:
                    response = opener.open(urllib.request.Request(url, data=data, headers=headers), timeout=40)
                except urllib.error.HTTPError as error:
                    response = error
                with response:
                    if response.status >= 500:
                        for kind in roots:
                            diagnostic = directory / f"{kind}-failure.txt"
                            if diagnostic.exists():
                                print("Diagnóstico local", kind, diagnostic.read_text(encoding="ascii"))
                    return response.status, response.headers, response.read()
            def redirect(url):
                for _ in range(12):
                    status, headers, _ = request(url)
                    if status not in (301, 302, 303, 307, 308):
                        return url, status
                    url = urllib.parse.urljoin(url, headers["Location"])
                raise RuntimeError("redirect loop")
            stage = "redirección a Core"
            url, status = redirect(origin["presto"] + "/auth/caona/start/login")
            if status != 200 or "/identity/login" not in url:
                parsed = urllib.parse.urlsplit(url)
                known = ("/login", "/identity/login", "/oauth/authorize", "/auth/caona/start/login")
                print("Destino local", "Core" if parsed.netloc == urllib.parse.urlsplit(origin["core"]).netloc else "Presto",
                      parsed.path if parsed.path in known else "ruta no clasificada")
                raise RuntimeError(f"HTTP {status}")
            stage = "autenticación de usuario sintético"
            status, headers, _ = request(url, {"email": "presto-oauth@example.test", "password": password}, True)
            if status != 409 or not headers.get("X-Inertia-Location"):
                raise RuntimeError(f"HTTP {status}")
            stage = "intercambio PKCE y perfil"
            url, status = redirect(headers["X-Inertia-Location"])
            if status != 200 or "/auth/caona/complete" not in url:
                raise RuntimeError(f"HTTP {status}")
            stage = "creación explícita de usuario local"
            status, headers, _ = request(origin["presto"] + "/auth/caona/create", {"confirm": "1"})
            if status != 302 or "/carteras" not in headers.get("Location", ""):
                raise RuntimeError(f"HTTP {status}")
            stage = "sesión protegida y cierre"
            if request(origin["presto"] + "/carteras")[0] != 200:
                raise RuntimeError("protected")
            status, headers, _ = request(origin["presto"] + "/logout", {})
            if (status != 302 or "/auth/caona/signed-out" not in headers.get("Location", "")
                    or request(urllib.parse.urljoin(origin["presto"], headers["Location"]))[0] != 200
                    or request(origin["presto"] + "/carteras")[0] != 302):
                raise RuntimeError(f"HTTP {status}")
            print("OAuth real local con TLS, PKCE, perfil, alta explícita, sesión y logout verificados.")
    except Exception as error:
        # Never print exceptions that may contain callback URLs or credentials.
        detail = str(error) if type(error) is RuntimeError and str(error).startswith("HTTP ") else type(error).__name__
        sys.exit(f"Prueba OAuth detenida en {stage} ({detail}).")


if __name__ == "__main__":
    main()
