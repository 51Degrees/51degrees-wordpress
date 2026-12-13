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

use fiftyone\pipeline\cloudrequestengine\CloudEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestEngine;
use fiftyone\pipeline\cloudrequestengine\CloudRequestException;
use fiftyone\pipeline\cloudrequestengine\DerivedCloudEngine;
use fiftyone\pipeline\cloudrequestengine\HumanConfidenceTransactions;
use fiftyone\pipeline\core\PipelineBuilder;
use fiftyone\pipeline\core\Utils;

require_once __DIR__ . '/../options.php';
require_once __DIR__ . '/client-ip.php';
require_once __DIR__ . '/fiftyone-strings.php';
require_once __DIR__ . '/wp-http-client.php';
require_once __DIR__ . '/cloud-metadata.php';

class Pipeline
{
    /**
     * Single instance of processed flow data.
     * This is populated by the process() method, and is only populated
     * once per request.
     */
    public static $data;

    /**
     * Whether Pipeline::$data was taken from the session rather than
     * processed for this request.
     */
    public static $fromSession = false;

    /**
     * Resets the processed data to null. This is primarily used in tests
     * to simulate a fresh web request.
     */
    public static function reset()
    {
        Pipeline::$data = null;
        Pipeline::$fromSession = false;
    }

    /**
     * Records a runtime failure to the PHP error log with a rich,
     * single-line context block followed by the stack trace.
     */
    public static function record_runtime_error(
        string $context,
        ?\Throwable $e = null,
        ?string $fallbackMessage = null
    ): void {
        if ($e !== null) {
            $class   = get_class($e);
            $message = $e->getMessage();
            $file    = $e->getFile();
            $line    = $e->getLine();
            $code    = $e->getCode();
            $trace   = $e->getTraceAsString();
        } else {
            $class   = 'N/A';
            $message = (string) $fallbackMessage;
            $file    = '';
            $line    = 0;
            $code    = 0;
            $trace   = (new \Exception())->getTraceAsString();
        }

        error_log(sprintf(
            '[51Degrees] %s | %s: %s @ %s:%d (code=%s)%s%s',
            $context,
            $class,
            $message,
            $file,
            $line,
            (string) $code,
            PHP_EOL,
            $trace
        ));
    }

    /**
     * Makes a pipeline from a Resource Key that
     * can be serialized to the database.
     *
     * @param string $resourceKey Resource Key
     * @param string $licenseKey License Key, or empty for none
     * @return array an array containing pipeline and engines
     */
    public static function make_pipeline($resourceKey, $licenseKey = '')
    {
        // Prepare PipelineBuilder and add the JavaScript settings for the
        // JavaScriptBuilder, in this case an endpoint to call back to
        // retrieve additional properties populated by client side evidence
        // this ?json endpoint is used later to serve results from a special
        // json engine automatically included in the pipeline.
        // Host and protocol are intentionally left empty so that
        // JavascriptBuilderElement uses per-request evidence (the browser's
        // Host header). This avoids baking in a build-time hostname that
        // may differ from how the browser reaches the site.
        $builder = new PipelineBuilder([
            'javascriptBuilderSettings' => [
                'endpoint' => Pipeline::getRestEndpoint(),
                'minify' => false
            ]
        ]);

        $error = null;

        // The engine redeems from this folder, and is kept with the pipeline,
        // so the folder is kept beside it for the pages to use.
        $folder = Pipeline::human_confidence_folder();

        try {
            $settings = [
                'resourceKey'        => $resourceKey,
                'httpClient'         => new FiftyOneDegreesWpHttpClient(),
                'cloudRequestOrigin' => FiftyOneDegreesWpHttpClient::defaultOrigin(),
                'humanConfidenceTransactions' =>
                    new HumanConfidenceTransactions($folder),
            ];
            // The License Key lets the engine redeem a sealed Human
            // Confidence result. The engine sends it with every call.
            if (is_string($licenseKey) && trim($licenseKey) !== '') {
                $settings['licenseKey'] = $licenseKey;
            }
            $cloud = new CloudRequestEngine($settings);
            // Entitlement map advertised by the cloud for this Resource Key:
            // [engine => [propertyName => meta]]. Cached separately because
            // optional engines (e.g. fodid) may be filtered out of the runtime
            // pipeline below, yet callers still need to know whether the key
            // is entitled to their properties.
            $engineProperties = $cloud->getEngineProperties();
            $engines          = array_keys($engineProperties);
        } catch (\Throwable $e) {
            Pipeline::record_runtime_error(
                'Pipeline build failed while contacting the 51Degrees cloud (resource key save).',
                $e
            );

            return [
                'pipeline' => null,
                'available_engines' => null,
                'engine_properties' => null,
                'error' => self::user_facing_pipeline_error($e),
            ];
        }

        // Add CloudRequestEngine to the pipeline.
        $builder->add($cloud);

        // Skip engines: both would crash CloudEngine's missing-isset() path; robotstxt also has a direct-HTTP fetcher.
        $excluded = ['robotstxt'];
        if (get_option(Options::SUSPICIOUS_ENABLE, 'off') !== 'on') {
            $excluded[] = 'fodid';
        }
        $engines = array_values(array_filter(
            $engines,
            fn($e) => !in_array($e, $excluded, true)
        ));
        foreach ($engines as $engine) {
            // The derived engine gives HumanConfidence and
            // HumanConfidenceSource, and reads a sealed Human Confidence
            // result as the specification says.
            $cloudEngine = $engine === 'derived'
                ? new DerivedCloudEngine()
                : new CloudEngine();
            $cloudEngine->dataKey = $engine;
            $builder->add($cloudEngine);
        }

        // Build the pipeline
        $pipeline = $builder->build();

        return [
            'pipeline' => $pipeline,
            'available_engines' => $engines,
            'engine_properties' => $engineProperties,
            'human_confidence_folder' => $folder,
            'error' => $error
        ];
    }

