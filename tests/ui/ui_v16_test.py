"""
IDDMask v1.6.0 — teste no browser das funcionalidades da v1.6.0:
recuperação da palavra-passe por email (e fim das sessões antigas), perguntas
sobre documentos selecionados, reprocessar o projeto e isolamento.

Requisitos iguais aos de tests/ui/ui_v15_test.py, mais:
  - tests/ui/fake_smtp.py a correr (porta 2525), a gravar em MAIL_LOG
  - no app.ini de teste:
      [web]  base_url = http://127.0.0.1:8080
      [mail] host = 127.0.0.1 · port = 2525 · encryption = none · user = teste · pass = x · from = iddmask@teste.pt
  IDDMASK_CONFIG=teste.ini FAKE_LOG=/tmp/anthropic.log MAIL_LOG=/tmp/mails.jsonl BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v16_test.py
"""
import json, os, re, subprocess, sys, tempfile, time
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
FAKE_LOG = os.environ["FAKE_LOG"]
MAIL_LOG = os.environ["MAIL_LOG"]
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ui16_")
results = []
errors = []


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


def worker():
    subprocess.run(["php", ROOT + "/app/cli/iddmask.php", "worker", "--once"], env=ENV, capture_output=True)


def mails():
    if not os.path.exists(MAIL_LOG):
        return []
    return [json.loads(l) for l in open(MAIL_LOG) if l.strip()]


def login(pg, email, pw="PalavraPasse123"):
    pg.goto(BASE + "/login")
    pg.fill("#email", email)
    pg.fill("#password", pw)
    pg.click("button[type=submit]")


