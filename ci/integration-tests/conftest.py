"""Fixtures for 51Degrees WordPress Selenium tests.

Infrastructure-agnostic: receives a WordPress URL and works with just that.
Rewrite rule management (.htaccess, server config) is the responsibility
of whoever sets up the test environment, not the tests.
"""

import os
import re
import time
from pathlib import Path

import pytest
import requests
from selenium import webdriver
from selenium.webdriver.chrome.options import Options

# Where a test records the browser's state when it fails. CI uploads the
# repository's artifacts folder.
ARTIFACTS_DIR = Path(os.environ.get(
    'ARTIFACTS_DIR', Path(__file__).resolve().parents[2] / 'artifacts'))

# Configuration from environment
WORDPRESS_URL = os.environ.get('WORDPRESS_URL', 'http://localhost:8080')
ADMIN_USER = os.environ.get('WP_ADMIN_USER', 'admin')
ADMIN_PASS = os.environ.get('WP_ADMIN_PASS', 'admin')
SELENIUM_URL = os.environ.get('SELENIUM_URL', 'http://localhost:4444')

_old_key_name_printed = False


def resource_key():
    """Return the Resource Key from _51DEGREES_RESOURCE_KEY, or from the
    deprecated RESOURCE_KEY when that is not set or is empty, which is
    printed once."""
    global _old_key_name_printed
    key = os.environ.get('_51DEGREES_RESOURCE_KEY', '')
    if key:
        return key
    key = os.environ.get('RESOURCE_KEY', '')
    if key and not _old_key_name_printed:
        _old_key_name_printed = True
        print('RESOURCE_KEY is deprecated. Set _51DEGREES_RESOURCE_KEY to '
              'the same value instead.')
    return key


@pytest.fixture(scope='module')
def wp_admin_session():
    """Return a requests.Session authenticated to the WordPress admin."""
    session = requests.Session()

    # Log in via the standard WordPress login form.
    # Don't follow redirects: WordPress may redirect to siteurl which
    # differs from the host-accessible URL.
    login_url = WORDPRESS_URL.rstrip('/') + '/wp-login.php'
    resp = session.post(login_url, data={
        'log': ADMIN_USER,
        'pwd': ADMIN_PASS,
        'wp-submit': 'Log In',
        'redirect_to': WORDPRESS_URL.rstrip('/') + '/wp-admin/',
        'testcookie': '1',
    }, allow_redirects=False)
    # A 302 with Set-Cookie means login succeeded
    assert resp.status_code in (200, 302), f'WP login returned {resp.status_code}'
    assert 'wordpress_logged_in' in '|'.join(
        c.name for c in session.cookies
    ), 'WP admin login failed — no wordpress_logged_in cookie'

    yield session

    session.close()


def set_permalink(session, structure):
    """Change the WordPress permalink structure via the admin settings page.

    GETs the permalink page to extract the _wpnonce, then POSTs the form
    data. WordPress fires update_option() internally, which triggers the
    plugin's pipeline rebuild hook.
    """
    base = WORDPRESS_URL.rstrip('/')
    permalink_url = base + '/wp-admin/options-permalink.php'

    # GET the form to extract the nonce
    resp = session.get(permalink_url)
    resp.raise_for_status()

    match = re.search(r'name="_wpnonce"\s+value="([^"]+)"', resp.text)
    assert match, 'Could not extract _wpnonce from permalink settings page'
    nonce = match.group(1)

    # Determine the 'selection' radio value WordPress expects
    if structure == '':
        selection = ''
    elif structure == '/%year%/%monthnum%/%day%/%postname%/':
        selection = '/%year%/%monthnum%/%day%/%postname%/'
    elif structure == '/%year%/%monthnum%/%postname%/':
        selection = '/%year%/%monthnum%/%postname%/'
    elif structure == '/archives/%post_id%':
        selection = '/archives/%post_id%'
    elif structure == '/%postname%/':
        selection = '/%postname%/'
    else:
        selection = 'custom'

    data = {
        '_wpnonce': nonce,
        '_wp_http_referer': '/wp-admin/options-permalink.php',
        'selection': selection,
        'permalink_structure': structure,
        'submit': 'Save Changes',
    }

    # Don't follow redirects — WordPress may redirect to siteurl which
    # differs from the host-accessible URL. A 302 means the save succeeded.
    resp = session.post(permalink_url, data=data, allow_redirects=False)
    assert resp.status_code in (200, 302), (
        f'Permalink save returned {resp.status_code}'
    )


@pytest.fixture(scope='module')
def browser():
    """Create a Selenium WebDriver connected to the remote Selenium instance."""
    options = webdriver.ChromeOptions()
    options.add_argument("--headless=new")
    # Keep the browser console, so a failure can record it.
    options.set_capability('goog:loggingPrefs', {'browser': 'ALL'})
    driver = webdriver.Chrome(options=options)
    driver.set_script_timeout(20)
    driver.implicitly_wait(10)

    yield driver

    driver.quit()


# Written in place of a key in anything a test records. CI uploads the
# artifacts folder to a public repository, where secrets are not masked.
KEY_MARKER = '[51DEGREES KEY REMOVED]'


def _keys():
    """The value of every 51Degrees key in the environment."""
    return [value for name, value in os.environ.items()
            if name.startswith('_51DEGREES_') and 'KEY' in name and value]


def redact_keys(text):
    """The text with every 51Degrees key in the environment, and its URL
    encoded form, replaced with KEY_MARKER."""
    for key in _keys():
        text = text.replace(key, KEY_MARKER)
        text = text.replace(requests.utils.quote(key, safe=''), KEY_MARKER)
    return text


def record_browser_state(browser, name):
    """Write the browser's URL, page source and console log to the artifacts
    folder, with every key replaced, and return a summary for the failure
    message: the URL, the page title, any error notice on the page, the
    browser version and the console's last entries.

    A screenshot cannot have a key replaced, so one is taken only on
    wp-login.php, and only when no key is in the page's text or its form
    fields."""
    ARTIFACTS_DIR.mkdir(parents=True, exist_ok=True)
    stem = ARTIFACTS_DIR / f'{name}-{time.strftime("%Y%m%dT%H%M%SZ", time.gmtime())}'
    url = browser.current_url
    (stem.parent / f'{stem.name}.url.txt').write_text(redact_keys(url) + '\n')
    (stem.parent / f'{stem.name}.html').write_text(redact_keys(browser.page_source))
    console = browser.get_log('browser')
    (stem.parent / f'{stem.name}.console.log').write_text(redact_keys(''.join(
        f"{entry['timestamp']} {entry['level']} {entry['message']}\n"
        for entry in console)))
    shown = browser.execute_script(
        'return document.body.innerText + " " + [...document.querySelectorAll('
        '"input, textarea")].map(e => e.value).join(" ");')
    on_login_page = url.split('?')[0].endswith('/wp-login.php')
    if on_login_page and redact_keys(shown) == shown:
        browser.save_screenshot(str(stem.parent / f'{stem.name}.png'))
    notice = browser.execute_script(
        'const n = document.querySelector("#login_error, .notice-error, .error");'
        'return n ? n.innerText : "";')
    last = '; '.join(entry['message'][:200] for entry in console[-5:])
    return redact_keys(
        f'url={url} title={browser.title!r} notice={notice.strip()!r} '
        f'browser={browser.capabilities.get("browserVersion")} '
        f'console_entries={len(console)} last_console=[{last}] '
        f'files={stem}.*')
