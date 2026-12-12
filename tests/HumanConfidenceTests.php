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

use fiftyone\pipeline\cloudrequestengine\CloudEngine;
use fiftyone\pipeline\cloudrequestengine\DerivedCloudEngine;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use Brain\Monkey\Functions;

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

    public function set_up() {
        parent::set_up();
        Brain\Monkey\setUp();
        Functions\when('home_url')->justReturn('https://wp.example.com');
        Functions\when('rest_url')->justReturn(
            'https://wp.example.com/wp-json/fiftyonedegrees/v4/json');
        $this->options = [];
        Functions\when('get_option')->alias(function ($name, $default = false) {
            return array_key_exists($name, $this->options)
                ? $this->options[$name]
                : $default;
        });
        $this->calls = [];
        // Messages for properties with no value go to a file of their own.
        ini_set('error_log', tempnam(sys_get_temp_dir(), 'fiftyone-log'));
        Pipeline::reset();
    }

    public function tear_down() {
        Pipeline::reset();
        Patchwork\undoAll();
        Brain\Monkey\tearDown();
        parent::tear_down();
    }

    /**
     * Answers the cloud service's calls. The key's properties are those
     * given, and each JSON call is answered by the function given.
     */
    private function cloud(array $products, callable $answer) {
        Patchwork\redefine(
            'FiftyOneDegreesWpHttpClient::makeCloudRequest',
            function ($type, $url, $content, $origin) use ($products, $answer) {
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
                $this->calls[] = $fields;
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
}