open(TMP + "/girassol.txt", "w").write("Relatório Girassol. Responsável: Marta Sousa Pinto, NIF 123456789.\n")
open(TMP + "/zeppelin.txt", "w").write("Relatório Zeppelin. Responsável: Paulo Jorge Neves, telemóvel 912 345 678.\n")

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    track = lambda pg: pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)

    # ---------------- recuperação da palavra-passe
    old = b.new_context()
    po = old.new_page(); track(po)
    login(po, "bruno@b.pt")
    check("Bruno entra (sessão antiga)", "Projetos" in po.content())

    ctx = b.new_context(viewport={"width": 1440, "height": 900})
    pg = ctx.new_page(); track(pg)
    pg.goto(BASE + "/login")
    check("ligação «Esqueci-me da palavra-passe»", pg.locator("a[href='/forgot']").count() == 1)
    n0 = len(mails())
    pg.click("a[href='/forgot']")
    pg.fill("#email", "ninguem@nada.pt")
    pg.click("button[type=submit]")
    msg_unknown = pg.inner_text(".flash") if pg.locator(".flash").count() else ""
    check("email desconhecido: resposta genérica e sem envio", "Se o email corresponder" in msg_unknown and len(mails()) == n0)
    pg.goto(BASE + "/forgot")
    pg.fill("#email", "bruno@b.pt")
    pg.click("button[type=submit]")
    msg_known = pg.inner_text(".flash") if pg.locator(".flash").count() else ""
    check("email existente: a MESMA resposta", msg_known == msg_unknown)
    time.sleep(0.5)
    m = mails()[n0:] if len(mails()) > n0 else []
    check("email enviado ao Bruno", len(m) == 1 and m[0]["to"] == ["bruno@b.pt"] and m[0]["auth"] == "teste")
    link = re.search(r"https?://\S+/reset\?t=[A-Za-z0-9_-]+", m[0]["body"]).group(0) if m else ""
    check("ligação usa o base_url configurado", link.startswith(BASE + "/reset?t="))
    pg.screenshot(path=TMP + "/esqueci.png", full_page=True)

    pg.goto(link)
    check("formulário da palavra-passe nova", pg.locator("#new").count() == 1)
    pg.fill("#new", "curta")
    pg.fill("#confirm", "curta")
    pg.evaluate("document.querySelectorAll('input[minlength]').forEach(i => i.removeAttribute('minlength'))")
    pg.click("button[type=submit]")
    check("palavra-passe curta recusada (e a ligação continua válida)", "pelo menos 10" in pg.content() and pg.locator("#new").count() == 1)
    pg.fill("#new", "NovaPalavra2026")
    pg.fill("#confirm", "NovaPalavra2026")
    pg.click("button[type=submit]")
    check("palavra-passe definida", "Já pode entrar" in pg.content())
    pg.screenshot(path=TMP + "/reposta.png", full_page=True)
    pg.goto(link)
    check("ligação não serve duas vezes", "inválida, já foi usada ou expirou" in pg.content())
    po.goto(BASE + "/")
    check("sessão antiga do Bruno terminou", po.url.endswith("/login"))
    login(pg, "bruno@b.pt")
    check("palavra-passe antiga deixou de servir", "incorretos" in pg.content())
    login(pg, "bruno@b.pt", "NovaPalavra2026")
    check("entra com a palavra-passe nova", "Projetos" in pg.content())
    bruno = pg

    # ---------------- perguntas sobre documentos selecionados
    actx = b.new_context(viewport={"width": 1440, "height": 900})
    pa = actx.new_page(); track(pa)
    pa.on("dialog", lambda d: d.accept())
    login(pa, "ana@a.pt")
    pa.goto(BASE + "/projects/new")   # v2.2.0: o formulário tem página própria
    pa.fill("#name", "Projeto seleção")
    pa.uncheck("input[name=review_required]")
    pa.click("text=Criar projeto")
    pid = re.search(r"/p/(\d+)", pa.url).group(1)
    pa.set_input_files(".js-files", [TMP + "/girassol.txt", TMP + "/zeppelin.txt"])
    time.sleep(3)
    worker()
    pa.goto(BASE + "/p/" + pid)
    check("botão desligado sem seleção", pa.is_disabled(".js-selask"))
    row = pa.locator("tr", has_text="girassol.txt")
    row.locator(".js-sel").check()
    check("botão ativo com seleção", not pa.is_disabled(".js-selask") and "1 documento" in pa.inner_text(".js-selcount"))
    pa.screenshot(path=TMP + "/selecao.png", full_page=True)
    pa.click(".js-selask")
    pa.wait_for_load_state()
    check("conversa com o documento escolhido", "girassol.txt" in pa.content() and pa.locator("input[name='document_ids[]']").count() == 1)
    pa.fill("#q", "Quem é o responsável?")
    pa.click("button:has-text('Enviar')")
    pa.wait_for_url(re.compile(r"chat\?c=\d+"))
    body = json.dumps([json.loads(l) for l in open(FAKE_LOG)][-1]["body"], ensure_ascii=False)
    check("só o documento escolhido seguiu para a IA", "Girassol" in body and "Zeppelin" not in body)
    check("âmbito mostrado na conversa", "Âmbito: girassol.txt" in pa.content())
    pa.screenshot(path=TMP + "/conversa_docs.png", full_page=True)
    r = bruno.request.get(BASE + "/p/%s/chat?docs=1,2" % pid)
    check("Bruno sem acesso à conversa do projeto da Ana", r.status == 404)

    # ---------------- reprocessar
    pa.goto(BASE + "/p/%s/settings" % pid)
    pa.click("button:has-text('Reprocessar documentos')")
    pa.wait_for_load_state()
    check("reprocessamento na fila", "2 documento(s) na fila" in pa.content())
    worker()
    pa.goto(BASE + "/p/" + pid)
    check("documentos prontos depois de reprocessar", pa.locator(".js-status[data-status=ready]").count() == 2)
    btok = bruno.get_attribute("body", "data-csrf")
    r = bruno.request.post(BASE + "/p/%s/reprocess" % pid, form={"_csrf": btok}, headers={"Accept": "application/json"})
    check("Bruno não reprocessa o projeto da Ana", r.status == 404)
    b.close()

check("sem erros de JavaScript/CSP (%d)" % len(errors), not errors)
for e in errors[:5]:
    print("     ", e)
print("\nResultado: %d ok, %d falhas (capturas em %s)" % (results.count(True), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
