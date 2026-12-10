"""
IDDMask NLP Service v2.9.0 — testes
Correr:  SPACY_MODEL=pt_core_news_sm SERVICE_TOKEN=teste pytest -q
"""
import io
import json
import os
import shutil
import subprocess

import pytest

os.environ.setdefault("SERVICE_TOKEN", "teste")
os.environ.setdefault("SPACY_MODEL", "pt_core_news_sm")

from fastapi.testclient import TestClient  # noqa: E402

from app.chunker import chunk  # noqa: E402
from app.detect import detect, normalize  # noqa: E402
from app.main import app  # noqa: E402
from app.validators import valid_cc, valid_iban, valid_luhn, valid_nib, valid_nif, valid_niss  # noqa: E402

H = {"X-Service-Token": "teste"}


def _types(ents):
    return {(e["type"], e["text"]) for e in ents}


def test_validators():
    assert valid_nif("123456789")
    assert not valid_nif("123456788")
    assert valid_niss("12345678902")
    assert valid_cc("00000000 0 ZZ4")
    assert valid_iban("PT50 0002 0123 1234 5678 9015 4")
    assert valid_nib("0002 0123 12345678901 54")
    assert valid_luhn("4111 1111 1111 1111")


def test_patterns():
    txt = (
        "NIF 123456789, NISS 12345678902, CC 00000000 0 ZZ4.\n"
        "IBAN PT50 0002 0123 1234 5678 9015 4 PARA pagamento. Cartão 4111 1111 1111 1111.\n"
        "Email Joao.Silva@Exemplo.pt, tel. +351 912 345 678, servidor 192.168.1.10.\n"
        "Viatura AA-12-BC, código postal 3830-123."
    )
    ents = detect([txt], types=["NIF", "NISS", "CC", "IBAN", "CARTAO_PAGAMENTO", "EMAIL", "TELEFONE",
                                "IP", "MATRICULA", "CODIGO_POSTAL"])[0]
    found = _types(ents)
    assert ("NIF", "123456789") in found
    assert ("NISS", "12345678902") in found
    assert ("CC", "00000000 0 ZZ4") in found
    assert ("IBAN", "PT50 0002 0123 1234 5678 9015 4") in found
    assert ("CARTAO_PAGAMENTO", "4111 1111 1111 1111") in found
    assert ("EMAIL", "Joao.Silva@Exemplo.pt") in found
    assert ("TELEFONE", "+351 912 345 678") in found
    assert ("IP", "192.168.1.10") in found
    assert ("MATRICULA", "AA-12-BC") in found
    assert ("CODIGO_POSTAL", "3830-123") in found


def test_nif_vs_phone_context():
    a = detect(["Contribuinte n.º 123456789"], types=["NIF", "TELEFONE"])[0]
    assert a[0]["type"] == "NIF"
    b = detect(["Telemóvel: 912 345 678"], types=["NIF", "TELEFONE"])[0]
    assert b[0]["type"] == "TELEFONE"


def test_date_not_plate():
    assert detect(["Data: 12-03-24"], types=["MATRICULA"])[0] == []


def test_address():
    ents = detect(["Morada: Rua Dr. António José de Almeida, n.º 25, 2.º Esq., 3830-123 Gafanha"],
                  types=["MORADA", "CODIGO_POSTAL"])[0]
    found = _types(ents)
    assert ("MORADA", "Rua Dr. António José de Almeida, n.º 25, 2.º Esq") in found
    assert ("CODIGO_POSTAL", "3830-123") in found


def test_ner_and_propagation():
    texts = ["O contrato foi celebrado entre João Pereira e a empresa.",
             "Mais tarde, João Pereira assinou o aditamento."]
    res = detect(texts, types=["PESSOA"])
    assert ("PESSOA", "João Pereira") in _types(res[0])
    assert ("PESSOA", "João Pereira") in _types(res[1])


def test_always_never():
    res = detect(["Projeto Atlântida da empresa Gamma."],
                 types=["PESSOA"], always=[{"term": "atlântida", "type": None}], never=["Gamma"])[0]
    assert ("TERMO", "Atlântida") in _types(res)
    assert all(e["text"] != "Gamma" for e in res)


def test_normalize():
    assert normalize("TELEFONE", "+351 912 345 678") == "912345678"
    assert normalize("IBAN", "0002 0123 12345678901 54") == "PT50000201231234567890154"
    assert normalize("PESSOA", "JOÃO  Pereira") == "joão pereira"


