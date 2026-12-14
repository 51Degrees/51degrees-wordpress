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
require_once __DIR__ . '/visitor-identity.php';
require_once __DIR__ . '/did-signature.php';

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
                // The session cookie never reaches the cloud, which reads
                // cookies named 51D_ as evidence.
                $flowData->evidence->setFromWebRequest(
                    Pipeline::server_without_session_cookie($_SERVER),
                    Pipeline::cookies_without_session_cookie($_COOKIE));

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

        $kept = Pipeline::kept_value($engine, $key);
        if ($kept !== null) {
            return $kept;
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
            $json = $flowData->jsonbundler->json;
        } catch (\Exception $e) {
            error_log($e->getMessage());

            return null;
        }

        // A HumanConfidence the session holds replaces what the pipeline
        // gives, for the properties the result already lists.
        if (isset($json['derived']) && is_array($json['derived'])) {
            foreach (['humanconfidence', 'humanconfidencesource'] as $name) {
                $kept = Pipeline::kept_value('derived', $name);
                if ($kept !== null &&
                    array_key_exists($name, $json['derived'])) {
                    $json['derived'][$name] = $kept;
                    unset($json['derived'][$name . 'nullreason']);
                }
            }
        }

        return $json;
    }

    /**
     * The HumanConfidence or HumanConfidenceSource the visitor's session
     * holds, for derived.humanconfidence and derived.humanconfidencesource,
     * or null, in which case the pipeline's value is used.
     *
     * @param string $engine
     * @param string $key
     * @return null|string
     */
    public static function kept_value($engine, $key)
    {
        if (strcasecmp((string) $engine, 'derived') !== 0) {
            return null;
        }
        if (strcasecmp((string) $key, 'humanconfidence') === 0) {
            return FiftyOneDegreesVisitorIdentity::human_confidence();
        }
        if (strcasecmp((string) $key, 'humanconfidencesource') === 0) {
            return FiftyOneDegreesVisitorIdentity::human_confidence_source();
        }
        return null;
    }

    /**
     * The request's cookies without the session cookie.
     *
     * @param array $cookies
     * @return array
     */
    public static function cookies_without_session_cookie(array $cookies)
    {
        unset($cookies[FiftyOneDegreesSessionCookie::NAME]);
        return $cookies;
    }

    /**
     * The server values with the session cookie taken out of the Cookie
     * header.
     *
     * @param array $server
     * @return array
     */
    public static function server_without_session_cookie(array $server)
    {
        if (!isset($server['HTTP_COOKIE']) || !is_string($server['HTTP_COOKIE'])) {
            return $server;
        }
        $kept = [];
        foreach (explode(';', $server['HTTP_COOKIE']) as $pair) {
            $name = trim(explode('=', $pair, 2)[0]);
            if ($name !== FiftyOneDegreesSessionCookie::NAME &&
                trim($pair) !== '') {
                $kept[] = trim($pair);
            }
        }
        if ($kept === []) {
            unset($server['HTTP_COOKIE']);
        } else {
            $server['HTTP_COOKIE'] = implode('; ', $kept);
        }
        return $server;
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
            // The client script's reply carries the visitor's IdProbGlobal
            // 51Did only when the call names the 51Did's usage.
            return [
                'page' => $page->pageId(),
                'script' => $page->scriptUrl(
                    FiftyOneDegreesCloudMetadata::get_cloud_api_url(),
                    (string) get_option(Options::RESOURCE_KEY)) .
                    '&id.usage=non-marketing',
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
     * address. It is never cached, as each page needs its own. A request
     * with no session is given one. Where the session holds a current
     * HumanConfidence the answer is 204, so the page runs nothing. That is
     * decided here rather than in the page, so a cached page never stops a
     * new visitor's run.
     *
     * @return WP_REST_Response
     */
    public static function human_confidence_page_response()
    {
        $page = null;
        if (Pipeline::human_confidence_enabled()) {
            FiftyOneDegreesVisitorIdentity::ensure();
            if (FiftyOneDegreesVisitorIdentity::human_confidence() === null) {
                $page = Pipeline::new_human_confidence_page();
            }
        }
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
     * nothing redeemed for this page. A redeemed HumanConfidence, being
     * High, Medium or Low with HumanConfidenceSource Passive or Active, is
     * kept in the session with the time, for the 51Did the session holds.
     *
     * @return WP_REST_Response
     */
    public static function human_confidence_response()
    {
        if (Pipeline::human_confidence_enabled()) {
            if (Pipeline::$fromSession) {
                Pipeline::reset();
                Pipeline::process(true);
            }
            if (Pipeline::from_the_page()) {
                FiftyOneDegreesVisitorIdentity::keep_human_confidence(
                    Pipeline::processed_value('derived', 'humanconfidence'),
                    Pipeline::processed_value('derived', 'humanconfidencesource'));
            }
        }
        $response = new WP_REST_Response(Pipeline::getJSON(), 200);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * REST callback that keeps the IdProbGlobal 51Did the page posts as
     * text, once it parses as a probabilistic 51Did made for non-marketing
     * use and its signature verifies. 204 when it is kept, and when Human
     * Confidence is off, keeping nothing. 403 for a post the page's own
     * fetch did not make, 400 for a 51Did that is refused, 503 when its
     * signature could not be checked and 422 when the session cannot be
     * written. A 51Did with another MatchKey than the one held clears the
     * HumanConfidence held.
     *
     * @param WP_REST_Request $request
     * @return WP_REST_Response
     */
    public static function did_response($request)
    {
        $status = 204;
        if (Pipeline::human_confidence_enabled()) {
            $text = trim((string) $request->get_body());
            $did = Pipeline::from_the_page()
                ? FiftyOneDegreesDidSignature::parse($text)
                : null;
            if (!Pipeline::from_the_page()) {
                $status = 403;
            } elseif ($did === null) {
                $status = 400;
            } else {
                $check = FiftyOneDegreesDidSignature::check($did,
                    (string) get_option(Options::RESOURCE_KEY));
                if ($check === FiftyOneDegreesDidSignature::REFUSED) {
                    $status = 400;
                } elseif ($check === FiftyOneDegreesDidSignature::UNAVAILABLE) {
                    $status = 503;
                } elseif (!FiftyOneDegreesVisitorIdentity::keep_did($did,
                    FiftyOneDegreesSessionCookie::did_bytes($text))) {
                    $status = 422;
                }
            }
        }
        $response = new WP_REST_Response(null, $status);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * Whether the request was made by the page's own fetch, so a form on
     * another site cannot plant a 51Did or a HumanConfidence in the
     * visitor's session. A browser says which site made the request and
     * how. A request that does not say is taken unless its Origin names
     * another host or port.
     *
     * @return bool
     */
    public static function from_the_page()
    {
        $site = (string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
        if ($site !== '') {
            return strcasecmp($site, 'same-origin') === 0 &&
                strcasecmp((string) ($_SERVER['HTTP_SEC_FETCH_MODE'] ?? ''),
                    'navigate') !== 0;
        }
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '') {
            return true;
        }
        $from = parse_url($origin);
        $host = parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''));
        if (!is_array($from) || !is_array($host) || empty($from['host']) ||
            empty($host['host'])) {
            return false;
        }
        $fromPort = $from['port'] ??
            (strcasecmp($from['scheme'] ?? '', 'https') === 0 ? 443 : 80);
        $hostPort = $host['port'] ?? $fromPort;
        return strcasecmp($from['host'], $host['host']) === 0 &&
            $fromPort === $hostPort;
    }

    /**
     * The value the pipeline gave this request for the property, never
     * one the session holds, or null.
     *
     * @param string $engine
     * @param string $key
     * @return mixed
     */
    public static function processed_value($engine, $key)
    {
        $flowData = Pipeline::$data['flowData'] ?? null;
        if ($flowData === null) {
            return null;
        }
        try {
            $property = $flowData->{$engine}->{$key};
            return ($property->hasValue ?? false) ? $property->value : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The properties the Resource Key gives each engine, from the pipeline
     * stored when the key was saved. It reads no request's result and calls
     * no cloud service. A pipeline stored before the cloud's property map
     * was kept with it lists each engine's properties from the stored
     * engines instead.
     *
     * @return array [engine => [propertyName => meta]], or an empty array
     *               when no pipeline is stored or it failed to build
     */
    public static function stored_engine_properties()
    {
        $cachedPipeline = get_option(Options::PIPELINE);
        if (!is_array($cachedPipeline) || isset($cachedPipeline['error'])) {
            return [];
        }
        if (!empty($cachedPipeline['engine_properties'])) {
            return $cachedPipeline['engine_properties'];
        }
        $properties = [];
        try {
            foreach ($cachedPipeline['available_engines'] ?? [] as $engine) {
                $properties[$engine] = $cachedPipeline['pipeline']
                    ->getElement($engine)->getProperties();
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $properties;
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
