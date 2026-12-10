"""
IDDMask NLP Service v2.0.0
Deteção de dados sensíveis em texto português.

Fontes de deteção (por ordem de prioridade):
  4  termos "always" do projeto (lista de termos a mascarar sempre)
  3  padrões com validação (NIF, NISS, CC, IBAN/NIB, cartão, email, IP, telefone)
  2  padrões sem validação forte (morada, código postal, matrícula)
  1  NER spaCy (pessoas, organizações, locais)

Conflitos: ganha a prioridade mais alta, depois o trecho mais longo, depois a pontuação.
Este módulo só DETETA. O mascaramento (tokens, mapa cifrado) é feito no PHP.
"""
from __future__ import annotations

import ipaddress
import math
import re
import threading
import unicodedata
from dataclasses import dataclass, asdict

from . import config
from .validators import (
    only_digits, valid_cc, valid_iban, valid_luhn, valid_nib, valid_nif, valid_niss,
)

ALL_TYPES = [
    "PESSOA", "ORGANIZACAO", "LOCAL", "MORADA", "CODIGO_POSTAL", "NIF", "NISS", "CC",
    "IBAN", "CARTAO_PAGAMENTO", "TELEFONE", "EMAIL", "MATRICULA", "IP", "TERMO",
    "EMPRESA", "IDENTIFICADOR", "DATA_NASCIMENTO", "PROCESSO", "SEGREDO",
]

NER_TYPES = {"PESSOA", "ORGANIZACAO", "LOCAL"}
SPACY_LABELS = {"PER": "PESSOA", "ORG": "ORGANIZACAO", "LOC": "LOCAL"}


@dataclass
class Entity:
    text_index: int
    start: int
    end: int
    text: str
    type: str
    score: float
    source: str          # always | pattern | ner | propagated
    priority: int
    normalized: str = ""

    def length(self) -> int:
        return self.end - self.start

    def public(self) -> dict:
        d = asdict(self)
        d.pop("priority")
        d.pop("text_index")
        return d


# --------------------------------------------------------------------------- #
# spaCy (carregado uma vez por processo)
# --------------------------------------------------------------------------- #
_nlp = None
_nlp_lock = threading.Lock()


def get_nlp():
    global _nlp
    if _nlp is None:
        with _nlp_lock:
            if _nlp is None:
                import spacy
                nlp = spacy.load(config.SPACY_MODEL)
                keep = {"tok2vec", "ner"}
                nlp.select_pipes(disable=[p for p in nlp.pipe_names if p not in keep])
                nlp.max_length = max(nlp.max_length, config.MAX_DETECT_CHARS + 1000)
                _nlp = nlp
    return _nlp


# --------------------------------------------------------------------------- #
# Padrões
# --------------------------------------------------------------------------- #
UP = "A-ZÀ-ÖØ-Ý"          # maiúsculas (incl. acentuadas)
WORDCH = r"\wºª'’.\-"

RE_EMAIL = re.compile(r"(?<![\w.+\-])[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}(?![\w\-])")

RE_IBAN_COMPACT = re.compile(r"(?<![A-Za-z0-9])[A-Z]{2}\d{2}[A-Z0-9]{11,30}(?![A-Za-z0-9])")
RE_IBAN_GROUPED = re.compile(r"(?<![A-Za-z0-9])[A-Z]{2}\d{2}(?:[ ][A-Z0-9]{4}){2,7}(?:[ ][A-Z0-9]{1,4})?(?![A-Za-z0-9])")
RE_NIB = re.compile(r"(?<![\d])\d{4}[ .]?\d{4}[ .]?\d{11}[ .]?\d{2}(?![\d])")

RE_CARD = re.compile(r"(?<![\d])[3-6]\d{3}(?:[ \-]?\d){9,15}(?![\d])")

RE_NIF = re.compile(r"(?<![\w])(?:PT[ ]?)?(\d{3}[ .]?\d{3}[ .]?\d{3})(?![\d])")
RE_NISS = re.compile(r"(?<![\d])[12]\d{10}(?![\d])")
RE_CC = re.compile(r"(?<![\w])\d{8}[ ]?\d[ ]?[A-Z0-9]{2}[ ]?\d(?![\w])")

RE_PHONE_PT = re.compile(
    r"(?<![\w+])((?:\+|00)351[ .\-]?)?((?:9[1236]\d|2\d{2}|30\d|70[78]|80[08])(?:[ .\-]?\d{3}){2})(?![\d])"
)
RE_PHONE_INTL = re.compile(r"(?<![\w+])\+(?!351)\d{1,3}(?:[ .\-]?\d){7,13}(?![\d])")

RE_POSTAL = re.compile(r"(?<![\d\-])\d{4}-\d{3}(?![\d\-])")