    private static function user_facing_pipeline_error(\Throwable $e): string
    {
        $unreachable = $e instanceof \TypeError
            || ($e instanceof CloudRequestException && $e->httpStatusCode === 0);
        $key = $unreachable ? 'common.cloud.unreachable' : 'common.cloud.rejected';

        $host = FiftyOneDegreesCloudMetadata::get_cloud_host_url();

        return strip_tags(FiftyOneDegreesStrings::get($key))
            . ' ' . FiftyOneDegreesStrings::get('common.cloud.host_suffix', $host);
    }

    /**
     * Process function sets the evidence from web request in flowData and
     * runs the process function on each attached FlowElement.
     *
     * @param bool $ignoreSession process the request even where the session
     *   holds data from an earlier one
     * @return void
     */
    public static function process($ignoreSession = false)
    {
        // Only process if the data has not already been populated.
        if (Pipeline::$data === null) {
            // Fetch the data from the session if it's enabled and is already
            // there.
            if (
                !$ignoreSession &&
                session_status() === PHP_SESSION_ACTIVE &&
                isset($_SESSION['fiftyonedegrees_data']) &&
                Pipeline::session_is_invalidated() === false
            ) {
                Pipeline::$data = $_SESSION['fiftyonedegrees_data'];
                Pipeline::$fromSession = true;

                return;
            }

            require_once dirname(__DIR__) . '/lib/vendor/autoload.php';

            // Get the preconstructed pipeline from the cached option.
            $cachedPipeline = get_option(Options::PIPELINE);

            if (!$cachedPipeline) {
                // There is no pipeline, so return null.
                return;
            }

            if (isset($cachedPipeline['error'])) {
                Pipeline::record_runtime_error(
                    'Pipeline build failed at activation/save time.',
                    null,
                    $cachedPipeline['error']
                );

                return;
            }

            // Wrap the entire pipeline-processing block in a single
            // try/catch so any failure (createFlowData, evidence setup,
            // process(), setResponseHeader, getProperties) leaves
            // Pipeline::$data null without leaking exceptions to the
            // public traffic path.
            try {
                $pipeline = $cachedPipeline['pipeline'];
                $engines = $cachedPipeline['available_engines'];

                $flowData = $pipeline->createFlowData();
                $flowData->evidence->setFromWebRequest();

                $resolvedIp = ClientIpResolver::resolve();
                if ($resolvedIp !== '') {
                    $flowData->evidence->set('query.client-ip', $resolvedIp);
                }

                if (isset($pipeline->flowElementsList['fodid'])) {
                    $flowData->evidence->set('query.id.usage', 'non-marketing');
                }

                $flowData->process();

                // https://51degrees.com/blog/user-agent-client-hints?utm_source=code&utm_medium=comment&utm_campaign=51degrees-wordpress&utm_content=includes-pipeline.php&utm_term=process
                Utils::setResponseHeader($flowData);

                // Prefer the cloud's entitlement map cached at build time:
                // it covers optional engines (e.g. fodid) that may be absent
                // from the runtime pipeline yet entitled by the Resource Key.
                // Fall back to live-pipeline introspection for legacy caches
                // built before engine_properties was stored.
                if (!empty($cachedPipeline['engine_properties'])) {
                    $properties = $cachedPipeline['engine_properties'];
                } else {
                    $properties = [];
                    foreach ($engines as $engine) {
                        $properties[$engine] =
                            $pipeline->getElement($engine)->getProperties();
                    }
                }

                Pipeline::$data = [
                    'flowData' => $flowData,
                    'properties' => $properties,
                    'errors' => $flowData->errors,
                    'createdAt' => time()
                ];
            } catch (\Throwable $e) {
                Pipeline::record_runtime_error(
                    'Pipeline processing failed for an incoming request.',
                    $e
                );

                return;
            }

            // If session cache is enabled then store the result in it.
            if (session_status() == PHP_SESSION_ACTIVE) {
                $_SESSION['fiftyonedegrees_data'] = Pipeline::$data;
            }
        }
    }

