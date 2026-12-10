"""
IDDMask v1.3.0 — teste da interface web no browser (Playwright).

Requisitos: BD de teste com as contas ana@a.pt (admin, chave sk-ant-valid-…) e
bruno@b.pt, ambas com a palavra-passe PalavraPasse123; tests/e2e/fakes.py a correr;
a interface em BASE_URL.  Uso:
  IDDMASK_CONFIG=teste.ini FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_test.py
"""
import os, subprocess, sys, time, re, json, tempfile
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
S = tempfile.mkdtemp(prefix="iddmask_ui_")
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
FAKE_LOG = os.environ["FAKE_LOG"]
SHOTS = S + "/shots"
os.makedirs(SHOTS, exist_ok=True)
errors = []
results = []

def check(name, cond):
    results.append((name, bool(cond)))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)

def worker():
    subprocess.run(["php", ROOT + "/app/cli/iddmask.php", "worker", "--once"], env=ENV, capture_output=True)

# documentos com pastas
d = S + "/upA/Processo"
os.makedirs(d + "/Contratos/2026", exist_ok=True); os.makedirs(d + "/Faturas", exist_ok=True)
open(d + "/Contratos/2026/contrato.txt", "w").write(
    "CONTRATO DE PRESTAÇÃO DE SERVIÇOS\n\nEntre: Carlos Manuel Ribeiro, residente na Avenida da República, 120, 3.º Dto, "
    "3830-045 Ílhavo, NIF 123456789, telemóvel 912 345 678, e a sociedade Alfa Soluções, Lda., representada pela "
    "Dra. Ana Sofia Martins.\n\nCláusula 4.ª — O pagamento é feito por transferência para o IBAN "
    "PT50 0002 0123 1234 5678 9015 4, no prazo de 30 dias após a fatura.\n")
