"""A mail server for test-ops.sh, on this machine only: it takes a mail over TLS from who signs in with the right name and
password, and writes it to a file. It sends nothing anywhere.

    smtp-sink.py <folder> <cert.pem> <key.pem> <user> <password>

<folder>/port says where it listens, <folder>/mail-1, mail-2, ... are the mails. While <folder>/down exists it takes none.
"""
import base64
import socketserver
import ssl
import sys
from pathlib import Path

FOLDER, CERT, KEY, USER, PASSWORD = Path(sys.argv[1]), sys.argv[2], sys.argv[3], sys.argv[4], sys.argv[5]
CONTEXT = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
CONTEXT.load_cert_chain(CERT, KEY)


class Mail(socketserver.StreamRequestHandler):
    def setup(self):
        self.request = CONTEXT.wrap_socket(self.request, server_side=True)
        super().setup()

    def say(self, line):
        self.wfile.write(line.encode() + b"\r\n")

    def handle(self):
        if (FOLDER / "down").exists():
            return self.say("421 not now")
        self.say("220 sink")
        known, envelope = False, []
        while line := self.rfile.readline().decode().rstrip("\r\n"):
            word = line.split(" ")[0].upper()
            if word == "EHLO":
                self.say("250-sink")
                self.say("250 AUTH PLAIN")
            elif word == "AUTH":
                given = line.split(" ")[2] if line.count(" ") > 1 else ""
                if not given:
                    self.say("334 ")
                    given = self.rfile.readline().decode().strip()
                # What stands before the first zero is optional: curl leaves it out, others write the name there too.
                known = base64.b64decode(given).decode().split("\0")[1:] == [USER, PASSWORD]
                self.say("235 ok" if known else "535 wrong name or password")
            elif word in ("MAIL", "RCPT"):
                envelope.append(line)
                self.say("250 ok" if known else "530 sign in first")
            elif word == "DATA":
                self.say("354 go on")
                text = b""
                while (part := self.rfile.readline()) != b".\r\n":
                    text += part[1:] if part.startswith(b"..") else part  # the sender doubles a dot that begins a line
                number = len(list(FOLDER.glob("mail-*"))) + 1
                (FOLDER / f"mail-{number}").write_bytes("\n".join(envelope).encode() + b"\n--\n" + text)
                envelope = []  # the next mail on this connection has a receiver of its own
                self.say("250 ok")
            elif word == "QUIT":
                return self.say("221 bye")
            else:
                self.say("250 ok")


class Server(socketserver.TCPServer):
    def handle_error(self, request, client_address):
        """A caller that does not trust the certificate hangs up: that is one of the tests."""


with Server(("127.0.0.1", 0), Mail) as server:
    (FOLDER / "port").write_text(str(server.server_address[1]))
    server.serve_forever()
