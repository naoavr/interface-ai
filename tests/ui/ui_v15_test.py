"""
IDDMask v1.5.0 — teste no browser das funcionalidades da v1.5.0:
análise em massa e metadados, preços dos modelos, 2FA (TOTP + códigos de
recuperação, anti-repetição) e página de cópias de segurança.

Requisitos iguais aos de tests/ui/ui_test.py (BD de teste com ana@a.pt admin com
chave sk-ant-valid-… e bruno@b.pt, palavra-passe PalavraPasse123; fakes.py a correr;
[app] batch_poll_delay = 0 no app.ini de teste).
  IDDMASK_CONFIG=teste.ini FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v15_test.py
"""
import base64, hashlib, hmac, os, re, struct, subprocess, sys, tempfile, time
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ui15_")
results = []
errors = []


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


def worker():
    subprocess.run(["php", ROOT + "/app/cli/iddmask.php", "worker", "--once"], env=ENV, capture_output=True)


def totp(secret, step=None):
    key = base64.b32decode(secret + "=" * (-len(secret) % 8))
    step = int(time.time() // 30) if step is None else step
    h = hmac.new(key, struct.pack(">Q", step), hashlib.sha1).digest()
    o = h[19] & 15
    return "%06d" % ((struct.unpack(">I", h[o:o + 4])[0] & 0x7FFFFFFF) % 1000000)


def login(pg, email, pw="PalavraPasse123"):
    pg.goto(BASE + "/login")
    pg.fill("#email", email)
    pg.fill("#password", pw)
    pg.click("button[type=submit]")


os.makedirs(TMP + "/Contratos", exist_ok=True)
open(TMP + "/Contratos/contrato.txt", "w").write(
    "CONTRATO\nEntre: Carlos Manuel Ribeiro, NIF 123456789.\nPagamento por transferência para o IBAN PT50 0002 0123 1234 5678 9015 4.\n")
open(TMP + "/Contratos/fatura.txt", "w").write("Fatura. Cliente: Carlos Manuel Ribeiro, NIF 123456789. Total 1.230,00 EUR.\n")

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    ctx = b.new_context(viewport={"width": 1440, "height": 900})
    pg = ctx.new_page()
    pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    pg.on("dialog", lambda d: d.accept())
    login(pg, "ana@a.pt")

    # ---------------- projeto sem revisão + análise em massa
    pg.goto(BASE + "/projects/new")   # v2.2.0: o formulário tem página própria
    pg.fill("#name", "Projeto análise")
    pg.uncheck("input[name=review_required]")
    pg.click("text=Criar projeto")
    pid = re.search(r"/p/(\d+)", pg.url).group(1)
    pg.set_input_files(".js-folder", TMP + "/Contratos")
    time.sleep(3)
    worker()
    pg.goto(BASE + "/p/%s/analysis" % pid)
    check("página de análise", "Nova análise em massa" in pg.content())
    pg.click("button:has-text('Enviar análise')")
    pg.wait_for_load_state()
    check("análise enviada", "Análise enviada" in pg.content())
    worker()
    pg.goto(BASE + "/p/%s/analysis" % pid)
    html = pg.content()
    check("lote concluído", "Concluído" in html)
    check("metadados com valores reais", "Carlos Manuel Ribeiro" in html and "1 230,00" in html)
    pg.fill("#de", "2027-01-01")
    pg.click("button:has-text('Filtrar')")
    check("filtro por prazo", "1 documento(s)" in pg.content())
    pg.screenshot(path=TMP + "/analise.png", full_page=True)

    # ---------------- preços
    pg.goto(BASE + "/admin/prices")
    check("preços pré-carregados", "claude-sonnet-5-5" in pg.content())
    pg.fill("input[name='p[claude-sonnet-5-5][in]']", "2.5")
    pg.fill("input[name=new_model]", "claude-teste-1")
    pg.fill("input[name=new_in]", "1")
    pg.click("button:has-text('Guardar preços')")
    pg.wait_for_load_state()
    check("preço editado e modelo novo", "Preços guardados" in pg.content() and "claude-teste-1" in pg.content()
          and pg.input_value("input[name='p[claude-sonnet-5-5][in]']") == "2.5")
    pg.screenshot(path=TMP + "/precos.png", full_page=True)

    # ---------------- cópias de segurança (página)
    r = pg.goto(BASE + "/admin/backups")
    check("página de cópias", r.status == 200 and "Cópias de segurança" in pg.content())

    # ---------------- 2FA
    pg.goto(BASE + "/account/security")
    pg.click("a:has-text('Ativar')")
    pg.wait_for_selector(".js-qr svg")
    check("QR gerado localmente", pg.locator(".js-qr svg").count() == 1)
    secret = pg.inner_text(".masked.center").replace(" ", "")
    pg.screenshot(path=TMP + "/2fa.png", full_page=True)
    pg.fill("#code", "000000")
    pg.click("button:has-text('Ativar')")
    check("código errado recusado", "Código inválido" in pg.content())
    secret2 = pg.inner_text(".masked.center").replace(" ", "")
    check("segredo mantém-se durante a configuração", secret == secret2)
    enable_step = int(time.time() // 30)
    pg.fill("#code", totp(secret, enable_step))
    pg.click("button:has-text('Ativar')")
    codes = [c.inner_text() for c in pg.locator(".codes span").all()]
    check("10 códigos de recuperação", len(codes) == 10)

    ctx2 = b.new_context()
    p2 = ctx2.new_page()
    p2.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    login(p2, "ana@a.pt")
    check("login pede o 2.º passo", p2.url.endswith("/login/2fa"))
    r = p2.goto(BASE + "/")
    check("sem o código não entra", p2.url.endswith("/login"))
    while int(time.time() // 30) <= enable_step:   # o código usado na ativação já não pode servir
        time.sleep(1)
    login(p2, "ana@a.pt")
    used = totp(secret)
    p2.fill("#code", used)
    p2.click("button[type=submit]")
    check("código válido entra", "Projetos" in p2.content() and not p2.url.endswith("/login/2fa"))
    ctx3 = b.new_context()
    p3 = ctx3.new_page()
    login(p3, "ana@a.pt")
    p3.fill("#code", used)
    p3.click("button[type=submit]")
    check("o mesmo código não serve duas vezes", "Código inválido" in p3.content())
    p3.fill("#code", codes[0])
    p3.click("button[type=submit]")
    check("código de recuperação entra", "Projetos" in p3.content())
    ctx4 = b.new_context()
    p4 = ctx4.new_page()
    login(p4, "ana@a.pt")
    p4.fill("#code", codes[0])
    p4.click("button[type=submit]")
    check("código de recuperação gasto", "Código inválido" in p4.content())

    # admin desliga o 2FA do Bruno? (o Bruno não tem; verificar que o utilizador normal não acede)
    ctx5 = b.new_context()
    p5 = ctx5.new_page()
    login(p5, "bruno@b.pt")
    check("Bruno entra sem 2FA", "Projetos" in p5.content())
    check("Bruno sem acesso a preços", p5.goto(BASE + "/admin/prices").status == 404)
    check("Bruno sem acesso a cópias", p5.goto(BASE + "/admin/backups").status == 404)
    check("Bruno sem acesso à análise da Ana", p5.goto(BASE + "/p/%s/analysis" % pid).status == 404)
    b.close()

check("sem erros de JavaScript/CSP (%d)" % len(errors), not errors)
for e in errors[:5]:
    print("     ", e)
print("\nResultado: %d ok, %d falhas (capturas em %s)" % (results.count(True), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
