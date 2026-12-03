# Copyright (c) 2023-present Plane Software, Inc. and contributors.
# SPDX-License-Identifier: AGPL-3.0-only
"""Loopback-fixture SMTP endpoint. Hold the final DATA reply, then record one acknowledgement."""
from email.parser import BytesParser
from pathlib import Path
from socketserver import StreamRequestHandler, TCPServer
import time


class Delivery(StreamRequestHandler):
    def reply(self, status):
        self.wfile.write(status + b"\r\n")

    def handle(self):
        self.request.settimeout(20)
        self.reply(b"220 fixture")
        recipient = False
        for raw in self.rfile:
            cmd = raw.rstrip().upper()
            if cmd.startswith((b"EHLO ", b"HELO ")):
                self.reply(b"250 fixture")
            elif cmd.startswith(b"MAIL FROM:"):
                recipient = False
                self.reply(b"250 OK")
            elif cmd.startswith(b"RCPT TO:"):
                recipient = b"<AIO-RELEASE@EXAMPLE.TEST>" in cmd
                self.reply(b"250 OK" if recipient else b"550 Unknown fixture recipient")
            elif cmd == b"DATA" and recipient:
                self.reply(b"354 End with dot")
                message = bytearray()
                for line in self.rfile:
                    if line == b".\r\n":
                        break
                    message.extend(line)
                    if len(message) > 512_000:
                        raise ValueError("Unexpected fixture message size")
                parsed = BytesParser().parsebytes(message)
                assert parsed["To"] == "aio-release@example.test" and parsed["Subject"]
                Path("/tmp/data-in-progress").touch()
                time.sleep(9)
                with Path("/tmp/accepted").open("a") as receipts:
                    receipts.write("accepted\n")
                self.reply(b"250 Accepted")
            elif cmd == b"QUIT":
                self.reply(b"221 Bye")
                return
            else:
                self.reply(b"250 OK")


with TCPServer(("0.0.0.0", 2525), Delivery) as server:
    server.serve_forever()
