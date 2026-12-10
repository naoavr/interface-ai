"""
IDDMask v2.4.0 — teste no browser das chaves de acesso à API (Acesso e segurança):
criar (mostrada uma única vez), usar, ver na lista e revogar.

Requisitos iguais aos de tests/ui/ui_v15_test.py.
  IDDMASK_CONFIG=teste.ini BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v24_test.py
"""
import json, os, re, subprocess, sys, tempfile, urllib.request, urllib.error
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
TMP = tempfile.mkdtemp(prefix="iddmask_ui24_")
results = []
errors = []


def check(name, cond):
    results.append(bool(cond))
    print(("  ok   " if cond else "  FALHA ") + name, flush=True)


def models(token):
    req = urllib.request.Request(BASE + "/v1/models", headers={"Authorization": "Bearer " + token})
    try:
        with urllib.request.urlopen(req, timeout=20) as r:
            return r.status
    except urllib.error.HTTPError as e:
        return e.code


with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    pg = b.new_page(viewport={"width": 1440, "height": 900})
    pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    pg.on("dialog", lambda d: d.accept())
    pg.goto(BASE + "/login"); pg.fill("#email", "ana@a.pt"); pg.fill("#password", "PalavraPasse123"); pg.click("button[type=submit]")
    pg.goto(BASE + "/projects/new"); pg.fill("#name", "Projeto para a API"); pg.click("button:has-text('Criar projeto')")
    pg.wait_for_url(re.compile(r"/p/\d+$"))
    pg.goto(BASE + "/account/security")
    check("secção Acesso pela API", pg.locator("#api h2:has-text('Acesso pela API')").count() == 1)
    pg.fill("#tok_name", "n8n faturas")
    pg.select_option("#tok_project", label="Projeto para a API")
    pg.click("button:has-text('Criar chave de acesso')")
    pg.wait_for_load_state()
    token = pg.inner_text(".newtoken code").strip() if pg.locator(".newtoken code").count() else ""
    check("chave mostrada uma vez (idm_…)", token.startswith("idm_"))
    pg.screenshot(path=TMP + "/chave_nova.png", full_page=True)
    check("chave funciona na API", models(token) == 200)
    row = pg.inner_text("#api .tbl")
    check("lista com nome, início da chave e projeto", "n8n faturas" in row and token[:12] in row and "Projeto para a API" in row)
    pg.reload()
    check("ao recarregar, a chave já não aparece", pg.locator(".newtoken").count() == 0 and token not in pg.content())
    check("último uso registado", "nunca" not in pg.inner_text("#api .tbl"))
    pg.click("#api button:has-text('Revogar')")
    pg.wait_for_load_state()
    check("chave revogada deixa de funcionar", "revogada" in pg.content() and models(token) == 401)
    check("sem erros na consola (%d)" % len(errors), not errors)
    b.close()

print("\nResultado: %d ok, %d falhas  (capturas em %s)" % (sum(results), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
