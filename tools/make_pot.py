"""Extracts translatable strings of the yaso-permissions text domain into languages/yaso-permissions.pot.
SPDX-License-Identifier: GPL-2.0-or-later

    python3 tools/make_pot.py        (needs: pip install polib)
"""
import os, re
import polib

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
FUNCS = r'(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)'
STR = r"'((?:[^'\\]|\\.)*)'"
PATTERN = re.compile(FUNCS + r'\(\s*' + STR + r"\s*,\s*'yaso-permissions'\s*\)", re.S)

pot = polib.POFile()
pot.metadata = {'Project-Id-Version': 'Yaso permissions', 'MIME-Version': '1.0', 'Content-Type': 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding': '8bit', 'X-Domain': 'yaso-permissions'}
seen = {}
for base, dirs, files in os.walk(ROOT):
    dirs[:] = [d for d in dirs if d not in ('vendor', 'tests', 'tools', '.git', 'node_modules', 'languages')]
    for name in sorted(files):
        if not name.endswith('.php'):
            continue
        path = os.path.join(base, name)
        rel = os.path.relpath(path, ROOT)
        text = open(path, encoding='utf-8').read()
        for m in PATTERN.finditer(text):
            msgid = m.group(1).replace("\\'", "'").replace('\\\\', '\\')
            line = text.count('\n', 0, m.start()) + 1
            if msgid in seen:
                seen[msgid].occurrences.append((rel, str(line)))
                continue
            entry = polib.POEntry(msgid=msgid, msgstr='', occurrences=[(rel, str(line))])
            if '%' in msgid:
                entry.flags.append('php-format')
            seen[msgid] = entry
            pot.append(entry)
pot.save(os.path.join(ROOT, 'languages', 'yaso-permissions.pot'))
print(len(pot), 'strings')
