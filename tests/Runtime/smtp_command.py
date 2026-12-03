# Copyright (c) 2023-present Plane Software, Inc. and contributors
# SPDX-License-Identifier: AGPL-3.0-only
# See the LICENSE file for details.

"""Send an operator test message over certificate-verified STARTTLS to a temporary local Mailpit."""
from contextlib import ExitStack
import os
from pathlib import Path
import subprocess
import tempfile

from serve_acceptance import PHP, ROOT, free_port, get, process, until


def main():
    with tempfile.TemporaryDirectory(prefix="plane-operator-mail-") as folder, ExitStack() as stack:
        root = Path(folder)
        smtp, http = free_port(), free_port()
        cert, key = root / "smtp.pem", root / "smtp.key"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1", "-keyout", str(key),
                        "-out", str(cert), "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1,DNS:localhost"],
                       check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        log = stack.enter_context((root / "services.log").open("ab"))
        stack.enter_context(process(["mailpit", "--listen", f"127.0.0.1:{http}", "--smtp", f"127.0.0.1:{smtp}",
                                     "--smtp-tls-cert", str(cert), "--smtp-tls-key", str(key), "--smtp-require-starttls"], stdout=log, stderr=log))
        inbox = f"http://127.0.0.1:{http}/api/v1/messages"
        until(lambda: get(inbox) is not None)
        env = {**os.environ, "APP_ENV":"testing", "PLANE_RUNTIME":"native", "DB_CONNECTION":"sqlite",
               "DB_URL":"", "DB_DATABASE":str(root/"domain.sqlite"), "PLANE_STORAGE_PATH":str(root/"plane"),
               "SKIP_ENV_VAR":"0", "EMAIL_HOST":"127.0.0.1", "EMAIL_PORT":str(smtp), "EMAIL_USE_TLS":"1", "EMAIL_USE_SSL":"0",
               "EMAIL_FROM":"Plane <operations@example.test>"}
        recipient = "operator-check@example.test"
        command = [PHP, "-d", f"openssl.cafile={cert}", "artisan", "plane:test-email", recipient]
        subprocess.run(command,cwd=ROOT,env=env,check=True)
        msg = until(lambda: next((m for m in get(inbox)["messages"] if m["Subject"]=="Email Notification from Plane"),None))
        assert [to["Address"] for to in msg["To"]] == [recipient]
        assert msg["From"]["Address"] == "operations@example.test"
        assert subprocess.run(command[:2] + ["openssl.cafile=/dev/null"] + command[3:], cwd=ROOT, env=env, capture_output=True).returncode != 0
        assert get(inbox)["total"] == 1
        print("PASS: CLI SMTP sender, recipient and certificate-verified STARTTLS. An untrusted certificate delivered no mail.")


if __name__ == "__main__":
    main()