RE_PLATE = re.compile(r"(?<![\w\-])([A-Z]{2}|\d{2})-([A-Z]{2}|\d{2})-([A-Z]{2}|\d{2})(?![\w\-])")
_PLATE_OK = {("L", "D", "D"), ("D", "D", "L"), ("D", "L", "D"), ("L", "D", "L")}

RE_IPV4 = re.compile(r"(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?!\.?\d)")
RE_IPV6 = re.compile(r"(?<![\w:])(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(?![\w:])")

_STREET = (
    r"(?i:rua|r\.|avenida|av\.|av|travessa|tv\.|largo|praça|praca|pç\.|estrada|beco|calçada|calcada|"
    r"alameda|urbanização|urbanizacao|urb\.|bairro|lugar|rotunda|caminho|quinta|praceta|parque|"
    r"zona industrial|z\.\s?i\.)"
)
RE_ADDRESS = re.compile(
    r"(?<![\w])" + _STREET +
    rf"(?:\s+(?:(?:d[aeo]s?|e|de)\s+)?[{UP}0-9][{WORDCH}]*)+"
    r"(?:\s*,?\s*(?:n\.?\s?º|nº|n\.|número|numero|no\.)?\s*\d{1,5}[A-Za-z]?(?![\d\-])"
    r"(?:\s*,?\s*\d{1,2}\s*\.?\s*º\s*(?:(?i:esq|dto|dt|frt|frente|direito|esquerdo)\.?)?)?)?"
)

# Moradas em minúsculas ("rua fernando pessoa, 28"): só com vírgula ou "n.º" antes do número de porta,
# para não apanhar texto corrido ("na rua de baixo havia 3 casas")
RE_ADDRESS_LC = re.compile(
    r"(?<![\w])(?i:rua|avenida|av\.|travessa|largo|praça|praca|estrada|calçada|calcada|alameda|urbanização|urbanizacao|praceta|bairro)"
    r"(?:[ \t]+[\w'’.\-]+){1,7}?(?:[ \t]*,[ \t]*(?:n\.?\s?º|nº|n\.)?|[ \t]+(?:n\.?\s?º|nº|n\.))[ \t]*\d{1,5}[A-Za-z]?(?![\d\-])"
)
# Moradas estrangeiras comuns em faturas: "Industriestr. 25", "Hauptstraße 3a", "12 Baker Street"
RE_ADDRESS_FOREIGN = re.compile(
    rf"(?<![\w])[{UP}][\w\-]*(?:straße|strasse|str\.|gasse|weg|platz|allee|ring|damm)[ \t]+\d{{1,4}}[a-z]?(?![\d\w])"
    rf"|(?<![\w])\d{{1,5}}[ \t]+[{UP}][\w\-]*(?:[ \t]+[{UP}][\w\-]*){{0,3}}[ \t]+(?:Street|St\.|Road|Rd\.|Avenue|Ave\.|Lane|Ln\.|Drive|Boulevard|Blvd\.)(?![\w])"
)
# Empresas com forma jurídica ("Hetzner Online GmbH", "Alfa Soluções, Lda.", "Banco X, S.A.")
_LEGAL_FORM = (
    r"(?:,?[ \t]+(?:Unipessoal,?[ \t]+)?(?:Lda|Limitada|S\.A|SGPS,?[ \t]*S\.A|Unipessoal)\.?"
    r"|[ \t]+(?:GmbH(?:[ \t]*&[ \t]*Co\.?[ \t]*KG)?|AG|KG|Ltd\.?|Limited|LLC|Inc\.?|Corp\.?|PLC|S\.L\.U?|SLU|S\.A\.R\.L|SARL|SAS|B\.V\.?|BV|N\.V\.?|S\.p\.A\.?|S\.r\.l\.?|Oy|AB|ApS))"
    r"(?![\w])"
)
RE_COMPANY = re.compile(
    rf"(?<![\w])[{UP}0-9][\w&'’\-]*(?:[ \t]+(?:(?:d[aeo]s?|e|&|und|and|of)[ \t]+)?[{UP}0-9&][\w&'’.\-]*){{0,5}}" + _LEGAL_FORM
)
# N.º de cliente, conta, contrato, apólice, utente: o valor a seguir à etiqueta
RE_IDENT = re.compile(
    r"(?i:(?:customer|client|cliente)[ \t]*(?:id|no\.?|n\.?\s?º|nº|number|número|numero|code|código)"
    r"|(?:id|n\.?\s?º|nº|número|numero|código)[ \t]+(?:de|do)[ \t]+(?:cliente|conta|contrato|utente|apólice|apolice|sócio|socio)"
    r"|(?:account|contract|policy|member)[ \t]*(?:id|no\.?|number)"
    r"|(?:conta|contrato|apólice|apolice|utente|passaporte|carta[ \t]+de[ \t]+condução|cartão[ \t]+de[ \t]+utente)[ \t]+(?:n\.?\s?º|nº|n\.)"
    r"|(?:passport|driving[ \t]+licen[cs]e)[ \t]*(?:no\.?|number))"
    r"[ \t]*[:#.]?[ \t]*([A-Z0-9][A-Z0-9\-/.]{3,24}[A-Z0-9])(?![\w])"
)
# Nomes depois de um tratamento, mesmo em minúsculas ("Ms. maria cardoso", "Exma. Sra. ana silva")
RE_HONORIFIC_NAME = re.compile(
    r"(?<![\w])(?:Mr|Mrs|Ms|Miss|Dr|Dra|Sr|Sra|Exmo|Exma|Herr|Frau)\.?[ \t]+"
    r"((?:[A-Za-zÀ-ÖØ-öø-ÿ'’\-]{2,})(?:[ \t]+(?:(?:d[aeo]s?|e|de|van|von|der|del)[ \t]+)?[A-Za-zÀ-ÖØ-öø-ÿ'’\-]{2,}){1,4})"
)