def test_chunker_pages_and_tokens():
    pages = [{"page": 1, "text": ("Parágrafo [PESSOA_1] " * 60).strip()},
             {"page": 2, "text": ("Outro texto [NIF_1] aqui. " * 80).strip()}]
    ch = chunk(pages, target_words=100, overlap_words=20)
    assert len(ch) >= 3
    assert ch[0]["page_from"] == 1
    assert ch[-1]["page_to"] == 2
    for c in ch:
        assert c["words"] <= 100
        for w in c["text"].split():
            if "[" in w:
                assert w.startswith("[") and "]" in w


def test_api_auth_and_extract():
    client = TestClient(app)
    assert client.get("/types").status_code == 401
    assert client.get("/types", headers=H).status_code == 200
    data = "Cliente: Maria Fernandes\nNIF 123456789\n".encode()
    r = client.post("/extract", headers=H, files={"file": ("doc.txt", io.BytesIO(data), "text/plain")})
    assert r.status_code == 200
    j = r.json()
    assert j["page_count"] == 1 and "123456789" in j["pages"][0]["text"]
    r = client.post("/detect", headers=H, json={"texts": [j["pages"][0]["text"]]})
    assert r.status_code == 200
    assert any(e["type"] == "NIF" for e in r.json()["results"][0])
    r = client.post("/extract", headers=H, files={"file": ("x.exe", io.BytesIO(b"MZ"), "application/octet-stream")})
    assert r.status_code == 415


def test_pdf_strip_repeated(tmp_path):
    import fitz
    from app.extract import extract
    doc = fitz.open()
    for i in range(5):
        p = doc.new_page()
        p.insert_text((50, 50), "EMPRESA EXEMPLO LDA - Confidencial")
        p.insert_text((50, 100), f"Clausula {i + 1}: texto do contrato.")
        p.insert_text((50, 800), f"Pagina {i + 1} de 5")
    f = tmp_path / "t.pdf"
    doc.save(str(f))
    r = extract(str(f), "t.pdf", ocr_mode="off")
    assert r["removed_repeated_lines"] == 10
    assert r["pages"][2]["text"] == "Clausula 3: texto do contrato."


def test_embed_dims_check(monkeypatch):
    import httpx
    from app import embed as emb

    def handler(request):
        n = len(__import__("json").loads(request.content)["input"])
        return httpx.Response(200, json={"embeddings": [[0.1] * 1024 for _ in range(n)]})

    real = httpx.Client
    monkeypatch.setattr(emb.httpx, "Client", lambda **kw: real(transport=httpx.MockTransport(handler), **kw))
    out = emb.embed(["a"] * 20)
    assert out["dims"] == 1024 and len(out["embeddings"]) == 20
    monkeypatch.setattr(emb.config, "EMBED_DIMS", 768)
    try:
        emb.embed(["a"])
        assert False
    except emb.EmbedError:
        pass


def test_all_caps_names_and_surnames():
    t = ["CONTRATO DE PRESTAÇÃO DE SERVIÇOS\n"
         "Presentes: ANTÓNIO JOSÉ DA SILVA e Joana Ferreira Lopes.\n"
         "O SILVA abriu a sessão e a Lopes aceitou. Assinatura: Silva."]
    res = detect(t, types=["PESSOA"])[0]
    got = {e["text"]: e for e in res}
    assert "ANTÓNIO JOSÉ DA SILVA" in got
    assert not any("CONTRATO" in e["text"] or "SERVIÇOS" in e["text"] for e in res)
    # apelidos sozinhos com o normalizado do nome completo (o PHP dá o mesmo marcador)
    assert got["SILVA"]["normalized"] == "antónio josé da silva"
    assert got["Silva"]["normalized"] == "antónio josé da silva"
    assert got["Lopes"]["normalized"] == "joana ferreira lopes"


def test_ambiguous_surname_not_merged():
    res = detect(["Ana Ribeiro e Carlos Ribeiro reuniram-se. O Ribeiro saiu cedo."], types=["PESSOA"])[0]
    lone = [e for e in res if e["text"] == "Ribeiro"]
    assert all(e["normalized"] == "ribeiro" for e in lone)   # não é atribuído a nenhum dos dois


