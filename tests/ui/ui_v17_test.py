"""
IDDMask v1.7.0 — teste no browser das funcionalidades da v1.7.0:
resposta da IA em streaming (sem marcadores visíveis, nem partidos) e limites de
gasto (conta, conversa, administração, chave da plataforma) com isolamento.

Requisitos iguais aos de tests/ui/ui_v15_test.py (BD de teste com ana@a.pt admin com
chave sk-ant-valid-… e bruno@b.pt, palavra-passe PalavraPasse123; fakes.py a correr).
  IDDMASK_CONFIG=teste.ini FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v17_test.py
"""
import os, re, subprocess, sys, tempfile, time
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ui17_")
results = []
errors = []


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


def worker():
    subprocess.run(["php", ROOT + "/app/cli/iddmask.php", "worker", "--once"], env=ENV, capture_output=True)


def login(pg, email, pw="PalavraPasse123"):
    pg.goto(BASE + "/login")
    pg.fill("#email", email)
    pg.fill("#password", pw)
    pg.click("button[type=submit]")


def ask(pg, question):
    """Envia a pergunta e regista o texto da resposta enquanto chega."""
    start = pg.url
    pg.fill("#q", question)
    pg.click("button:has-text('Enviar')")
    seen = []
    t0 = time.time()
    while time.time() - t0 < 30:
        try:
            if pg.locator(".msg-a .body.streaming").count():
                seen.append(pg.inner_text(".msg-a .body.streaming"))
            if pg.locator(".js-ask-err").count() and pg.inner_text(".js-ask-err").strip():
                break
            if pg.url != start and re.search(r"chat\?c=\d+", pg.url):
                pg.wait_for_load_state()
                break
        except Exception:
            pass   # a página mudou a meio da leitura (redirecionamento no fim)
        time.sleep(0.03)
    return seen


open(TMP + "/contrato.txt", "w").write(
    "CONTRATO\nPrimeira outorgante: Marta Sousa Pinto, NIF 123456789, telemóvel 912 345 678.\n"
    "Segundo outorgante: Rui Manuel Tavares.\n")

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    track = lambda pg: pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    ctx = b.new_context(viewport={"width": 1440, "height": 900})
    pa = ctx.new_page(); track(pa)
    pa.on("dialog", lambda d: d.accept())
    login(pa, "ana@a.pt")
    pa.goto(BASE + "/projects/new")   # v2.2.0: o formulário tem página própria
    pa.fill("#name", "Projeto streaming")
    pa.uncheck("input[name=review_required]")
    pa.click("text=Criar projeto")
    pid = re.search(r"/p/(\d+)", pa.url).group(1)
    pa.set_input_files(".js-files", [TMP + "/contrato.txt"])
    time.sleep(2)
    worker()

    # ---------------- streaming
    pa.goto(BASE + "/p/%s/chat" % pid)
    seen = ask(pa, "Quem são as partes do contrato da Marta Sousa Pinto?")
    check("a resposta apareceu aos poucos (%d leituras)" % len(seen), len(set(seen)) >= 3)
    check("o texto foi crescendo", len(seen) >= 2 and len(seen[-1]) > len(seen[0]))
    check("valores reais durante o streaming", any("Marta Sousa Pinto" in s for s in seen))
    check("nunca se viu um marcador, nem partido", not any(re.search(r"\[[A-Z]", s) for s in seen))
    pa.wait_for_url(re.compile(r"chat\?c=\d+"))
    check("no fim fica a conversa gravada", "Marta Sousa Pinto" in pa.inner_text(".msgs"))
    pa.screenshot(path=TMP + "/streaming.png", full_page=True)
    pa.goto(BASE + "/p/%s/chat" % pid)          # conversa nova: o mesmo pedido sai da cache local
    seen2 = ask(pa, "Quem são as partes do contrato da Marta Sousa Pinto?")
    check("pergunta repetida (cache local) também aparece", "Marta Sousa Pinto" in pa.inner_text(".msgs")
          and "cache local" in pa.inner_text(".msgs").lower())

    # ---------------- limites (administração)
    pa.goto(BASE + "/admin")
    check("coluna de gasto/limite", "Gasto do mês / limite" in pa.content())
    row = pa.locator("tr", has_text="ana@a.pt")
    row.locator("input[name=limit]").fill("0.000001")
    row.locator("button:text-is('Definir')").click()
    pa.wait_for_load_state()
    check("limite definido", "Limite de gasto mensal definido" in pa.content())
    pa.goto(BASE + "/account")
    check("conta mostra o limite atingido", pa.locator("meter.limitbar").count() == 1 and "Limite atingido" in pa.content())
    pa.screenshot(path=TMP + "/conta.png", full_page=True)
    pa.goto(BASE + "/p/%s/chat" % pid)
    check("aviso na conversa", pa.locator(".flash.error.js-limit").count() == 1)
    ask(pa, "Uma pergunta nova com o limite atingido?")
    check("pergunta recusada pelo limite", "limite de gasto" in pa.inner_text(".js-ask-err"))
    pa.screenshot(path=TMP + "/limite.png", full_page=True)

    pa.goto(BASE + "/admin")
    row = pa.locator("tr", has_text="ana@a.pt")
    row.locator("input[name=limit]").fill("1000")
    row.locator("button:text-is('Definir')").click()
    pa.wait_for_load_state()
    pa.goto(BASE + "/p/%s/chat" % pid)
    check("limite alto: sem aviso", pa.locator(".js-limit").count() == 0)
    row = None
    pa.goto(BASE + "/admin")
    pa.fill("#platform_limit", "5")
    pa.fill("#warn_pct", "75")
    pa.click("button:has-text('Guardar limites')")
    pa.wait_for_load_state()
    check("limite da plataforma guardado", "Limites guardados" in pa.content() and pa.input_value("#platform_limit") == "5.00"
          and pa.input_value("#warn_pct") == "75")
    pa.screenshot(path=TMP + "/admin.png", full_page=True)
    pa.fill("#platform_limit", "")
    pa.click("button:has-text('Guardar limites')")
    pa.goto(BASE + "/admin")
    row = pa.locator("tr", has_text="ana@a.pt")
    row.locator("input[name=limit]").fill("")
    row.locator("button:text-is('Definir')").click()
    pa.wait_for_load_state()
    check("limite removido", "Limite de gasto removido" in pa.content())

    # ---------------- isolamento
    bctx = b.new_context()
    pb = bctx.new_page(); track(pb)
    login(pb, "bruno@b.pt")
    tok = pb.get_attribute("body", "data-csrf")
    r = pb.request.post(BASE + "/admin/limits", form={"_csrf": tok or "", "platform_limit": "0", "warn_pct": "80"})
    check("Bruno não altera limites", r.status == 404)
    r = pb.request.post(BASE + "/admin/users/1/limit", form={"_csrf": tok or "", "limit": "0"})
    check("Bruno não define limites de outras contas", r.status == 404)
    b.close()

check("sem erros de JavaScript/CSP (%d)" % len(errors), not errors)
for e in errors[:5]:
    print("     ", e)
print("\nResultado: %d ok, %d falhas (capturas em %s)" % (results.count(True), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