# Data de nascimento: só com a etiqueta (uma data sozinha não é dado pessoal)
_MONTHS = r"(?:janeiro|fevereiro|março|marco|abril|maio|junho|julho|agosto|setembro|outubro|novembro|dezembro)"
RE_BIRTH = re.compile(
    r"(?i:data\s+de\s+nascimento|nascid[oa]s?(?:\s+(?:a|em|no\s+dia))?|date\s+of\s+birth|d\.o\.b\.?|dob|born(?:\s+on)?)"
    r"\s*[:\-]?\s*"
    rf"(\d{{1,2}}[/.\-]\d{{1,2}}[/.\-](?:\d{{4}}|\d{{2}})|\d{{4}}-\d{{2}}-\d{{2}}|\d{{1,2}}\s+de\s+(?i:{_MONTHS})\s+de\s+\d{{4}})"
)
# N.º de processo judicial (formato CITIUS): 1234/20.5T8LSB, 567/19.0TBAVR, 12/21.3YRPRT
RE_PROCESSO = re.compile(r"(?<![\w/])\d{1,6}/\d{2}\.\d[A-Z]{1,5}[A-Z0-9\-]{0,8}(?![\w])")

# --------------------------------------------------------------------------- #
# Segredos (v2.2.2): chaves de API, tokens, chaves privadas, palavras-passe
# --------------------------------------------------------------------------- #
RE_PEM = re.compile(
    r"-----BEGIN (?:RSA |EC |DSA |OPENSSH |ENCRYPTED |PGP )?PRIVATE KEY(?: BLOCK)?-----[\s\S]*?"
    r"-----END (?:RSA |EC |DSA |OPENSSH |ENCRYPTED |PGP )?PRIVATE KEY(?: BLOCK)?-----")
# formatos conhecidos: o valor inteiro é o segredo
RE_SECRET_KNOWN = re.compile(
    r"(?<![A-Za-z0-9_\-])(?:"
    r"sk-ant-[A-Za-z0-9_\-]{20,}"                       # Anthropic
    r"|sk-(?:proj-|svcacct-)?[A-Za-z0-9_\-]{32,}"       # OpenAI
    r"|(?:AKIA|ASIA)[0-9A-Z]{16}"                       # AWS access key id
    r"|gh[pousr]_[A-Za-z0-9]{36,}|github_pat_[A-Za-z0-9_]{40,}"   # GitHub
    r"|glpat-[A-Za-z0-9_\-]{20,}"                       # GitLab
    r"|AIza[0-9A-Za-z_\-]{35}"                          # Google
    r"|xox[abprs]-[A-Za-z0-9\-]{10,}"                   # Slack
    r"|(?:sk|rk|pk)_(?:live|test)_[A-Za-z0-9]{16,}"     # Stripe
    r"|SG\.[A-Za-z0-9_\-]{16,}\.[A-Za-z0-9_\-]{16,}"    # SendGrid
    r"|hf_[A-Za-z0-9]{30,}"                             # Hugging Face
    r"|eyJ[A-Za-z0-9_\-]{10,}\.eyJ[A-Za-z0-9_\-]{10,}\.[A-Za-z0-9_\-]{10,}"   # JWT
    r")(?![A-Za-z0-9_\-])")
