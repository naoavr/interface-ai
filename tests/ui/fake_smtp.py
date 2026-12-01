"""
IDDMask v1.6.0 — servidor SMTP falso para os testes (sem TLS).
Aceita EHLO, AUTH PLAIN/LOGIN, MAIL, RCPT, DATA e QUIT e grava cada mensagem
(já descodificada) numa linha JSON do ficheiro indicado.

  python3 tests/ui/fake_smtp.py /tmp/mails.jsonl [porta=2525]
"""
import base64, email, email.header, json, socketserver, sys

OUT = sys.argv[1]
PORT = int(sys.argv[2]) if len(sys.argv) > 2 else 2525


class H(socketserver.StreamRequestHandler):
    def send(self, s):
        self.wfile.write((s + "\r\n").encode())

    def handle(self):
        self.send("220 fake ESMTP")
        mail_from, rcpt, auth = None, [], None
        while True:
            line = self.rfile.readline()
            if not line:
                return
            cmd = line.decode("utf-8", "replace").strip()
            up = cmd.upper()
            if up.startswith("EHLO") or up.startswith("HELO"):
                self.wfile.write(b"250-fake\r\n250-AUTH PLAIN LOGIN\r\n250 8BITMIME\r\n")
            elif up.startswith("AUTH PLAIN"):
                auth = base64.b64decode(cmd.split()[2]).split(b"\0")[1].decode()
                self.send("235 ok")
            elif up == "AUTH LOGIN":
                self.send("334 VXNlcm5hbWU6")
                auth = base64.b64decode(self.rfile.readline().strip()).decode()
                self.send("334 UGFzc3dvcmQ6")
                self.rfile.readline()
                self.send("235 ok")
            elif up.startswith("MAIL FROM"):
                mail_from = cmd[10:].strip("<> ")
                self.send("250 ok")
            elif up.startswith("RCPT TO"):
                rcpt.append(cmd[8:].strip("<> "))
                self.send("250 ok")
            elif up == "DATA":
                self.send("354 go")
                raw = b""
                while True:
                    l = self.rfile.readline()
                    if l in (b".\r\n", b".\n", b""):
                        break
                    raw += l
                msg = email.message_from_bytes(raw)
                body = msg.get_payload(decode=True).decode("utf-8", "replace")
                subj = str(email.header.make_header(email.header.decode_header(msg["Subject"])))
                with open(OUT, "a") as f:
                    f.write(json.dumps({"from": mail_from, "to": rcpt, "auth": auth, "subject": subj, "body": body},
                                       ensure_ascii=False) + "\n")
                self.send("250 queued")
            elif up == "QUIT":
                self.send("221 bye")
                return
            else:
                self.send("250 ok")


socketserver.ThreadingTCPServer.allow_reuse_address = True
with socketserver.ThreadingTCPServer(("127.0.0.1", PORT), H) as s:
    s.serve_forever()
