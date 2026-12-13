"""Human Confidence through a real page view.

With a Resource Key that includes HumanConfidence and a License Key valid
for Human Confidence, the page gets a page id from the site, loads the
51Degrees client script, and sends the visitor's 51Did and then the
sealed result back. The site keeps the 51Did and the redeemed
HumanConfidence in the session cookie, so the next page view runs nothing
and its JSON result holds HumanConfidence as High, Medium or Low, which
only a kept, redeemed value gives.

The License Key is read from _51DEGREES_LICENSE_KEY. The tests are skipped
without it.
"""
import json
import os
import re
import time

import pytest
import requests

from conftest import WORDPRESS_URL, resource_key

RESOURCE_KEY = resource_key()
LICENSE_KEY = os.environ.get('_51DEGREES_LICENSE_KEY', '')
SETUP_TAB_PATH = '/wp-admin/admin.php?page=51Degrees&tab=setup'
PAGE_ROUTE = '/?rest_route=/fiftyonedegrees/v4/humanconfidence/page'
LEVELS = ('High', 'Medium', 'Low')
SOURCES = ('Passive', 'Active')

pytestmark = pytest.mark.skipif(
    not RESOURCE_KEY or not LICENSE_KEY,
    reason='_51DEGREES_RESOURCE_KEY and _51DEGREES_LICENSE_KEY required.',
)

# Records the result of each fetch the page makes, so the test can read
# what the site gave back for the sealed result.
# Tests share a browser, so a page can get the recorder more than once. It
# records each fetch once.
FETCH_RECORDER = r"""
(function () {
  if (window.__fiftyoneFetches) {
    return;
  }
  window.__fiftyoneFetches = [];
  var original = window.fetch;
  window.fetch = function (address, options) {
    var url = String(address);
    return original.apply(this, arguments).then(function (response) {
      response.clone().text().then(function (text) {
        window.__fiftyoneFetches.push(
          { url: url, status: response.status, body: text });
      });
      return response;
    });
  };
})();
"""


# Makes every fod's complete handlers run twice for each completion, to show
# the page still sends its sealed result once.
COMPLETE_TWICE = r"""
window.__fiftyoneCompletions = [];
(function () {
  var current;
  function twice(manager) {
    if (!manager || typeof manager.complete !== 'function' ||
        manager.__twice) {
      return manager;
    }
    var index = window.__fiftyoneCompletions.push(0) - 1;
    var complete = manager.complete;
    manager.complete = function (handler) {
      var rest = Array.prototype.slice.call(arguments, 1);
      var both = function (data) {
        window.__fiftyoneCompletions[index] += 2;
        handler(data);
        handler(data);
      };
      return complete.apply(this, [both].concat(rest));
    };
    manager.__twice = true;
    return manager;
  }
  Object.defineProperty(window, 'fod', {
    configurable: true,
    get: function () { return current; },
    set: function (value) { current = twice(value); }
  });
})();
"""


def _base():
    return WORDPRESS_URL.rstrip('/')


def _holds_license_key(text):
    """Whether the text holds the License Key. A function, so a failed
    assertion never shows the key."""
    return LICENSE_KEY in text


def _save_keys(session, license_key):
    """Saves the Setup tab with the Resource Key and the License Key."""
    resp = session.get(_base() + SETUP_TAB_PATH)
    resp.raise_for_status()
    match = re.search(r'name="_wpnonce"\s+value="([^"]+)"', resp.text)
    assert match, 'Could not find _wpnonce on setup tab'
    fields = [
        ('option_page', 'fiftyonedegrees_options'),
        ('action', 'update'),
        ('_wpnonce', match.group(1)),
        ('_wp_http_referer', SETUP_TAB_PATH),
        ('fiftyonedegrees_resource_key', RESOURCE_KEY),
        ('fiftyonedegrees_license_key', license_key),
        ('fiftyonedegrees_pipeline_enable', 'on'),
    ]
    resp = session.post(_base() + '/wp-admin/options.php', data=fields,
                        allow_redirects=False)
    assert resp.status_code in (200, 302), f'Save returned {resp.status_code}'


@pytest.fixture
def without_license_key(wp_admin_session):
    _save_keys(wp_admin_session, '')
    yield


@pytest.fixture
def with_license_key(wp_admin_session):
    _save_keys(wp_admin_session, LICENSE_KEY)
    yield
    _save_keys(wp_admin_session, '')


def test_no_license_key_changes_nothing(without_license_key):
    page = requests.get(_base() + '/')
    assert page.status_code == 200
    assert 'fiftyonedegrees-js' in page.text
    assert 'human-confidence.js' not in page.text

    resp = requests.post(_base() + PAGE_ROUTE)
    assert resp.status_code == 204


