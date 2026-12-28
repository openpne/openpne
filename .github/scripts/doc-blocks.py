#!/usr/bin/env python3
# The guide's commands under the headings given, for release-archive.sh shared-update, which says
# what each argument is: a block naming a .sqlite file is SQLite's alone, and one naming
# mysql-backup.cnf MySQL's alone.
#
#   --block <doc> <heading> <text>   for modified-site.sh: the one block under the heading that holds
#                                    the text, as it is written
import os
import re
import sys

# What the guides write for the version; the second is in those of 4.0.0-alpha.7 and older.
PLACEHOLDER = re.compile(r'YYYY\.MM\.DD|4\.0\.0-alpha\.N')
CSH_UNSAFE = re.compile(r'\$\(|`|2>&1|!|#|<<|^\s*[A-Za-z_][A-Za-z0-9_]*=')


def blocks(path):
    heading, lines = None, None
    with open(path, encoding='utf-8') as doc:
        for line in doc.read().split('\n'):
            if lines is not None:
                if line.lstrip().startswith('```'):
                    yield heading, lines
                    lines = None
                else:
                    lines.append(line.strip())
            elif line.lstrip().startswith('```'):
                lines = []
            elif re.match(r'#{1,6} ', line):
                heading = line.lstrip('#').strip()


def block(doc, heading, text):
    found = [b for b in ('\n'.join(b) for h, b in blocks(doc) if h == heading) if text in b]
    if len(found) != 1:
        print(f'::error::{doc} has {len(found)} blocks under "{heading}" with "{text}", not one', file=sys.stderr)
        return 1
    print(found[0])
    return 0


def main(argv):
    if argv[:1] == ['--block'] and len(argv) == 4:
        return block(*argv[1:])
    if len(argv) < 6 or argv[1] not in ('sqlite', 'mysql'):
        sys.exit('usage: doc-blocks.py <doc> <sqlite|mysql> <version> <database> <files> <heading>...')
    doc, db, version, database, files, *headings = argv
    found = list(blocks(doc))

    unsafe = [(h, line) for h, b in found for line in b if CSH_UNSAFE.search(line)]
    for h, line in unsafe:
        print(f'::error::{doc}, "{h}": a csh login shell does not read this as sh does: {line}', file=sys.stderr)
    missing = [h for h in headings if h not in {h for h, _ in found}]
    for h in missing:
        print(f'::error::{doc} has no block under "{h}"', file=sys.stderr)
    if unsafe or missing:
        return 1

    for h, b in found:
        body = '\n'.join(b)
        arm = 'sqlite' if '.sqlite' in body else 'mysql' if 'mysql-backup.cnf' in body else None
        if h not in headings or 'shasum' in body or (arm or db) != db:
            continue
        for line in b:
            line = re.sub(r'\bDATABASE\b', database, PLACEHOLDER.sub(version, line))
            if line.startswith('curl '):
                line = "cp '%s' ." % os.path.join(files, line.rsplit('/', 1)[1])
            print(line)
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
