"""
IDDMask v2.9.0 — teste no browser da rasura no documento original (PDF com texto e imagem
digitalizada): barras pretas por cima dos dados, marcadores nas barras, metadados limpos,
aviso quando um valor não é encontrado, e isolamento.

Requisitos iguais aos de tests/ui/ui_v15_test.py (serviço NLP com Tesseract).
  IDDMASK_CONFIG=teste.ini BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v29_test.py
"""
import os, re, subprocess, sys, tempfile, time
import fitz
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ui29_")
REAL = ["Marta Sousa Pinto", "123456789", "912 345 678"]
results = []
errors = []


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


def cli(*a):
    return subprocess.run(["php", ROOT + "/app/cli/iddmask.php", *a], env=ENV, capture_output=True, text=True).stdout


# documentos de teste
d = fitz.open(); p = d.new_page()
p.insert_text((72, 100), "CONTRATO DE PRESTAÇÃO DE SERVIÇOS", fontsize=13)
p.insert_text((72, 140), "Primeira outorgante: Marta Sousa Pinto, NIF 123456789.", fontsize=11)
p.insert_text((72, 165), "Telemóvel 912 345 678. Valor mensal: 750 euros.", fontsize=11)
d.set_metadata({"author": "Marta Sousa Pinto", "title": "Contrato Marta Sousa Pinto"})
d.save(TMP + "/contrato.pdf")
pix = d[0].get_pixmap(dpi=200); pix.save(TMP + "/digitalizado.png")

with sync_playwright() as pw:
    b = pw.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    ctx = b.new_context(viewport={"width": 1440, "height": 900}, accept_downloads=True)
    pg = ctx.new_page()
    pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    pg.goto(BASE + "/login"); pg.fill("#email", "ana@a.pt"); pg.fill("#password", "PalavraPasse123"); pg.click("button[type=submit]")
    pg.goto(BASE + "/projects/new"); pg.fill("#name", "Projeto rasura"); pg.uncheck("input[name=review_required]")
    pg.click("button:has-text('Criar projeto')"); pg.wait_for_url(re.compile(r"/p/\d+$"))
    pid = re.search(r"/p/(\d+)", pg.url).group(1)
    pg.set_input_files(".js-files", [TMP + "/contrato.pdf", TMP + "/digitalizado.png"])
    for _ in range(60):
        lst = cli("doc:list", "ana@a.pt", pid)
        if "contrato.pdf" in lst and "digitalizado.png" in lst:
            break
        time.sleep(0.25)
    cli("worker", "--once"); cli("worker", "--once")
    pg.goto(BASE + "/p/%s" % pid)
    row = pg.locator("tr", has_text="contrato.pdf")
    did = row.get_attribute("data-doc")
    row.locator("details.dd summary").click()
    check("menu com «Original rasurado (PDF)»", row.locator(".dd-menu a:has-text('Original rasurado (PDF)')").count() == 1)
    pg.screenshot(path=TMP + "/menu.png")
    with pg.expect_download() as dl:
        row.locator(".dd-menu a:has-text('Original rasurado (PDF)')").click()
    check("nome: contrato-rasurado-original.pdf", dl.value.suggested_filename == "contrato-rasurado-original.pdf")
    out = fitz.open(dl.value.path())
    txt = "".join(x.get_text() for x in out)
    check("PDF original sem valores reais", not any(v in txt for v in REAL) and "750 euros" in txt and "CONTRATO" in txt)
    check("metadados limpos", "Marta" not in str(out.metadata))
    check("mantém o aspeto (1 página, sem aviso)", out.page_count == 1)
    out[0].get_pixmap(dpi=80).save(TMP + "/rasurado.png")

    r = pg.request.get(BASE + "/d/%s/export?f=orig&m=tokens" % did)
    t2 = "".join(x.get_text() for x in fitz.open("pdf", r.body()))
    check("original com marcadores nas barras", r.status == 200 and "[PESSOA_1]" in t2 and "[NIF_1]" in t2 and not any(v in t2 for v in REAL))

    did2 = pg.locator("tr", has_text="digitalizado.png").get_attribute("data-doc")
    r = pg.request.get(BASE + "/d/%s/export?f=orig&m=redact" % did2)
    ok = r.status == 200 and r.body()[:5] == b"%PDF-"
    check("imagem digitalizada: PDF rasurado (OCR)", ok and r.headers.get("x-redact-missing") == "0")
    if ok:
        import pytesseract
        from PIL import Image
        sp = fitz.open("pdf", r.body())[0].get_pixmap(dpi=200)
        o = pytesseract.image_to_string(Image.frombytes("RGB", (sp.width, sp.height), sp.samples))
        check("imagem: os dados já não se leem (OCR do resultado)", "Marta" not in o and "123456789" not in o and "750" in o)
        fitz.open("pdf", r.body())[0].get_pixmap(dpi=80).save(TMP + "/digitalizado_rasurado.png")

    n = subprocess.run(["php", "-r", 'require "%s/app/lib/bootstrap.php"; $a = IDDMask\\App::boot(); echo $a->db->value("SELECT COUNT(*) FROM audit_log WHERE action = \'export_masked\' AND JSON_EXTRACT(detail, \'$.format\') = \'original\'");' % ROOT],
                       env=ENV, capture_output=True, text=True).stdout.strip()
    check("exportações do original na auditoria (%s), sem contar como descarga" % n, n == "3" and "download" not in subprocess.run(
        ["php", "-r", 'require "%s/app/lib/bootstrap.php"; $a = IDDMask\\App::boot(); echo $a->db->value("SELECT GROUP_CONCAT(action) FROM audit_log");' % ROOT],
        env=ENV, capture_output=True, text=True).stdout)

    c2 = b.new_context(); pb = c2.new_page()
    pb.goto(BASE + "/login"); pb.fill("#email", "bruno@b.pt"); pb.fill("#password", "PalavraPasse123"); pb.click("button[type=submit]")
    r = pb.request.get(BASE + "/d/%s/export?f=orig&m=redact" % did)
    check("Bruno não exporta o original da Ana (404)", r.status == 404 and b"%PDF" not in r.body())
    check("sem erros na consola (%d)" % len(errors), not errors)
    b.close()

print("\nResultado: %d ok, %d falhas  (capturas em %s)" % (sum(results), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
