"""
IDDMask v2.1.0 — teste no browser da exportação do documento mascarado:
menu "Exportar", PDF/Word/texto com marcadores ou rasurado, nenhum valor real nos
ficheiros, registo na auditoria e isolamento entre contas.

Requisitos iguais aos de tests/ui/ui_v15_test.py (BD de teste com ana@a.pt admin e
bruno@b.pt, palavra-passe PalavraPasse123; serviço NLP a correr).
  IDDMASK_CONFIG=teste.ini BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v21_test.py
"""
import io, os, re, subprocess, sys, tempfile, time, zipfile
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ui21_")
REAL = ["Marta Sousa Pinto", "123456789", "912 345 678", "Rui Manuel Tavares", "PT50000201231234567890154"]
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


def pdf_text(data):
    import fitz
    return "".join(pg.get_text() for pg in fitz.open("pdf", data))


def docx_text(data):
    with zipfile.ZipFile(io.BytesIO(data)) as z:
        return re.sub(r"<[^>]+>", "", z.read("word/document.xml").decode("utf-8"))


open(TMP + "/contrato.txt", "w").write(
    "CONTRATO\nPrimeira outorgante: Marta Sousa Pinto, NIF 123456789, telemóvel 912 345 678.\n"
    "Segundo outorgante: Rui Manuel Tavares, IBAN PT50000201231234567890154.\n")

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    track = lambda pg: pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    ctx = b.new_context(viewport={"width": 1440, "height": 900}, accept_downloads=True)
    pa = ctx.new_page(); track(pa)
    login(pa, "ana@a.pt")
    pa.goto(BASE + "/projects/new")   # v2.2.0: o formulário tem página própria
    pa.fill("#name", "Projeto exportação")
    pa.uncheck("input[name=review_required]")
    pa.click("text=Criar projeto")
    pid = re.search(r"/p/(\d+)", pa.url).group(1)
    pa.set_input_files(".js-files", [TMP + "/contrato.txt"])
    time.sleep(2)
    worker()
    pa.goto(BASE + "/p/%s" % pid)
    did = pa.get_attribute("tr[data-doc]", "data-doc")

    check("menu Exportar no documento pronto", pa.locator("details.dd summary:has-text('Exportar')").count() == 1)
    pa.click(".docs-card details.dd summary")
    check("menu abre com 5 opções", pa.locator(".docs-card .dd-menu a:visible").count() == 5)
    pa.screenshot(path=TMP + "/menu.png")
    with pa.expect_download() as dl:
        pa.click(".docs-card .dd-menu a:has-text('PDF com marcadores')")
    d = dl.value
    check("nome do ficheiro: contrato-mascarado.pdf", d.suggested_filename == "contrato-mascarado.pdf")
    data = open(d.path(), "rb").read()
    check("é um PDF", data[:5] == b"%PDF-")
    txt = pdf_text(data)
    check("PDF tem marcadores", "[PESSOA_1]" in txt and "[NIF_1]" in txt)
    check("PDF sem valores reais", not any(v in txt for v in REAL))
    check("menu fecha depois de escolher", pa.locator("details.dd[open]").count() == 0)

    got = {}
    for f, m in [("pdf", "redact"), ("docx", "tokens"), ("docx", "redact"), ("txt", "tokens")]:
        r = pa.request.get(BASE + "/d/%s/export?f=%s&m=%s" % (did, f, m))
        got[(f, m)] = (r.status, r.headers, r.body())
    s, h, body = got[("pdf", "redact")]
    t = pdf_text(body)
    check("PDF rasurado: barras, sem marcadores nem valores", s == 200 and "████████" in t and "[PESSOA" not in t
          and not any(v in t for v in REAL))
    s, h, body = got[("docx", "tokens")]
    t = docx_text(body)
    check("Word com marcadores, sem valores reais", s == 200 and body[:2] == b"PK" and "[PESSOA_1]" in t
          and not any(v in t for v in REAL))
    check("Word: nome contrato-mascarado.docx", "contrato-mascarado.docx" in h.get("content-disposition", ""))
    s, h, body = got[("docx", "redact")]
    t = docx_text(body)
    check("Word rasurado", s == 200 and "████████" in t and "[PESSOA" not in t and not any(v in t for v in REAL))
    s, h, body = got[("txt", "tokens")]
    t = body.decode("utf-8")
    check("texto com marcadores, sem valores reais", s == 200 and "[PESSOA_2]" in t and not any(v in t for v in REAL))
    check("sem cache no navegador", h.get("cache-control") == "no-store")
    check("formato inválido: 404", pa.request.get(BASE + "/d/%s/export?f=exe&m=tokens" % did).status == 404)

    n = subprocess.run(["php", "-r", 'require "%s/app/lib/bootstrap.php"; $a = IDDMask\\App::boot(); '
                        'echo $a->db->value("SELECT COUNT(*) FROM audit_log WHERE action = \'export_masked\'");' % ROOT],
                       env=ENV, capture_output=True, text=True).stdout.strip()
    check("exportações registadas na auditoria (%s)" % n, n == "5")

    # ---------------- isolamento
    bctx = b.new_context()
    pb = bctx.new_page(); track(pb)
    login(pb, "bruno@b.pt")
    r = pb.request.get(BASE + "/d/%s/export?f=pdf&m=tokens" % did)
    check("Bruno não exporta documento da Ana (404)", r.status == 404 and b"%PDF" not in r.body())
    pb.goto(BASE + "/")
    check("Bruno não vê o menu de exportação da Ana", pb.locator(".docs-card details.dd").count() == 0)

    check("sem erros na consola (%d)" % len(errors), not errors)
    b.close()

print("\nResultado: %d ok, %d falhas  (capturas em %s)" % (sum(results), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
