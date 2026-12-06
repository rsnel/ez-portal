# checks js/uitklap.js in headless Chrome on the page of tests/render_test.php
# usage: python3 tests/uitklap_test.py [path to chrome]   (needs playwright)
import os, subprocess, sys, tempfile
from playwright.sync_api import sync_playwright
here = os.path.dirname(os.path.abspath(__file__))
page = os.path.join(tempfile.mkdtemp(), 'rooster.html')
with open(page, 'w') as f:
    f.write(subprocess.run(['php', os.path.join(here, 'render_test.php'), 'w'],
        check=True, capture_output=True, text=True).stdout)
chrome = {'executable_path': sys.argv[1]} if len(sys.argv) > 1 else {}
fails = 0
def check(cond, msg):
    global fails
    print(('ok   ' if cond else 'FAIL ') + msg)
    if not cond: fails += 1
with sync_playwright() as p:
    b = p.chromium.launch(args=['--allow-file-access-from-files'], **chrome)
    pg = b.new_page(viewport={'width': 1300, 'height': 900})
    errors = []
    pg.on('pageerror', lambda e: errors.append(str(e)))
    pg.goto('file://' + page)
    # find a block whose content does not fit
    # a block does not fit if it overflows, or if one of its lines is cut off (...)
    fits = '''b => !(b.scrollWidth > b.clientWidth + 1 || b.scrollHeight > b.clientHeight + 1 ||
        [...b.querySelectorAll('.regel')].some(r => r.scrollWidth > r.clientWidth + 1))'''
    idx = pg.evaluate('''() => { const bl = [...document.querySelectorAll('#rooster .blok')];
        return bl.findIndex(b => !(%s)(b)); }''' % fits)
    check(idx >= 0, 'there is a block that does not fit (index %d)' % idx)
    blk = pg.query_selector_all('#rooster .blok')[idx]
    r = blk.bounding_box()
    eps = 0.5
    for name, fx, fy in [('upper left', 0.02, 0.02), ('upper right', 0.98, 0.02),
                         ('lower left', 0.02, 0.98), ('lower right', 0.98, 0.98), ('middle', 0.5, 0.5)]:
        x, y = r['x'] + fx*r['width'], r['y'] + fy*r['height']
        pg.mouse.move(x, y)
        c = pg.query_selector('.blok.uitgeklapt')
        check(c is not None, name + ': copy shown')
        if not c: continue
        cr = c.bounding_box()
        check(cr['width'] >= r['width'] - eps and cr['height'] >= r['height'] - eps, name + ': copy not smaller (%dx%d vs %dx%d)' % (cr['width'], cr['height'], r['width'], r['height']))
        gx, gy = (x - cr['x'])/cr['width'], (y - cr['y'])/cr['height']
        check(abs(gx - fx) < 0.01 and abs(gy - fy) < 0.01, name + ': same relative position in copy (%.3f,%.3f)' % (gx, gy))
        on_copy = pg.evaluate('([x, y]) => !!document.elementFromPoint(x, y).closest(".uitgeklapt")', [x, y])
        check(on_copy, name + ': the mouse is on the copy (links clickable)')
    # leaving the original closes the copy
    pg.mouse.move(r['x'] + r['width'] + 3, r['y'] + r['height']/2)
    check(pg.query_selector('.blok.uitgeklapt') is None or
          pg.evaluate('() => document.querySelectorAll(".uitgeklapt").length') <= 1, 'leaving: at most the copy of the next block')
    pg.mouse.move(5, 5)
    check(pg.query_selector('.blok.uitgeklapt') is None, 'mouse away: no copy')
    # a block that fits gets no copy
    idx2 = pg.evaluate('''() => { const bl = [...document.querySelectorAll('#rooster .blok')];
        return bl.findIndex(b => (%s)(b)); }''' % fits)
    if idx2 >= 0:
        r2 = pg.query_selector_all('#rooster .blok')[idx2].bounding_box()
        pg.mouse.move(r2['x'] + r2['width']/2, r2['y'] + r2['height']/2)
        check(pg.query_selector('.blok.uitgeklapt') is None, 'a block that fits gets no copy')
    # screenshot with an expanded block
    pg.mouse.move(r['x'] + 0.3*r['width'], r['y'] + 0.7*r['height'])
    check(not errors, 'no javascript errors ' + str(errors))
    b.close()
print('failures:', fails)
sys.exit(1 if fails else 0)
