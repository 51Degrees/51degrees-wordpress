<?php
/*
    This Original Work is copyright of 51 Degrees Mobile Experts Limited.
    Copyright 2019 51 Degrees Mobile Experts Limited, 5 Charlotte Close,
    Caversham, Reading, Berkshire, United Kingdom RG4 7BY.

    This Original Work is licensed under the European Union Public Licence (EUPL)
    v.1.2 and is subject to its terms as set out below.

    If a copy of the EUPL was not distributed with this file, You can obtain
    one at https://opensource.org/licenses/EUPL-1.2.

    The 'Compatible Licences' set out in the Appendix to the EUPL (as may be
    amended by the European Commission) shall be deemed incompatible for
    the purposes of the Work and the provisions of the compatibility
    clause in Article 5 of the EUPL shall not apply.
*/

require_once(__DIR__ . '/../options.php');
require_once(__DIR__ . '/../includes/pipeline.php');
require_once(__DIR__ . '/../includes/consent-api.php');

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use Brain\Monkey\Functions;
use Brain\Monkey;

/**
 * The plugin declares that it uses the WP Consent API and registers each
 * cookie its settings set, in the category for it.
 */
class ConsentApiTests extends TestCase
{
    private $options = [];

    public function set_up()
    {
        parent::set_up();
        Monkey\setUp();
        $this->options = [];
        $options = &$this->options;
        Functions\when('get_option')->alias(function ($key, $default = false) use (&$options) {
            return array_key_exists($key, $options) ? $options[$key] : $default;
        });
        Functions\when('__')->returnArg();
    }

    public function tear_down()
    {
        Monkey\tearDown();
        parent::tear_down();
    }

    /**
     * Settings with Human Confidence, the page script, PMP and Google
     * Analytics all on.
     */
    private function everything_on()
    {
        $this->options = [
            Options::RESOURCE_KEY => 'a-resource-key',
            Options::LICENSE_KEY => 'a-license-key',
            Options::PIPELINE => [
                'pipeline' => 'built',
                'engine_properties' => [
                    'derived' => ['humanconfidence' => ['name' => 'HumanConfidence']],
                ],
            ],
            Options::PMP_ENABLE => 'on',
            Options::GA_MEASUREMENT_ID => 'G-ABC123',
            Options::GA_JS => '<script>the fragment</script>',
        ];
    }

    /**
     * The registrations made, as name => [service, category, expires].
     */
    private function registered()
    {
        $registered = [];
        Functions\when('wp_add_cookie_info')->alias(
            function ($name, $service, $category, $expires, $function) use (&$registered) {
                $registered[$name] = [$service, $category, $expires, $function];
            });
        FiftyOneDegreesConsentApi::register_cookies();
        return $registered;
    }

    /**
     * Runs first, before any test here defines wp_add_cookie_info, as a
     * site without the WP Consent API has none.
     */
    public function testDoesNothingWithoutTheApi()
    {
        $this->everything_on();

        $this->assertFalse(function_exists('wp_add_cookie_info'));
        FiftyOneDegreesConsentApi::register_cookies();
        $this->addToAssertionCount(1);
    }

    public function testDeclaresThatThePluginUsesTheApi()
    {
        FiftyOneDegreesConsentApi::setup('fiftyonedegrees/fiftyonedegrees.php');

        $this->assertNotFalse(has_filter(
            'wp_consent_api_registered_fiftyonedegrees/fiftyonedegrees.php',
            '__return_true'));
        $this->assertNotFalse(has_action(
            'plugins_loaded',
            ['FiftyOneDegreesConsentApi', 'register_cookies']));
    }

    public function testRegistersEachCookieInItsCategory()
    {
        $this->everything_on();

        $registered = $this->registered();

        $this->assertSame([
            '51D_SessionId',
            '51D_GetHighEntropyValues',
            '51D_HasWebDriver',
            '51D_IsVisible',
            '51D_ThirdPartyCookiesEnabled',
            '__mtm_pref',
            '__51d_pmp_share',
            '_ga',
            '_ga_ABC123',
        ], array_keys($registered));
        foreach (['51D_SessionId', '51D_GetHighEntropyValues', '51D_HasWebDriver',
            '51D_IsVisible', '51D_ThirdPartyCookiesEnabled', '__mtm_pref',
            '__51d_pmp_share'] as $name) {
            $this->assertSame('functional', $registered[$name][1], $name);
        }
        $this->assertSame('statistics', $registered['_ga'][1]);
        $this->assertSame('statistics', $registered['_ga_ABC123'][1]);
        $this->assertSame('Session', $registered['51D_SessionId'][2]);
        $this->assertSame('400 days', $registered['__mtm_pref'][2]);
        $this->assertSame('400 days', $registered['_ga'][2]);
        $this->assertSame('Google Analytics', $registered['_ga'][0]);
        $this->assertSame('51Degrees', $registered['51D_SessionId'][0]);
    }

    public function testRegistersOnlyWhatTheSettingsSet()
    {
        $this->options = [Options::RESOURCE_KEY => 'a-resource-key'];

        $registered = $this->registered();

        $this->assertSame(
            FiftyOneDegreesConsentApi::PAGE_SCRIPT_COOKIES,
            array_keys($registered),
            'no License Key, PMP or Google Analytics, so only the page script\'s cookies');
    }

    public function testRegistersNothingWhereThePipelineIsOff()
    {
        $this->everything_on();
        $this->options[Options::PIPELINE_ENABLE] = 'off';
        $this->options[Options::PMP_ENABLE] = 'off';
        $this->options[Options::GA_JS] = '';

        $this->assertSame([], $this->registered());
    }
}
