"""IDDMask v2.3.0 — servidores falsos para testes: Ollama (11434), API Anthropic (9911) e API compatível
com OpenAI (9912: OpenAI, Gemini, Mistral e servidor local).

Compatível com OpenAI (9912):
  GET  /v1/models                       200 se a chave tiver "valid" (ou sem chave: servidor local), senão 401
  POST /v1/chat/completions             responde com os marcadores recebidos; stream: true em SSE "data:" com usage no fim

Anthropic falsa:
  GET  /v1/models                       200 se a chave começar por sk-ant-valid, senão 401
  POST /v1/messages                     responde com os marcadores que recebeu; simula prompt cache (e stream: true)
  POST /v1/messages/batches             guarda o lote; GET devolve-o já terminado
  GET  /v1/messages/batches/<id>/results  JSONL com metadados extraídos (o 1.º pedido falha de propósito)
Todos os pedidos ficam registados (uma linha JSON por pedido) no ficheiro indicado.
"""
import hashlib, json, math, re, sys, threading, uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

LOG = sys.argv[1]
TOKEN_RE = re.compile(r"\[[A-Z]+(?:_[A-Z]+)*_\d+\]")


def vec(text):
    v = [0.0] * 1024
    for w in re.findall(r"\w+|\[[A-Z_]+_\d+\]", text.lower()):
        h = int(hashlib.md5(w.encode()).hexdigest(), 16)
        v[h % 1024] += 1.0
    n = math.sqrt(sum(x * x for x in v)) or 1.0
    return [x / n for x in v]


