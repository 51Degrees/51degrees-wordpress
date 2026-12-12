<?php

require_once __DIR__ . '/../options.php';

use fiftyone\pipeline\cloudrequestengine\CloudRequestException;
use fiftyone\pipeline\cloudrequestengine\Constants;

require_once __DIR__ . '/wp-http-client.php';

class FiftyOneDegreesCloudMetadata {

    // Whether reading the deprecated endpoint name has been logged. PHP
    // clears static state when a request ends, so the message is logged
    // once in each request that reads the address.
    private static $deprecated_endpoint_logged = false;

    public static function get_cloud_host_url(): string {
        $apiUrl = self::get_cloud_endpoint();
        if (!empty($apiUrl)) {
            $parsed = parse_url(rtrim($apiUrl, '/'));
            $scheme = $parsed['scheme'] ?? 'https';
            $host   = $parsed['host']   ?? 'cloud.51degrees.com';
            $port   = isset($parsed['port']) ? ':' . $parsed['port'] : '';
            return $scheme . '://' . $host . $port;
        }
        return 'https://cloud.51degrees.com';
    }

    /**
     * The cloud API address the Cloud Request Engine uses, ending in a
     * slash. It is read from the environment, or is the default, without
     * contacting the cloud service.
     *
     * @return string the cloud API address
     */
    public static function get_cloud_api_url(): string {
        $url = self::get_cloud_endpoint();
        if ($url === '') {
            $url = Constants::BASE_URL_DEFAULT;
        }
        return rtrim($url, '/') . '/';
    }

    /**
     * The cloud endpoint set in the environment. _51DEGREES_CLOUD_ENDPOINT is
     * read first, and the deprecated FOD_CLOUD_API_URL only when that is not
     * set or is empty, which is logged once per request.
     *
     * @return string the endpoint, or an empty string if neither is set
     */
    private static function get_cloud_endpoint(): string {
        $url = getenv(Constants::CLOUD_ENDPOINT_VARIABLE);
        if (is_string($url) && $url !== '') {
            return $url;
        }
        $url = getenv(Constants::FOD_CLOUD_API_URL);
        if (!is_string($url) || $url === '') {
            return '';
        }
        if (!self::$deprecated_endpoint_logged) {
            self::$deprecated_endpoint_logged = true;
            error_log(sprintf(
                Constants::MESSAGE_ENDPOINT_VARIABLE_DEPRECATED,
                Constants::FOD_CLOUD_API_URL,
                Constants::CLOUD_ENDPOINT_VARIABLE));
        }
        return $url;
    }

    protected static function do_cloud_request(string $url): string {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : null;
        if (!empty($ip)) {
            $url .= (strpos($url, '?') !== false ? '&' : '?') . 'client-ip=' . urlencode($ip);
        }
        $httpClient = new FiftyOneDegreesWpHttpClient();
        return $httpClient->makeCloudRequest('GET', $url, null, FiftyOneDegreesWpHttpClient::defaultOrigin());
    }

    private static function get_transient_key() {
        return 'fiftyonedegrees_metadata';
    }

    private static function get_failure_key() {
        return 'fiftyonedegrees_metadata_fail';
    }

    public static function invalidate() {
        delete_transient(self::get_transient_key());
        delete_transient(self::get_failure_key());
    }

    public static function fetch_accessible_properties() {
        $transient = get_transient(self::get_transient_key());
        if ($transient !== false) {
            return is_array($transient) ? $transient : [];
        }

        $failData = get_transient(self::get_failure_key());
        if ($failData !== false && is_array($failData)) {
            return [];
        }

        $resourceKey = get_option(Options::RESOURCE_KEY, '');
        if (empty($resourceKey)) {
            return [];
        }

        $url = self::get_cloud_host_url() . '/api/v4/accessibleProperties?resource=' . urlencode($resourceKey);

        try {
            $body = self::do_cloud_request($url);
        } catch (\Throwable $e) {
            usleep(150000);
            try {
                $body = self::do_cloud_request($url);
            } catch (\Throwable $e) {
                self::cache_failure($e);
                return [];
            }
        }

        $data = json_decode($body, true);

        if (!$data || !isset($data['Products'])) {
            self::cache_failure();
            return [];
        }

        $properties = [];
        foreach ($data['Products'] as $engineName => $engineData) {
            if (isset($engineData['Properties'])) {
                foreach ($engineData['Properties'] as $prop) {
                    $properties[] = $prop['Name'];
                }
            }
        }

        delete_transient(self::get_failure_key());
        set_transient(self::get_transient_key(), $properties, HOUR_IN_SECONDS);

        return $properties;
    }

