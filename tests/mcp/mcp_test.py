"""
IDDMask v2.8.0 — teste do servidor MCP (/mcp): HTTP direto (JSON-RPC) e, se estiver instalado,
o cliente oficial "mcp" de Python (pip install mcp) pelo transporte Streamable HTTP.

Requisitos iguais aos de tests/ui/ui_v15_test.py.
  IDDMASK_CONFIG=teste.ini BASE_URL=http://127.0.0.1:8080 python3 tests/mcp/mcp_test.py
"""
import asyncio, json, os, re, subprocess, sys, tempfile, urllib.request, urllib.error

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
results = []
REAL = ["Marta Sousa Pinto", "123456789", "912 345 678", "Marta"]


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


def php(code, *a):
    return subprocess.run(["php", "-r", 'require "%s/app/lib/bootstrap.php"; $a = IDDMask\\App::boot(); %s' % (ROOT, code), *a],
                          env=ENV, capture_output=True, text=True).stdout.strip()


def cli(*a):
    return subprocess.run(["php", ROOT + "/app/cli/iddmask.php", *a], env=ENV, capture_output=True, text=True).stdout


def rpc(body, token=None):
    req = urllib.request.Request(BASE + "/mcp", method="POST", data=json.dumps(body).encode(),
                                 headers={"Content-Type": "application/json", "Accept": "application/json, text/event-stream",
                                          **({"Authorization": "Bearer " + token} if token else {})})
    try:
        with urllib.request.urlopen(req, timeout=60) as r:
            t = r.read().decode()
            return r.status, (json.loads(t) if t else None)
    except urllib.error.HTTPError as e:
        t = e.read().decode()
        return e.code, (json.loads(t) if t else None)


tmp = tempfile.mkdtemp()
os.makedirs(tmp + "/Contratos")
open(tmp + "/Contratos/Contrato Marta Sousa Pinto.txt", "w").write(
    "CONTRATO DE ARRENDAMENTO\nSenhoria: Marta Sousa Pinto, NIF 123456789, telemóvel 912 345 678.\nRenda mensal de 750 euros, paga até ao dia 8.\n")
pid = re.search(r"\d+", cli("project:add", "ana@a.pt", "Projeto MCP", "--no-review")).group()
cli("doc:add", "ana@a.pt", pid, tmp + "/Contratos"); cli("worker", "--once")
uid = php('echo $a->db->value("SELECT id FROM users WHERE email = ?", ["ana@a.pt"]);')
token = php('echo (new IDDMask\\ApiTokens($a))->create($a->workspace((int) $argv[1]), (int) $argv[2], "mcp");', uid, pid)
did = php('echo $a->db->value("SELECT id FROM documents WHERE project_id = ?", [(int) $argv[1]]);', pid)

s, r = rpc({"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {}})
check("sem chave: 401", s == 401)
s, r = rpc({"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-06-18", "capabilities": {}, "clientInfo": {"name": "t", "version": "1"}}}, token)
check("initialize", s == 200 and r["result"]["serverInfo"]["name"] == "iddmask" and r["result"]["protocolVersion"] == "2025-06-18" and "tools" in r["result"]["capabilities"])
s, r = rpc({"jsonrpc": "2.0", "method": "notifications/initialized"}, token)
check("notificação: 202 sem corpo", s == 202 and r is None)
s, r = rpc({"jsonrpc": "2.0", "id": 2, "method": "tools/list"}, token)
names = [t["name"] for t in r["result"]["tools"]]
check("ferramentas", names == ["project_info", "list_documents", "search_documents", "read_document"])


def tool(name, args):
    s, r = rpc({"jsonrpc": "2.0", "id": 3, "method": "tools/call", "params": {"name": name, "arguments": args}}, token)
    return r["result"]["content"][0]["text"] if s == 200 and "result" in r else json.dumps(r)


t = tool("list_documents", {})
check("listar: DOC_n e nome do ficheiro mascarado (%s)" % t.splitlines()[-1], ("DOC_%s" % did) in t and "[PESSOA_" in t and not any(v in t for v in REAL))
t = tool("search_documents", {"query": "Qual é a renda e quem é a senhoria Marta Sousa Pinto?"})
check("pesquisar: excertos mascarados com DOC e página", ("[DOC_%s, p. 1]" % did) in t and "750 euros" in t and "[PESSOA_" in t and not any(v in t for v in REAL))
t = tool("read_document", {"document": "DOC_%s" % did})
check("ler: texto mascarado", "Renda mensal" in t and "[NIF_" in t and "[TELEFONE_" in t and not any(v in t for v in REAL))
t = tool("read_document", {"document": "DOC_99999"})
check("documento de outro projeto: erro", "não existe neste projeto" in t)
t = tool("project_info", {})
check("projeto", "Documentos prontos: 1" in t)
s, r = rpc({"jsonrpc": "2.0", "id": 9, "method": "resources/list"}, token)
check("método desconhecido: erro JSON-RPC", r["error"]["code"] == -32601)
php('$a->db->run("UPDATE projects SET policies = \'{\\"TELEFONE\\":\\"remove\\"}\' WHERE id = ?", [(int) $argv[1]]);', pid)
t = tool("read_document", {"document": str(did)})
check("política remover aplicada", "[REMOVIDO]" in t and "[TELEFONE_" not in t)
check("chamadas na auditoria", int(php('echo $a->db->value("SELECT COUNT(*) FROM audit_log WHERE action = \'mcp_call\'");') or 0) >= 5)

try:
    from mcp import ClientSession
    import mcp.client.streamable_http as sh

    async def official():
        if hasattr(sh, "streamablehttp_client"):          # SDK 1.x
            cm = sh.streamablehttp_client(BASE + "/mcp", headers={"Authorization": "Bearer " + token})
        else:                                             # SDK 2.x: cabeçalhos num cliente HTTP próprio
            try:
                import httpx2 as hx
            except ImportError:
                import httpx as hx
            cm = sh.streamable_http_client(BASE + "/mcp", http_client=hx.AsyncClient(headers={"Authorization": "Bearer " + token}, timeout=60),
                                           terminate_on_close=False)
        async with cm as streams:
            rd, wr = streams[0], streams[1]
            async with ClientSession(rd, wr) as sess:
                info = await sess.initialize()
                tools = await sess.list_tools()
                res = await sess.call_tool("search_documents", {"query": "renda mensal"})
                si = getattr(info, "server_info", None) or getattr(info, "serverInfo")   # 2.x usa snake_case
                return si.name, [t.name for t in tools.tools], res.content[0].text
    name, tl, txt = asyncio.run(official())
    check("cliente MCP oficial: initialize e tools/list", name == "iddmask" and "read_document" in tl)
    check("cliente MCP oficial: tools/call mascarado", "750 euros" in txt and not any(v in txt for v in REAL))
except ImportError:
    print("  (biblioteca mcp não instalada: verificações ignoradas)")

cli("project:share", "ana@a.pt", pid, "bruno@b.pt", "leitor")
buid = php('echo $a->db->value("SELECT id FROM users WHERE email = ?", ["bruno@b.pt"]);')
btok = php('echo (new IDDMask\\ApiTokens($a))->create($a->workspace((int) $argv[1]), (int) $argv[2], "b");', buid, pid)
cli("project:share", "ana@a.pt", pid, "bruno@b.pt", "--remove")
s, r = rpc({"jsonrpc": "2.0", "id": 1, "method": "tools/list"}, btok)
check("sem acesso ao projeto: 403", s == 403)

print("\nResultado: %d ok, %d falhas" % (sum(results), results.count(False)))
sys.exit(0 if all(results) else 1)