# credenciais num URL: mysql://user:SEGREDO@host
RE_SECRET_URL = re.compile(r"(?i)\b(?:[a-z][a-z0-9+.\-]{1,20})://[^\s:/@]+:([^\s@/]{3,})@")
# etiqueta + valor: password: xxx, api_key = "xxx", token: xxx, palavra-passe: xxx
RE_SECRET_LABEL = re.compile(
    r"(?i)(?<![\w])(?:pass(?:word|wd)?|pwd|senha|palavra[- ]passe|contrase[ñn]a|"
    r"api[_\- ]?key|apikey|secret(?:[_\- ]?key)?|client[_\- ]?secret|access[_\- ]?key|auth[_\- ]?token|"
    r"token|bearer|chave(?: (?:da )?api)?|private[_\- ]?key)"
    r"[\"']?\s*(?:[:=]|=>|\bé\b)\s*[\"']?([^\s\"',;]{6,200})")
RE_BEARER = re.compile(r"(?i)\b(?:Authorization:\s*)?Bearer\s+([A-Za-z0-9_\-\.=:/+]{16,})")
# sequência longa e aleatória sem etiqueta (letras maiúsculas, minúsculas e dígitos)
RE_SECRET_BLOB = re.compile(r"(?<![A-Za-z0-9_\-/+=])[A-Za-z0-9_\-+/=]{32,}(?![A-Za-z0-9_\-/+=])")


def _entropy(s: str) -> float:
    if not s:
        return 0.0
    n = len(s)
    return -sum(c / n * math.log2(c / n) for c in (s.count(ch) for ch in set(s)))


def _looks_random(v: str, min_entropy: float = 3.5) -> bool:
    classes = sum(bool(re.search(p, v)) for p in (r"[a-z]", r"[A-Z]", r"\d"))
    return classes >= 2 and _entropy(v) >= min_entropy


RE_NIF_CTX = re.compile(r"(?i)(nif|nipc|contribuinte|n\.?\s?i\.?\s?f|tax\s?id|vat)")
RE_PHONE_CTX = re.compile(r"(?i)(tel|telef|telem|tlm|tlf|móvel|movel|fax|contacto|phone|ligar|whatsapp)")

_TITLES = re.compile(
    r"^(?:(?:Exm[oa]s?\.?|Ex\.?m[oa]s?\.?|Sr\.?|Sra\.?|Srs\.?|Senhor[a]?|Dr\.?|Dra\.?|Dr\.ª|Eng\.?|Enga\.?|Eng\.ª|"
    r"Prof\.?|Prof\.ª|Profª|Arq\.?|D\.)\s+)+"
)

# Termos que o NER confunde com nomes/locais/organizações em documentos portugueses
_NER_STOP = {
    "exmo", "exma", "exmos", "senhor", "senhora", "requerente", "requerido", "requerida", "autor", "autora",
    "réu", "ré", "arguido", "arguida", "tribunal", "artigo", "cláusula", "clausula", "contrato", "outorgante",
    "primeiro outorgante", "segundo outorgante", "terceiro outorgante", "cliente", "fornecedor", "anexo",
    "assunto", "data", "nif", "nipc", "niss", "iban", "nib", "swift", "bic", "iva", "lda", "lda.", "s.a.",
    "unipessoal", "dr", "dra", "eng", "enga", "prof", "sr", "sra", "telemóvel", "telemovel", "telefone",
    "email", "e-mail", "morada", "sede", "código postal", "codigo postal", "localidade", "considerando",
    "parágrafo", "paragrafo", "alínea", "alinea", "número", "numero", "página", "pagina", "total", "subtotal",
}

# Tipos de documento: um "nome" que comece por um destes é um título, não uma pessoa
_DOC_WORDS = {
    "relatório", "relatorio", "contrato", "ata", "fatura", "recibo", "proposta", "orçamento", "orcamento",
    "anexo", "processo", "certidão", "certidao", "declaração", "declaracao", "procuração", "procuracao",
    "acordo", "adenda", "aditamento", "ofício", "oficio", "memorando", "parecer", "projeto", "plano",
    "regulamento", "caderno", "auto", "requerimento", "notificação", "notificacao", "minuta",
}


# --------------------------------------------------------------------------- #
# Normalização (usada no PHP para o HMAC do valor -> mesmo token)
# --------------------------------------------------------------------------- #
def normalize(etype: str, value: str) -> str:
    v = unicodedata.normalize("NFC", value).strip()
    if etype in {"NIF", "NISS", "CARTAO_PAGAMENTO"}:
        return only_digits(v)
    if etype == "TELEFONE":
        d = only_digits(v)
        if d.startswith("00351"):
            d = d[5:]
        elif d.startswith("351") and len(d) == 12:
            d = d[3:]
        return d
    if etype == "IBAN":
        s = re.sub(r"[\s.]", "", v).upper()
        if s.isdigit() and len(s) == 21:      # NIB -> IBAN PT
            s = "PT50" + s
        return s
    if etype == "CC":
        return re.sub(r"\s", "", v).upper()
    if etype == "EMAIL":
        return v.lower()
    if etype == "MATRICULA":
        return v.upper()
    if etype == "PROCESSO":
        return v.upper()
    if etype == "SEGREDO":
        return v           # maiúsculas e minúsculas contam: dois segredos diferentes nunca se juntam
    if etype == "IDENTIFICADOR":
        return re.sub(r"\s", "", v).upper()
    if etype == "EMPRESA":
        return re.sub(r"[\s,.]+", " ", v).strip().casefold()
    if etype == "IP":
        try:
            return str(ipaddress.ip_address(v))
        except ValueError:
            return v
    return re.sub(r"\s+", " ", v).casefold()


