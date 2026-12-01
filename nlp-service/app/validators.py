"""
IDDMask NLP Service v1.1.0
Validadores com dígito de controlo (NIF, NISS, Cartão de Cidadão, IBAN, NIB, Luhn).
"""
import re

_NIF_PREFIXES_1 = set("123568")          # 1,2,3: singular | 5: coletiva | 6: adm. pública | 8: empresário em nome individual (antigo)
_NIF_PREFIXES_2 = {"45", "70", "71", "72", "74", "75", "77", "79", "90", "91", "98", "99"}


def only_digits(value: str) -> str:
    return re.sub(r"\D", "", value)


def valid_nif(value: str) -> bool:
    d = only_digits(value)
    if len(d) != 9:
        return False
    if d[0] not in _NIF_PREFIXES_1 and d[:2] not in _NIF_PREFIXES_2:
        return False
    total = sum(int(d[i]) * (9 - i) for i in range(8))
    r = total % 11
    check = 0 if r < 2 else 11 - r
    return check == int(d[8])


def valid_niss(value: str) -> bool:
    d = only_digits(value)
    if len(d) != 11 or d[0] not in "12":
        return False
    weights = (29, 23, 19, 17, 13, 11, 7, 5, 3, 2)
    total = sum(int(d[i]) * weights[i] for i in range(10))
    return (9 - total % 10) == int(d[10])


def _cc_char_value(c: str) -> int:
    if c.isdigit():
        return int(c)
    return ord(c.upper()) - 55  # A=10 ... Z=35


def valid_cc(value: str) -> bool:
    """Cartão de Cidadão: 8 dígitos + 1 dígito + 2 letras + 1 dígito (ex.: 00000000 0 ZZ4)."""
    s = re.sub(r"\s", "", value).upper()
    if not re.fullmatch(r"\d{9}[A-Z0-9]{2}\d", s):
        return False
    total = 0
    second = False
    for c in reversed(s):
        v = _cc_char_value(c)
        if second:
            v *= 2
            if v > 9:
                v -= 9
        total += v
        second = not second
    return total % 10 == 0


_IBAN_LENGTHS = {
    "PT": 25, "ES": 24, "FR": 27, "DE": 22, "IT": 27, "GB": 22, "IE": 22, "NL": 18,
    "BE": 16, "LU": 20, "CH": 21, "AT": 20, "PL": 28, "SE": 24, "DK": 18, "NO": 15,
    "FI": 18, "GR": 27, "CZ": 24, "SK": 24, "HU": 28, "RO": 24, "BG": 22, "HR": 21,
    "SI": 19, "EE": 20, "LV": 21, "LT": 20, "MT": 31, "CY": 28, "IS": 26, "LI": 21,
    "MC": 27, "SM": 27, "AD": 24, "BR": 29, "AO": 25, "MZ": 25, "CV": 25,
}


def valid_iban(value: str) -> bool:
    s = re.sub(r"\s", "", value).upper()
    if not re.fullmatch(r"[A-Z]{2}\d{2}[A-Z0-9]{11,30}", s):
        return False
    expected = _IBAN_LENGTHS.get(s[:2])
    if expected is not None and len(s) != expected:
        return False
    rearranged = s[4:] + s[:4]
    numeric = "".join(str(int(c, 36)) for c in rearranged)
    return int(numeric) % 97 == 1


def valid_nib(value: str) -> bool:
    d = only_digits(value)
    if len(d) != 21:
        return False
    return 98 - (int(d[:19]) * 100) % 97 == int(d[19:])


def valid_luhn(value: str) -> bool:
    d = only_digits(value)
    if not 13 <= len(d) <= 19:
        return False
    total = 0
    for i, c in enumerate(reversed(d)):
        v = int(c)
        if i % 2 == 1:
            v *= 2
            if v > 9:
                v -= 9
        total += v
    return total % 10 == 0
