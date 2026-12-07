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
        # lessons with a comment column: the lesson keeps its room, the comment
        # gives way (down to its minimum width) and runs over several lines
        com = pg.evaluate('''() => [...document.querySelectorAll('#rooster .les')].filter(l => l.querySelector('.rechts')).map(l => {
            const links = l.querySelector('.links'), c = l.querySelector('.rechts');
            const first = links.querySelector('.regel');
            const range = document.createRange(); range.selectNodeContents(first);
            const need = range.getBoundingClientRect().width;
            const cs = getComputedStyle(first);
            const has = first.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight);
            const lb = links.getBoundingClientRect(), cb = c.getBoundingClientRect();
            return {text: first.textContent.trim(), need, has, overlap: lb.right - cb.left,
                cw: cb.width, cmin: Math.min(3*parseFloat(getComputedStyle(c).fontSize), 0.25*l.clientWidth),
                lines: Math.round(c.querySelector('.comment') ? c.querySelector('.comment').getClientRects().length : 0)}; })''')
        check(len(com) > 0, '%s: %d lessons with a comment' % (entity, len(com)))
        check(all(e['overlap'] <= 0.5 for e in com), '%s: the comment never overlaps the lesson' % entity)
        unfair = [e['text'] for e in com if e['has'] < e['need'] - 0.5 and e['cw'] > e['cmin'] + 1.5]
        check(not unfair, '%s: the lesson is only cut off when the comment is at its minimum%s' % (entity, ' (not: %s)' % unfair if unfair else ''))
        if entity == 'xxxx':
            check(any(e['lines'] > 1 for e in com), 'a comment runs over more than one line')
            # 4h.ges2 with '(was brir,papv)' in a narrow lesson: the lesson must
            # not get ... while it fits (it used to shrink by a fraction of a pixel)
            for w in (118, 100, 90):
                cut = pg.evaluate('''(w) => {
                    const blk = [...document.querySelectorAll('#rooster .blok')].find(b => /ges2/i.test(b.textContent));
                    blk.style.width = w + 'px';
                    const first = blk.querySelector('.links .regel');
                    return first.scrollWidth > first.clientWidth; }''', w)
                check(not cut, '4h.ges2 with comment in %dpx: the lesson is not cut off' % w)
        if entity == 'xxxx':
            sample = [x['text'] for x in full if x['text'][1] in ('woll', 'snel')]
            check(len(sample) > 0 and sample[0][2] == '153', 'order: klas/vak, teacher, room %s' % (sample[:1],))
    b.close()
print('failures:', fails)
sys.exit(1 if fails else 0)