# --------------------------------------------------------------------------- #
# Detetores
# --------------------------------------------------------------------------- #
def _ctx_before(text: str, start: int, n: int = 30) -> str:
    return text[max(0, start - n):start]


def _patterns(ti: int, text: str, types: set[str]) -> list[Entity]:
    out: list[Entity] = []

    def add(m_start, m_end, etype, score, prio):
        if etype in types:
            out.append(Entity(ti, m_start, m_end, text[m_start:m_end], etype, round(score, 3), "pattern", prio))

    if "SEGREDO" in types:
        for m in RE_PEM.finditer(text):
            add(m.start(), m.end(), "SEGREDO", 1.0, 5)
        for m in RE_SECRET_KNOWN.finditer(text):
            add(m.start(), m.end(), "SEGREDO", 0.98, 5)
        for m in RE_SECRET_URL.finditer(text):
            add(m.start(1), m.end(1), "SEGREDO", 0.95, 5)
        for m in RE_BEARER.finditer(text):
            add(m.start(1), m.end(1), "SEGREDO", 0.95, 5)
        for m in RE_SECRET_LABEL.finditer(text):
            v = m.group(1).rstrip(".")
            # palavra-passe: qualquer valor; chaves e tokens: só se parecer aleatório
            is_pw = re.match(r"(?i)pass|pwd|senha|palavra|contrase", m.group(0))
            if v and (is_pw or _looks_random(v, 3.0)) and not re.fullmatch(r"(?i)\*+|x+|null|none|true|false|\$\{?\w+\}?|<[^>]*>", v):
                add(m.start(1), m.start(1) + len(v), "SEGREDO", 0.9, 5)
        for m in RE_SECRET_BLOB.finditer(text):
            v = m.group()
            if re.fullmatch(r"[0-9a-fA-F]+", v):      # hashes hexadecimais (commits, sha256): não
                continue
            if _looks_random(v, 4.2) and re.search(r"[a-z]", v) and re.search(r"[A-Z]", v) and re.search(r"\d", v):
                add(m.start(), m.end(), "SEGREDO", 0.8, 4)

    if "EMAIL" in types:
        for m in RE_EMAIL.finditer(text):
            add(m.start(), m.end(), "EMAIL", 0.95, 3)

    if "IBAN" in types:
        for m in RE_IBAN_COMPACT.finditer(text):
            if valid_iban(m.group()):
                add(m.start(), m.end(), "IBAN", 0.99, 3)
        for m in RE_IBAN_GROUPED.finditer(text):
            cand = m.group()
            # se o grupo final "comeu" uma palavra a seguir, vai cortando grupos
            while len(cand.replace(" ", "")) >= 15 and not valid_iban(cand):
                if " " not in cand:
                    break
                cand = cand.rsplit(" ", 1)[0]
            if valid_iban(cand):
                add(m.start(), m.start() + len(cand), "IBAN", 0.99, 3)
        for m in RE_NIB.finditer(text):
            if valid_nib(m.group()):
                add(m.start(), m.end(), "IBAN", 0.97, 3)

    if "CARTAO_PAGAMENTO" in types:
        for m in RE_CARD.finditer(text):
            if valid_luhn(m.group()):
                add(m.start(), m.end(), "CARTAO_PAGAMENTO", 0.9, 3)

    if "CC" in types:
        for m in RE_CC.finditer(text):
            if valid_cc(m.group()):
                add(m.start(), m.end(), "CC", 0.97, 3)

    if "NISS" in types:
        for m in RE_NISS.finditer(text):
            if valid_niss(m.group()):
                score = 0.9 + (0.08 if re.search(r"(?i)(niss|seg\.?\s?social|segurança social)", _ctx_before(text, m.start())) else 0)
                add(m.start(), m.end(), "NISS", score, 3)

    if "NIF" in types:
        for m in RE_NIF.finditer(text):
            digits_part = m.group(1)
            if not valid_nif(digits_part):
                continue
            score = 0.85
            if RE_NIF_CTX.search(_ctx_before(text, m.start())):
                score += 0.3
            if re.fullmatch(r"\d{9}", digits_part):
                score += 0.05
            if m.group().upper().startswith("PT"):
                score += 0.1
            add(m.start(), m.end(), "NIF", score, 3)

    if "TELEFONE" in types:
        for m in RE_PHONE_PT.finditer(text):
            number = m.group(2)
            score = 0.8 if number[0] == "9" else 0.7
            if m.group(1):
                score += 0.3
            if re.search(r"[ .\-]", number):
                score += 0.1
            if RE_PHONE_CTX.search(_ctx_before(text, m.start())):
                score += 0.3
            add(m.start(), m.end(), "TELEFONE", score, 3)
        for m in RE_PHONE_INTL.finditer(text):
            add(m.start(), m.end(), "TELEFONE", 0.85, 3)

    if "IP" in types:
        for m in RE_IPV4.finditer(text):
            try:
                ipaddress.IPv4Address(m.group())
                add(m.start(), m.end(), "IP", 0.85, 3)
            except ValueError:
                pass
        for m in RE_IPV6.finditer(text):
            s = m.group()
            if s.count(":") < 2 or len(s) < 6:
                continue
            try:
                ipaddress.IPv6Address(s)
                add(m.start(), m.end(), "IP", 0.85, 3)
            except ValueError:
                pass

    if "CODIGO_POSTAL" in types:
        for m in RE_POSTAL.finditer(text):
            add(m.start(), m.end(), "CODIGO_POSTAL", 0.7, 2)

    if "MATRICULA" in types:
        for m in RE_PLATE.finditer(text):
            shape = tuple("D" if g.isdigit() else "L" for g in m.groups())
            if shape in _PLATE_OK:
                add(m.start(), m.end(), "MATRICULA", 0.8, 2)

    if "MORADA" in types:
        for m in RE_ADDRESS.finditer(text):
            s, e = m.start(), m.end()
            while e > s and text[e - 1] in " ,.;:-":
                e -= 1
            if e - s >= 6:
                add(s, e, "MORADA", 0.7, 2)
        for rx in (RE_ADDRESS_LC, RE_ADDRESS_FOREIGN):
            for m in rx.finditer(text):
                add(m.start(), m.end(), "MORADA", 0.7, 2)

    if "EMPRESA" in types:
        for m in RE_COMPANY.finditer(text):
            st, val = m.start(), m.group()
            # artigo ou preposição no início da frase ("A Alfa Soluções, Lda.") não faz parte do nome
            lead = re.match(r"(?:(?:A|O|As|Os|À|Ao|Aos|Às|Da|Do|Das|Dos|De|Na|No|Nas|Nos|Pela|Pelo|E|The)[ \t]+)+", val)
            if lead and len(val) - lead.end() >= 3:
                st += lead.end()
                val = val[lead.end():]
            if val.split()[0].casefold() in _NER_STOP:
                continue
            add(st, m.end(), "EMPRESA", 0.85, 2)

    if "DATA_NASCIMENTO" in types:
        for m in RE_BIRTH.finditer(text):
            add(m.start(1), m.end(1), "DATA_NASCIMENTO", 0.9, 3)

    if "PROCESSO" in types:
        for m in RE_PROCESSO.finditer(text):
            add(m.start(), m.end(), "PROCESSO", 0.9, 3)

    if "IDENTIFICADOR" in types:
        for m in RE_IDENT.finditer(text):
            if re.search(r"\d", m.group(1)):
                add(m.start(1), m.end(1), "IDENTIFICADOR", 0.85, 3)

    if "PESSOA" in types:
        for m in RE_HONORIFIC_NAME.finditer(text):
            words = m.group(1).split()
            if any(w.casefold() in _CAPS_STOP for w in words):
                continue
            add(m.start(1), m.end(1), "PESSOA", 0.8, 2)

    return out


