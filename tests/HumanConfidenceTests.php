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

require_once(__DIR__ . "/../options.php");
require_once(__DIR__ . "/../includes/wp-http-client.php");
require_once(__DIR__ . "/../includes/pipeline.php");
require_once(__DIR__ . "/../includes/fiftyone-service.php");

use fiftyone\pipeline\cloudrequestengine\CloudEngine;
use fiftyone\pipeline\cloudrequestengine\DerivedCloudEngine;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use Brain\Monkey\Functions;
use Brain\Monkey\Filters;
use fiftyone\pipeline\did\FodId;
use SwanCommunity\Owid\Creator;
use SwanCommunity\Owid\Crypto;

/**
 * Human Confidence in the pipeline the plugin builds, with the cloud
 * service answered by the test.
 */
class HumanConfidenceTests extends TestCase {

    const SEALED = 'SEALED-RESULT-abcdefghijklmnopqrstuvwxyz0123456789';

    /** @var array the form fields of each JSON call the pipeline made */
    private $calls = [];

    /** @var array the options get_option returns */
    private $options = [];

    /** @var string the temporary folder the test's transactions go in */
    private $folder = '';

    /** @var array the values the session cookie was sent with, in order */
    private $sent = [];

    /** @var array the 51Dids whose signature was checked */
    private $checked = [];

    public function set_up() {
        parent::set_up();
        Brain\Monkey\setUp();
        Functions\when('home_url')->justReturn('https://wp.example.com');
        $this->options = [];
        Functions\when('get_option')->alias(function ($name, $default = false) {
            return array_key_exists($name, $this->options)
                ? $this->options[$name]
                : $default;
        });
        $this->calls = [];
        // The transactions go in a folder of the test's own, as the system
        // one may be shared with other users.
        $this->folder = sys_get_temp_dir() . '/fiftyone-hc-' .
            bin2hex(random_bytes(6));
        mkdir($this->folder, 0700);
        $folder = $this->folder;
        Patchwork\redefine('sys_get_temp_dir', function () use ($folder) {
            return $folder;
        });
        Functions\when('rest_url')->alias(function ($route) {
            return 'https://wp.example.com/wp-json/' . $route;
        });
        // Messages for properties with no value go to a file of their own.
        ini_set('error_log', tempnam(sys_get_temp_dir(), 'fiftyone-log'));
        Pipeline::reset();
        Functions\when('wp_salt')->justReturn('the site salts');
        $this->sent = [];
        $sent = &$this->sent;
        Patchwork\redefine('FiftyOneDegreesSessionCookie::send',
            function ($value) use (&$sent) {
                $sent[] = $value;
                return true;
            });
        $this->checked = [];
        $this->signature(FiftyOneDegreesDidSignature::VERIFIED);
        $_COOKIE = [];
        FiftyOneDegreesVisitorIdentity::reset();
    }

    public function tear_down() {
        $_POST = [];
        $_COOKIE = [];
        unset($_SERVER['HTTP_USER_AGENT'], $_SERVER['REQUEST_URI'],
            $_SERVER['HTTP_COOKIE'], $_SERVER['HTTP_SEC_FETCH_SITE'],
            $_SERVER['HTTP_SEC_FETCH_MODE'], $_SERVER['HTTP_ORIGIN'],
            $_SERVER['HTTP_HOST']);
        FiftyOneDegreesVisitorIdentity::reset();
        self::remove($this->folder);
        Pipeline::reset();
        Patchwork\undoAll();
        Brain\Monkey\tearDown();
        parent::tear_down();
    }

    private static function remove($path) {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $name) {
                self::remove($path . '/' . $name);
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }

    /**
     * Answers the cloud service's calls. The key's properties are those
     * given, and each JSON call is answered by the function given.
     */
    private function cloud(array $products, callable $answer) {
        // Patchwork binds the function to the client, so the calls are
        // recorded through a reference.
        $calls = &$this->calls;
        Patchwork\redefine(
            'FiftyOneDegreesWpHttpClient::makeCloudRequest',
            function ($type, $url, $content, $origin) use ($products, $answer, &$calls) {
                if (stripos($url, 'accessibleProperties') !== false) {
                    $json = [];
                    foreach ($products as $product => $names) {
                        $json[$product] = ['DataTier' => 'tier',
                            'Properties' => array_map(function ($name) {
                                return ['Name' => $name, 'Type' => 'String',
                                    'Category' => 'Test'];
                            }, $names)];
                    }
                    return json_encode(['Products' => $json]);
                }
                if (stripos($url, 'evidencekeys') !== false) {
                    return '["header.user-agent", "query.humanconfidence", ' .
                        '"query.client-ip"]';
                }
                parse_str((string) $content, $fields);
                $calls[] = $fields;
                return $answer($fields);
            }
        );
    }

