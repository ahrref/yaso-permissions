"""Builds languages/yaso-permissions-ar.{po,mo} from the POT and tools/ar.py.
SPDX-License-Identifier: GPL-2.0-or-later

    python3 tools/make_pot.py && python3 tools/build_l10n.py      (needs: pip install polib)
"""
import os, sys
import polib

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from ar import AR  # noqa: E402

pot = polib.pofile(os.path.join(ROOT, 'languages', 'yaso-permissions.pot'))
po = polib.POFile()
po.metadata = {
    'Project-Id-Version': 'Yaso permissions', 'Language': 'ar', 'MIME-Version': '1.0',
    'Content-Type': 'text/plain; charset=UTF-8', 'Content-Transfer-Encoding': '8bit',
    'Plural-Forms': 'nplurals=6; plural=(n==0 ? 0 : n==1 ? 1 : n==2 ? 2 : n%100>=3 && n%100<=10 ? 3 : n%100>=11 ? 4 : 5);',
    'X-Domain': 'yaso-permissions',
}
missing = [e.msgid for e in pot if e.msgid not in AR]
if missing:
    sys.exit('Missing translations:\n  ' + '\n  '.join(missing))
for e in pot:
    po.append(polib.POEntry(msgid=e.msgid, msgstr=AR[e.msgid], occurrences=e.occurrences, flags=e.flags))
unused = set(AR) - {e.msgid for e in pot}
if unused:
    print('Unused translations:', *sorted(unused), sep='\n  ')
out = os.path.join(ROOT, 'languages', 'yaso-permissions-ar')
po.save(out + '.po')
po.save_as_mofile(out + '.mo')
print('ok', len(po))