def _ner(texts: list[str], types: set[str]) -> list[Entity]:
    wanted = {lbl for lbl, t in SPACY_LABELS.items() if t in types}
    if not wanted:
        return []
    nlp = get_nlp()
    out: list[Entity] = []
    for ti, doc in enumerate(nlp.pipe(texts, batch_size=8)):
        for ent in doc.ents:
            if ent.label_ not in wanted:
                continue
            etype = SPACY_LABELS[ent.label_]
            s, e = ent.start_char, ent.end_char
            frag = texts[ti][s:e]
            if etype == "PESSOA":
                m = _TITLES.match(frag)
                if m:
                    s += m.end()
            while e > s and texts[ti][e - 1] in " ,.;:-–—\"'»)":
                e -= 1
            while s < e and texts[ti][s] in " ,.;:-–—\"'«(":
                s += 1
            value = texts[ti][s:e]
            if len(value) < 3 or not re.search(rf"[{UP}]", value):
                continue
            if "\n" in value:
                continue
            if value.casefold().rstrip(".") in _NER_STOP or value.casefold() in _NER_STOP:
                continue
            if etype == "PESSOA" and value.split()[0].casefold() in _DOC_WORDS:
                continue  # "Relatório Girassol", "Contrato Lusitânia": título de documento, não pessoa
            if etype in ("PESSOA", "LOCAL") and len(value.split()) == 1 and value.isupper():
                continue  # palavras isoladas em maiúsculas são quase sempre títulos ou siglas
            if etype == "ORGANIZACAO" and len(value.split()) == 1 and value.isupper() and len(value) <= 2:
                continue
            score = 0.6 if etype == "PESSOA" else 0.5
            out.append(Entity(ti, s, e, value, etype, score, "ner", 1))
    return out


