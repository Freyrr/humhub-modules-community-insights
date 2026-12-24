"""Marketplace screenshots of the module page, from the development HumHub
of tests/docker-compose.yml filled by tests/bin/dev-setup.sh.

Usage, from the module root (Chrome and selenium needed):
    python tests/bin/take-screenshots.py        # English and Italian
    python tests/bin/take-screenshots.py en     # one language only

English screenshots go to resources/screenshots (nine of them listed
in module.json, shown on the Marketplace); the same screenshots in Italian go to
resources/screenshots/it. The language is set on the account and checked on
the page before any screenshot: the language of the page, the admin menu of
HumHub and the tabs of the module.
"""
import base64
import re
import subprocess
import sys
import time
from pathlib import Path

from selenium import webdriver
from selenium.webdriver.chrome.options import Options
from selenium.webdriver.common.by import By

BASE = 'http://localhost:8082'
REPO = Path(__file__).resolve().parents[2]
SETUP = (REPO / 'tests' / 'bin' / 'dev-setup.sh').read_text(encoding='utf-8')
USER = re.search(r"^ADMIN_USER=(\S+)", SETUP, re.M).group(1)
PW = re.search(r"^ADMIN_PASS='([^']+)'", SETUP, re.M).group(1)
COMPOSE = ['docker', 'compose', '-f', 'tests/docker-compose.yml', 'exec', '-T', 'db',
           'mariadb', '-u', 'humhub', '-phumhub', 'humhub', '-e']
CHROME = r'C:\Program Files\Google\Chrome\Application\chrome.exe'
OUT = REPO / 'resources' / 'screenshots'

# Screenshot name: tab and period shown.
SHOTS = {
    'overview': ('overview', '90d'),
    'engagement': ('engagement', '90d'),
    'users': ('users', '1y'),
    'groups': ('groups', '90d'),
    'online': ('online', '30d'),
    'content': ('content', '90d'),
    'interactions': ('interactions', '1y'),
    'files': ('files', 'all'),
    'spaces': ('spaces', '90d'),
}
# The statistics page of a space (menu of the space -> Statistics).
SPACE_SHOT = ('space', '/s/board/community-insights/space/index?range=90d')
# Checked on every page: the "html lang" attribute, the Users entry of the
# admin menu of HumHub (translated by HumHub) and the first tab of the module
# (translated by the module).
LANGS = {
    'en': {'account': 'en-US', 'chrome': 'en-US', 'html': 'en', 'admin_users': 'Users', 'tab': 'Overview', 'space': 'Statistics of the space', 'out': OUT},
    'it': {'account': 'it', 'chrome': 'it-IT', 'html': 'it', 'admin_users': 'Utenti', 'tab': 'Panoramica', 'space': 'Statistiche dello spazio', 'out': OUT / 'it'},
}


def set_user_language(code):
    subprocess.run(COMPOSE + ["UPDATE user SET language='%s' WHERE username='%s'" % (LANGS[code]['account'] if code else '', USER)],
                   cwd=REPO, check=True, capture_output=True)


def check_language(driver, lang):
    cfg = LANGS[lang]
    html = driver.find_element(By.TAG_NAME, 'html').get_attribute('lang')
    users = driver.find_element(By.CSS_SELECTOR, 'a[href="/admin/user"]').text.strip()
    tabs = [el.text.strip() for el in driver.find_elements(By.CSS_SELECTOR, '.nav-tabs a.nav-link')]
    if not html.startswith(cfg['html']) or users != cfg['admin_users'] or not tabs or tabs[0] != cfg['tab']:
        raise RuntimeError(f'Language check failed for {lang}: html lang "{html}", admin menu "{users}", tabs {tabs}')
    return html, users, tabs


def check_space_language(driver, lang):
    """The space page has no admin menu: the language of the page and the
    title of the panel of the module."""
    cfg = LANGS[lang]
    html = driver.find_element(By.TAG_NAME, 'html').get_attribute('lang')
    titles = [el.text.strip() for el in driver.find_elements(By.CSS_SELECTOR, '.panel-heading, .card-header')]
    if not html.startswith(cfg['html']) or not any(cfg['space'] in t for t in titles):
        raise RuntimeError(f'Language check failed for {lang} on the space page: html lang "{html}", titles {titles}')


def shoot(driver, out):
    driver.execute_cdp_cmd('Emulation.setDeviceMetricsOverride', {
        'width': 1280, 'height': 900, 'deviceScaleFactor': 1, 'mobile': False,
    })
    time.sleep(0.5)
    png = driver.execute_cdp_cmd('Page.captureScreenshot', {
        'format': 'png',
        'captureBeyondViewport': True,
    })
    with open(out, 'wb') as fh:
        fh.write(base64.b64decode(png['data']))
    print(out)


def run(lang):
    cfg = LANGS[lang]
    cfg['out'].mkdir(parents=True, exist_ok=True)
    set_user_language(lang)
    o = Options()
    o.binary_location = CHROME
    o.add_argument('--headless=new')
    o.add_argument('--lang=' + cfg['chrome'])
    o.add_argument('--window-size=1280,1400')
    o.add_argument('--hide-scrollbars')
    o.add_experimental_option('prefs', {'intl.accept_languages': cfg['chrome']})
    d = webdriver.Chrome(options=o)
    try:
        d.get(BASE + '/user/auth/login')
        time.sleep(1.5)
        d.find_element(By.ID, 'login_username').send_keys(USER)
        d.find_element(By.ID, 'continue-button').click()
        time.sleep(1.5)
        d.find_element(By.ID, 'login_password').send_keys(PW)
        d.find_element(By.ID, 'login-button').click()
        time.sleep(2.5)

        pages = [(name, f'/community-insights/admin?tab={tab}&range={period}') for name, (tab, period) in SHOTS.items()]
        pages.append(('settings', '/community-insights/admin/settings'))
        for name, url in pages:
            d.get(BASE + url)
            time.sleep(3)
            html, users, tabs = check_language(d, lang)
            if name == 'overview':
                print(lang, 'html lang:', html, '| admin menu:', users, '| tabs:', tabs)
            if name != 'settings' and not d.find_elements(By.CSS_SELECTOR, '.ci-chart svg'):
                raise RuntimeError(f'No chart drawn on the {name} tab: {d.current_url}')
            # The dev environment runs its cron jobs: no warning expected.
            if d.find_elements(By.CSS_SELECTOR, '.alert-warning:not(.ci-signal), .alert-danger:not(.ci-signal)'):
                raise RuntimeError(f'Warning shown on the {name} tab: check the cron jobs of the dev environment.')
            shoot(d, str(cfg['out'] / f'{name}.png'))

        name, url = SPACE_SHOT
        d.get(BASE + url)
        time.sleep(3)
        check_space_language(d, lang)
        if not d.find_elements(By.CSS_SELECTOR, '.ci-chart svg'):
            raise RuntimeError(f'No chart drawn on the space page: {d.current_url}')
        shoot(d, str(cfg['out'] / f'{name}.png'))
    finally:
        d.quit()


if __name__ == '__main__':
    try:
        for code in sys.argv[1:] or ['en', 'it']:
            run(code)
    finally:
        set_user_language('')
