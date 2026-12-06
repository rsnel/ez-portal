# checks the time axis labels (js/tijdas.js, css) in headless Chrome:
# the line of every label goes through the middle of its x-height, there is
# room above the first label and the end of the day (16:10) is on the axis
# usage: python3 tests/tijdas_test.py [path to chrome]   (needs playwright)
import os, subprocess, sys, tempfile
from playwright.sync_api import sync_playwright
here = os.path.dirname(os.path.abspath(__file__))
page = os.path.join(tempfile.mkdtemp(), 'rooster.html')
env = dict(os.environ, AXIS='1', UPPER='1')
with open(page, 'w') as f:
    f.write(subprocess.run(['php', os.path.join(here, 'render_test.php'), 'w'],
        check=True, capture_output=True, text=True, env=env).stdout)
chrome = {'executable_path': sys.argv[1]} if len(sys.argv) > 1 else {}
fails = 0
def check(cond, msg):
    global fails
    print(('ok   ' if cond else 'FAIL ') + msg)
    if not cond: fails += 1
with sync_playwright() as p:
    b = p.chromium.launch(args=['--allow-file-access-from-files'], **chrome)
    pg = b.new_page(viewport={'width': 1300, 'height': 1000})
    errors = []
    pg.on('pageerror', lambda e: errors.append(str(e)))
    pg.goto('file://' + page)
    res = pg.evaluate('''() => {
        const axis = document.querySelector('#rooster .tijdas');
        const ar = axis.getBoundingClientRect();
        const out = [];
        for (const l of axis.querySelectorAll('.tijdlabel')) {
            const line = ar.top + axis.clientTop + l.offsetTop;   // the untransformed top
            const m = document.createElement('span');
            m.style.cssText = 'display:inline-block;width:0;height:0';
            l.appendChild(m);
            const e = document.createElement('span');
            e.style.cssText = 'position:absolute;width:0;height:1ex';
            l.appendChild(e);
            const baseline = m.getBoundingClientRect().top;
            const ex = e.getBoundingClientRect().height;
            m.remove(); e.remove();
            out.push({text: l.textContent, line: line, mid: baseline - ex/2,
                top: l.getBoundingClientRect().top - ar.top});
        }
        return out;
    }''')
    worst = max(abs(r['line'] - r['mid']) for r in res)
    check(worst < 0.6, 'every line goes through the middle of the x-height (worst %.2fpx, %d labels)' % (worst, len(res)))
    check(min(r['top'] for r in res) >= 0, 'room above the first label (%.1fpx)' % min(r['top'] for r in res))
    check(any(r['text'] == '16:10' for r in res), 'the end of the day 16:10 is on the axis')
    check(not errors, 'no javascript errors ' + str(errors))
    b.close()
print('failures:', fails)
sys.exit(1 if fails else 0)
