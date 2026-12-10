"""
IDDMask v2.6.0 — teste no browser: entrada única (OpenID Connect, fornecedor falso em 9913),
página de auditoria (filtros, CSV) e alertas (limite por hora, email aos administradores).

Requisitos iguais aos de tests/ui/ui_v15_test.py, mais no app.ini de teste:
  [web] base_url = http://127.0.0.1:8080
  [sso_oidc] issuer = http://127.0.0.1:9913, client_id = iddmask-teste, client_secret = "segredo-teste",
             label = "Entrar com a Empresa", auto_create = 0
  IDDMASK_CONFIG=teste.ini MAIL_LOG=/tmp/mails.jsonl BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v26_test.py
O teste altera temporariamente auto_create e allowed_domains no app.ini e repõe-nos no fim.
"""
import json, os, re, subprocess, sys, tempfile, time, urllib.request
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
INI = os.environ["IDDMASK_CONFIG"]
MAIL_LOG = os.environ["MAIL_LOG"]
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ui26_")
results = []
errors = []
ORIG = open(INI).read()


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


def ini(key, value):
    s = open(INI).read()
    sec = s.index("[sso_oidc]")
    head, tail = s[:sec], s[sec:]
    tail = re.sub(r"(?m)^%s\s*=.*$" % key, "%s = %s" % (key, value), tail, count=1)
    open(INI, "w").write(head + tail)


def next_email(e):
    urllib.request.urlopen("http://127.0.0.1:9913/_next?email=" + e, timeout=5).read()


def php(code):
    return subprocess.run(["php", "-r", 'require "%s/app/lib/bootstrap.php"; $a = IDDMask\\App::boot(); %s' % (ROOT, code)],
                          env=ENV, capture_output=True, text=True).stdout.strip()


try:
    with sync_playwright() as p:
        b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)

        # ---------------- entrada única
        c1 = b.new_context(viewport={"width": 1440, "height": 900}); pg = c1.new_page()
        pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
        pg.goto(BASE + "/login")
        check("botão de entrada única no login", pg.locator("a:has-text('Entrar com a Empresa')").count() == 1)
        pg.screenshot(path=TMP + "/login.png")
        next_email("bruno@b.pt")
        pg.click("a:has-text('Entrar com a Empresa')"); pg.wait_for_load_state()
        check("conta existente entra pela entrada única", pg.url.rstrip("/") == BASE and "Projetos" in pg.content())
        check("ligação ao fornecedor guardada", php('echo $a->db->value("SELECT CONCAT(sso_provider, \'/\', sso_subject) FROM users WHERE email = \'bruno@b.pt\'");') == "oidc/sub-bruno@b.pt")

        c2 = b.new_context(); pg2 = c2.new_page()
        next_email("nova@empresa.pt")
        pg2.goto(BASE + "/login/sso/oidc"); pg2.wait_for_load_state()
        check("sem conta e sem criação automática: recusado", "/login" in pg2.url and "Não existe conta para nova@empresa.pt" in pg2.content())
        ini("auto_create", "1"); ini("allowed_domains", "outra.pt")
        next_email("nova@empresa.pt")
        pg2.goto(BASE + "/login/sso/oidc"); pg2.wait_for_load_state()
        check("domínio fora da lista: recusado", "domínio" in pg2.content())
        ini("allowed_domains", "empresa.pt")
        next_email("nova@empresa.pt")
        pg2.goto(BASE + "/login/sso/oidc"); pg2.wait_for_load_state()
        check("criação automática na primeira entrada", pg2.url.rstrip("/") == BASE and php('echo $a->db->value("SELECT name FROM users WHERE email = \'nova@empresa.pt\'");') == "Pessoa SSO")
        pg2.goto(BASE + "/login/sso/oidc/callback?code=x&state=forjado"); pg2.wait_for_load_state()
        check("state forjado recusado", "expirou ou não é válida" in pg2.content())

        # ---------------- alertas
        c3 = b.new_context(viewport={"width": 1440, "height": 900}); pa = c3.new_page()
        pa.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
        pa.goto(BASE + "/login"); pa.fill("#email", "ana@a.pt"); pa.fill("#password", "PalavraPasse123"); pa.click("button[type=submit]")
        pa.goto(BASE + "/admin/audit")
        check("página de auditoria", "Auditoria e alertas" in pa.content() and pa.locator(".audittbl").count() == 1)
        check("entrada única registada", "login_sso" in pa.inner_text(".audittbl"))
        pa.fill("#t_login_failed", "3")
        pa.fill("#aemails", "seguranca@empresa.pt, invalido")
        pa.click("button:has-text('Guardar alertas')"); pa.wait_for_load_state()
        check("limites e destinatários guardados", pa.input_value("#t_login_failed") == "3" and pa.input_value("#aemails") == "seguranca@empresa.pt")
        open(MAIL_LOG, "w").close()
        c4 = b.new_context(); px = c4.new_page()
        for i in range(4):
            px.goto(BASE + "/login"); px.fill("#email", "bruno@b.pt"); px.fill("#password", "errada-%d" % i); px.click("button[type=submit]")
        time.sleep(1)
        mails = [json.loads(l) for l in open(MAIL_LOG) if l.strip()]
        check("alerta por email ao destinatário (%d)" % len(mails), len(mails) == 1 and "seguranca@empresa.pt" in json.dumps(mails[0]) and "Entradas falhadas" in json.dumps(mails[0], ensure_ascii=False))
        pa.goto(BASE + "/admin/audit"); pa.reload()
        check("alerta listado (um por hora)", pa.locator("#alertas .tbl tbody tr").count() == 1 and "bruno@b.pt" in pa.inner_text("#alertas .tbl"))

        # ---------------- filtros e CSV
        pa.select_option("#fa", "login_failed"); pa.click("button:has-text('Filtrar')"); pa.wait_for_load_state()
        acts = set(t.strip() for t in pa.locator(".audittbl tbody td:nth-child(2)").all_inner_texts())
        check("filtro por ação", acts == {"login_failed"})
        pa.screenshot(path=TMP + "/auditoria.png", full_page=True)
        with pa.expect_download() as dl:
            pa.click("a:has-text('Exportar CSV')")
        csv = open(dl.value.path(), encoding="utf-8-sig").read().splitlines()
        check("CSV com os mesmos filtros", csv[0].startswith("id;data_utc;acao") and len(csv) >= 5 and all(";login_failed;" in l for l in csv[1:]))
        check("exportação registada", "audit_exported" in php('echo $a->db->value("SELECT action FROM audit_log ORDER BY id DESC LIMIT 1");'))
        pb = c1.new_page()
        r = pb.goto(BASE + "/admin/audit")
        check("só administradores", r.status in (403, 404) or "/admin/audit" not in pb.url or "Auditoria" not in pb.content())
        check("sem erros na consola (%d)" % len(errors), not [e for e in errors if "403" not in e and "404" not in e])
        b.close()
finally:
    open(INI, "w").write(ORIG)

print("\nResultado: %d ok, %d falhas  (capturas em %s)" % (sum(results), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