# Palavras de títulos e cabeçalhos que, em maiúsculas, o NER pode tomar por nomes
_CAPS_STOP = _NER_STOP | {
    "prestação", "prestacao", "serviços", "servicos", "objeto", "partes", "fatura", "recibo", "proposta",
    "orçamento", "orcamento", "relatório", "relatorio", "ata", "acordo", "termos", "condições", "condicoes",
    "gerais", "particulares", "declaração", "declaracao", "procuração", "procuracao", "notificação",
    "notificacao", "sentença", "sentenca", "acórdão", "acordao", "processo", "certidão", "certidao",
    "valor", "preço", "preco", "pagamento", "prazo", "vigência", "vigencia", "rescisão", "rescisao",
    "confidencialidade", "disposições", "disposicoes", "finais", "capítulo", "capitulo", "secção", "seccao",
    "introdução", "introducao", "conclusão", "conclusao", "resumo", "índice", "indice", "nota", "notas",
    "importante", "atenção", "atencao", "urgente", "confidencial", "república", "republica", "portuguesa",
    "ministério", "ministerio", "câmara", "camara", "municipal", "junta", "freguesia", "lisboa", "porto",
}
_CONNECTORS = {"de", "da", "do", "das", "dos", "e", "d'"}
RE_CAPS_RUN = re.compile(rf"[{UP}]{{2,}}(?:[ \-]+[{UP}]{{2,}})+")


def _title_copy(text: str) -> str | None:
    """Cópia do texto com as palavras em MAIÚSCULAS em Título (mesmo comprimento) para o NER."""
    def fix(m: re.Match) -> str:
        w = m.group()
        t = w.lower() if w.lower() in _CONNECTORS else w[:1] + w[1:].lower()
        return t if len(t) == len(w) else w
    out = re.sub(rf"[{UP}]{{2,}}", fix, text)
    return out if len(out) == len(text) and out != text else None


def _ner_caps(texts: list[str], types: set[str]) -> list[Entity]:
    """Nomes de pessoas escritos todos em MAIÚSCULAS (o spaCy só os reconhece em Título)."""
    if "PESSOA" not in types:
        return []
    idx, alts = [], []
    for ti, text in enumerate(texts):
        if RE_CAPS_RUN.search(text):
            alt = _title_copy(text)
            if alt:
                idx.append(ti)
                alts.append(alt)
    if not alts:
        return []
    out: list[Entity] = []
    found = _ner(alts, {"PESSOA"})
    for e in found:
        ti = idx[e.text_index]
        value = texts[ti][e.start:e.end]
        words = value.split()
        if not value.isupper() or not 2 <= len(words) <= 5:
            continue
        low = [w.casefold() for w in words]
        if low[0] in _CONNECTORS or low[-1] in _CONNECTORS:
            continue
        if any(w in _CAPS_STOP for w in low):
            continue
        out.append(Entity(ti, e.start, e.end, value, "PESSOA", 0.5, "ner", 1))
    return out


def _surname_map(found: list[Entity]) -> dict[str, str]:
    """apelido (casefold) -> nome completo normalizado, só para apelidos de UMA pessoa."""
    full: dict[str, set[str]] = {}
    for e in found:
        if e.type != "PESSOA" or e.source != "ner":
            continue
        words = e.text.split()
        if len(words) < 2:
            continue
        last = words[-1].strip(".,;:")
        if len(last) < 3 or last.casefold() in _CAPS_STOP or last.casefold() in _CONNECTORS:
            continue
        key = last.casefold()
        full.setdefault(key, set()).add(normalize("PESSOA", e.text))
    return {k: next(iter(v)) for k, v in full.items() if len(v) == 1}


