# browser tests of the pages with the stub database (tests/stub): the day
# view, the small screen, swipe and arrow keys, the search suggestions,
# naast.php, matrix.php, tussenuren.php, json.php and ical.php
# usage: python3 tests/pages_test.py [path to chrome]   (needs playwright)
import os, subprocess, sys, time, json, urllib.request
from playwright.sync_api import sync_playwright
here = os.path.dirname(os.path.abspath(__file__))
repo = os.path.dirname(here)
port = 8765
base = 'http://127.0.0.1:%d/' % port

# the config of the institution 'pagetest' (config_*.php is not in git)
cfg = os.path.join(repo, 'config_pagetest.php')
with open(cfg, 'w') as f:
    f.write("""<?php
// made by tests/pages_test.py
$config = array('DATADIR' => '/tmp/', 'PERMALINK_SECRET' => 'geheim', 'TIMEZONE' => 'Europe/Amsterdam',
	'TIME_AXIS_GROUPS' => '', 'TIME_AXIS_BREAKS' => '', 'HIDE_SUBJECTS' => '', 'TEACHERS_UPPERCASE' => 'false',
	'GROUPS_UPPERCASE' => 'false', 'SUBJECTS_SPELLING' => '', 'DOCFILTER' => 'TRUE', 'MAX_LESUUR' => '9');
?>
""")
log = open('/tmp/pages_test_server.log', 'w')
server = subprocess.Popen(['php', '-d', 'disable_functions=mysqli_query,mysqli_real_escape_string',
    '-S', '127.0.0.1:%d' % port, '-t', repo, os.path.join(here, 'stub', 'router.php')],
    cwd=repo, stdout=log, stderr=subprocess.STDOUT, env=dict(os.environ, COURSES='1'))
time.sleep(1)

fails = 0
def check(cond, msg):
    global fails
    print(('ok   ' if cond else 'FAIL ') + msg)
    if not cond: fails += 1

def get(path, token='tok-snel'):
    req = urllib.request.Request(base + path, headers={'Cookie': 'access_token=' + token})
    with urllib.request.urlopen(req) as r:
        return r.headers.get('Content-Type'), r.read().decode('utf-8')