    private static function products() {
        return [
            'device' => ['IsMobile'],
            'derived' => ['HumanConfidence', 'HumanConfidenceSource'],
        ];
    }

    public function testMakePipeline_UsesTheDerivedEngineForDerived() {
        $this->cloud(self::products(), function () {
            return '{}';
        });

        $built = Pipeline::make_pipeline('resource_key');

        $this->assertNull($built['error']);
        $this->assertInstanceOf(DerivedCloudEngine::class,
            $built['pipeline']->getElement('derived'));
        $device = $built['pipeline']->getElement('device');
        $this->assertInstanceOf(CloudEngine::class, $device);
        $this->assertNotInstanceOf(DerivedCloudEngine::class, $device);
    }

    public function testProcess_SealedValueWithoutRedeemGivesNoValue() {
        $this->cloud(self::products(), function () {
            return json_encode([
                'device' => ['ismobile' => 'False'],
                'derived' => ['humanconfidence' => self::SEALED,
                    'humanconfidencesource' => 'Passive'],
            ]);
        });
        $this->options[Options::PIPELINE] =
            Pipeline::make_pipeline('resource_key');
        $_SERVER['HTTP_USER_AGENT'] = 'agent';

        Pipeline::process();

        $this->assertNotNull(Pipeline::$data);
        $this->assertNull(Pipeline::get('derived', 'humanconfidence'));
        $this->assertSame('Passive',
            Pipeline::get('derived', 'humanconfidencesource'));
        $this->assertSame('False', Pipeline::get('device', 'ismobile'));
        $this->assertStringNotContainsString(self::SEALED,
            json_encode(Pipeline::getJSON()));
    }

    public function testMakePipeline_SendsTheLicenseKeyWhenGiven() {
        $this->cloud(self::products(), function () {
            return '{"device": {"ismobile": "False"}}';
        });
        $built = Pipeline::make_pipeline('resource_key', 'license_key');
        $flowData = $built['pipeline']->createFlowData();
        $flowData->evidence->set('header.user-agent', 'agent');
        $flowData->process();

        $this->assertSame('license_key', end($this->calls)['license']);
    }

    public function testMakePipeline_SendsNoLicenseKeyWithoutOne() {
        $this->cloud(self::products(), function () {
            return '{"device": {"ismobile": "False"}}';
        });
        foreach (['', '  '] as $licenseKey) {
            $built = Pipeline::make_pipeline('resource_key', $licenseKey);
            $flowData = $built['pipeline']->createFlowData();
            $flowData->evidence->set('header.user-agent', 'agent');
            $flowData->process();

            $this->assertArrayNotHasKey('license', end($this->calls));
        }
    }

    public function testLicenseKeySetting_IsRegisteredInTheSetupGroup() {
        $registered = [];
        Functions\when('add_option')->justReturn(null);
        Functions\when('register_setting')->alias(
            function ($group, $option, $args = []) use (&$registered) {
                $registered[$option] = [$group, $args];
            });

        (new FiftyoneService())->fiftyonedegrees_register_settings();

        $this->assertArrayHasKey(Options::LICENSE_KEY, $registered);
        list($group, $args) = $registered[Options::LICENSE_KEY];
        $this->assertSame(Options::GROUP_KEY, $group);
        $this->assertIsCallable($args['sanitize_callback']);
    }

    public function testLicenseKeySetting_IsSanitized() {
        Functions\when('sanitize_text_field')->alias(function ($value) {
            return strip_tags($value);
        });

        $this->assertSame('license_key',
            FiftyoneService::fiftyonedegrees_sanitize_license_key(
                " <b>license_key</b> "));
        $this->assertSame('',
            FiftyoneService::fiftyonedegrees_sanitize_license_key(null));
    }

    public function testLicenseKeyChange_BuildsThePipelineWithTheNewKey() {
        $this->options[Options::RESOURCE_KEY] = 'resource_key';
        $this->options[Options::LICENSE_KEY] = 'old_key';
        Functions\when('update_option')->justReturn(true);
        Functions\when('delete_option')->justReturn(true);
        $made = [];
        Patchwork\redefine('Pipeline::make_pipeline',
            function ($resourceKey, $licenseKey = '') use (&$made) {
                $made[] = [$resourceKey, $licenseKey];
                return ['pipeline' => null, 'available_engines' => [],
                    'engine_properties' => [], 'error' => null];
            });

        (new FiftyoneService())->fiftyonedegrees_update_option(
            Options::LICENSE_KEY, 'old_key', 'new_key');

        $this->assertSame([['resource_key', 'new_key']], $made);
    }

