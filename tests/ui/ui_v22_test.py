"""
IDDMask v2.2.0 — teste no browser: nova disposição (definições no menu da conta, no canto
superior direito; listas na largura toda), equipas, partilha de projetos, papéis e
conversas partilhadas (só leitura).

Requisitos iguais aos de tests/ui/ui_v15_test.py (BD de teste com ana@a.pt admin com
chave sk-ant-valid-… e bruno@b.pt, palavra-passe PalavraPasse123; fakes.py a correr).
  IDDMASK_CONFIG=teste.ini BASE_URL=http://127.0.0.1:8080 python3 tests/ui/ui_v22_test.py
"""
import os, re, subprocess, sys, tempfile, time
from playwright.sync_api import sync_playwright

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
BASE = os.environ.get("BASE_URL", "http://127.0.0.1:8080")
ENV = dict(os.environ, IDDMASK_SQL_DIR=ROOT + "/sql")
TMP = tempfile.mkdtemp(prefix="iddmask_ui22_")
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


def new_project(pg, name, team=None):
    pg.goto(BASE + "/projects/new")
    pg.fill("#name", name)
    pg.uncheck("input[name=review_required]")
    if team:
        pg.select_option("#team_id", label="Equipa " + team)
    pg.click("button:has-text('Criar projeto')")
    pg.wait_for_url(re.compile(r"/p/\d+$"))
    return re.search(r"/p/(\d+)", pg.url).group(1)


open(TMP + "/contrato.txt", "w").write("CONTRATO\nPrimeira outorgante: Marta Sousa Pinto, NIF 123456789.\n")

