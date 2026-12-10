"""
IDDMask v2.4.0 — teste do modo API compatível com OpenAI (/v1/models, /v1/chat/completions).
Usa HTTP direto e, se estiver instalada, a biblioteca oficial "openai" (pip install openai).

Requisitos: BD de teste preparada como nos testes da interface (ana@a.pt com chave sk-ant-valid-…,
bruno@b.pt), fakes.py a correr, serviço NLP e o servidor web.
  IDDMASK_CONFIG=teste.ini FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 python3 tests/api/api_test.py
"""
import json, os, re, subprocess, sys, tempfile, time, urllib.request, urllib.error

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
FAKE_LOG = os.environ["FAKE_LOG"]
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
C = ["php", ROOT + "/app/cli/iddmask.php"]
results = []
REAL = ["Marta Sousa Pinto", "123456789"]


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


def php(code, *args):
    return subprocess.run(["php", "-r", 'require "%s/app/lib/bootstrap.php"; $a = IDDMask\\App::boot(); %s' % (ROOT, code), *args],
                          env=ENV, capture_output=True, text=True).stdout.strip()


def cli(*args):
    return subprocess.run(C + list(args), env=ENV, capture_output=True, text=True).stdout


def call(method, path, token=None, body=None, raw=False):
    req = urllib.request.Request(BASE + path, method=method, data=json.dumps(body).encode() if body is not None else None)
    req.add_header("Content-Type", "application/json")
    if token:
        req.add_header("Authorization", "Bearer " + token)
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            data = r.read().decode()
            return r.status, (data if raw else json.loads(data))
    except urllib.error.HTTPError as e:
        data = e.read().decode()
        return e.code, (data if raw else json.loads(data or "{}"))


tmp = tempfile.mkdtemp()
open(tmp + "/c.txt", "w").write("CONTRATO\nPrimeira outorgante: Marta Sousa Pinto, NIF 123456789.\n")
pid = re.search(r"\d+", cli("project:add", "ana@a.pt", "Projeto API", "--no-review")).group()
cli("doc:add", "ana@a.pt", pid, tmp + "/c.txt"); cli("worker", "--once")
uid = php('echo $a->db->value("SELECT id FROM users WHERE email = ?", ["ana@a.pt"]);')
token = php('echo (new IDDMask\\ApiTokens($a))->create($a->workspace((int) $argv[1]), (int) $argv[2], "teste");', uid, pid)
check("chave de acesso criada (idm_…)", token.startswith("idm_") and len(token) > 30)
php('$a->db->run("INSERT IGNORE INTO model_prices (model, provider, input_per_mtok, output_per_mtok, cache_write_mult, cache_write_1h_mult, cache_read_mult, batch_mult) VALUES (\'gpt-teste\', \'openai\', 2, 8, 1, 1, 0.25, 1)");')

s, r = call("GET", "/v1/models")
check("sem chave: 401 no formato OpenAI", s == 401 and r.get("error", {}).get("code") == "invalid_api_key")
s, r = call("GET", "/v1/models", "idm_falsa_xxxxxxxxxxxxxxxxxxxxxxxx")
check("chave falsa: 401", s == 401)
s, r = call("GET", "/v1/models", token)
ids = [m["id"] for m in r.get("data", [])]
check("modelos: auto, Anthropic e OpenAI", s == 200 and "auto" in ids and "claude-sonnet-5-5" in ids and "gpt-teste" in ids)

open(FAKE_LOG, "w").close()
s, r = call("POST", "/v1/chat/completions", token, {"model": "claude-sonnet-5-5", "messages": [
    {"role": "system", "content": "És um assistente."},
    {"role": "user", "content": "A Marta Sousa Pinto (NIF 123456789) assinou o contrato?"}]})
ans = r["choices"][0]["message"]["content"] if s == 200 else ""
check("resposta (sem streaming) com valores reais", s == 200 and "Marta Sousa Pinto" in ans and not re.search(r"\[[A-Z]+_\d+\]", ans))
check("resposta no formato OpenAI", r.get("object") == "chat.completion" and r["choices"][0]["finish_reason"] == "stop" and r["usage"]["total_tokens"] > 0)
log = open(FAKE_LOG).read()
check("nada de valores reais na IA", not any(v in log for v in REAL) and "PESSOA_" in log and "NIF_" in log)

s, raw = call("POST", "/v1/chat/completions", token, {"model": "claude-sonnet-5-5", "stream": True, "stream_options": {"include_usage": True},
                                                      "messages": [{"role": "user", "content": "Quem é a Marta Sousa Pinto?"}]}, raw=True)
chunks = [json.loads(l[6:]) for l in raw.splitlines() if l.startswith("data: {")]
text = "".join(c["choices"][0]["delta"].get("content", "") for c in chunks if c.get("choices"))
check("streaming: vários pedaços e [DONE]", s == 200 and len(chunks) > 5 and raw.strip().endswith("data: [DONE]"))
check("streaming: valores reais, sem marcadores", "Marta Sousa Pinto" in text and not re.search(r"\[[A-Z]", text))
check("streaming: uso no fim (include_usage)", any(c.get("usage") for c in chunks))