    public function testResourceKeyChange_KeepsTheLicenseKey() {
        $this->options[Options::LICENSE_KEY] = 'license_key';
        Functions\when('update_option')->justReturn(true);
        Functions\when('delete_option')->justReturn(true);
        Functions\when('delete_transient')->justReturn(true);
        $made = [];
        Patchwork\redefine('Pipeline::make_pipeline',
            function ($resourceKey, $licenseKey = '') use (&$made) {
                $made[] = [$resourceKey, $licenseKey];
                return ['pipeline' => null, 'available_engines' => [],
                    'engine_properties' => [], 'error' => null];
            });

        (new FiftyoneService())->fiftyonedegrees_update_option(
            Options::RESOURCE_KEY, 'old_key', 'new_resource_key');

        $this->assertSame([['new_resource_key', 'license_key']], $made);
    }

    public function testUninstall_RemovesTheLicenseKey() {
        $deleted = [];
        Functions\when('delete_option')->alias(function ($key) use (&$deleted) {
            $deleted[] = $key;
            return true;
        });

        (new FiftyoneService())->delete_pipeline_options();

        $this->assertContains(Options::LICENSE_KEY, $deleted);
    }

    public function testSetupTab_ShowsTheLicenseKeyAsAPasswordField() {
        $this->options[Options::LICENSE_KEY] = 'license_key';
        Functions\when('settings_fields')->justReturn(null);
        Functions\when('esc_attr')->returnArg();
        Functions\when('esc_html')->returnArg();
        Functions\when('checked')->justReturn('');

        ob_start();
        include __DIR__ . '/../setup.php';
        $output = ob_get_clean();

        $this->assertMatchesRegularExpression(
            '/<input name="' . Options::LICENSE_KEY . '" type="password"/',
            $output);
        $this->assertStringContainsString('License Key</label>', $output);
    }

    /**
     * The options of a site with Human Confidence: a pipeline built with a
     * Resource Key and a License Key, from a key that includes
     * HumanConfidence.
     */
    private function site(callable $answer, array $products = null) {
        $this->cloud($products ?? self::products(), $answer);
        $this->options[Options::RESOURCE_KEY] = 'resource key';
        $this->options[Options::LICENSE_KEY] = 'license_key';
        $this->options[Options::PIPELINE] =
            Pipeline::make_pipeline('resource key', 'license_key');
    }

    /** A new page, with its transaction from the script address. */
    private function newPage() {
        $page = Pipeline::new_human_confidence_page();
        $this->assertNotNull($page);
        parse_str((string) parse_url($page['script'], PHP_URL_QUERY), $query);
        $page['transaction'] = $query['transaction'];
        return $page;
    }

    /** Processes the request the page sends with its sealed result. */
    private function redeem($pageId, $sealed = self::SEALED) {
        $_SERVER['HTTP_USER_AGENT'] = 'agent';
        $_POST = ['humanconfidence' => $sealed,
            'humanconfidencepage' => $pageId];
        Pipeline::reset();
        Pipeline::process();
        return Pipeline::human_confidence_response();
    }

    /** The signature check answers as given, and records each 51Did. */
    private function signature($answer) {
        $checked = &$this->checked;
        Patchwork\redefine('FiftyOneDegreesDidSignature::check',
            function ($did, $key) use ($answer, &$checked) {
                $checked[] = $did;
                return $answer;
            });
    }

    /** A 51Did as text, signed here. Flags 0x01 is non-marketing. */
    private static function didText($matchKey = null, $flags = 0x01) {
        $payload = chr($flags) . "\x00\x00\x00\x07" .
            ($matchKey ?? random_bytes(32));
        return (new Creator('test.example', Crypto::new()))
            ->create($payload)->asBase64();
    }

    /** Posts the 51Did to the route that keeps it. */
    private function postDid($text) {
        $request = new class($text) {
            private $body;
            public function __construct($body) { $this->body = $body; }
            public function get_body() { return $this->body; }
        };
        return Pipeline::did_response($request);
    }

    /** Starts the next request with the session cookie last sent. */
    private function nextRequest() {
        $_COOKIE = [FiftyOneDegreesSessionCookie::NAME => end($this->sent)];
        FiftyOneDegreesVisitorIdentity::reset();
        Pipeline::reset();
    }

