# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Run with CADDY_BIN pointing to the release Caddy binary."""

import contextlib
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.error
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from threading import Thread


PROXY = Path(__file__).resolve().parents[1]
CADDY = os.environ.get("CADDY_BIN", "caddy")


@contextlib.contextmanager
def upstream(name):
    class Handler(BaseHTTPRequestHandler):
        def do_GET(self):
            self.send_response(200)
            self.end_headers()
            self.wfile.write(name.encode())

        do_POST = do_GET

        def log_message(self, *args):
            pass

    server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
    thread = Thread(target=server.serve_forever, daemon=True)
    thread.start()
    try:
        yield f"127.0.0.1:{server.server_port}"
    finally:
        server.shutdown()
        server.server_close()
        thread.join()


def run_proxies(config, django):
    """Use a mock Django backend at the production network boundary."""
    if isinstance(config, dict):
        if config.get("dial") in {"api:8000", "localhost:3004"}:
            config["dial"] = django
        for value in config.values():
            run_proxies(value, django)
    elif isinstance(config, list):
        for value in config:
            run_proxies(value, django)


def request(origin, method, path):
    try:
        with urllib.request.urlopen(urllib.request.Request(origin + path, method=method), timeout=2) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, ""


class AdminAuthRoutes(unittest.TestCase):
    def test_deployed_route_ownership(self):
        with upstream("django") as django, upstream("laravel") as laravel:
            for caddyfile in [PROXY / "Caddyfile.ce", PROXY / "Caddyfile.aio.ce", PROXY / "Caddyfile.api-local",
                              PROXY.parent / "admin-svelte" / "Caddyfile.preview"]:
                for driver in ["django", "laravel"]:
                    with self.subTest(config=caddyfile.name, driver=driver):
                        self.check_routes(caddyfile, driver, django, laravel)

    def check_routes(self, caddyfile, driver, django, laravel):
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            port = sock.getsockname()[1]
        env = dict(os.environ, PLANE_ADMIN_AUTH_DRIVER=driver, PLANE_LARAVEL_URL="http://" + laravel,
                   PLANE_UPSTREAM=django, FILE_SIZE_LIMIT="5MB", BUCKET_NAME="uploads",
                   SITE_ADDRESS=f"http://127.0.0.1:{port}", PILOT_PORT=str(port))
        rendered = subprocess.check_output([CADDY, "adapt", "--config", str(caddyfile),
                                            "--adapter", "caddyfile"], env=env)
        config = json.loads(rendered)
        config["admin"] = {"disabled": True}
        for server in config["apps"]["http"]["servers"].values():
            server["listen"] = [f"127.0.0.1:{port}"]
        run_proxies(config, django)
        with tempfile.TemporaryDirectory() as temp:
            path = Path(temp) / "test.json"
            path.write_text(json.dumps(config))
            with subprocess.Popen([CADDY, "run", "--config", str(path)], cwd=temp,
                                  env=dict(env, HOME=temp, XDG_DATA_HOME=temp, XDG_CONFIG_HOME=temp),
                                  stdout=subprocess.DEVNULL, stderr=subprocess.PIPE) as process:
                try:
                    origin = f"http://127.0.0.1:{port}"
                    for _ in range(100):
                        if process.poll() is not None:
                            self.fail(process.stderr.read().decode())
                        try:
                            request(origin, "GET", "/api/instances/")
                            break
                        except urllib.error.URLError:
                            time.sleep(0.03)
                    for method, endpoint in [("GET", "csrf"), ("POST", "sign-in"), ("POST", "sign-out")]:
                        self.assertEqual(request(origin, method, "/api/instances/admins/" + endpoint + "/"),
                                         (200, driver))
                    for method, path in [("GET", "/api/instances/"), ("GET", "/api/instances/admins/me/"),
                                         ("POST", "/api/instances/admins/sign-up/"), ("GET", "/auth/get-csrf-token/")]:
                        self.assertEqual(request(origin, method, path), (200, "django"))
                    for endpoint in ["admin-session", "member-session", "mail"]:
                        self.assertEqual(request(origin, "POST", "/internal/auth/" + endpoint)[0], 404)
                finally:
                    process.terminate()


if __name__ == "__main__":
    unittest.main()