class Base(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def _j(self, code, obj, ctype="application/json"):
        b = obj if isinstance(obj, bytes) else json.dumps(obj).encode()
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Content-Length", str(len(b)))
        self.end_headers()
        self.wfile.write(b)


class Ollama(Base):
    def do_GET(self):
        self._j(200, {"models": [{"name": "bge-m3:latest"}, {"name": "qwen2.5:7b"}]})

    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        if self.path == "/api/chat":
            # modelo local falso: devolve o nome a seguir a "engenheiro" e "Padaria Central"
            text = body["messages"][-1]["content"]
            ents = [{"type": "PESSOA", "text": m.group(1)} for m in re.finditer(r"engenheiro (\w+ \w+)", text)]
            if "Padaria Central" in text:
                ents.append({"type": "EMPRESA", "text": "Padaria Central"})
            ents.append({"type": "PESSOA", "text": "inventado que não existe"})
            return self._j(200, {"message": {"role": "assistant", "content": json.dumps({"entities": ents})}})
        self._j(200, {"embeddings": [vec(t) for t in body["input"]]})


seen = set()
batches = {}


def text_of(params):
    return json.dumps(params, ensure_ascii=False)


def metadata_answer(doc_text):
    toks = sorted(set(TOKEN_RE.findall(doc_text)))
    pessoas = [t for t in toks if t.startswith("[PESSOA_")]
    return json.dumps({
        "tipo": "contrato" if "CONTRATO" in doc_text.upper() else "fatura",
        "resumo": "Documento de teste com " + (", ".join(pessoas) or "sem partes") + ".",
        "partes": pessoas,
        "datas": [{"descricao": "assinatura", "data": "2026-03-15"}],
        "prazos": [{"descricao": "pagamento", "data": "2027-01-31"}],
        "valores": [{"descricao": "preço", "valor": 1230.0, "moeda": "EUR"}],
    }, ensure_ascii=False)


class Anthropic(Base):
    def _key(self):
        return self.headers.get("x-api-key", "")

    def do_GET(self):
        k = self._key()
        if self.path.startswith("/v1/models"):
            ok = k.startswith("sk-ant-valid")
            return self._j(200 if ok else 401, {"data": []} if ok else {"error": {"message": "invalid x-api-key"}})
        m = re.match(r"^/v1/messages/batches/([\w-]+)(/results)?$", self.path)
        if m and m.group(1) in batches:
            b = batches[m.group(1)]
            if not m.group(2):
                return self._j(200, {"id": b["id"], "type": "message_batch", "processing_status": "ended",
                                     "results_url": f"http://127.0.0.1:9911/v1/messages/batches/{b['id']}/results"})
            lines = []
            for i, r in enumerate(b["requests"]):
                if i == 0 and len(b["requests"]) > 1:
                    lines.append({"custom_id": r["custom_id"], "result": {"type": "errored", "error": {"type": "error", "error": {"type": "api_error", "message": "falha simulada"}}}})
                    continue
                doc = r["params"]["messages"][0]["content"][0]["text"]
                lines.append({"custom_id": r["custom_id"], "result": {"type": "succeeded", "message": {
                    "id": "msg_b", "type": "message", "role": "assistant", "model": r["params"]["model"],
                    "content": [{"type": "text", "text": "```json\n" + metadata_answer(doc) + "\n```"}],
                    "usage": {"input_tokens": 1000, "output_tokens": 100, "cache_read_input_tokens": 50, "cache_creation_input_tokens": 0}}}})
            return self._j(200, "\n".join(json.dumps(x, ensure_ascii=False) for x in lines).encode(), "application/x-jsonl")
        self._j(404, {"error": {"message": "not found"}})

    def do_POST(self):
        k = self._key()
        raw = self.rfile.read(int(self.headers.get("Content-Length", 0) or 0))
        body = json.loads(raw) if raw else {}
        with open(LOG, "ab") as f:
            f.write(json.dumps({"key": k, "path": self.path, "body": body}).encode() + b"\n")
        if not k.startswith("sk-ant-"):
            return self._j(401, {"error": {"message": "invalid x-api-key"}})
        if self.path == "/v1/messages/batches":
            bid = "msgbatch_" + uuid.uuid4().hex[:12]
            batches[bid] = {"id": bid, "requests": body["requests"]}
            return self._j(200, {"id": bid, "type": "message_batch", "processing_status": "in_progress"})
        if re.match(r"^/v1/messages/batches/[\w-]+/cancel$", self.path):
            return self._j(200, {"processing_status": "canceling"})
        rawt = raw.decode()
        if "LENTO" in rawt:
            __import__("time").sleep(25)
        sys_txt = "".join(b["text"] for b in body.get("system", []))
        if sys_txt.startswith("Resume a conversa"):
            ans = "Resumo de teste: falou-se de " + ", ".join(sorted(set(TOKEN_RE.findall(rawt)))[:4]) + "."
        else:
            toks = sorted(set(TOKEN_RE.findall(rawt)))
            docs = sorted(set(re.findall(r"DOC_\d+", rawt)))
            ans = "Resposta de teste. Marcadores vistos: " + ", ".join(toks[:6]) + (f" (fonte {docs[0]}, p. 1)" if docs else "")
        n = len(sys_txt) // 4
        key = hashlib.sha256((k + body.get("model", "") + sys_txt).encode()).hexdigest()
        hit = key in seen
        seen.add(key)
        usage = {"input_tokens": 20, "output_tokens": 30,
                 "cache_read_input_tokens": n if hit else 0, "cache_creation_input_tokens": 0 if hit else n}
        if body.get("stream"):
            return self._stream(body["model"], ans, usage)
        self._j(200, {"id": "msg_test", "type": "message", "role": "assistant", "model": body["model"],
                      "content": [{"type": "text", "text": ans}], "stop_reason": "end_turn", "usage": usage})

    def _stream(self, model, ans, usage):
        """Resposta em SSE como a API real, em pedaços de 3 caracteres (corta os marcadores a meio)."""
        self.send_response(200)
        self.send_header("Content-Type", "text/event-stream")
        self.end_headers()

        def ev(name, data):
            self.wfile.write(f"event: {name}\ndata: {json.dumps(data)}\n\n".encode())
            self.wfile.flush()
        start = dict(usage, output_tokens=1)
        ev("message_start", {"type": "message_start", "message": {"id": "msg_test", "type": "message", "role": "assistant",
                             "model": model, "content": [], "stop_reason": None, "usage": start}})
        ev("content_block_start", {"type": "content_block_start", "index": 0, "content_block": {"type": "text", "text": ""}})
        ev("ping", {"type": "ping"})
        for i in range(0, len(ans), 3):
            ev("content_block_delta", {"type": "content_block_delta", "index": 0,
                                       "delta": {"type": "text_delta", "text": ans[i:i + 3]}})
            __import__("time").sleep(0.02)
        ev("content_block_stop", {"type": "content_block_stop", "index": 0})
        ev("message_delta", {"type": "message_delta", "delta": {"stop_reason": "end_turn"},
                             "usage": {"output_tokens": usage["output_tokens"]}})
        ev("message_stop", {"type": "message_stop"})


class OpenAICompat(Base):
    def _key(self):
        a = self.headers.get("authorization", "")
        return a[7:] if a.lower().startswith("bearer ") else ""

    def do_GET(self):
        k = self._key()
        if self.path.startswith("/v1/models"):
            ok = k == "" or "valid" in k
            return self._j(200 if ok else 401, {"data": [{"id": "gpt-teste"}]} if ok else {"error": {"message": "Incorrect API key"}})
        self._j(404, {"error": {"message": "not found"}})

    def do_POST(self):
        k = self._key()
        raw = self.rfile.read(int(self.headers.get("Content-Length", 0) or 0))
        body = json.loads(raw) if raw else {}
        with open(LOG, "ab") as f:
            f.write(json.dumps({"key": k, "path": "openai:" + self.path, "body": body}).encode() + b"\n")
        if k and "valid" not in k:
            return self._j(401, {"error": {"message": "Incorrect API key"}})
        if self.path != "/v1/chat/completions":
            return self._j(404, {"error": {"message": "not found"}})
        if body.get("model") == "nao-existe":
            return self._j(404, {"error": {"message": "The model does not exist"}})
        rawt = raw.decode()
        sys_txt = next((m["content"] for m in body["messages"] if m["role"] == "system"), "")
        toks = sorted(set(TOKEN_RE.findall(rawt)))
        if sys_txt.startswith("Resume a conversa"):
            ans = "Resumo de teste: falou-se de " + ", ".join(toks[:4]) + "."
        else:
            ans = "Resposta compatível. Marcadores vistos: " + ", ".join(toks[:6])
        usage = {"prompt_tokens": 120, "completion_tokens": 30, "total_tokens": 150, "prompt_tokens_details": {"cached_tokens": 100}}
        if body.get("stream"):
            self.send_response(200)
            self.send_header("Content-Type", "text/event-stream")
            self.end_headers()
            for i in range(0, len(ans), 3):
                ch = {"id": "c1", "object": "chat.completion.chunk", "model": body["model"],
                      "choices": [{"index": 0, "delta": {"content": ans[i:i + 3]}, "finish_reason": None}]}
                self.wfile.write(f"data: {json.dumps(ch)}\n\n".encode()); self.wfile.flush()
                __import__("time").sleep(0.02)
            last = {"id": "c1", "object": "chat.completion.chunk", "model": body["model"],
                    "choices": [{"index": 0, "delta": {}, "finish_reason": "stop"}]}
            self.wfile.write(f"data: {json.dumps(last)}\n\n".encode())
            if (body.get("stream_options") or {}).get("include_usage"):
                self.wfile.write(f"data: {json.dumps({'id': 'c1', 'choices': [], 'usage': usage})}\n\n".encode())
            self.wfile.write(b"data: [DONE]\n\n"); self.wfile.flush()
            return
        self._j(200, {"id": "c1", "object": "chat.completion", "model": body["model"],
                      "choices": [{"index": 0, "message": {"role": "assistant", "content": ans}, "finish_reason": "stop"}],
                      "usage": usage})


import base64, urllib.parse
oidc_codes = {}
oidc_next = {"email": "sso@empresa.pt"}


class OIDC(Base):
    """Fornecedor OpenID Connect falso (9913). /authorize?login_hint=<email> devolve logo o código."""
    def do_GET(self):
        u = urllib.parse.urlparse(self.path)
        q = dict(urllib.parse.parse_qsl(u.query))
        if u.path == "/.well-known/openid-configuration":
            return self._j(200, {"issuer": "http://127.0.0.1:9913", "authorization_endpoint": "http://127.0.0.1:9913/authorize",
                                 "token_endpoint": "http://127.0.0.1:9913/token"})
        if u.path == "/_next":          # o teste escolhe com que email o "fornecedor" vai responder
            oidc_next["email"] = q.get("email", "sso@empresa.pt")
            return self._j(200, {"ok": True})
        if u.path == "/authorize":
            code = uuid.uuid4().hex
            oidc_codes[code] = {"nonce": q.get("nonce"), "email": q.get("login_hint", oidc_next["email"]),
                                "challenge": q.get("code_challenge"), "client": q.get("client_id")}
            loc = q["redirect_uri"] + "?" + urllib.parse.urlencode({"code": code, "state": q.get("state", "")})
            self.send_response(302); self.send_header("Location", loc); self.end_headers(); return
        self._j(404, {"error": "not_found"})

    def do_POST(self):
        raw = self.rfile.read(int(self.headers.get("Content-Length", 0) or 0)).decode()
        f = dict(urllib.parse.parse_qsl(raw))
        c = oidc_codes.pop(f.get("code", ""), None)
        if not c or f.get("client_secret") != "segredo-teste":
            return self._j(400, {"error": "invalid_grant"})
        ch = base64.urlsafe_b64encode(hashlib.sha256(f.get("code_verifier", "").encode()).digest()).decode().rstrip("=")
        if ch != c["challenge"]:
            return self._j(400, {"error": "invalid_grant", "error_description": "PKCE"})
        b64 = lambda d: base64.urlsafe_b64encode(json.dumps(d).encode()).decode().rstrip("=")
        claims = {"iss": "http://127.0.0.1:9913", "aud": c["client"], "exp": int(__import__("time").time()) + 300,
                  "nonce": c["nonce"], "sub": "sub-" + c["email"], "email": c["email"], "email_verified": True, "name": "Pessoa SSO"}
        self._j(200, {"access_token": "at", "token_type": "Bearer", "id_token": b64({"alg": "RS256"}) + "." + b64(claims) + ".assinatura"})


for port, h in ((11434, Ollama), (9911, Anthropic), (9912, OpenAICompat), (9913, OIDC)):
    threading.Thread(target=ThreadingHTTPServer(("127.0.0.1", port), h).serve_forever, daemon=True).start()
print("fakes ok", flush=True)
threading.Event().wait()