    /** A session that holds a 51Did and, where given, a HumanConfidence. */
    private function session($value = null, $source = null, $keptAt = null) {
        $did = FodId::tryFromBase64(self::didText())->fodId;
        $_COOKIE = [FiftyOneDegreesSessionCookie::NAME =>
            FiftyOneDegreesSessionCookie::seal([
                'id' => random_bytes(16),
                'did' => $did->asByteArray(),
                'code' => FiftyOneDegreesSessionCookie::code($value, $source),
                'kept_at' => $keptAt ?? time(),
            ])];
        FiftyOneDegreesVisitorIdentity::reset();
    }

    private static function answer(array $derived) {
        return function () use ($derived) {
            return json_encode(['device' => ['ismobile' => 'False'],
                'derived' => $derived]);
        };
    }

    public function testEnabled_WithALicenseKeyAndHumanConfidence() {
        $this->site(self::answer([]));
        $this->assertTrue(Pipeline::human_confidence_enabled());
    }

    public function testEnabled_NotWithoutALicenseKey() {
        $this->site(self::answer([]));
        foreach (['', ' '] as $licenseKey) {
            $this->options[Options::LICENSE_KEY] = $licenseKey;
            $this->assertFalse(Pipeline::human_confidence_enabled());
            $this->assertNull(Pipeline::new_human_confidence_page());
        }
    }

    public function testEnabled_NotWhenTheKeyLacksHumanConfidence() {
        $this->site(self::answer([]), ['device' => ['IsMobile'],
            'derived' => ['IsGdpr']]);
        $this->assertFalse(Pipeline::human_confidence_enabled());
    }

    public function testEnabled_NotWhenTheKeyHasNoDerivedProperties() {
        $this->site(self::answer([]), ['device' => ['IsMobile']]);
        $this->assertFalse(Pipeline::human_confidence_enabled());
    }

    public function testEnabled_NotWhenDetectionIsOff() {
        $this->site(self::answer([]));
        $this->options[Options::PIPELINE_ENABLE] = 'off';
        $this->assertFalse(Pipeline::human_confidence_enabled());
    }

    public function testPageRoute_GivesANewPageThatIsNeverCached() {
        $this->site(self::answer([]));

        $first = Pipeline::human_confidence_page_response();
        $second = Pipeline::human_confidence_page_response();

        $this->assertSame(200, $first->get_status());
        $this->assertSame('no-store', $first->get_headers()['Cache-Control']);
        $this->assertSame(['page', 'script'],
            array_keys($first->get_data()));
        $this->assertNotSame($first->get_data()['page'],
            $second->get_data()['page']);
        $this->assertStringStartsWith(
            'https://cloud.51degrees.com/api/v4/resource%20key.js?transaction=',
            $first->get_data()['script']);
        $this->assertStringNotContainsString('license_key',
            json_encode($first->get_data()));
    }

    public function testPageRoute_GivesNothingWithoutHumanConfidence() {
        $this->site(self::answer([]));
        $this->options[Options::LICENSE_KEY] = '';

        $response = Pipeline::human_confidence_page_response();

        $this->assertSame(204, $response->get_status());
        $this->assertNull($response->get_data());
        $this->assertSame('no-store', $response->get_headers()['Cache-Control']);
    }

    public function testRedeemed_GivesTheValueAndTheSource() {
        $this->site(self::answer(['humanconfidence' => 'High',
            'humanconfidencesource' => 'Active']));
        $page = $this->newPage();

        $response = $this->redeem($page['page']);

        $call = end($this->calls);
        $this->assertSame(self::SEALED, $call['humanconfidence']);
        $this->assertSame($page['transaction'], $call['transaction']);
        $this->assertSame('license_key', $call['license']);
        $this->assertArrayNotHasKey('humanconfidencepage', $call);
        $this->assertSame('High', Pipeline::get('derived', 'humanconfidence'));
        $this->assertSame('Active',
            Pipeline::get('derived', 'humanconfidencesource'));
        $this->assertSame('no-store', $response->get_headers()['Cache-Control']);
        $this->assertStringNotContainsString(self::SEALED,
            json_encode($response->get_data()));
        $this->assertStringNotContainsString('license_key',
            json_encode($response->get_data()));
    }

    public function testRedeemed_PassiveAndLow() {
        $this->site(self::answer(['humanconfidence' => 'Low',
            'humanconfidencesource' => 'Passive']));
        $page = $this->newPage();

        $this->redeem($page['page']);

        $this->assertSame('Low', Pipeline::get('derived', 'humanconfidence'));
        $this->assertSame('Passive',
            Pipeline::get('derived', 'humanconfidencesource'));
    }

