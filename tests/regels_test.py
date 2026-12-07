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
        # first lines with a comment: the lesson keeps its room, the comment gives way
        eerste = pg.evaluate('''() => [...document.querySelectorAll('#rooster .regel.eerste')].map(r => {
            const h = r.querySelector('.hoofd'), c = r.querySelector('.rechts');
            const range = document.createRange(); range.selectNodeContents(h);
            const need = range.getBoundingClientRect().width;
            const cs = getComputedStyle(r);
            const room = r.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
            const hb = h.getBoundingClientRect(), cb = c.getBoundingClientRect();
            return {text: h.textContent, need, room, hoofd: hb.width, overlap: hb.right - cb.left,
                cut_comment: c.scrollWidth > c.clientWidth + 1}; })''')
        check(len(eerste) > 0, '%s: %d first lines with a comment' % (entity, len(eerste)))
        lesson_cut = [e['text'] for e in eerste if e['room'] >= e['need'] + 0.5 and e['hoofd'] < e['need'] - 0.5]
        check(not lesson_cut, '%s: the lesson is not cut off while it fits%s' % (entity, ' (cut: %s)' % lesson_cut if lesson_cut else ''))
        check(all(e['overlap'] <= 0.5 for e in eerste), '%s: the comment never overlaps the lesson' % entity)
        if entity == 'xxxx':
            check(any(e['cut_comment'] for e in eerste), 'a comment that does not fit is cut off (shrinks first)')
        if entity == 'xxxx':
            sample = [x['text'] for x in full if x['text'][1] in ('woll', 'snel')]
            check(len(sample) > 0 and sample[0][2] == '153', 'order: klas/vak, teacher, room %s' % (sample[:1],))
    b.close()
print('failures:', fails)
sys.exit(1 if fails else 0)
