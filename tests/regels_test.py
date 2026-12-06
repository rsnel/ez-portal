# checks the lines of the lessons in headless Chrome: a lesson of 40 minutes
# holds 3 lines (klas/vak, teacher, room) without vertical overflow, and the
# lines of a lesson are in that order; with the room left out (the schedule
# of room 153) there are 2 lines
# usage: python3 tests/regels_test.py [path to chrome]   (needs playwright)
import os, subprocess, sys, tempfile
from playwright.sync_api import sync_playwright
here = os.path.dirname(os.path.abspath(__file__))
chrome = {'executable_path': sys.argv[1]} if len(sys.argv) > 1 else {}
fails = 0
def check(cond, msg):
    global fails
    print(('ok   ' if cond else 'FAIL ') + msg)
    if not cond: fails += 1
def page(entity):
    path = os.path.join(tempfile.mkdtemp(), 'rooster.html')
    with open(path, 'w') as f:
        f.write(subprocess.run(['php', os.path.join(here, 'render_test.php'), 'w'], check=True,
            capture_output=True, text=True, env=dict(os.environ, ENTITY=entity, AXIS='1')).stdout)
    return 'file://' + path
with sync_playwright() as p:
    b = p.chromium.launch(args=['--allow-file-access-from-files'], **chrome)
    pg = b.new_page(viewport={'width': 1300, 'height': 1000})
    for entity, nlines in (('xxxx', 3), ('153', 2)):
        pg.goto(page(entity))
        r = pg.evaluate('''() => [...document.querySelectorAll('#rooster .blok')].map(b => {
            const les = b.querySelector('.les');
            return {h: b.getBoundingClientRect().height, lines: b.querySelectorAll('.regel').length,
                overflow: les.scrollHeight - (b.clientHeight), text: [...b.querySelectorAll('.regel')].map(r => r.textContent.trim())}; })''')
        forty = [x for x in r if abs(x['h'] - 59) < 1]
        check(len(forty) > 10, '%s: %d lessons of 40 minutes' % (entity, len(forty)))
        full = [x for x in forty if x['lines'] == nlines]
        check(len(full) > 5, '%s: %d of them have %d lines' % (entity, len(full), nlines))
        over = [x['text'] for x in full if x['overflow'] > 0]
        check(not over, '%s: %d lines fit in 40 minutes%s' % (entity, nlines, ' (not: %s)' % over[:2] if over else ''))
        if entity == 'xxxx':
            sample = [x['text'] for x in full if x['text'][1] in ('woll', 'snel')]
            check(len(sample) > 0 and sample[0][2] == '153', 'order: klas/vak, teacher, room %s' % (sample[:1],))
    b.close()
print('failures:', fails)
sys.exit(1 if fails else 0)
