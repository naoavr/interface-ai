"""
IDDMask v2.3.0 — teste no browser dos vários fornecedores de IA: modelos e fornecedores na
administração, chaves por fornecedor em Acesso e segurança, escolha do modelo no projeto e
conversa (em streaming) com um modelo compatível com OpenAI e com o servidor local.

Requisitos iguais aos de tests/ui/ui_v15_test.py, mais no app.ini de teste:
  [openai] api_url = http://127.0.0.1:9912/v1     [local] api_url = http://127.0.0.1:9912/v1
  IDDMASK_CONFIG=teste.ini FAKE_LOG=/tmp/anthropic.log BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v23_test.py
"""
import json, os, re, subprocess, sys, tempfile, time
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
FAKE_LOG = os.environ["FAKE_LOG"]
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ui23_")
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
    pg.wait_for_load_state()


def ask(pg, q):
    pg.fill("#q", q)
    pg.click("button:has-text('Enviar')")
    seen = []
    t0 = time.time()
    start = pg.url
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
            pass
        time.sleep(0.03)
    return seen


open(TMP + "/contrato.txt", "w").write("CONTRATO\nPrimeira outorgante: Marta Sousa Pinto, NIF 123456789.\n")

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    ctx = b.new_context(viewport={"width": 1440, "height": 900})
    pa = ctx.new_page()
    pa.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    login(pa, "ana@a.pt")

    # ---------------- administração: modelos e fornecedores
    pa.goto(BASE + "/admin/prices")
    check("página Modelos e preços", "Modelos e preços" in pa.content() and "Fornecedores neste servidor" in pa.content())
    rows = pa.inner_text("section.list-card")
    check("fornecedores listados (OpenAI e servidor local configurados)", "OpenAI" in rows and "http://127.0.0.1:9912/v1" in rows and "Servidor local" in rows)
    pa.fill("input[name=new_model]", "gpt-teste")
    pa.select_option("select[name=new_provider]", "openai")
    pa.fill("input[name=new_in]", "2")
    pa.fill("input[name=new_out]", "8")
    pa.click("button:has-text('Guardar preços')")
    pa.wait_for_load_state()
    pa.fill("input[name=new_model]", "qwen2.5:14b")
    pa.select_option("select[name=new_provider]", "local")
    pa.click("button:has-text('Guardar preços')")
    pa.wait_for_load_state()
    check("modelos novos com fornecedor", pa.input_value("select[name='p[gpt-teste][provider]']") == "openai"
          and pa.input_value("select[name='p[qwen2.5:14b][provider]']") == "local")
    check("modelo local sem custo", pa.input_value("input[name='p[qwen2.5:14b][in]']") == "0")
    pa.screenshot(path=TMP + "/modelos.png", full_page=True)

    # ---------------- chaves por fornecedor
    pa.goto(BASE + "/account/security")
    for lbl in ["Anthropic", "OpenAI", "Google Gemini", "Mistral"]:
        pass
    keys = pa.inner_text(".keys")
    check("chaves para os quatro fornecedores", all(x in keys for x in ["Anthropic", "OpenAI", "Google Gemini", "Mistral"]))
    pa.fill("#api_key_openai", "sk-oa-wrong-xxxxxxxxxxxxxxxxxxxxxx")
    pa.locator(".keyrow", has_text="OpenAI").locator("button:has-text('Validar e guardar')").click()
    pa.wait_for_load_state()
    check("chave errada recusada", "recusou" in pa.content())
    pa.fill("#api_key_openai", "sk-oa-valid-xxxxxxxxxxxxxxxxxxxxxx")
    pa.locator(".keyrow", has_text="OpenAI").locator("button:has-text('Validar e guardar')").click()
    pa.wait_for_load_state()
    row = pa.inner_text(".keyrow:has-text('OpenAI')")
    check("chave da OpenAI guardada", "Chave própria ativa" in row and "…xxxx" in row)
    pa.screenshot(path=TMP + "/chaves.png", full_page=True)

    # ---------------- projeto com modelo da OpenAI
    pa.goto(BASE + "/projects/new")
    pa.fill("#name", "Projeto multimodelo")
    pa.uncheck("input[name=review_required]")
    pa.click("button:has-text('Criar projeto')")
    pa.wait_for_url(re.compile(r"/p/\d+$"))
    pid = re.search(r"/p/(\d+)", pa.url).group(1)
    pa.set_input_files(".js-files", [TMP + "/contrato.txt"])
    time.sleep(2)
    worker()
    pa.goto(BASE + "/p/%s/settings" % pid)
    groups = pa.eval_on_selector_all("#default_model optgroup", "els => els.map(e => e.label)")
    check("modelos agrupados por fornecedor (%s)" % ", ".join(groups), "Anthropic" in groups and "OpenAI" in groups and "Servidor local" in groups)
    batch_opts = pa.eval_on_selector_all("#batch_model option", "els => els.map(e => e.value)")
    check("análise em massa só com modelos da Anthropic", batch_opts and all(o.startswith("claude") for o in batch_opts))
    pa.select_option("#default_model", "gpt-teste")
    pa.click("button:has-text('Guardar definições')")
    pa.wait_for_load_state()
    check("modelo guardado", pa.input_value("#default_model") == "gpt-teste")

    open(FAKE_LOG, "w").close()
    pa.goto(BASE + "/p/%s/chat" % pid)
    seen = ask(pa, "Quem é a Marta Sousa Pinto?")
    check("resposta da OpenAI aos poucos (%d leituras)" % len(seen), len(set(seen)) >= 3)
    check("sem marcadores visíveis durante o streaming", not any(re.search(r"\[[A-Z]", s) for s in seen))
    check("resposta final com valores reais", "Marta Sousa Pinto" in pa.inner_text(".msgs") and "Resposta compatível" in pa.inner_text(".msgs"))
    sent = pa.inner_text(".sent")
    check("painel mostra fornecedor e chave", "OpenAI" in sent and "própria" in sent)
    log = open(FAKE_LOG).read()
    check("nada de valores reais na OpenAI", "Marta" not in log and "123456789" not in log and "openai:/v1/chat/completions" in log)
    pa.screenshot(path=TMP + "/conversa_openai.png", full_page=True)

    pa.goto(BASE + "/p/%s/settings" % pid)
    pa.select_option("#default_model", "qwen2.5:14b")
    pa.click("button:has-text('Guardar definições')")
    pa.wait_for_load_state()
    pa.goto(BASE + "/p/%s/chat" % pid)
    ask(pa, "Pergunta ao servidor local sobre a Marta Sousa Pinto?")
    sent = pa.inner_text(".sent")
    check("servidor local: sem custo", "Servidor local" in sent and "servidor local (sem custo)" in sent)
    pa.goto(BASE + "/account")
    check("consumo mostra o servidor local", "servidor local" in pa.inner_text(".tbl"))

    check("sem erros na consola (%d)" % len(errors), not errors)
    b.close()

print("\nResultado: %d ok, %d falhas  (capturas em %s)" % (sum(results), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
