"""
IDDMask v2.5.0 — teste no browser das políticas por tipo de dado: definir no projeto,
aviso com confirmação na conversa, pergunta bloqueada, valor removido.

Requisitos iguais aos de tests/ui/ui_v15_test.py.
  IDDMASK_CONFIG=teste.ini FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v25_test.py
"""
import os, re, subprocess, sys, tempfile, time
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
FAKE_LOG = os.environ["FAKE_LOG"]
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ui25_")
results = []
errors = []


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


open(TMP + "/c.txt", "w").write("CONTRATO\nPrimeira outorgante: Marta Sousa Pinto, NIF 123456789, telemóvel 912 345 678.\n")

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    pg = b.new_page(viewport={"width": 1440, "height": 900})
    pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    pg.goto(BASE + "/login"); pg.fill("#email", "ana@a.pt"); pg.fill("#password", "PalavraPasse123"); pg.click("button[type=submit]")
    pg.goto(BASE + "/projects/new"); pg.fill("#name", "Projeto políticas"); pg.uncheck("input[name=review_required]")
    pg.click("button:has-text('Criar projeto')"); pg.wait_for_url(re.compile(r"/p/\d+$"))
    pid = re.search(r"/p/(\d+)", pg.url).group(1)
    pg.set_input_files(".js-files", [TMP + "/c.txt"])
    for _ in range(40):   # espera que o envio termine antes de processar
        n = subprocess.run(["php", ROOT + "/app/cli/iddmask.php", "doc:list", "ana@a.pt", pid], env=ENV, capture_output=True, text=True).stdout
        if "c.txt" in n:
            break
        time.sleep(0.25)
    subprocess.run(["php", ROOT + "/app/cli/iddmask.php", "worker", "--once"], env=ENV, capture_output=True)

    pg.goto(BASE + "/p/%s/settings" % pid)
    check("tabela de tipos com política", pg.locator("select[name='pol[NIF]']").count() == 1 and "Ao enviar à IA" in pg.content())
    pg.select_option("select[name='pol[TELEFONE]']", "warn")
    pg.select_option("select[name='pol[NIF]']", "block")
    pg.click("button:has-text('Guardar definições')"); pg.wait_for_load_state()
    check("políticas guardadas", pg.input_value("select[name='pol[TELEFONE]']") == "warn" and pg.input_value("select[name='pol[NIF]']") == "block"
          and pg.input_value("select[name='pol[IBAN]']") == "mask")
    pg.screenshot(path=TMP + "/definicoes.png", full_page=True)

    pg.goto(BASE + "/p/%s/chat" % pid)
    open(FAKE_LOG, "w").close()
    pg.fill("#q", "Liguei para o 912 345 678, de quem é?")
    pg.click("button:has-text('Enviar')")
    pg.wait_for_selector(".askwarn", timeout=20000)
    check("aviso antes de enviar", "pede confirmação" in pg.inner_text(".askwarn") and pg.locator(".msg-u").count() == 0)
    check("nada enviado à IA antes de confirmar", open(FAKE_LOG).read().strip() == "")
    pg.screenshot(path=TMP + "/aviso.png")
    pg.click(".askwarn button:has-text('Enviar mesmo assim')")
    pg.wait_for_url(re.compile(r"chat\?c=\d+"), timeout=30000)
    check("confirmado: resposta recebida", "Resposta de teste" in pg.inner_text(".msgs"))
    log = open(FAKE_LOG).read()
    check("telefone saiu mascarado; NIF (bloqueado) removido do documento", "912 345 678" not in log and "TELEFONE_" in log and not re.search(r"NIF_\d", log) and "REMOVIDO" in log)

    pg.goto(BASE + "/p/%s/chat" % pid)
    pg.fill("#q", "O NIF 123456789 é de quem?")
    pg.click("button:has-text('Enviar')")
    pg.wait_for_function("document.querySelector('.js-ask-err').textContent.length > 0", timeout=20000)
    check("pergunta com NIF bloqueada", "não permite enviar" in pg.inner_text(".js-ask-err"))
    check("sem erros na consola (%d)" % len(errors), not errors)
    b.close()

print("\nResultado: %d ok, %d falhas  (capturas em %s)" % (sum(results), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