with sync_playwright() as p:
    b = p.chromium.launch(executable_path=os.environ.get("CHROME") or None)
    track = lambda pg: pg.on("console", lambda m: errors.append(m.text) if m.type == "error" else None)
    actx = b.new_context(viewport={"width": 1440, "height": 900})
    pa = actx.new_page(); track(pa)
    pa.on("dialog", lambda d: d.accept())
    login(pa, "ana@a.pt")

    # ---------------- disposição
    nav = pa.inner_text(".appnav")
    check("barra lateral: Projetos e Equipas", "Projetos" in nav and "Equipas" in nav)
    check("definições fora da barra lateral", "Regras de mascaramento" not in nav and "Conta e consumo" not in nav)
    box = pa.locator(".usermenu summary").bounding_box()
    check("menu da conta no canto superior direito", box and box["x"] > 1100 and box["y"] < 60)
    pa.click(".usermenu summary")
    items = [t.strip() for t in pa.locator(".usermenu .dd-menu [role=menuitem]").all_inner_texts()]
    check("menu: conta e consumo, acesso e segurança, regras, sair",
          items == ["Conta e consumo", "Acesso e segurança", "Regras de mascaramento", "Sair"])
    pa.screenshot(path=TMP + "/menu.png")
    pa.click(".usermenu a:has-text('Acesso e segurança')")
    check("página de acesso e segurança", pa.url.endswith("/account/security") and "Chave própria ativa" in pa.content())
    pa.goto(BASE + "/account")
    check("conta e consumo sem formulários de segurança", "Consumo por dia" in pa.content() and pa.locator("#api_key").count() == 0)
    pa.goto(BASE + "/")
    check("lista de projetos sem formulário ao lado", pa.locator("#name").count() == 0 and pa.locator("a:has-text('Novo projeto')").count() == 1)
    pid = new_project(pa, "Processo pessoal")
    pa.set_input_files(".js-files", [TMP + "/contrato.txt"])
    time.sleep(2)
    worker()
    nav = pa.inner_text(".appnav")
    check("dentro do projeto: só o projeto e «Todos os projetos»", "Todos os projetos" in nav and "Equipas" not in nav and "Documentos" in nav)
    pa.goto(BASE + "/")
    card = pa.locator("section.list-card").bounding_box()
    main = pa.locator("main.main").bounding_box()
    check("lista ocupa a largura toda (%d de %d px)" % (card["width"], main["width"]), card["width"] >= main["width"] - 80)
    pa.goto(BASE + "/rules")
    check("regras: formulário numa linha por cima da lista", pa.locator("form.formbar").count() == 1 and pa.locator(".grid2").count() == 0)

    # ---------------- equipa
    pa.goto(BASE + "/teams")
    pa.fill("#tname", "Jurídico")
    pa.click("button:has-text('Criar equipa')")
    pa.wait_for_url(re.compile(r"/t/\d+$"))
    tid = re.search(r"/t/(\d+)", pa.url).group(1)
    pa.fill("#memail", "bruno@b.pt")
    pa.select_option("#mrole", "leitor")
    pa.click("button:has-text('Acrescentar')")
    pa.wait_for_load_state()
    check("Bruno acrescentado como leitor", "Membro guardado" in pa.content() and pa.locator("tr", has_text="bruno@b.pt").count() == 1)
    pa.screenshot(path=TMP + "/equipa.png", full_page=True)
    tpid = new_project(pa, "Contencioso", team="Jurídico")
    pa.set_input_files(".js-files", [TMP + "/contrato.txt"])
    time.sleep(2)
    worker()

    # ---------------- partilha avulsa do projeto pessoal (editor)
    pa.goto(BASE + "/p/%s/members" % pid)
    pa.fill("#semail", "bruno@b.pt")
    pa.select_option("#srole", "editor")
    pa.click("button:has-text('Partilhar')")
    pa.wait_for_load_state()
    check("partilha guardada", "Acesso guardado" in pa.content() and "Partilha: Editor" in pa.inner_text(".list-card"))
    pa.screenshot(path=TMP + "/acesso.png", full_page=True)

    # ---------------- conversa da Ana, partilhada
    pa.goto(BASE + "/p/%s/chat" % tpid)
    pa.fill("#q", "Quem é a Marta Sousa Pinto?")
    pa.click("button:has-text('Enviar')")
    pa.wait_for_url(re.compile(r"chat\?c=\d+"), timeout=30000)
    cid = re.search(r"c=(\d+)", pa.url).group(1)
    pa.click("button:has-text('Partilhar com o projeto')")
    pa.wait_for_load_state()
    check("conversa partilhada", "Deixar de partilhar" in pa.content())

    # ---------------- Bruno
    bctx = b.new_context(viewport={"width": 1440, "height": 900})
    pb = bctx.new_page(); track(pb)
    login(pb, "bruno@b.pt")
    rows = pb.inner_text("section.list-card")
    check("Bruno vê os dois projetos com o papel", "Contencioso" in rows and "Processo pessoal" in rows and "Leitor" in rows and "Editor" in rows)
    pb.goto(BASE + "/p/%s" % tpid)
    check("leitor: sem envio de ficheiros nem pastas", pb.locator(".js-drop").count() == 0 and pb.locator(".newfolder").count() == 0)
    check("leitor: sem Definições nem Apagar", pb.locator(".appnav a:has-text('Definições')").count() == 0
          and pb.locator(".docs-card button:has-text('Apagar')").count() == 0)
    check("leitor: exporta e descarrega", pb.locator(".docs-card details.dd").count() == 1 and pb.locator("a:has-text('Original')").count() == 1)
    pb.screenshot(path=TMP + "/leitor.png", full_page=True)
    r = pb.goto(BASE + "/p/%s/settings" % tpid)
    check("leitor: definições dão 403", r.status == 403 and "não permite" in pb.content())
    tok = pb.get_attribute("body", "data-csrf")
    r = pb.request.post(BASE + "/p/%s/members" % tpid, form={"_csrf": tok, "a": "share", "email": "bruno@b.pt", "role": "gestor"})
    check("leitor não se promove", "não permite" in r.text())
    pb.goto(BASE + "/p/%s" % pid)
    check("editor: pode enviar ficheiros", pb.locator(".js-drop").count() == 1)
    check("editor: sem Definições", pb.locator(".appnav a:has-text('Definições')").count() == 0)
    pb.goto(BASE + "/p/%s/chat" % tpid)
    check("conversa da Ana em 'Partilhadas por outros membros'", "Partilhadas por outros membros" in pb.content() and "Ana" in pb.inner_text(".convs"))
    pb.goto(BASE + "/p/%s/chat?c=%s" % (tpid, cid))
    check("partilhada: Bruno lê com valores reais", "Marta Sousa Pinto" in pb.inner_text(".msgs"))
    check("partilhada: só leitura (sem caixa de pergunta)", pb.locator("#q").count() == 0 and "só leitura" in pb.content())
    pb.screenshot(path=TMP + "/partilhada.png", full_page=True)
    r = pb.request.post(BASE + "/c/%s/delete" % cid, form={"_csrf": tok})
    check("Bruno não apaga a conversa da Ana", "Conversa não encontrada" in r.text() or r.status == 404)

    pa.goto(BASE + "/p/%s/chat?c=%s" % (tpid, cid))
    pa.click("button:has-text('Deixar de partilhar')")
    pb.goto(BASE + "/p/%s/chat?c=%s" % (tpid, cid))
    check("deixou de partilhar: Bruno já não a abre", "não encontrad" in pb.content().lower())

    # ---------------- retirar da equipa
    pa.goto(BASE + "/t/%s" % tid)
    pa.locator("tr", has_text="bruno@b.pt").locator("button:has-text('Retirar')").click()
    pa.wait_for_load_state()
    r = pb.goto(BASE + "/p/%s" % tpid)
    check("retirado da equipa: sem acesso ao projeto da equipa", r.status == 404)

    # ---------------- sair pelo menu
    pb.goto(BASE + "/")
    pb.click(".usermenu summary")
    pb.click(".usermenu button:has-text('Sair')")
    pb.wait_for_load_state()
    check("sair pelo menu da conta", "/login" in pb.url)

    m = b.new_context(viewport={"width": 390, "height": 844}, storage_state=actx.storage_state())
    mp = m.new_page(); mp.goto(BASE + "/")
    sw = mp.evaluate("document.documentElement.scrollWidth")
    check("telemóvel: sem scroll horizontal na lista (%s px)" % sw, sw <= 392)
    mp.screenshot(path=TMP + "/telemovel.png", full_page=True)

    # as respostas 403/404 pedidas de propósito acima aparecem como "Failed to load resource"
    real = [e for e in errors if not re.search(r"status of (403|404)", e)]
    check("sem erros na consola (%d)" % len(real), not real)
    b.close()

print("\nResultado: %d ok, %d falhas  (capturas em %s)" % (sum(results), results.count(False), TMP))
sys.exit(0 if all(results) else 1)