@pytest.mark.skipif(not shutil.which("soffice"), reason="LibreOffice não instalado")
def test_legacy_formats(tmp_path):
    from docx import Document
    from openpyxl import Workbook
    d = Document()
    d.add_paragraph("Contrato com Maria Fernandes, NIF 123456789.")
    d.save(tmp_path / "a.docx")
    wb = Workbook()
    wb.active["A1"] = "Cliente"
    wb.active["B1"] = "Rui Tavares 912345678"
    wb.save(tmp_path / "b.xlsx")
    for src, fmt in (("a.docx", "doc"), ("a.docx", "odt"), ("a.docx", "rtf"), ("b.xlsx", "xls"), ("b.xlsx", "ods")):
        subprocess.run(["soffice", f"-env:UserInstallation=file://{tmp_path}/lo", "--headless",
                        "--convert-to", fmt, "--outdir", str(tmp_path), str(tmp_path / src)],
                       check=True, capture_output=True, timeout=180)
    client = TestClient(app)
    for name, needle in (("a.doc", "123456789"), ("a.odt", "Maria Fernandes"), ("a.rtf", "123456789"),
                         ("b.xls", "Rui Tavares"), ("b.ods", "912345678")):
        data = (tmp_path / name).read_bytes()
        r = client.post("/extract", headers=H, files={"file": (name, io.BytesIO(data), "application/octet-stream")})
        assert r.status_code == 200, (name, r.text)
        j = r.json()
        assert j["ext"] == "." + name.split(".")[1] and j.get("converted_from")
        assert needle in " ".join(p["text"] for p in j["pages"]), name
    # ficheiro corrompido: nunca rebenta o serviço (500)
    r = client.post("/extract", headers=H, files={"file": ("x.doc", io.BytesIO(b"lixo" * 10), "application/msword")})
    assert r.status_code in (415, 200)


def test_document_titles_not_people():
    res = detect(["Relatório Girassol. Responsável: Marta Sousa Pinto."], types=["PESSOA"])[0]
    assert ("PESSOA", "Marta Sousa Pinto") in _types(res)
    assert not any("Girassol" in e["text"] for e in res)


def test_invoice_companies_ids_lowercase():
    t = ["Hetzner Online GmbH\nIndustriestr. 25\nMs. maria cardoso\nrua fernando pessoa, 28\n"
         "Customer ID: K1176832423\nVAT-ID: PT165571276\n"
         "A Alfa Soluções, Lda. e o Banco Exemplo, S.A. assinaram o contrato n.º CT-2026/0042.\n"
         "Na rua de baixo havia 3 casas."]
    got = _types(detect(t)[0])
    for exp in [("EMPRESA", "Hetzner Online GmbH"), ("MORADA", "Industriestr. 25"), ("PESSOA", "maria cardoso"),
                ("MORADA", "rua fernando pessoa, 28"), ("IDENTIFICADOR", "K1176832423"), ("NIF", "PT165571276"),
                ("EMPRESA", "Alfa Soluções, Lda."), ("EMPRESA", "Banco Exemplo, S.A."), ("IDENTIFICADOR", "CT-2026/0042")]:
        assert exp in got, exp
    assert not any("havia" in v for _, v in got)    # texto corrido não é morada


def test_birth_date_and_case_number():
    t = ["Nascido em 12/03/1980. Data de nascimento: 5 de maio de 1975. Processo n.º 1234/20.5T8LSB. "
         "Reunião marcada para 12/03/2026. Passaporte n.º CA123456."]
    got = _types(detect(t)[0])
    assert ("DATA_NASCIMENTO", "12/03/1980") in got and ("DATA_NASCIMENTO", "5 de maio de 1975") in got
    assert ("PROCESSO", "1234/20.5T8LSB") in got and ("IDENTIFICADOR", "CA123456") in got
    assert not any(v == "12/03/2026" for _, v in got)   # uma data sem etiqueta não é dado pessoal


def test_llm_check_uses_only_values_found_in_text(monkeypatch):
    from app import llmcheck
    monkeypatch.setattr(llmcheck, "entities", lambda text, types: [("PESSOA", "joaquim tavares"), ("PESSOA", "nome inventado")])
    res = detect(["Presente o engenheiro joaquim tavares."], types=["PESSOA"], llm=True)[0]
    assert [(e["text"], e["source"]) for e in res] == [("joaquim tavares", "llm")]