open(d + "/Faturas/fatura.txt", "w").write("Cliente: Carlos Manuel Ribeiro, NIF 123456789.\nValor: 1.230,00 EUR. Email: carlos.ribeiro@exemplo.pt\n")

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    ctx = b.new_context(viewport={"width": 1440, "height": 900})
    pg = ctx.new_page()
    pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    pg.on("pageerror", lambda e: errors.append(str(e)))

    pg.goto(BASE + "/")
    check("sem sessão vai para /login", pg.url.endswith("/login"))
    pg.fill("#email", "ana@a.pt"); pg.fill("#password", "errada-123456"); pg.click("button[type=submit]")
    check("palavra-passe errada recusada", "incorretos" in pg.content())
    pg.fill("#email", "ana@a.pt"); pg.fill("#password", "PalavraPasse123"); pg.click("button[type=submit]")
    check("login (sem a administração na área de trabalho)", "Projetos" in pg.content() and "/admin" not in pg.content())
    pg.screenshot(path=SHOTS + "/1_projetos.png", full_page=True)

    pg.goto(BASE + "/projects/new")   # v2.2.0: o formulário tem página própria

    pg.fill("#name", "Processo Silva vs. Alfa"); pg.fill("#instructions", "Analista jurídico. Responde em pt-PT.")
    pg.click("text=Criar projeto"); pg.wait_for_load_state()
    check("projeto criado", re.search(r"/p/\d+$", pg.url))
    pid = re.search(r"/p/(\d+)", pg.url).group(1)

    pg.set_input_files(".js-folder", d)
    pg.wait_for_url(re.compile(r".*/p/%s.*" % pid)); time.sleep(3)
    pg.wait_for_load_state()
    html = pg.content()
    check("upload da pasta com subpastas", "Contratos/2026" in html or "Processo/Contratos/2026" in html)
    worker(); pg.reload()
    check("documentos em revisão", "Em revisão" in pg.content())
    pg.screenshot(path=SHOTS + "/2_projeto.png", full_page=True)

    pg.click("tr:has-text('contrato.txt') >> text=Rever"); pg.wait_for_load_state()
    check("revisão mostra entidades reais", "Carlos Manuel Ribeiro" in pg.content() and "123456789" in pg.content())
    # desligar a 2.ª pessoa clicando no destaque, acrescentar termo manual
    pg.click("mark:has-text('Ana Sofia Martins')")
    check("clicar no destaque desmarca", not pg.is_checked(".ent:has-text('Ana Sofia Martins') input"))
    pg.fill("input[name='add_term[]']", "Alfa Soluções"); pg.select_option("select[name='add_type[]']", "ORGANIZACAO")
    pg.screenshot(path=SHOTS + "/3_revisao.png", full_page=True)
    pg.click("text=Confirmar e indexar"); pg.wait_for_load_state()
    check("revisão confirmada", "Revisão confirmada" in pg.content())
    pg.click("tr:has-text('fatura.txt') >> text=Rever"); pg.click("text=Confirmar e indexar"); pg.wait_for_load_state()
    worker(); pg.reload()
    check("documentos prontos", pg.content().count(">Pronto<") == 2)

    pg.click("text=Perguntar ao projeto"); pg.wait_for_load_state()
    pg.fill("#q", "Qual o prazo de pagamento acordado com o Carlos Manuel Ribeiro e qual o IBAN?")
    pg.click("button:has-text('Enviar')")
    pg.wait_for_url(re.compile(r".*/chat\?c=\d+"), timeout=60000)
    html = pg.content()
    check("resposta reidentificada na página", "PT50 0002 0123 1234 5678 9015 4" in html)
    check("painel mostra pergunta mascarada", "[PESSOA_1]" in html)
    check("fontes com nome do ficheiro", "contrato.txt" in html)
    pg.screenshot(path=SHOTS + "/4_conversa.png", full_page=True)
    pg.fill("#q", "E o NIF dele?"); pg.click("button:has-text('Enviar')"); time.sleep(2); pg.wait_for_load_state()
    check("seguimento na mesma conversa", pg.content().count('class="msg-u"') == 2)

    sent = [json.loads(l) for l in open(FAKE_LOG)]
    raw = json.dumps([x["body"] for x in sent], ensure_ascii=False)
    check("Ana Sofia Martins (desmarcada) seguiu em claro", "Ana Sofia Martins" in raw)
    check("termo manual Alfa Soluções mascarado", "Alfa Soluções" not in raw and "[ORGANIZACAO_1]" in raw)
    check("sem Ribeiro/NIF/IBAN nos pedidos", not any(w in raw for w in ["Ribeiro", "123456789", "PT50 0002"]))

    for path, name in [("/account", "5_conta"), ("/rules", "6_regras"), ("/admin", "7_admin"), ("/p/%s/settings" % pid, "8_definicoes")]:
        pg.goto(BASE + path); pg.screenshot(path=SHOTS + "/%s.png" % name, full_page=True)
    pg.goto(BASE + "/account/security"); check("página de acesso e segurança", "Chave própria ativa" in pg.content())

    # largura de telemóvel
    m = b.new_context(viewport={"width": 390, "height": 844}, storage_state=ctx.storage_state())
    mp = m.new_page(); mp.goto(BASE + "/p/" + pid); mp.screenshot(path=SHOTS + "/9_telemovel.png", full_page=True)
    sw = mp.evaluate("document.documentElement.scrollWidth")
    check("sem scroll horizontal no telemóvel (%s px)" % sw, sw <= 392)

    # isolamento: Bruno
    c2 = b.new_context(); p2 = c2.new_page()
    p2.goto(BASE + "/login"); p2.fill("#email", "bruno@b.pt"); p2.fill("#password", "PalavraPasse123"); p2.click("button[type=submit]")
    check("Bruno não vê projetos da Ana", "Processo Silva" not in p2.content())
    r = p2.goto(BASE + "/p/" + pid); check("Bruno /p/<id da Ana> = 404", r.status == 404)
    r = p2.goto(BASE + "/p/%s/chat" % pid); check("Bruno chat da Ana = 404", r.status == 404)
    r = p2.goto(BASE + "/d/1/download"); check("Bruno download da Ana = 404", r.status == 404)
    r = p2.goto(BASE + "/admin"); check("Bruno sem acesso à administração", r.status == 404)
    tok = p2.get_attribute("body", "data-csrf")
    resp = p2.request.post(BASE + "/p/%s/ask" % pid, form={"_csrf": tok, "question": "NIF?"}, headers={"Accept": "application/json"})
    check("Bruno pergunta ao projeto da Ana: recusado", "não encontrado" in resp.text())
    resp = p2.request.post(BASE + "/d/1/delete", form={"_csrf": tok}, headers={"Accept": "application/json"})
    check("Bruno apagar documento da Ana: recusado", resp.status == 404)
    resp = p2.request.post(BASE + "/p/%s/upload" % pid, multipart={"_csrf": tok, "file": {"name": "x.txt", "mimeType": "text/plain", "buffer": b"ola"}}, headers={"Accept": "application/json"})
    check("Bruno upload para projeto da Ana: recusado", resp.status in (400, 404) and "não encontrado" in resp.text())
    resp = p2.request.post(BASE + "/projects", form={"name": "x"}, max_redirects=0)
    check("POST sem CSRF recusado", resp.status == 303 and "/" in resp.headers.get("location", ""))

    b.close()

check("sem erros de JavaScript/CSP na consola (%d)" % len(errors), not errors)
for e in errors[:5]:
    print("     ", e)
print("\nResultado: %d ok, %d falhas (capturas em %s)" % (sum(1 for _, ok in results if ok), sum(1 for _, ok in results if not ok), SHOTS))
sys.exit(1 if any(not ok for _, ok in results) else 0)