    public function testNotRedeemed_AUsedPageGivesMediumAndNoSource() {
        $this->site(self::answer(['humanconfidence' => 'High',
            'humanconfidencesource' => 'Active']));
        $page = $this->newPage();
        $this->redeem($page['page']);
        $calls = count($this->calls);

        $this->redeem($page['page']);

        $this->assertSame('Medium', Pipeline::get('derived', 'humanconfidence'));
        $this->assertNull(Pipeline::get('derived', 'humanconfidencesource'));
        $this->assertArrayNotHasKey('humanconfidence', $this->calls[$calls]);
        $this->assertArrayNotHasKey('transaction', $this->calls[$calls]);
        $source = Pipeline::$data['flowData']->derived->humanconfidencesource;
        $this->assertSame(
            'No value: no transaction is kept for this page. Send the sealed ' .
            'result once, with its page id, to the server that served the page.',
            $source->noValueMessage);
        $this->assertCount(0, Pipeline::$data['errors']);
    }

    public function testNotRedeemed_AnUnknownPageGivesMediumAndNoSource() {
        $this->site(self::answer(['humanconfidence' => 'High',
            'humanconfidencesource' => 'Active']));

        $this->redeem('not-a-page');

        $this->assertSame('Medium', Pipeline::get('derived', 'humanconfidence'));
        $this->assertNull(Pipeline::get('derived', 'humanconfidencesource'));
    }

    public function testNotRedeemed_TheCloudStatusReachesTheSource() {
        $reason = 'No value: the sealed result expired. Redeem it within 10 ' .
            'seconds of it being made.';
        $this->site(self::answer(['humanconfidence' => 'Medium',
            'humanconfidencesource' => null,
            'humanconfidencesourcenullreason' => $reason]));
        $page = $this->newPage();

        $this->redeem($page['page']);

        $this->assertSame('Medium', Pipeline::get('derived', 'humanconfidence'));
        $this->assertNull(Pipeline::get('derived', 'humanconfidencesource'));
        $this->assertSame($reason, Pipeline::$data['flowData']->derived
            ->humanconfidencesource->noValueMessage);
    }

    public function testNotRedeemed_WithoutALicenseKeyNothingIsSent() {
        $this->site(self::answer(['humanconfidence' => 'High',
            'humanconfidencesource' => 'Active']));
        $page = $this->newPage();
        $this->options[Options::PIPELINE] =
            Pipeline::make_pipeline('resource key', '');

        $this->redeem($page['page']);

        $this->assertSame('Medium', Pipeline::get('derived', 'humanconfidence'));
        $this->assertNull(Pipeline::get('derived', 'humanconfidencesource'));
        $this->assertArrayNotHasKey('humanconfidence', end($this->calls));
    }

    public function testRedeem_ReplacesDataTheSessionGave() {
        $this->site(self::answer(['humanconfidence' => 'High',
            'humanconfidencesource' => 'Active']));
        $page = $this->newPage();
        Patchwork\redefine('session_status',
            Patchwork\always(PHP_SESSION_ACTIVE));
        $this->options[Options::SESSION_INVALIDATED] = 0;
        $_SESSION = [];
        Pipeline::reset();
        Pipeline::process();
        $_SERVER['HTTP_USER_AGENT'] = 'agent';
        $_POST = ['humanconfidence' => self::SEALED,
            'humanconfidencepage' => $page['page']];
        Pipeline::reset();
        Pipeline::process();
        $this->assertTrue(Pipeline::$fromSession);

        Pipeline::human_confidence_response();

        $this->assertFalse(Pipeline::$fromSession);
        $this->assertSame('High', Pipeline::get('derived', 'humanconfidence'));
        $this->assertSame(Pipeline::$data, $_SESSION['fiftyonedegrees_data']);
        $_SESSION = [];
    }

    public function testPageScript_IsAddedOnlyWithHumanConfidence() {
        $this->site(self::answer([]));
        Functions\when('plugin_dir_url')->justReturn('https://wp.example.com/p/');
        Functions\when('wp_json_encode')->alias('json_encode');
        $enqueued = [];
        $inline = [];
        Functions\when('wp_enqueue_script')->alias(
            function ($handle) use (&$enqueued) { $enqueued[] = $handle; });
        Functions\when('wp_add_inline_script')->alias(
            function ($handle, $code) use (&$inline) { $inline[$handle] = $code; });

        (new FiftyoneService())->fiftyonedegrees_javascript();

        $this->assertContains('fiftyonedegrees-human-confidence', $enqueued);
        $settings = $inline['fiftyonedegrees-human-confidence'];
        $this->assertStringContainsString(
            '"page":"\/wp-json\/fiftyonedegrees\/v4\/humanconfidence\/page"',
            str_replace('wp.example.com', '', $settings));
        $this->assertStringNotContainsString('license_key', $settings);

        $enqueued = [];
        $this->options[Options::LICENSE_KEY] = '';
        (new FiftyoneService())->fiftyonedegrees_javascript();
        $this->assertNotContains('fiftyonedegrees-human-confidence', $enqueued);
    }