    /**
     * Retrieves property by engine and property key. If there is no flow data
     * available, or it contains errors, then null is returned.
     *
     * @param string $engine FlowElementDataKey e.g. device
     * @param string $key Property Key e.g. browsername
     * @return null|string Property Value
     */
    public static function get($engine, $key)
    {
        $data = Pipeline::$data;

        if (!$data) {
            // There is no processed flow data.
            return null;
        }

        if (isset($data['errors']) && count($data['errors'])) {
            // There were errors from processing.
            error_log('Errors processing Flow Data' . $data['errors']);

            return null;
        }

        $flowData = $data['flowData'];

        // Wrap the property dereference: AspectData::__get() throws (via
        // MissingPropertyService) when the resource key doesn't include the
        // requested property, which would otherwise short-circuit the
        // ?? false defences and bubble a fatal up to the renderer.
        try {
            $property = $flowData->{$engine}->{$key};
            if ($property->hasValue ?? false) {
                return $property->value;
            }
            if ($property->noValueMessage ?? false) {
                error_log($property->noValueMessage);
            }
        } catch (\Throwable $e) {
            error_log(sprintf(
                "[51Degrees] Pipeline::get('%s', '%s') no value: %s",
                $engine,
                $key,
                $e->getMessage()
            ));
        }

        return null;
    }

    /**
     * Retrieves processed flow data as a JSON object.
     *
     * @return null|object flow data as a JSON Object
     */
    public static function getJSON()
    {
        $data = Pipeline::$data;

        if (!$data) {
            return null;
        }
        if (isset($data['errors']) && count($data['errors'])) {
            error_log('Errors processing Flow Data' . $data['errors']);

            return null;
        }

        $flowData = $data['flowData'];

        try {
            return $flowData->jsonbundler->json;
        } catch (\Exception $e) {
            error_log($e->getMessage());

            return null;
        }
    }

    /**
     * Retrieves a properties list for the specified category.
     *
     * @param string $category the category name to get properties for
     * @return null|array the list of properties
     */
    public static function getCategory($category)
    {
        $data = Pipeline::$data;

        if (!$data) {
            return null;
        }

        if (isset($data['errors']) && count($data['errors'])) {
            error_log('Errors processing Flow Data' . $data['errors']);

            return null;
        }

        $flowData = $data['flowData'];

        $categoryResults = $flowData->getWhere('category', $category);
        $output = [];

        foreach ($categoryResults as $key => $property) {
            $value = null;

            if ($property->hasValue) {
                $value = $property->value;
            }

            $output[$key] = $value;
        }

        return $output;
    }

    /**
     * Gets client side javascript from FlowData.
     *
     * @return null|string the Javascript for the requesting device
     */
    public static function getJavaScript()
    {
        $data = Pipeline::$data;

        if (!$data) {
            return null;
        }

        if (isset($data['errors']) && count($data['errors'])) {
            error_log('Errors processing Flow Data' . $data['errors']);

            return null;
        }

        $flowData = $data['flowData'];

        try {
            return $flowData->javascriptbuilder->javascript;
        } catch (\Exception $e) {
            error_log($e->getMessage());

            return '';
        }
    }

    /**
     * Gets AppContext from the URL.
     *
     * @param string $url
     * @return string the app context
     */
    public static function getAppContext($url)
    {
        $urlParts = explode(
            '/',
            str_replace('https://', '', str_replace('http://', '', $url))
        );

        if (count($urlParts) > 1) {
            return '/' . end($urlParts);
        }

        return '';
    }

