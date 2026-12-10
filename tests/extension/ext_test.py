"""
IDDMask v2.7.0 — teste da extensão do browser carregada no Chromium (Playwright, contexto persistente).
Uma página falsa (http://127.0.0.1:8099) faz de caixa de pergunta de uma IA; o manifesto é copiado
e alargado a esse endereço e ao servidor de teste, para não haver pedidos de permissão.

Requisitos iguais aos de tests/ui/ui_v15_test.py.
  IDDMASK_CONFIG=teste.ini BASE_URL=http://127.0.0.1:8080 python3 tests/extension/ext_test.py
"""
import json, os, re, shutil, subprocess, sys, tempfile, threading, time
from http.server import SimpleHTTPRequestHandler, ThreadingHTTPServer
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ext_")
results = []


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


def php(code, *a):
    return subprocess.run(["php", "-r", 'require "%s/app/lib/bootstrap.php"; $a = IDDMask\\App::boot(); %s' % (ROOT, code), *a],
                          env=ENV, capture_output=True, text=True).stdout.strip()


def cli(*a):
    return subprocess.run(["php", ROOT + "/app/cli/iddmask.php", *a], env=ENV, capture_output=True, text=True).stdout


# projeto com um documento (para os marcadores conhecidos) e chave de acesso
open(TMP + "/c.txt", "w").write("CONTRATO\nPrimeira outorgante: Marta Sousa Pinto, NIF 123456789.\n")
pid = re.search(r"\d+", cli("project:add", "ana@a.pt", "Projeto extensão", "--no-review")).group()
cli("doc:add", "ana@a.pt", pid, TMP + "/c.txt"); cli("worker", "--once")
uid = php('echo $a->db->value("SELECT id FROM users WHERE email = ?", ["ana@a.pt"]);')
token = php('echo (new IDDMask\\ApiTokens($a))->create($a->workspace((int) $argv[1]), (int) $argv[2], "extensão");', uid, pid)

# página falsa de "IA"
site = TMP + "/site"; os.makedirs(site)
open(site + "/index.html", "w").write("""<!doctype html><html><body>
<textarea id="t" rows="4" cols="60"></textarea>
<div id="ce" contenteditable="true" style="border:1px solid #999;min-height:40px"></div>
<div class="resp" id="resp"></div></body></html>""")
srv = ThreadingHTTPServer(("127.0.0.1", 8099), lambda *a, **k: SimpleHTTPRequestHandler(*a, directory=site, **k))
threading.Thread(target=srv.serve_forever, daemon=True).start()

# cópia da extensão, alargada à página de teste
ext = TMP + "/ext"
shutil.copytree(ROOT + "/extension", ext)
m = json.load(open(ext + "/manifest.json"))
m["content_scripts"][0]["matches"].append("http://127.0.0.1:8099/*")
m["host_permissions"] = [BASE + "/*"]
json.dump(m, open(ext + "/manifest.json", "w"))

with sync_playwright() as p:
    ctx = p.chromium.launch_persistent_context(TMP + "/profile", headless=True, channel="chromium",
                                               args=["--disable-extensions-except=" + ext, "--load-extension=" + ext])
    sw = ctx.service_workers[0] if ctx.service_workers else ctx.wait_for_event("serviceworker", timeout=15000)
    check("extensão carregada (service worker)", "background.js" in sw.url)
    sw.evaluate("([s, t]) => chrome.storage.local.set({server: s, token: t, pasteMask: true})", [BASE, token])
    pg = ctx.new_page()
    pg.goto("http://127.0.0.1:8099/")
    pg.wait_for_selector(".iddmask-bar", timeout=10000)
    check("barra da extensão na página", pg.locator(".iddmask-bar button:has-text('Mascarar')").count() == 1)

    # colar numa textarea
    pg.focus("#t")
    pg.evaluate("""() => { const dt = new DataTransfer(); dt.setData('text/plain', 'A Marta Sousa Pinto tem o NIF 123456789?');
        document.getElementById('t').dispatchEvent(new ClipboardEvent('paste', {clipboardData: dt, bubbles: true, cancelable: true})); }""")
    pg.wait_for_function("document.getElementById('t').value.length > 0", timeout=15000)
    v = pg.input_value("#t")
    check("colar: entra mascarado (%s)" % v, "[PESSOA_1]" in v and "[NIF_1]" in v and "Marta" not in v and "123456789" not in v)

    # Ctrl+Shift+M num contenteditable
    pg.click("#ce")
    pg.keyboard.type("Ligar à Marta Sousa Pinto sobre o contrato.")
    pg.keyboard.press("Control+Shift+M")
    pg.wait_for_function("document.getElementById('ce').innerText.includes('[PESSOA_')", timeout=15000)
    t = pg.inner_text("#ce")
    check("atalho: caixa mascarada (%s)" % t.strip(), "[PESSOA_1]" in t and "Marta" not in t)

    # ver valores reais
    pg.evaluate("() => { document.getElementById('resp').textContent = 'Resposta: [PESSOA_1] tem o NIF [NIF_1]. Outro: [PESSOA_99].'; }")
    pg.click(".iddmask-bar button:has-text('Ver valores reais')")
    pg.wait_for_function("document.getElementById('resp').textContent.includes('Marta')", timeout=15000)
    r = pg.inner_text("#resp")
    check("ver valores reais: trocados só no ecrã", "Marta Sousa Pinto" in r and "123456789" in r and "[PESSOA_99]" in r)
    check("caixa de pergunta não é tocada ao revelar", "Marta" not in pg.input_value("#t"))
    pg.screenshot(path=TMP + "/pagina.png")

    # políticas: bloquear
    php('$a->db->run("UPDATE projects SET policies = \'{\\"NIF\\":\\"block\\"}\' WHERE id = ?", [(int) $argv[1]]);', pid)
    pg.fill("#t", "")
    pg.focus("#t")
    pg.evaluate("""() => { const dt = new DataTransfer(); dt.setData('text/plain', 'NIF 123456789');
        document.getElementById('t').dispatchEvent(new ClipboardEvent('paste', {clipboardData: dt, bubbles: true, cancelable: true})); }""")
    pg.wait_for_selector(".iddmask-toast.on[data-kind=error]", timeout=15000)
    check("política bloquear: nada inserido e aviso", pg.input_value("#t") == "" and "não permite" in pg.inner_text(".iddmask-toast"))

    # opções
    php('$a->db->run("UPDATE projects SET policies = NULL WHERE id = ?", [(int) $argv[1]]);', pid)
    op = ctx.new_page()
    op.goto(sw.url.replace("background.js", "options.html"))
    check("página de opções preenchida", op.input_value("#server") == BASE and op.input_value("#token") == token)
    op.click("#test")
    op.wait_for_selector("#msg.ok, #msg.err", timeout=15000)   # a página da extensão não permite eval (CSP)
    check("testar ligação", "Ligação certa" in op.inner_text("#msg"))
    op.screenshot(path=TMP + "/opcoes.png", full_page=True)
    ctx.close()

n = php('echo $a->db->value("SELECT COUNT(*) FROM audit_log WHERE action IN (\'api_mask\', \'api_unmask\')");')
check("pedidos da extensão na auditoria (%s)" % n, int(n or 0) >= 3)
srv.shutdown()
print("\nResultado: %d ok, %d falhas  (capturas em %s)" % (sum(results), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
