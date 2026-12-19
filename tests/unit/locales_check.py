"""Traductions : chaque langue couvre toutes les phrases du français, avec les mêmes paramètres (%s, %1$d…).

    python3 tests/unit/locales_check.py      (nécessite polib : pip install polib)
"""
import pathlib
import re
import sys

import polib

ROOT = pathlib.Path(__file__).resolve().parents[2] / "locales"
LANGS = ["fr_FR", "fr_BE", "de_DE", "nl_NL", "nl_BE", "it_IT", "pt_PT", "es_ES"]
PARAM = re.compile(r"%(?:\d+\$)?[sdf]")

ref = {e.msgid for e in polib.pofile(str(ROOT / "fr_FR.po")) if e.msgid and not e.obsolete}
problems = []
for lang in LANGS:
    po = polib.pofile(str(ROOT / f"{lang}.po"))
    entries = {e.msgid: e for e in po if e.msgid and not e.obsolete}
    for mid in sorted(ref - entries.keys()):
        problems.append(f"{lang} : phrase absente « {mid[:60]} »")
    for mid, e in entries.items():
        if not (e.msgstr or any(e.msgstr_plural.values())):
            problems.append(f"{lang} : traduction vide « {mid[:60]} »")
        elif sorted(PARAM.findall(mid)) != sorted(PARAM.findall(e.msgstr)):
            problems.append(f"{lang} : paramètres différents « {mid[:60]} »")
    if not (ROOT / f"{lang}.mo").exists():
        problems.append(f"{lang} : fichier .mo absent")
for p in problems[:50]:
    print(p)
print(f"{len(LANGS)} langues, {len(ref)} phrases, {len(problems)} problème(s)")
sys.exit(1 if problems else 0)
