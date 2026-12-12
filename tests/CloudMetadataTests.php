<?php

require_once(__DIR__ . "/../options.php");

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use Brain\Monkey\Functions;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;

class CloudMetadataTests extends TestCase {

    private $originalServer;

    public function set_up() {
        parent::set_up();
        Brain\Monkey\setUp();
        $this->originalServer = $_SERVER;

        Functions\when('add_filter')->returnArg();
        Functions\when('add_action')->returnArg();
        require_once(__DIR__ . "/../includes/cloud-metadata.php");
    }

    public function tear_down() {
        putenv('_51DEGREES_CLOUD_ENDPOINT');
        putenv('FOD_CLOUD_API_URL');
        $_SERVER = $this->originalServer;
        Patchwork\undoAll();
        Brain\Monkey\tearDown();
        parent::tear_down();
    }

    private function mockCrawlerUsageApiResponse() {
        return [
            [
                'PropertyName' => 'CrawlerUsage',
                'Name' => 'Train',
                'Description' => 'Indicates that the crawler is used to train AI models.',
                'Url' => 'Lite',
            ],
            [
                'PropertyName' => 'CrawlerUsage',
                'Name' => 'Search',
                'Description' => 'Indicates that the crawler is used to build search indexes and provide search results.',
                'Url' => 'Lite',
            ],
            [
                'PropertyName' => 'CrawlerUsage',
                'Name' => '',
                'Description' => 'Indicates that the crawler has unknown use.',
                'Url' => 'Lite',
            ],
            [
                'PropertyName' => 'CrawlerUsage',
                'Name' => 'N/A',
                'Description' => 'Not Applicable',
                'Url' => 'Lite',
            ],
        ];
    }

    /**
     * Clears the record that the deprecated name has been logged, and sends
     * the error log to a new file, whose path is returned.
     */
    private function newErrorLog() {
        if (property_exists(
            'FiftyOneDegreesCloudMetadata', 'deprecated_endpoint_logged')) {
            $logged = new ReflectionProperty(
                'FiftyOneDegreesCloudMetadata', 'deprecated_endpoint_logged');
            $logged->setAccessible(true);
            $logged->setValue(null, false);
        }
        $log = tempnam(sys_get_temp_dir(), 'fiftyone-log');
        ini_set('error_log', $log);
        return $log;
    }

    public function testCloudHostUrlDefault() {
        putenv('_51DEGREES_CLOUD_ENDPOINT');
        putenv('FOD_CLOUD_API_URL');
        $this->assertSame('https://cloud.51degrees.com',
            FiftyOneDegreesCloudMetadata::get_cloud_host_url());
    }

    public function testCloudHostUrlReadsTheEndpointVariable() {
        $log = $this->newErrorLog();
        putenv('_51DEGREES_CLOUD_ENDPOINT=http://new.example.com:8443/api/v4/');
        $this->assertSame('http://new.example.com:8443',
            FiftyOneDegreesCloudMetadata::get_cloud_host_url());
        $this->assertStringNotContainsString('FOD_CLOUD_API_URL',
            file_get_contents($log));
    }

    public function testCloudHostUrlPrefersTheEndpointVariable() {
        $log = $this->newErrorLog();
        putenv('_51DEGREES_CLOUD_ENDPOINT=https://new.example.com/api/v4/');
        putenv('FOD_CLOUD_API_URL=https://old.example.com/api/v4/');
        $this->assertSame('https://new.example.com',
            FiftyOneDegreesCloudMetadata::get_cloud_host_url());
        $this->assertStringNotContainsString('FOD_CLOUD_API_URL',
            file_get_contents($log));
    }

    public function testCloudApiUrlDefault() {
        putenv('_51DEGREES_CLOUD_ENDPOINT');
        putenv('FOD_CLOUD_API_URL');
        $this->assertSame('https://cloud.51degrees.com/api/v4/',
            FiftyOneDegreesCloudMetadata::get_cloud_api_url());
    }

    public function testCloudApiUrlKeepsTheEndpointPath() {
        putenv('_51DEGREES_CLOUD_ENDPOINT=http://new.example.com:8443/api/v4');
        $this->assertSame('http://new.example.com:8443/api/v4/',
            FiftyOneDegreesCloudMetadata::get_cloud_api_url());
    }