def test_page_ids_come_from_an_uncached_request(with_license_key):
    page = requests.get(_base() + '/')
    assert page.status_code == 200
    assert 'human-confidence.js' in page.text
    assert 'transaction=' not in page.text
    assert not _holds_license_key(page.text), 'The License Key reached the page'

    first = requests.post(_base() + PAGE_ROUTE)
    second = requests.post(_base() + PAGE_ROUTE)
    assert first.status_code == 200
    assert first.headers.get('Cache-Control') == 'no-store'
    assert first.json()['page'] != second.json()['page']
    assert 'transaction=' in first.json()['script']
    assert not _holds_license_key(first.text), 'The License Key reached the page'


def _new_browser_session(browser):
    """Starts a browser session with no cookies or stored results for the
    site, as tests share a browser. The client script gives a 51Did only on
    the call that carries the browser tests' answers, and a tab that has
    stored them does not run the tests again."""
    browser.get(_base() + '/wp-login.php')
    browser.delete_all_cookies()
    browser.execute_script('sessionStorage.clear(); localStorage.clear();')


def _fetches(browser, route):
    return [fetch for fetch in browser.execute_script(
        'return window.__fiftyoneFetches || []')
        if re.search(r'/' + route + r'/?$', fetch['url'].split('&')[0])]


def _json_result(browser):
    """The JSON result the site gives this browser session."""
    browser.set_script_timeout(30)
    return browser.execute_async_script(r"""
      var done = arguments[arguments.length - 1];
      fetch(arguments[0], {method: 'POST', credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (j) { done(typeof j === 'string' ? JSON.parse(j) : j); })
        .catch(function () { done(null); });
    """, _base() + '/?rest_route=/fiftyonedegrees/v4/json')


def _redeems(browser):
    """The calls the page made to the redeem route, after waiting for the
    first and then a few seconds more for any other."""
    deadline = time.time() + 40
    redeems = []
    while not redeems and time.time() < deadline:
        time.sleep(0.5)
        redeems = [fetch for fetch in browser.execute_script(
            'return window.__fiftyoneFetches || []')
            if re.search(r'/humanconfidence/?$', fetch['url'].split('&')[0])]
    time.sleep(5)
    return [fetch for fetch in browser.execute_script(
        'return window.__fiftyoneFetches || []')
        if re.search(r'/humanconfidence/?$', fetch['url'].split('&')[0])]


def test_page_view_redeems_human_confidence(with_license_key, browser):
    _new_browser_session(browser)
    browser.execute_cdp_cmd('Page.addScriptToEvaluateOnNewDocument',
                            {'source': FETCH_RECORDER})
    browser.get(_base() + '/')

    redeems = _redeems(browser)

    assert len(redeems) == 1, 'The page must send its sealed result once'
    assert redeems[0]['status'] == 200
    result = json.loads(redeems[0]['body'])
    if isinstance(result, str):
        result = json.loads(result)
    derived = result.get('derived') or {}
    assert derived.get('humanconfidence') in LEVELS, (
        'HumanConfidence must be High, Medium or Low, not a sealed result')
    # The result lists HumanConfidenceSource where the Resource Key
    # includes it.
    if 'humanconfidencesource' in derived:
        assert derived['humanconfidencesource'] in SOURCES


def test_page_sends_once_when_complete_runs_twice(with_license_key, browser):
    _new_browser_session(browser)
    browser.execute_cdp_cmd('Page.addScriptToEvaluateOnNewDocument',
                            {'source': COMPLETE_TWICE})
    browser.execute_cdp_cmd('Page.addScriptToEvaluateOnNewDocument',
                            {'source': FETCH_RECORDER})
    browser.get(_base() + '/')

    redeems = _redeems(browser)
    completions = browser.execute_script(
        'return window.__fiftyoneCompletions || []')

    assert max(completions or [0]) >= 2, 'complete did not run twice'
    assert len(redeems) == 1, 'The page must send its sealed result once'


def test_next_page_view_runs_nothing_after_a_redeem(with_license_key, browser):
    _new_browser_session(browser)
    browser.execute_cdp_cmd('Page.addScriptToEvaluateOnNewDocument',
                            {'source': FETCH_RECORDER})
    browser.get(_base() + '/')
    redeems = _redeems(browser)
    assert len(redeems) == 1, 'The page must send its sealed result once'
    assert [fetch['status'] for fetch in _fetches(
        browser, 'humanconfidence/did')] == [204], (
        'The site must keep the 51Did the page sends')
    cookie = browser.get_cookie('51D_SessionId')
    assert cookie, 'The site must set the session cookie'
    assert cookie['httpOnly'] and cookie['secure']
    assert cookie['sameSite'] == 'Lax'
    assert 'expiry' not in cookie, 'The cookie must end with the session'

    browser.get(_base() + '/')
    deadline = time.time() + 20
    pages = []
    while not pages and time.time() < deadline:
        time.sleep(0.5)
        pages = _fetches(browser, 'humanconfidence/page')
    time.sleep(3)

    assert [fetch['status'] for fetch in pages] == [204], (
        'The next page view must run nothing, so the redeemed value was not kept')
    assert _fetches(browser, 'humanconfidence') == []
    derived = (_json_result(browser) or {}).get('derived') or {}
    assert derived.get('humanconfidence') in LEVELS, (
        'The JSON result must hold the kept HumanConfidence')
