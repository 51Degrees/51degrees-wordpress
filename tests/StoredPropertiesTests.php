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

require_once(__DIR__ . '/../includes/fiftyone-service.php');
require_once(__DIR__ . '/TestFlowElement.php');

use fiftyone\pipeline\core\PipelineBuilder;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use Brain\Monkey\Functions;
use Brain\Monkey;

/**
 * The block editor's property list and the Google Analytics custom
 * dimensions take the properties from the pipeline stored when the Resource
 * Key was saved, as no admin request is processed.
 */
class StoredPropertiesTests extends TestCase
{
    private $stored;

    public function set_up()
    {
        parent::set_up();
        Monkey\setUp();
        Pipeline::reset();
        $this->stored = [
            'pipeline' => (new PipelineBuilder())
                ->add(new TestFlowElement())
                ->build(),
            'available_engines' => ['testElement'],
            'engine_properties' => [
                'device' => [
                    'ismobile' => ['name' => 'IsMobile'],
                    'browsername' => ['name' => 'BrowserName'],
                ],
            ],
            'error' => null,
        ];
        $stored = &$this->stored;
        Functions\when('get_option')->alias(
            function ($name, $default = false) use (&$stored) {
                return $name === Options::PIPELINE ? $stored : $default;
            });
    }

    public function tear_down()
    {
        Monkey\tearDown();
        parent::tear_down();
    }

    /**
     * The values the editor's property list offers.
     */
    private function editor_property_values()
    {
        Functions\when('plugins_url')->justReturn('');
        Functions\when('wp_register_script')->justReturn(true);
        Functions\when('wp_register_style')->justReturn(true);
        Functions\when('register_block_type')->justReturn(true);
        $listed = null;
        Functions\when('wp_localize_script')->alias(
            function ($handle, $name, $data) use (&$listed) {
                $listed = array_column($data, 'value');
            });
        (new FiftyoneService())->fiftyonedegrees_setup_blocks();
        return $listed;
    }

    public function testTheEditorListsTheStoredPropertiesWithNoRequestProcessed()
    {
        $this->assertNull(Pipeline::$data);
        $this->assertSame(
            ['', 'device|ismobile', 'device|browsername'],
            $this->editor_property_values());
    }

    /**
     * A pipeline stored before the cloud's property map was kept with it
     * lists each stored engine's properties.
     */
    public function testTheEditorListsAPipelineStoredWithoutThePropertyMap()
    {
        unset($this->stored['engine_properties']);
        $this->assertSame(
            ['', 'testelement|availableproperty',
                'testelement|novalueproperty', 'testelement|testproperty'],
            $this->editor_property_values());
    }

    public function testTheEditorListsNothingWhenThePipelineFailedToBuild()
    {
        $this->stored = ['pipeline' => null, 'error' => 'rejected'];
        $this->assertNull($this->editor_property_values());
    }

    /**
     * The custom dimensions table needs WordPress's list table, which the
     * unit tests stand in for in their own process.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function testTheCustomDimensionsMapTheStoredPropertiesWithNoRequestProcessed()
    {
        if (!defined('ABSPATH')) {
            define('ABSPATH', sys_get_temp_dir() . '/');
        }
        if (!class_exists('WP_List_Table')) {
            eval('class WP_List_Table {
                public $items = [];
                protected $_column_headers;
                public function __construct($args = []) {}
            }');
        }
        require_once(__DIR__ . '/../includes/ga4-dimension-service.php');
        require_once(__DIR__ . '/../includes/ga-custom-dimension-class.php');
        Functions\stubTranslationFunctions();
        Functions\stubEscapeFunctions();
        $mapped = null;
        Functions\when('update_option')->alias(
            function ($name, $value) use (&$mapped) {
                if ($name === Options::GA_CUSTOM_DIMENSIONS_MAP) {
                    $mapped = array_column($value, 'property_name');
                }
                return true;
            });

        $this->assertNull(Pipeline::$data);
        (new Fiftyonedegrees_Custom_Dimensions())->prepare_items();
        $this->assertSame(['ismobile', 'browsername'], $mapped);
    }
}