    public function testCloudHostUrlReadsTheDeprecatedVariableOnce() {
        $log = $this->newErrorLog();
        putenv('_51DEGREES_CLOUD_ENDPOINT=');
        putenv('FOD_CLOUD_API_URL=https://old.example.com/api/v4/');
        $this->assertSame('https://old.example.com',
            FiftyOneDegreesCloudMetadata::get_cloud_host_url());
        $this->assertSame('https://old.example.com',
            FiftyOneDegreesCloudMetadata::get_cloud_host_url());
        $text = file_get_contents($log);
        $this->assertSame(1, substr_count($text, 'FOD_CLOUD_API_URL'),
            'The deprecated name is logged once: ' . $text);
        $this->assertStringContainsString('_51DEGREES_CLOUD_ENDPOINT', $text);
    }

    public function testFetchCrawlerUsageValuesReturnsMap() {
        $apiData = $this->mockCrawlerUsageApiResponse();

        Functions\when('get_transient')->alias(function($key, $default = false) {
            return false;
        });
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            Patchwork\always(json_encode($apiData))
        );
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('get_option')->justReturn('some-key');

        $result = FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertArrayHasKey('Train', $result);
        $this->assertArrayHasKey('Search', $result);
        $this->assertArrayNotHasKey('', $result);
        $this->assertArrayNotHasKey('N/A', $result);
        $this->assertEquals('Indicates that the crawler is used to train AI models.', $result['Train']);
        $this->assertEquals('Indicates that the crawler is used to build search indexes and provide search results.', $result['Search']);
    }

    public function testFetchCrawlerUsageValuesReturnsFromCache() {
        $cached = ['Analytics' => 'gather data for marketing analytics'];
        Functions\when('get_transient')->alias(function($key) use ($cached) {
            if ($key === 'fiftyonedegrees_crawler_usage_values') {
                return $cached;
            }
            return false;
        });

        $result = FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertEquals($cached, $result);
    }

    public function testFetchCrawlerUsageValuesReturnsEmptyOnApiFailure() {
        Functions\when('get_transient')->justReturn(false);
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            function (string $url) {
                throw new \fiftyone\pipeline\cloudrequestengine\CloudRequestException('API error', 503, []);
            }
        );
        Functions\when('set_transient')->justReturn(true);

        $result = FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertEquals([], $result);
    }

    public function testFetchCrawlerUsageValuesReturnsEmptyOnFailureCircuitBreaker() {
        Functions\when('get_transient')->alias(function($key) {
            if ($key === 'fiftyonedegrees_crawler_usage_values') {
                return false;
            }
            if ($key === 'fiftyonedegrees_crawler_usage_fail') {
                return ['n' => 2];
            }
            return false;
        });

        $result = FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertEquals([], $result);
    }

    public function testSupportsRobotsTxtReturnsTrueWhenPlainTextPresent() {
        Functions\when('get_transient')->justReturn(false);
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            Patchwork\always(json_encode([
                'Products' => [
                    'robotstxt' => [
                        'Properties' => [
                            ['Name' => 'PlainText'],
                        ],
                    ],
                ],
            ]))
        );
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('get_option')->justReturn('some-key');

        $this->assertTrue(FiftyOneDegreesCloudMetadata::supports_robots_txt());
    }

    public function testSupportsRobotsTxtReturnsFalseWhenPropertiesMissing() {
        Functions\when('get_transient')->justReturn(false);
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            Patchwork\always(json_encode([
                'Products' => [
                    'device' => [
                        'Properties' => [
                            ['Name' => 'IsCrawler'],
                            ['Name' => 'CrawlerUsage'],
                        ],
                    ],
                ],
            ]))
        );
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('get_option')->justReturn('some-key');

        $this->assertFalse(FiftyOneDegreesCloudMetadata::supports_robots_txt());
    }

    public function testInvalidateAllClearsBothCaches() {
        $deleted = [];
        Functions\when('delete_transient')->alias(function($key) use (&$deleted) {
            $deleted[] = $key;
            return true;
        });

        FiftyOneDegreesCloudMetadata::invalidate_all();

        $this->assertContains('fiftyonedegrees_metadata', $deleted);
        $this->assertContains('fiftyonedegrees_metadata_fail', $deleted);
        $this->assertContains('fiftyonedegrees_crawler_usage_values', $deleted);
        $this->assertContains('fiftyonedegrees_crawler_usage_fail', $deleted);
    }

    public function testInvalidateCrawlerUsageClearsBothTransients() {
        $deleted = [];
        Functions\when('delete_transient')->alias(function($key) use (&$deleted) {
            $deleted[] = $key;
            return true;
        });

        FiftyOneDegreesCloudMetadata::invalidate_crawler_usage();

        $this->assertContains('fiftyonedegrees_crawler_usage_values', $deleted);
        $this->assertContains('fiftyonedegrees_crawler_usage_fail', $deleted);
    }

    public function testFetchCrawlerUsageAfterInvalidateCallsApi() {
        $apiData = $this->mockCrawlerUsageApiResponse();

        Functions\when('get_transient')->alias(function($key, $default = false) {
            return false;
        });
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            Patchwork\always(json_encode($apiData))
        );
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('set_transient')->justReturn(true);
        Functions\when('get_option')->justReturn('some-key');

        FiftyOneDegreesCloudMetadata::invalidate_crawler_usage();
        $result = FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertArrayHasKey('Train', $result);
        $this->assertArrayHasKey('Search', $result);
    }

    public function testFetchCrawlerUsageAfterInvalidateSetsFailureTransientOnApiFailure() {
        $attempts = [];
        Functions\when('get_transient')->alias(function($key) {
            return false;
        });
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            function (string $url) {
                throw new \fiftyone\pipeline\cloudrequestengine\CloudRequestException('API error', 503, []);
            }
        );
        Functions\when('set_transient')->alias(function($key, $value, $ttl) use (&$attempts) {
            if ($key === 'fiftyonedegrees_crawler_usage_fail') {
                $attempts[] = $value;
            }
            return true;
        });
        Functions\when('delete_transient')->justReturn(true);

        FiftyOneDegreesCloudMetadata::invalidate_crawler_usage();
        $result = FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertEquals([], $result);
        $this->assertNotEmpty($attempts);
        $this->assertTrue(is_array($attempts[0]));
        $this->assertArrayHasKey('n', $attempts[0]);
    }

    public function testDoCloudRequestAddsClientIpWhenRemoteAddrPresent() {
        $_SERVER['REMOTE_ADDR'] = '1.2.3.4';
        Functions\when('get_transient')->justReturn(false);
        $capturedUrl = null;
        Patchwork\redefine(
            'fiftyone\pipeline\cloudrequestengine\HttpClient::makeCloudRequest',
            function (string $type, string $url, ?string $content, ?string $originHeader) use (&$capturedUrl): string {
                $capturedUrl = $url;
                return json_encode([]);
            }
        );
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('set_transient')->justReturn(true);

        FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertNotNull($capturedUrl);
        $this->assertStringContainsString('client-ip=1.2.3.4', $capturedUrl);
    }

    public function testCacheFailureRecordsHttpStatusFromException() {
        $attempts = [];
        Functions\when('get_transient')->justReturn(false);
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            function (string $url) {
                throw new \fiftyone\pipeline\cloudrequestengine\CloudRequestException(
                    "'AQRb…' is not a valid Resource Key", 400, []);
            }
        );
        Functions\when('set_transient')->alias(function ($key, $value, $ttl) use (&$attempts) {
            if ($key === 'fiftyonedegrees_crawler_usage_fail') {
                $attempts[] = $value;
            }
            return true;
        });
        Functions\when('delete_transient')->justReturn(true);

        FiftyOneDegreesCloudMetadata::invalidate_crawler_usage();
        FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertNotEmpty($attempts);
        $this->assertSame(400, $attempts[0]['http_status']);
        $this->assertStringContainsString('not a valid Resource Key', $attempts[0]['message']);
        $this->assertIsInt($attempts[0]['last_attempt']);
    }

    public function testCacheFailureRecordsZeroStatusOnNetworkException() {
        $attempts = [];
        Functions\when('get_transient')->justReturn(false);
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            function (string $url) {
                throw new \fiftyone\pipeline\cloudrequestengine\CloudRequestException(
                    'Connection timed out', 0, []);
            }
        );
        Functions\when('set_transient')->alias(function ($key, $value, $ttl) use (&$attempts) {
            if ($key === 'fiftyonedegrees_crawler_usage_fail') {
                $attempts[] = $value;
            }
            return true;
        });
        Functions\when('delete_transient')->justReturn(true);

        FiftyOneDegreesCloudMetadata::invalidate_crawler_usage();
        FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertNotEmpty($attempts);
        $this->assertSame(0, $attempts[0]['http_status']);
    }

    public function testFetchAccessiblePropertiesRecordsHttpStatusFromException() {
        $attempts = [];
        Functions\when('get_transient')->justReturn(false);
        Functions\when('get_option')->alias(function ($key, $default = '') {
            return $key === Options::RESOURCE_KEY ? 'some-key' : $default;
        });
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            function (string $url) {
                throw new \fiftyone\pipeline\cloudrequestengine\CloudRequestException(
                    "'AQRb…' is not a valid Resource Key", 401, []);
            }
        );
        Functions\when('set_transient')->alias(function ($key, $value, $ttl) use (&$attempts) {
            if ($key === 'fiftyonedegrees_metadata_fail') {
                $attempts[] = $value;
            }
            return true;
        });
        Functions\when('delete_transient')->justReturn(true);

        FiftyOneDegreesCloudMetadata::invalidate();
        FiftyOneDegreesCloudMetadata::fetch_accessible_properties();

        $this->assertNotEmpty($attempts);
        $this->assertSame(401, $attempts[0]['http_status']);
        $this->assertStringContainsString('not a valid Resource Key', $attempts[0]['message']);
        $this->assertIsInt($attempts[0]['last_attempt']);
    }

    public function testFetchAccessiblePropertiesRecordsZeroStatusOnNetworkException() {
        $attempts = [];
        Functions\when('get_transient')->justReturn(false);
        Functions\when('get_option')->alias(function ($key, $default = '') {
            return $key === Options::RESOURCE_KEY ? 'some-key' : $default;
        });
        Patchwork\redefine(
            'FiftyOneDegreesCloudMetadata::do_cloud_request',
            function (string $url) {
                throw new \fiftyone\pipeline\cloudrequestengine\CloudRequestException(
                    'Connection timed out', 0, []);
            }
        );
        Functions\when('set_transient')->alias(function ($key, $value, $ttl) use (&$attempts) {
            if ($key === 'fiftyonedegrees_metadata_fail') {
                $attempts[] = $value;
            }
            return true;
        });
        Functions\when('delete_transient')->justReturn(true);

        FiftyOneDegreesCloudMetadata::invalidate();
        FiftyOneDegreesCloudMetadata::fetch_accessible_properties();

        $this->assertNotEmpty($attempts);
        $this->assertSame(0, $attempts[0]['http_status']);
    }

    public function testGetFailureSignalReturnsCrawlerUsageRecord() {
        Functions\when('get_transient')->alias(function ($key) {
            if ($key === 'fiftyonedegrees_crawler_usage_fail') {
                return ['n' => 1, 'http_status' => 400, 'message' => 'bad', 'last_attempt' => 12345];
            }
            return false;
        });

        $signal = FiftyOneDegreesCloudMetadata::get_failure_signal();
        $this->assertSame(400, $signal['http_status']);
        $this->assertSame('bad', $signal['message']);
    }

    public function testGetFailureSignalReturnsNullWhenNoFailureActive() {
        Functions\when('get_transient')->justReturn(false);
        $this->assertNull(FiftyOneDegreesCloudMetadata::get_failure_signal());
    }

    public function testDoCloudRequestOmitsClientIpWhenRemoteAddrAbsent() {
        unset($_SERVER['REMOTE_ADDR']);
        Functions\when('get_transient')->justReturn(false);
        $capturedUrl = null;
        Patchwork\redefine(
            'fiftyone\pipeline\cloudrequestengine\HttpClient::makeCloudRequest',
            function (string $type, string $url, ?string $content, ?string $originHeader) use (&$capturedUrl): string {
                $capturedUrl = $url;
                return json_encode([]);
            }
        );
        Functions\when('delete_transient')->justReturn(true);
        Functions\when('set_transient')->justReturn(true);

        FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();

        $this->assertNotNull($capturedUrl);
        $this->assertStringNotContainsString('client-ip', $capturedUrl);
    }
}