    public function testInit_DoesNotProcessTheRequestForAPage() {
        $this->site(self::answer([]));
        $calls = count($this->calls);
        $_SERVER['REQUEST_URI'] = '/wp-json/fiftyonedegrees/v4/humanconfidence/page';

        FiftyoneService::fiftyonedegrees_init();

        $this->assertNull(Pipeline::$data);
        $this->assertCount($calls, $this->calls);
    }

    public function testFolder_IsOneForEachSite() {
        $site = defined('ABSPATH') ? ABSPATH : dirname(__DIR__);

        $folder = Pipeline::human_confidence_folder();

        $this->assertSame($this->folder . DIRECTORY_SEPARATOR .
            '51degrees-human-confidence-' .
            substr(hash('sha256', $site), 0, 12), $folder);
        $this->assertMatchesRegularExpression(
            '/51degrees-human-confidence-[0-9a-f]{12}$/', $folder);
    }

    public function testFolder_FromTheFilterIsUsedByThePageAndTheRedeem() {
        $shared = $this->folder . DIRECTORY_SEPARATOR . 'shared';
        Filters\expectApplied('fiftyonedegrees_human_confidence_folder')
            ->andReturn($shared);
        $this->site(self::answer(['humanconfidence' => 'High',
            'humanconfidencesource' => 'Active']));

        $page = $this->newPage();

        $this->assertCount(1, glob($shared . '/*.transaction'));
        $this->assertSame([], glob($this->folder .
            '/51degrees-human-confidence*/*.transaction') ?: []);

        $this->redeem($page['page']);

        $this->assertSame($page['transaction'], end($this->calls)['transaction']);
        $this->assertSame('High', Pipeline::get('derived', 'humanconfidence'));
        $this->assertSame([], glob($shared . '/*.transaction') ?: []);
    }

    public function testFolder_AChangedFilterWaitsForTheNextBuild() {
        $built = $this->folder . DIRECTORY_SEPARATOR . 'built';
        $later = $this->folder . DIRECTORY_SEPARATOR . 'later';
        $folder = $built;
        Filters\expectApplied('fiftyonedegrees_human_confidence_folder')
            ->andReturnUsing(function () use (&$folder) {
                return $folder;
            });
        $this->site(self::answer(['humanconfidence' => 'Low',
            'humanconfidencesource' => 'Passive']));
        $folder = $later;

        $page = $this->newPage();
        $this->redeem($page['page']);

        $this->assertFalse(is_dir($later));
        $this->assertSame('Low', Pipeline::get('derived', 'humanconfidence'));
        $this->assertSame('Passive',
            Pipeline::get('derived', 'humanconfidencesource'));
    }

    public function testFolder_APipelineWithoutOneUsesThePackageDefault() {
        $this->site(self::answer([]));
        unset($this->options[Options::PIPELINE]['human_confidence_folder']);

        $this->newPage();

        $this->assertCount(1, glob($this->folder .
            '/51degrees-human-confidence/*.transaction'));
    }

    public function testPageRoute_GivesARequestWithNoSessionANewOne() {
        $this->site(self::answer([]));

        $response = Pipeline::human_confidence_page_response();

        $this->assertSame(200, $response->get_status());
        $this->assertCount(1, $this->sent);
        $this->assertNotNull(
            FiftyOneDegreesSessionCookie::open($this->sent[0]));
    }

    public function testPageRoute_KeepsTheSessionARequestCarries() {
        $this->site(self::answer([]));
        $this->session();

        $response = Pipeline::human_confidence_page_response();

        $this->assertSame(200, $response->get_status());
        $this->assertSame([], $this->sent);
    }

    public function testPageRoute_AsksTheClientScriptForTheNonMarketing51Did() {
        $this->site(self::answer([]));

        $page = Pipeline::human_confidence_page_response()->get_data();

        $this->assertStringEndsWith('&id.usage=non-marketing', $page['script']);
    }