s, r = call("POST", "/v1/iddmask/mask", token, {"text": "A Marta Sousa Pinto paga com o NIF 123456789."})
check("extensão: mascarar sem enviar à IA", s == 200 and "[PESSOA_" in r["masked"] and "Marta" not in r["masked"] and "PESSOA" in r["types"])
s2, r2 = call("POST", "/v1/iddmask/unmask", token, {"text": r.get("masked", "")})
check("extensão: repor os valores reais", s2 == 200 and "Marta Sousa Pinto" in r2["text"] and "123456789" in r2["text"])
s, r = call("POST", "/v1/chat/completions", token, {"model": "modelo-inventado", "messages": [{"role": "user", "content": "Olá"}]})
check("modelo desconhecido: 404 model_not_found", s == 404 and r["error"]["code"] == "model_not_found")
s, r = call("POST", "/v1/chat/completions", token, {"messages": [{"role": "user", "content": [{"type": "image_url", "image_url": {"url": "x"}}]}]})
check("imagens recusadas (não passam pelo mascaramento)", s == 400 and "texto" in r["error"]["message"])
s, r = call("POST", "/v1/chat/completions", token, {"model": "gpt-teste", "messages": [{"role": "user", "content": "Olá Marta Sousa Pinto"}]})
check("modelo da OpenAI sem chave da OpenAI: erro claro", s == 400 and "OpenAI" in r["error"]["message"])

try:
    from openai import OpenAI
    cl = OpenAI(base_url=BASE + "/v1", api_key=token)
    out = cl.chat.completions.create(model="claude-sonnet-5-5", messages=[{"role": "user", "content": "A Marta Sousa Pinto tem NIF?"}])
    check("biblioteca openai: resposta", "Marta Sousa Pinto" in out.choices[0].message.content)
    st = cl.chat.completions.create(model="auto", stream=True, messages=[{"role": "user", "content": "Resuma o contrato da Marta Sousa Pinto"}])
    t = "".join((c.choices[0].delta.content or "") for c in st if c.choices)
    check("biblioteca openai: streaming", "Marta Sousa Pinto" in t)
    check("biblioteca openai: lista de modelos", "gpt-teste" in [m.id for m in cl.models.list()])
except ImportError:
    print("  (biblioteca openai não instalada: verificações ignoradas)")

php('$a->db->run("UPDATE projects SET policies = \'{\\"NIF\\":\\"block\\"}\' WHERE id = ?", [(int) $argv[1]]);', pid)
s, r = call("POST", "/v1/chat/completions", token, {"messages": [{"role": "user", "content": "O NIF 123456789 é de quem?"}]})
check("política bloquear: 400 policy_blocked", s == 400 and r["error"]["code"] == "policy_blocked")
php('$a->db->run("UPDATE projects SET policies = NULL WHERE id = ?", [(int) $argv[1]]);', pid)
n = php('echo $a->db->value("SELECT COUNT(*) FROM api_usage WHERE kind = \'api\'");')
check("consumo registado como API (%s pedidos)" % n, int(n or 0) >= 3)
check("auditoria api_request", int(php('echo $a->db->value("SELECT COUNT(*) FROM audit_log WHERE action = \'api_request\'");') or 0) >= 3)

cli("user:limit", "ana@a.pt", "0.000001")
s, r = call("POST", "/v1/chat/completions", token, {"model": "claude-sonnet-5-5", "messages": [{"role": "user", "content": "Pergunta acima do limite"}]})
check("limite de gasto aplica-se à API", s == 400 and "limite" in r["error"]["message"].lower())
cli("user:limit", "ana@a.pt", "off")

# isolamento: chave do Bruno num projeto da Ana partilhado e depois retirado
cli("project:share", "ana@a.pt", pid, "bruno@b.pt", "leitor")
buid = php('echo $a->db->value("SELECT id FROM users WHERE email = ?", ["bruno@b.pt"]);')
btoken = php('echo (new IDDMask\\ApiTokens($a))->create($a->workspace((int) $argv[1]), (int) $argv[2], "b");', buid, pid)
s, r = call("GET", "/v1/models", btoken)
check("Bruno (com acesso) usa a sua chave de acesso", s == 200)
cli("project:share", "ana@a.pt", pid, "bruno@b.pt", "--remove")
s, r = call("POST", "/v1/chat/completions", btoken, {"messages": [{"role": "user", "content": "Olá"}]})
check("sem acesso ao projeto: 403", s == 403)
ana_private = re.search(r"\d+", cli("project:add", "ana@a.pt", "Privado", "--no-review")).group()
out = php('try { (new IDDMask\\ApiTokens($a))->create($a->workspace((int) $argv[1]), (int) $argv[2], "x"); echo "CRIADA"; } catch (IDDMask\\NotFound $e) { echo "RECUSADA"; }', buid, ana_private)
check("não cria chave para projeto sem acesso", out == "RECUSADA")
tid = php('echo $a->db->value("SELECT id FROM api_tokens WHERE user_id = ? ORDER BY id LIMIT 1", [(int) $argv[1]]);', uid)
php('(new IDDMask\\ApiTokens($a))->revoke((int) $argv[1], (int) $argv[2]);', uid, tid)
s, r = call("GET", "/v1/models", token)
check("chave revogada: 401", s == 401)

print("\nResultado: %d ok, %d falhas" % (sum(results), results.count(False)))
sys.exit(0 if all(results) else 1)