def test_render_pdf_docx_txt():
    import io, zipfile
    import fitz
    pages = [{"page": 1, "text": "Entre [PESSOA_1], NIF [NIF_1].\nPagamento ao IBAN [IBAN_1]."},
             {"page": 2, "text": "Assinado por [PESSOA_1] e [PESSOA_2]."}]
    body = {"title": "contrato.pdf", "pages": pages}
    client = TestClient(app)
    for mode in ("tokens", "redact"):
        r = client.post("/render", json=dict(body, format="pdf", mode=mode), headers=H)
        assert r.status_code == 200 and r.headers["content-type"] == "application/pdf"
        doc = fitz.open("pdf", r.content)
        assert doc.page_count == 2 or doc.page_count == 1
        t = "".join(p.get_text() for p in doc)
        assert ("[PESSOA_2]" in t) if mode == "tokens" else ("████████" in t and "[PESSOA" not in t)
        r = client.post("/render", json=dict(body, format="docx", mode=mode), headers=H)
        x = zipfile.ZipFile(io.BytesIO(r.content)).read("word/document.xml").decode()
        assert r.status_code == 200 and (("[NIF_1]" in x) if mode == "tokens" else ("[NIF" not in x))
    r = client.post("/render", json=dict(body, format="txt", mode="redact"), headers=H)
    assert r.status_code == 200 and "[IBAN" not in r.text and "████████" in r.text
    assert client.post("/render", json=dict(body, format="exe", mode="tokens"), headers=H).status_code == 422
    assert client.post("/render", json=dict(body, format="pdf", mode="tokens")).status_code in (401, 403)


def test_secrets():
    t = ["api_key = \"sk-ant-api03-AbCdEf1234567890XyZ_abcdefghijk\"; AWS AKIAIOSFODNN7EXAMPLE.\n"
         "DATABASE_URL=postgres://admin:S3gr3d0!x@db.local:5432/app\npassword: Ver@o2026\n"
         "Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U\n"
         "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA1234\n-----END RSA PRIVATE KEY-----\n"
         "commit 3f2a9c1d4e5b6a7c8d9e0f1a2b3c4d5e6f7a8b9c, token: ${API_TOKEN}, password: ******, "
         "referência ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefgh"]
    res = detect(t, types=["SEGREDO"])[0]
    got = {e["text"] for e in res}
    for v in ["sk-ant-api03-AbCdEf1234567890XyZ_abcdefghijk", "AKIAIOSFODNN7EXAMPLE", "S3gr3d0!x", "Ver@o2026"]:
        assert v in got, v
    assert any(v.startswith("eyJhbGci") for v in got) and any(v.startswith("-----BEGIN RSA") for v in got)
    assert not any("3f2a9c1d" in v or "API_TOKEN" in v or "***" in v or "ABCDEFGH" in v for v in got)
    # dois segredos que só diferem nas maiúsculas não se juntam
    a, b = detect(["password: AbcDef123", "password: abcdef123"], types=["SEGREDO"])
    assert a[0]["normalized"] != b[0]["normalized"]


def test_redact_original_text_and_scan():
    import fitz
    d = fitz.open(); p = d.new_page()
    p.insert_text((72, 100), "Contrato entre Marta Sousa Pinto, NIF 123 456 789.", fontsize=11)
    d.set_metadata({"author": "Marta Sousa Pinto"})
    pdf = d.tobytes()
    items = json.dumps([{"value": "Marta Sousa Pinto", "label": "[PESSOA_1]"}, {"value": "123 456 789", "label": "[NIF_1]"},
                        {"value": "Não Existe", "label": "[X_1]"}])
    client = TestClient(app)
    r = client.post("/redact", headers=H, files={"file": ("c.pdf", pdf, "application/pdf")}, data={"items": items, "mode": "tokens"})
    assert r.status_code == 200 and r.headers["x-redact-found"] == "2" and r.headers["x-redact-missing"] == "1"
    out = fitz.open("pdf", r.content)
    txt = "".join(pg.get_text() for pg in out)
    assert "Marta" not in txt and "123 456 789" not in txt and "[PESSOA_1]" in txt and "Aviso do IDDMask" in txt
    assert "Marta" not in (out.metadata.get("author") or "")
    # digitalizado (só imagem): OCR com caixas por palavra
    if shutil.which("tesseract"):
        pix = d[0].get_pixmap(dpi=200)
        s = fitz.open(); sp = s.new_page(width=d[0].rect.width, height=d[0].rect.height); sp.insert_image(sp.rect, pixmap=pix)
        r = client.post("/redact", headers=H, files={"file": ("s.pdf", s.tobytes(), "application/pdf")},
                        data={"items": items, "mode": "redact"})
        assert r.status_code == 200 and r.headers["x-redact-found"] == "2"
    assert client.post("/redact", headers=H, files={"file": ("c.pdf", pdf, "application/pdf")}, data={"items": "x", "mode": "redact"}).status_code == 422