    public function testPageRoute_RunsNothingWhereAHumanConfidenceIsHeld() {
        $this->site(self::answer([]));
        $this->session('Low', 'Passive');
        $before = count(glob($this->folder . '/*/*') ?: []);

        $response = Pipeline::human_confidence_page_response();

        $this->assertSame(204, $response->get_status());
        $this->assertNull($response->get_data());
        $this->assertSame('no-store', $response->get_headers()['Cache-Control']);
        $this->assertSame($before, count(glob($this->folder . '/*/*') ?: []));
    }

    public function testPageRoute_RunsAgainOnceTheHumanConfidenceIsOld() {
        $this->site(self::answer([]));
        $this->session('Low', 'Passive', time() - 24 * 3600 - 60);

        $this->assertSame(200,
            Pipeline::human_confidence_page_response()->get_status());
    }

    public function testDidRoute_KeepsAVerified51Did() {
        $this->site(self::answer([]));
        $text = self::didText();

        $response = $this->postDid($text);

        $this->assertSame(204, $response->get_status());
        $this->assertSame('no-store', $response->get_headers()['Cache-Control']);
        $this->assertCount(1, $this->checked);
        $this->nextRequest();
        $this->assertTrue(FiftyOneDegreesVisitorIdentity::has_did());
        $this->assertSame(base64_decode($text),
            FiftyOneDegreesVisitorIdentity::state()['did']);
    }

    public function testDidRoute_TakesTheUrlSafeAlphabet() {
        $this->site(self::answer([]));
        $text = self::didText();

        $response = $this->postDid(rtrim(strtr($text, '+/', '-_'), '='));

        $this->assertSame(204, $response->get_status());
        $this->nextRequest();
        $this->assertSame(base64_decode($text),
            FiftyOneDegreesVisitorIdentity::state()['did']);
    }

    public function testDidRoute_RefusesAPostFromAnotherSite() {
        $this->site(self::answer([]));
        $_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';

        $this->assertSame(403, $this->postDid(self::didText())->get_status());
        $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
        $_SERVER['HTTP_SEC_FETCH_MODE'] = 'navigate';
        $this->assertSame(403, $this->postDid(self::didText())->get_status());
        unset($_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_SEC_FETCH_MODE']);
        $_SERVER['HTTP_HOST'] = 'wp.example.com';
        $_SERVER['HTTP_ORIGIN'] = 'https://other.example.com';
        $this->assertSame(403, $this->postDid(self::didText())->get_status());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->checked);
    }

    public function testDidRoute_TakesAPostFromThePage() {
        $this->site(self::answer([]));
        $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
        $_SERVER['HTTP_SEC_FETCH_MODE'] = 'cors';
        $this->assertSame(204, $this->postDid(self::didText())->get_status());

        unset($_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_SEC_FETCH_MODE']);
        $_SERVER['HTTP_HOST'] = 'wp.example.com';
        $_SERVER['HTTP_ORIGIN'] = 'https://wp.example.com';
        $this->assertSame(204, $this->postDid(self::didText())->get_status());
    }

    public function testDidRoute_RefusesWhatIsNotAProbabilisticNonMarketing51Did() {
        $this->site(self::answer([]));

        $this->assertSame(400, $this->postDid('')->get_status());
        $this->assertSame(400, $this->postDid('not a 51Did')->get_status());
        $this->assertSame(400, $this->postDid(
            base64_encode(random_bytes(150)))->get_status());
        // 0x03 is standard marketing, and 0x41 a random 51Did.
        $this->assertSame(400, $this->postDid(
            self::didText(null, 0x03))->get_status());
        $this->assertSame(400, $this->postDid(
            self::didText(random_bytes(16), 0x41))->get_status());

        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->checked);
    }

    public function testDidRoute_RefusesASignatureThatFails() {
        $this->site(self::answer([]));
        $this->signature(FiftyOneDegreesDidSignature::REFUSED);

        $this->assertSame(400, $this->postDid(self::didText())->get_status());
        $this->assertSame([], $this->sent);
    }

    public function testDidRoute_AnswersUnavailableWhenTheSignatureCannotBeChecked() {
        $this->site(self::answer([]));
        $this->signature(FiftyOneDegreesDidSignature::UNAVAILABLE);

        $this->assertSame(503, $this->postDid(self::didText())->get_status());
        $this->assertSame([], $this->sent);
    }