    /**
     * Whether the site gives Human Confidence. That needs the pipeline to
     * be enabled and built, a License Key, and a Resource Key that includes
     * HumanConfidence.
     *
     * @return bool
     */
    public static function human_confidence_enabled()
    {
        if (get_option(Options::PIPELINE_ENABLE, 'on') === 'off' ||
            trim((string) get_option(Options::LICENSE_KEY, '')) === '' ||
            empty(get_option(Options::RESOURCE_KEY))) {
            return false;
        }
        $cached = get_option(Options::PIPELINE);
        if (!is_array($cached) || !empty($cached['error']) ||
            empty($cached['pipeline'])) {
            return false;
        }
        $derived = $cached['engine_properties']['derived'] ?? [];
        foreach ((array) $derived as $key => $property) {
            $name = is_array($property) ? ($property['name'] ?? $key) : $key;
            if (strcasecmp((string) $name, 'HumanConfidence') === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The folder the Human Confidence transactions are kept in, for both
     * the page and the engine that redeems. It is in the system's temporary
     * folder, with a short hash of the site's folder in its name, so two
     * sites on one host never share it. The filter
     * fiftyonedegrees_human_confidence_folder can give another, such as a
     * folder that the servers of a site on more than one machine share.
     * The pipeline keeps the folder it was built with, so a new folder is
     * used once the pipeline is built again.
     *
     * @return string the folder
     */
    public static function human_confidence_folder()
    {
        $site = defined('ABSPATH') ? ABSPATH : dirname(__DIR__);
        $folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR .
            HumanConfidenceTransactions::DEFAULT_FOLDER_NAME . '-' .
            substr(hash('sha256', $site), 0, 12);
        return (string) apply_filters(
            'fiftyonedegrees_human_confidence_folder',
            $folder);
    }

    /**
     * A new page for Human Confidence, being its page id and the address
     * of the 51Degrees client script, which carries the page's transaction.
     * The transaction is kept on this server until the page sends its
     * sealed result.
     *
     * @return null|array ['page' => page id, 'script' => address], or null
     *   where Human Confidence is off or no page could be made
     */
    public static function new_human_confidence_page()
    {
        if (!Pipeline::human_confidence_enabled()) {
            return null;
        }
        // The page's transaction goes in the folder the cached engine
        // redeems from. A pipeline built without one recorded uses the
        // package's default folder, as its engine does.
        $cached = get_option(Options::PIPELINE);
        $folder = $cached['human_confidence_folder'] ?? null;
        try {
            $page = (new HumanConfidenceTransactions(
                is_string($folder) && $folder !== '' ? $folder : null))->newPage();
            return [
                'page' => $page->pageId(),
                'script' => $page->scriptUrl(
                    FiftyOneDegreesCloudMetadata::get_cloud_api_url(),
                    (string) get_option(Options::RESOURCE_KEY)),
            ];
        } catch (\Throwable $e) {
            Pipeline::record_runtime_error(
                'A page for Human Confidence could not be made.',
                $e
            );
            return null;
        }
    }

    /**
     * REST callback that gives the page a new page id and client script
     * address. It is never cached, as each page needs its own.
     *
     * @return WP_REST_Response
     */
    public static function human_confidence_page_response()
    {
        $page = Pipeline::new_human_confidence_page();
        $response = $page === null
            ? new WP_REST_Response(null, 204)
            : new WP_REST_Response($page, 200);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * REST callback for the sealed result the page sends. The request is
     * processed with the pipeline, which redeems the sealed result, and the
     * result is kept in the session where one is active, as for any other
     * request. Data the session gave this request is replaced, as it holds
     * nothing redeemed for this page.
     *
     * @return WP_REST_Response
     */
    public static function human_confidence_response()
    {
        if (Pipeline::human_confidence_enabled() && Pipeline::$fromSession) {
            Pipeline::reset();
            Pipeline::process(true);
        }
        $response = new WP_REST_Response(Pipeline::getJSON(), 200);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Gets the REST API endpoint path for the 51Degrees JSON callback.
     * Uses WordPress rest_url() to support all permalink structures
     * (pretty permalinks, plain permalinks, subdirectory installs).
     *
     * @return string the endpoint path (e.g. "/wp-json/fiftyonedegrees/v4/json"
     *                or "/?rest_route=/fiftyonedegrees/v4/json")
     */
    public static function getRestEndpoint($route = 'json')
    {
        $restUrl = rest_url('fiftyonedegrees/v4/' . $route);
        $parsed = parse_url($restUrl);
        $endpoint = $parsed['path'] ?? '/';
        if (isset($parsed['query'])) {
            $endpoint .= '?' . $parsed['query'];
        }

        return $endpoint;
    }

    /**
     * Returns true if the data in the session has been invalidated by
     * another process updating the pipeline.
     *
     * @return bool
     */
    public static function session_is_invalidated()
    {
        $createdAt = $_SESSION['fiftyonedegrees_data']['createdAt'];
        $invalidatedAt = get_option(Options::SESSION_INVALIDATED);

        return $createdAt < $invalidatedAt;
    }
}