def _surnames(texts: list[str], smap: dict[str, str]) -> list[Entity]:
    """Apelidos usados sozinhos ("o Ribeiro", "RIBEIRO") de pessoas já detetadas pelo nome completo.

    O valor normalizado é o do nome completo, para o PHP lhes dar o MESMO marcador.
    Um apelido partilhado por duas pessoas diferentes é ignorado (seria ambíguo).
    """
    out: list[Entity] = []
    for key, norm in smap.items():
        forms = {key[:1].upper() + key[1:], key.upper()}
        for form in forms:
            rx = re.compile(r"(?<![\w])" + re.escape(form) + r"(?![\w])")
            for ti, text in enumerate(texts):
                for m in rx.finditer(text):
                    out.append(Entity(ti, m.start(), m.end(), m.group(), "PESSOA", 0.5, "propagated", 1,
                                      normalized=norm))
    return out


def _always(texts: list[str], always: list[dict]) -> list[Entity]:
    out: list[Entity] = []
    for item in always:
        term = (item.get("term") or "").strip()
        if len(term) < 2:
            continue
        etype = (item.get("type") or "TERMO").upper()
        if etype not in ALL_TYPES:
            etype = "TERMO"
        rx = re.compile(r"(?<![\w])" + re.escape(term) + r"(?![\w])", re.IGNORECASE)
        for ti, text in enumerate(texts):
            for m in rx.finditer(text):
                out.append(Entity(ti, m.start(), m.end(), m.group(), etype, 1.0, "always", 4))
    return out


def _propagate(texts: list[str], found: list[Entity]) -> list[Entity]:
    """Garante que um nome detetado pelo NER é apanhado em TODAS as ocorrências."""
    seen = {}
    for e in found:
        if e.type in NER_TYPES and e.source == "ner" and len(e.text) >= 3:
            seen.setdefault((e.text, e.type), e.score)
    out: list[Entity] = []
    for (value, etype), score in seen.items():
        rx = re.compile(r"(?<![\w])" + re.escape(value) + r"(?![\w])")
        for ti, text in enumerate(texts):
            for m in rx.finditer(text):
                out.append(Entity(ti, m.start(), m.end(), value, etype, round(score - 0.05, 3), "propagated", 1))
    return out


def _resolve(cands: list[Entity]) -> list[Entity]:
    by_text: dict[int, list[Entity]] = {}
    for c in cands:
        by_text.setdefault(c.text_index, []).append(c)
    result: list[Entity] = []
    for ti, items in by_text.items():
        items.sort(key=lambda e: (-e.priority, -e.length(), -e.score, e.start))
        taken: list[tuple[int, int]] = []
        for e in items:
            if any(e.start < te and ts < e.end for ts, te in taken):
                continue
            taken.append((e.start, e.end))
            result.append(e)
    result.sort(key=lambda e: (e.text_index, e.start))
    return result


def _llm(texts: list[str], active: set[str]) -> list[Entity]:
    """Verificação com o modelo local: localiza no texto cada valor que o modelo indicou."""
    from . import llmcheck
    out: list[Entity] = []
    for ti, text in enumerate(texts):
        for etype, value in llmcheck.entities(text, active):
            hits = [m.start() for m in re.finditer(re.escape(value), text)]
            if not hits:   # o modelo pode mudar maiúsculas
                hits = [m.start() for m in re.finditer(re.escape(value), text, re.IGNORECASE)]
            for s in hits:
                out.append(Entity(ti, s, s + len(value), text[s:s + len(value)], etype, 0.6, "llm", 0))
    return out


def detect(texts: list[str], types: list[str] | None = None,
           always: list[dict] | None = None, never: list[str] | None = None,
           min_score: float = 0.0, llm: bool = False) -> list[list[dict]]:
    active = {t.upper() for t in (types or config.DEFAULT_TYPES)} & set(ALL_TYPES)
    never_set = {n.strip().casefold() for n in (never or []) if n and n.strip()}

    cands: list[Entity] = []
    cands += _always(texts, always or [])
    for ti, text in enumerate(texts):
        cands += _patterns(ti, text, active)
    ner_found = _ner(texts, active)
    ner_found += _ner_caps(texts, active)
    cands += ner_found
    cands += _propagate(texts, ner_found)
    smap = _surname_map(ner_found) if "PESSOA" in active else {}
    cands += _surnames(texts, smap)
    if llm:
        cands += _llm(texts, active)

    cands = [
        c for c in cands
        if c.text.strip().casefold() not in never_set and (c.source == "always" or c.score >= min_score)
    ]

    resolved = _resolve(cands)
    out: list[list[dict]] = [[] for _ in texts]
    for e in resolved:
        e.score = min(e.score, 1.0)
        if e.type == "PESSOA" and not e.normalized and len(e.text.split()) == 1:
            e.normalized = smap.get(e.text.strip(".,;:").casefold(), "")
        e.normalized = e.normalized or normalize(e.type, e.text)
        out[e.text_index].append(e.public())
    return out