    public function testDidRoute_KeepsNothingWithoutHumanConfidence() {
        $this->site(self::answer([]));
        $this->options[Options::LICENSE_KEY] = '';

        $this->assertSame(204, $this->postDid(self::didText())->get_status());
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->checked);
    }

    public function testInit_DoesNotProcessTheRequestToKeepA51Did() {
        $this->site(self::answer([]));
        $calls = count($this->calls);
        $_SERVER['REQUEST_URI'] = '/wp-json/fiftyonedegrees/v4/humanconfidence/did';

        FiftyoneService::fiftyonedegrees_init();

        $this->assertNull(Pipeline::$data);
        $this->assertCount($calls, $this->calls);
    }

    public function testRedeem_KeepsARedeemedValueForThe51DidHeld() {
        $this->site(self::answer(['humanconfidence' => 'High',
            'humanconfidencesource' => 'Active']));
        $this->postDid(self::didText());
        $this->nextRequest();
        $page = $this->newPage();
        $written = count($this->sent);

        $this->redeem($page['page']);

        $this->assertCount($written + 1, $this->sent);
        $this->nextRequest();
        $this->assertSame('High', FiftyOneDegreesVisitorIdentity::human_confidence());
        $this->assertSame('Active',
            FiftyOneDegreesVisitorIdentity::human_confidence_source());
    }

    public function testRedeem_NeverKeepsAValueThatWasNotRedeemed() {
        $this->site(self::answer(['humanconfidence' => 'Medium',
            'humanconfidencesource' => null]));
        $this->postDid(self::didText());
        $this->nextRequest();
        $page = $this->newPage();
        $written = count($this->sent);

        $this->redeem($page['page']);

        $this->assertCount($written, $this->sent);
        $this->assertNull(FiftyOneDegreesVisitorIdentity::human_confidence());
    }

    public function testRedeem_KeepsNothingWithoutA51Did() {
        $this->site(self::answer(['humanconfidence' => 'High',
            'humanconfidencesource' => 'Active']));
        $page = $this->newPage();

        $this->redeem($page['page']);

        $this->assertSame([], $this->sent);
        $this->assertSame('High', Pipeline::get('derived', 'humanconfidence'));
    }

    public function testRedeem_KeepsNothingFromAPostOfAnotherSite() {
        $this->site(self::answer(['humanconfidence' => 'High',
            'humanconfidencesource' => 'Active']));
        $this->postDid(self::didText());
        $this->nextRequest();
        $page = $this->newPage();
        $written = count($this->sent);
        $_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';

        $this->redeem($page['page']);

        $this->assertCount($written, $this->sent);
    }

    public function testFeatures_ReadTheHumanConfidenceTheSessionHolds() {
        $this->site(self::answer(['humanconfidence' => self::SEALED]),
            ['device' => ['IsMobile'], 'derived' => ['HumanConfidence']]);
        $this->session('Low', 'Passive');
        $_SERVER['HTTP_USER_AGENT'] = 'agent';

        Pipeline::process();

        $this->assertSame('Low', Pipeline::get('derived', 'humanconfidence'));
        $this->assertSame('Passive',
            Pipeline::get('derived', 'humanconfidencesource'));
        $this->assertSame('False', Pipeline::get('device', 'ismobile'));
        $json = Pipeline::getJSON();
        $this->assertSame('Low', $json['derived']['humanconfidence']);
        $this->assertArrayNotHasKey('humanconfidencenullreason', $json['derived']);
        // The key does not include HumanConfidenceSource, so the result
        // does not list it.
        $this->assertArrayNotHasKey('humanconfidencesource', $json['derived']);
    }

    public function testFeatures_SeeWhatThePipelineGivesUntilAValueIsKept() {
        $this->site(self::answer(['humanconfidence' => self::SEALED]));
        $this->session();
        $_SERVER['HTTP_USER_AGENT'] = 'agent';

        Pipeline::process();

        $this->assertNull(Pipeline::get('derived', 'humanconfidence'));
        $json = Pipeline::getJSON();
        $this->assertNull($json['derived']['humanconfidence']);
        $this->assertArrayHasKey('humanconfidencenullreason', $json['derived']);
    }

    public function testProcess_TheSessionCookieNeverReachesTheCloud() {
        $this->site(self::answer([]));
        $this->session('Low', 'Passive');
        $value = $_COOKIE[FiftyOneDegreesSessionCookie::NAME];
        $_COOKIE['other'] = 'kept';
        $_SERVER['HTTP_COOKIE'] = 'other=kept; ' .
            FiftyOneDegreesSessionCookie::NAME . '=' . $value;
        $_SERVER['HTTP_USER_AGENT'] = 'agent';

        Pipeline::process();

        $call = end($this->calls);
        $this->assertArrayNotHasKey(FiftyOneDegreesSessionCookie::NAME, $call);
        $this->assertSame('kept', $call['other']);
        $this->assertSame('other=kept', $call['cookie']);
        $this->assertStringNotContainsString($value, json_encode($call));
    }
}