    private static function cache_failure(?\Throwable $e = null) {
        $failData = get_transient(self::get_failure_key());
        $attempts = 1;
        if (is_array($failData) && isset($failData['n'])) {
            $attempts = $failData['n'] + 1;
        }

        $http_status = ($e instanceof CloudRequestException) ? $e->httpStatusCode : ($e !== null ? 0 : null);
        $message = $e !== null ? $e->getMessage() : 'Invalid response from cloud metadata endpoint';

        $ttl = min(60 * pow(2, $attempts - 1), 3600);
        set_transient(self::get_failure_key(), [
            'n' => $attempts,
            'http_status' => $http_status,
            'message' => $message,
            'last_attempt' => time(),
        ], $ttl);
    }

    public static function supports_crawler() {
        $props = self::fetch_accessible_properties();
        return in_array('IsCrawler', $props) || in_array('CrawlerUsage', $props);
    }

    // Enforcement gates on the IsCrawler value, so a key with CrawlerUsage but
    // not IsCrawler silently never redirects — supports_crawler()'s OR can't
    // distinguish that case, hence this dedicated check.
    public static function supports_iscrawler() {
        $props = self::fetch_accessible_properties();
        return in_array('IsCrawler', $props);
    }

    public static function supports_crawler_usage() {
        $props = self::fetch_accessible_properties();
        return in_array('CrawlerUsage', $props);
    }

    public static function supports_robots_txt() {
        $props = self::fetch_accessible_properties();
        return in_array('PlainText', $props);
    }

    private static function get_crawler_usage_transient_key() {
        return 'fiftyonedegrees_crawler_usage_values';
    }

    private static function get_crawler_usage_failure_key() {
        return 'fiftyonedegrees_crawler_usage_fail';
    }

    public static function invalidate_crawler_usage() {
        delete_transient(self::get_crawler_usage_transient_key());
        delete_transient(self::get_crawler_usage_failure_key());
    }

    public static function invalidate_all() {
        self::invalidate();
        self::invalidate_crawler_usage();
    }

    /**
     * Returns the most recent failure record from either backoff
     * transient (accessible-properties or crawler-usage), or null if
     * neither is active. Shape:
     *   ['n' => int, 'http_status' => ?int, 'message' => string, 'last_attempt' => int]
     * Used by the admin page to discriminate cloud-rejected (http_status > 0)
     * from cloud-unreachable (http_status === 0).
     */
    public static function get_failure_signal() {
        $failData = get_transient(self::get_failure_key());
        if (is_array($failData) && isset($failData['n'])) {
            return $failData;
        }
        $crawlerFailData = get_transient(self::get_crawler_usage_failure_key());
        if (is_array($crawlerFailData) && isset($crawlerFailData['n'])) {
            return $crawlerFailData;
        }
        return null;
    }

    public static function fetch_crawler_usage_values() {
        $transient = get_transient(self::get_crawler_usage_transient_key());
        if ($transient !== false) {
            return is_array($transient) ? $transient : [];
        }

        $failData = get_transient(self::get_crawler_usage_failure_key());
        if ($failData !== false && is_array($failData)) {
            return [];
        }

        $url = self::get_cloud_host_url() . '/api/metadata/values?propertyName=CrawlerUsage';

        try {
            $body = self::do_cloud_request($url);
        } catch (\Throwable $e) {
            usleep(150000);
            try {
                $body = self::do_cloud_request($url);
            } catch (\Throwable $e) {
                self::cache_crawler_usage_failure($e);
                return [];
            }
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            self::cache_crawler_usage_failure();
            return [];
        }

        $values = [];
        foreach ($data as $item) {
            if (isset($item['Name']) && $item['Name'] !== '' && $item['Name'] !== 'N/A') {
                $values[$item['Name']] = isset($item['Description']) ? $item['Description'] : '';
            }
        }

        delete_transient(self::get_crawler_usage_failure_key());
        set_transient(self::get_crawler_usage_transient_key(), $values, DAY_IN_SECONDS);

        return $values;
    }

    private static function cache_crawler_usage_failure(?\Throwable $e = null) {
        $failData = get_transient(self::get_crawler_usage_failure_key());
        $attempts = 1;
        if (is_array($failData) && isset($failData['n'])) {
            $attempts = $failData['n'] + 1;
        }

        $http_status = ($e instanceof CloudRequestException) ? $e->httpStatusCode : ($e !== null ? 0 : null);
        $message = $e !== null ? $e->getMessage() : 'Invalid response from cloud crawler-usage endpoint';

        $ttl = min(60 * pow(2, $attempts - 1), 3600);
        set_transient(self::get_crawler_usage_failure_key(), [
            'n' => $attempts,
            'http_status' => $http_status,
            'message' => $message,
            'last_attempt' => time(),
        ], $ttl);
    }
}
