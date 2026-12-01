"""IDDMask v1.2.0 — servidores falsos para testes: Ollama (11434) e API Anthropic (9911)."""
import hashlib, json, math, re, sys, threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

LOG = sys.argv[1]

def vec(text):
    v = [0.0]*1024
    for w in re.findall(r"\w+|\[[A-Z_]+_\d+\]", text.lower()):
        h = int(hashlib.md5(w.encode()).hexdigest(), 16)
        v[h % 1024] += 1.0
    n = math.sqrt(sum(x*x for x in v)) or 1.0
    return [x/n for x in v]

class Ollama(BaseHTTPRequestHandler):
    def log_message(self,*a): pass
    def _j(self, code, obj):
        b=json.dumps(obj).encode(); self.send_response(code); self.send_header("Content-Type","application/json"); self.send_header("Content-Length",str(len(b))); self.end_headers(); self.wfile.write(b)
    def do_GET(self):
        self._j(200, {"models":[{"name":"bge-m3:latest"}]})
    def do_POST(self):
        body=json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        self._j(200, {"embeddings":[vec(t) for t in body["input"]]})

seen=set()
class Anthropic(BaseHTTPRequestHandler):
    def log_message(self,*a): pass
    def _j(self, code, obj):
        b=json.dumps(obj).encode(); self.send_response(code); self.send_header("Content-Type","application/json"); self.send_header("Content-Length",str(len(b))); self.end_headers(); self.wfile.write(b)
    def do_GET(self):
        k=self.headers.get("x-api-key","")
        self._j(200 if k.startswith("sk-ant-valid") else 401, {"data":[]} if k.startswith("sk-ant-valid") else {"error":{"message":"invalid x-api-key"}})
    def do_POST(self):
        k=self.headers.get("x-api-key","")
        raw=self.rfile.read(int(self.headers["Content-Length"]))
        with open(LOG,"ab") as f: f.write(json.dumps({"key":k,"body":json.loads(raw)}).encode()+b"\n")
        if not k.startswith("sk-ant-"):
            return self._j(401, {"error":{"message":"invalid x-api-key"}})
        body=json.loads(raw)
        sys_txt="".join(b["text"] for b in body["system"])
        toks=sorted(set(re.findall(r"\[[A-Z_]+_\d+\]", raw.decode())))
        docs=sorted(set(re.findall(r"DOC_\d+", raw.decode())))
        ans="Resposta de teste. Marcadores vistos: " + ", ".join(toks[:6]) + (f" (fonte {docs[0]}, p. 1)" if docs else "")
        n=len(sys_txt)//4
        key=hashlib.sha256((k+sys_txt).encode()).hexdigest()
        hit = key in seen; seen.add(key)
        usage={"input_tokens":20,"output_tokens":30,
               "cache_read_input_tokens": n if hit else 0,
               "cache_creation_input_tokens": 0 if hit else n}
        self._j(200, {"id":"msg_test","type":"message","role":"assistant","model":body["model"],
                      "content":[{"type":"text","text":ans}],"stop_reason":"end_turn","usage":usage})

for port,h in ((11434,Ollama),(9911,Anthropic)):
    threading.Thread(target=ThreadingHTTPServer(("127.0.0.1",port),h).serve_forever,daemon=True).start()
print("fakes ok", flush=True)
threading.Event().wait()