try:
    chrome = {'executable_path': sys.argv[1]} if len(sys.argv) > 1 else {}
    with sync_playwright() as p:
        b = p.chromium.launch(**chrome)
        errors = []
        def context(**kw):
            c = b.new_context(**kw)
            c.add_cookies([{'name': 'access_token', 'value': 'tok-snel', 'url': base}])
            return c
        ctx = context(viewport={'width': 1300, 'height': 900})
        pg = ctx.new_page()
        pg.on('pageerror', lambda e: errors.append(str(e)))

        # the week, then a day by its header
        pg.goto(base + 'index.php?q=snel')
        check(pg.locator('#rooster .dag').count() == 5, 'week view: 5 day columns')
        with pg.expect_navigation(): pg.click('#rooster .kop a:has-text("wo")')
        check('dy=3' in pg.url and pg.locator('#rooster .dag').count() == 1, 'header wo: the day view of wednesday')
        check(pg.locator('#rooster.eendag').count() == 1, 'day view has class eendag')
        check(pg.locator('.dagen a.gekozen').inner_text() == 'wo', 'day bar: wo is chosen')
        with pg.expect_navigation(): pg.keyboard.press('ArrowRight')
        check('dy=4' in pg.url, 'arrow right: thursday')
        pg.goto(base + 'index.php?q=snel&dy=5')
        with pg.expect_navigation(): pg.keyboard.press('ArrowRight')
        check('wk=51' in pg.url and 'dy=1' in pg.url, 'arrow right on friday: monday of the next week')
        with pg.expect_navigation(): pg.keyboard.press('ArrowLeft')
        check('dy=5' in pg.url and 'wk=51' not in pg.url, 'arrow left on monday: friday of the week before')
        with pg.expect_navigation(): pg.click('.dagen a:has-text("week")')
        check(pg.locator('#rooster .dag').count() == 5 and 'dy=0' in pg.url, 'day bar: back to the week')
        w = pg.evaluate("document.querySelector('#rooster .dag').getBoundingClientRect().width")
        check(w > 150, 'week view: day columns are wide (%d px)' % w)

        # search suggestions
        pg.goto(base + 'index.php?q=snel')
        pg.fill('#q', '5v')
        pg.wait_for_function("document.querySelectorAll('#q-suggesties option').length > 0", timeout=5000)
        opts = pg.evaluate("[...document.querySelectorAll('#q-suggesties option')].map(o => o.value)")
        check('5v1' in opts, 'suggestions for 5v: %s' % opts)
        pg.evaluate("""() => { const q = document.getElementById('q'); q.value = '5v1';
            q.dispatchEvent(new InputEvent('input', {inputType: 'insertReplacementText'})); }""")
        pg.wait_for_url('**q=5v1**', timeout=5000)
        check('Weekrooster van groep 5v1' in pg.inner_text('body'), 'choosing a suggestion shows that schedule')
        check(pg.locator('a[href^="matrix.php"]').count() == 1 and pg.locator('a[href^="tussenuren.php"]').count() == 1,
            'group: links to matrix and tussenuren')

        # a student: name, stamklas with subjects, groups, tussenuren
        pg.goto(base + 'index.php?q=12345')
        head = pg.inner_text('p:has-text("Weekrooster van")')
        check('Jan de Vries (12345) 5v1/ne, lo' in head and 'tussenuren)' in head, 'student heading: %s' % head[:90])

        # a small screen: today (wednesday), swipe
        mob = context(viewport={'width': 390, 'height': 800}, has_touch=True, is_mobile=True)
        m = mob.new_page()
        m.on('pageerror', lambda e: errors.append(str(e)))
        m.goto(base + 'index.php?q=snel')
        m.wait_for_url('**dy=3**', timeout=5000)
        check(m.locator('#rooster .dag').count() == 1, 'small screen: the day view of today (wednesday)')
        focused = m.evaluate("document.activeElement && document.activeElement.id")
        check(focused != 'q', 'small screen: the search box does not get the focus (no keyboard)')
        def swipe(dx):
            m.evaluate("""(dx) => { const r = document.getElementById('rooster'); const b = r.getBoundingClientRect();
                const x = b.left + b.width/2, y = b.top + 100;
                const t0 = new Touch({identifier: 1, target: r, clientX: x, clientY: y});
                const t1 = new Touch({identifier: 1, target: r, clientX: x + dx, clientY: y + 5});
                r.dispatchEvent(new TouchEvent('touchstart', {touches: [t0], changedTouches: [t0], bubbles: true}));
                r.dispatchEvent(new TouchEvent('touchend', {touches: [], changedTouches: [t1], bubbles: true})); }""", dx)
        swipe(-150)
        m.wait_for_url('**dy=4**', timeout=5000)
        check(True, 'swipe left: next day')
        swipe(150)
        m.wait_for_url('**dy=3**', timeout=5000)
        check(True, 'swipe right: previous day')
        m.goto(base + 'index.php?q=snel&dy=0')
        time.sleep(0.5)
        check('dy=0' in m.url and m.locator('#rooster .dag').count() == 5, 'small screen with dy=0: the week stays')

        # naast.php
        pg.goto(base + 'naast.php?q=snel,woll,kora,153&dy=3')
        check(pg.locator('#rooster .dag').count() == 4, 'naast: 4 columns')
        check(pg.locator('table.vrij tr').count() == 10, 'naast: free per lesson period (10 periods)')
        hrefs = pg.evaluate("[...document.querySelectorAll('#rooster .blok a')].map(a => a.getAttribute('href'))")
        check(len(hrefs) > 0 and all(h.startswith('index.php?q=') for h in hrefs), 'naast: links in the lessons go to the schedule')
        pg.goto(base + 'naast.php?q=lokalen&dy=4')
        check(pg.locator('#rooster .dag').count() == 4, 'naast lokalen: a column per room')
        ws = pg.evaluate("[...document.querySelectorAll('#rooster .dag')].map(d => d.getBoundingClientRect().width)")
        check(min(ws) >= 109, 'naast: columns at least 110px wide')
        with pg.expect_navigation(): pg.keyboard.press('ArrowRight')
        check('dy=5' in pg.url and 'q=lokalen' in pg.url, 'naast: arrow right is the next day')

        # matrix.php and tussenuren.php
        pg.goto(base + 'matrix.php?q=5v1')
        check(pg.locator('table.matrix tr').count() == 4, 'matrix: 3 students')
        ct, csv = get('matrix.php?q=5v1&csv')
        check(ct.startswith('text/csv') and csv.splitlines()[0].endswith('kora;snel;woll'), 'matrix csv: header')
        pg.goto(base + 'tussenuren.php?q=5v1')
        check(pg.locator('table.matrix tr').count() == 4, 'tussenuren: 3 students')
        with pg.expect_navigation(): pg.select_option('select[name=bw]', 'b')
        check('bw=b' in pg.url and 'basisrooster' in pg.inner_text('body'), 'tussenuren: basisrooster')

        # json and ical
        ct, body = get('json.php?q=snel&dy=3')
        d = json.loads(body)
        check(ct.startswith('application/json') and all(l['day'] == 3 for l in d['lessons']) and len(d['lessons']) > 0,
            'json: lessons of wednesday')
        ct, body = get('ical.php')
        check(ct.startswith('text/calendar') and body.count('BEGIN:VEVENT') > 10 and 'STATUS:CANCELLED' in body,
            'ical: events, some cancelled')
        check(all(len(l.encode()) <= 75 for l in body.split('\r\n')), 'ical: lines at most 75 octets')

        check(errors == [], 'no javascript errors %s' % errors)
        b.close()
finally:
    server.terminate()
    log.close()
    unhandled = [l for l in open('/tmp/pages_test_server.log') if 'UNHANDLED' in l or 'PHP Warning' in l or 'PHP Fatal' in l or 'Deprecated' in l]
    check(unhandled == [], 'server log without unknown queries and warnings %s' % unhandled[:5])
print('failures: %d' % fails)
sys.exit(1 if fails else 0)
