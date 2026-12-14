"""Browser tests for Google Analytics and the WP Consent API.

ci/run-integration-tests.ps1 runs this file twice after the other tests,
with Google Analytics set up, and names the stage in
_51DEGREES_CONSENT_API_STAGE:

- ``without-api``: the WP Consent API is not installed. Google Analytics
  loads as soon as the page has been read.
- ``with-api``: the WP Consent API is active with the consent type opt-in,
  as a consent banner plugin set to opt-in gives. Google Analytics loads
  only once the visitor allows statistics, and then without a reload.

With no stage named, as in the run of every other test, it skips.
"""

import os

import pytest
from selenium.webdriver.support.ui import WebDriverWait

from conftest import WORDPRESS_URL

STAGE = os.environ.get('_51DEGREES_CONSENT_API_STAGE', '')
GTAG = 'googletagmanager.com/gtag/js'

pytestmark = pytest.mark.skipif(
    STAGE not in ('without-api', 'with-api'),
    reason='run by ci/run-integration-tests.ps1 with Google Analytics set up')


def gtag_requested(browser):
    """Whether the page has requested gtag.js."""
    return browser.execute_script(
        "var gtag = arguments[0];"
        "return performance.getEntriesByType('resource')"
        ".some(function (e) { return e.name.indexOf(gtag) !== -1; });",
        GTAG)


def ga_cookies(browser):
    """The names of the Google Analytics cookies the browser holds."""
    return sorted(c['name'] for c in browser.get_cookies()
                  if c['name'] == '_ga' or c['name'].startswith('_ga_'))


def fresh_home_page(browser):
    """Loads the home page with no cookies, and waits for it to load."""
    browser.get(WORDPRESS_URL.rstrip('/') + '/')
    browser.delete_all_cookies()
    browser.get(WORDPRESS_URL.rstrip('/') + '/')
    WebDriverWait(browser, 20).until(
        lambda d: d.execute_script("return document.readyState") == 'complete')


@pytest.mark.skipif(STAGE != 'without-api', reason='the WP Consent API is installed')
def test_google_analytics_loads_without_the_consent_api(browser):
    fresh_home_page(browser)

    assert browser.execute_script("return typeof window.wp_has_consent") == 'undefined'
    WebDriverWait(browser, 20).until(gtag_requested)
    WebDriverWait(browser, 20).until(lambda d: '_ga' in ga_cookies(d))


@pytest.mark.skipif(STAGE != 'with-api', reason='the WP Consent API is not installed')
def test_google_analytics_waits_for_consent_to_statistics(browser):
    fresh_home_page(browser)
    browser.execute_script("wp_set_consent('statistics', 'deny');")
    browser.refresh()
    WebDriverWait(browser, 20).until(
        lambda d: d.execute_script("return document.readyState") == 'complete')
    # Time for anything the page would start on its own.
    browser.execute_async_script("setTimeout(arguments[arguments.length - 1], 5000);")

    assert browser.execute_script("return wp_has_consent('statistics')") is False
    assert not gtag_requested(browser), 'gtag.js loaded with statistics refused'
    assert ga_cookies(browser) == [], 'a Google Analytics cookie was set with statistics refused'

    # Allowed on the same page, Google Analytics starts without a reload.
    browser.execute_script("wp_set_consent('statistics', 'allow');")
    WebDriverWait(browser, 20).until(gtag_requested)
    WebDriverWait(browser, 20).until(lambda d: '_ga' in ga_cookies(d))
