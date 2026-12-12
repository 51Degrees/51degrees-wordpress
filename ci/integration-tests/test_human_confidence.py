"""Human Confidence through a real page view.

With a Resource Key that includes HumanConfidence and a License Key valid
for Human Confidence, the page gets a page id from the site, loads the
51Degrees client script, and sends the sealed result back. The site
redeems it, so the result the page gets back holds HumanConfidence as
High, Medium or Low, never a sealed result.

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
FETCH_RECORDER = r"""
window.__fiftyoneFetches = [];
(function () {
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


def test_page_view_redeems_human_confidence(with_license_key, browser):
    browser.execute_cdp_cmd('Page.addScriptToEvaluateOnNewDocument',
                            {'source': FETCH_RECORDER})
    browser.get(_base() + '/')

    redeemed = None
    deadline = time.time() + 40
    while redeemed is None and time.time() < deadline:
        for fetch in browser.execute_script(
                'return window.__fiftyoneFetches || []'):
            if re.search(r'/humanconfidence/?$', fetch['url'].split('&')[0]):
                redeemed = fetch
        time.sleep(0.5)

    assert redeemed is not None, 'The page never sent its sealed result'
    assert redeemed['status'] == 200
    result = json.loads(redeemed['body'])
    if isinstance(result, str):
        result = json.loads(result)
    derived = result.get('derived') or {}
    assert derived.get('humanconfidence') in LEVELS, (
        'HumanConfidence must be High, Medium or Low, not a sealed result')
    # The result lists HumanConfidenceSource where the Resource Key
    # includes it.
    if 'humanconfidencesource' in derived:
        assert derived['humanconfidencesource'] in SOURCES
