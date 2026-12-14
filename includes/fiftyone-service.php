<?php
/**
 *  Plugin Name: 51Degrees
 *  Plugin URI:  https://51degrees.com/?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-wordpress&utm_content=includes-fiftyone-service.php&utm_term=plugin-uri
 *  Description: Device detection and location-aware content for WordPress, with cloud-driven robots.txt management for AI/search crawlers and suspicious-activity protection against abusive traffic.
 *  Version:     1.0.11
 *  Author:      51Degrees
 *  Author URI:  https://51degrees.com/?utm_source=packagist&utm_medium=package&utm_campaign=51degrees-wordpress&utm_content=includes-fiftyone-service.php&utm_term=author-uri
 *  Text Domain: fiftyonedegrees
 *  License:     EUPL-1.2
 *
 *  This Original Work is copyright of 51 Degrees Mobile Experts Limited.
 *  Copyright 2019 51 Degrees Mobile Experts Limited, 5 Charlotte Close,
 *  Caversham, Reading, Berkshire, United Kingdom RG4 7BY.
 *
 *  This Original Work is licensed under the European Union Public Licence (EUPL) 
 *  v.1.2 and is subject to its terms as set out below.
 *
 *  If a copy of the EUPL was not distributed with this file, You can obtain
 *  one at https://opensource.org/licenses/EUPL-1.2.
 *
 *  The 'Compatible Licences' set out in the Appendix to the EUPL (as may be
 *  amended by the European Commission) shall be deemed incompatible for
 *  the purposes of the Work and the provisions of the compatibility
 *  clause in Article 5 of the EUPL shall not apply.
 */

require_once __DIR__ . '/pipeline.php';
require_once __DIR__ . '/standard-tdls.php';
require_once __DIR__ . '/cloud-metadata.php';

class FiftyoneService {

    /**
     * Setup action hooks for the plugin. These hooks are handled
     * by wordpress.
     * 
     * See available actions:
     * https://codex.wordpress.org/Plugin_API/Action_Reference
     *
     * @access      private
     * @since       1.0.11
     * @return      void
     */
    public function setup_wp_actions() {

        // Removes a stored copy of the old built-in TCF Vendor String
        // before any page is built.
        add_action(
            'plugins_loaded',
            array($this, 'pmp_remove_old_default_tcf_vendor_string'));

        // The main init action. This runs the processing.
        add_action(
            'init',
            array($this, 'fiftyonedegrees_init'));     

        // Admin actions. These are initialization actions to run before
        // loading the admin interface.
        add_action(
            'admin_init',
            array($this, 'fiftyonedegrees_register_settings'));
        add_action(
            'admin_init',
            array($this, 'fiftyonedegrees_setup_blocks'));
        add_action(
            'admin_init',
            array($this, 'submit_rk_submit_action'));

        // Admin menu actions. These are actions run before the admin
        // menu is written.
        add_action(
            'admin_menu',
            array($this, 'fiftyonedegrees_register_options_page'));

        // Enqueue scripts actions for admin.
        add_action(
            'admin_enqueue_scripts',
            array($this, 'fiftyonedegrees_admin_enqueue_scripts'));
        
        // Add Javascript to the enqueued scripts.
        add_action(
            'wp_enqueue_scripts',
            array($this, 'fiftyonedegrees_javascript'));

        // Add the JSON rest endpoint.
        add_action(
            'rest_api_init',
            array($this, 'fiftyonedegrees_rest_api_init'));     

        // Cache Resource Key data / pipeline after saving options page
        add_action(
            'update_option',
            array($this, 'fiftyonedegrees_update_option'),
            10,
            10);
	    add_action(
            'admin_init',
            array($this, 'fiftyonedegrees_register_settings'));

        // Rebuild pipeline when permalink structure changes
        add_action(
            'updated_option',
            array($this, 'fiftyonedegrees_updated_option'),
            10,
            3);

        add_action(
            'updated_option',
            array($this, 'fiftyonedegrees_suspicious_enable_updated'),
            10,
            3);

        // Build pipeline when resource key is first created (e.g. via WP-CLI)
        add_action(
            'add_option',
            array($this, 'fiftyonedegrees_add_option'),
            10,
            2);

        // Trigger Cloud robots.txt regeneration after robots settings are saved.
        add_action(
            'admin_init',
            array($this, 'fiftyonedegrees_re_generate_robots'));

        // Show admin notice when pipeline was auto-enabled.
        add_action(
            'admin_notices',
            array($this, 'fiftyonedegrees_pipeline_autoenable_notice'));
        add_action(
            'admin_notices',
            array($this, 'fiftyonedegrees_suspicious_toggle_failed_notice'));
    }
    
    /**
     * Setup filter hooks for the plugin. These hooks are handled
     * by wordpress.
     * 
     * See available filters:
     * https://codex.wordpress.org/Plugin_API/Filter_Reference
     *
     * @since       1.0.11
     * @param       string $pluginName name of the plugin
     * @return      void
     */
    public function setup_wp_filters($pluginName) {
        
        // Plugin page settings actions.
        add_filter(
            'plugin_action_links_' . $pluginName,
            array($this, 'fiftyonedegrees_add_plugin_page_settings_link'));

        // Add block filter
        add_filter(
            'render_block',
            array($this, 'fiftyonedegrees_block_filter'),
            10,
            2);
        // Register a custom block category
        add_filter(
            'block_categories_all',
            array($this, 'fiftyonedegrees_block_categories'));
        // Show and hide the conditional-group-block based on properties
        add_filter(
            'render_block',
            array($this, 'fiftyonedegrees_render_block'),
            10,
            2);
    }


    /**
     * Main initialization function. This calls the pipeline to process the
     * request. If there is a problem processing, then an error is logged.
     * 
     * @return void
     */
    static function fiftyonedegrees_init() {

        if (get_option(Options::PIPELINE_ENABLE, 'on') === 'off') {
            return;
        }

        // The requests for a Human Confidence page and to keep a 51Did
        // need no processing.
        if (self::is_rest_request('humanconfidence/page') ||
            self::is_rest_request('humanconfidence/did')) {
            return;
        }

        // Nothing the plugin does reads a result on an admin page or on a
        // request for the site icon, so neither calls the cloud. An
        // admin-ajax request is still processed, as a theme's own code may
        // read a result there.
        if ((is_admin() && !wp_doing_ajax()) || self::is_site_icon_request()) {
            return;
        }

        // Error logging happens inside process().
        Pipeline::process();

    }
      
    /**
     * Whether the request is for the site icon at the site's root, which
     * browsers ask for on their own and WordPress answers without a page.
     *
     * @return bool
     */
    private static function is_site_icon_request() {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        return is_string($path) &&
            $path === parse_url(home_url('/favicon.ico'), PHP_URL_PATH);
    }

    /**
     * Whether the request is for the plugin's REST route given, with pretty
     * or plain permalinks. WordPress works out the route only after init.
     *
     * @param string $route the route under fiftyonedegrees/v4
     * @return bool
     */
    private static function is_rest_request($route) {
        $wanted = '/fiftyonedegrees/v4/' . $route;
        if (isset($_GET['rest_route']) && is_string($_GET['rest_route'])) {
            return rtrim($_GET['rest_route'], '/') === $wanted;
        }
        $prefix = function_exists('rest_get_url_prefix')
            ? rest_get_url_prefix()
            : 'wp-json';
        $wanted = '/' . trim($prefix, '/') . $wanted;
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
        if (!is_string($path)) {
            return false;
        }
        $path = rtrim($path, '/');
        return substr($path, -strlen($wanted)) === $wanted;
    }

    /**
     * Register the settings used by the plugin.
     * 
     * @return void
     */
    function fiftyonedegrees_register_settings() {
        // This is the cached pipeline for the current Resource Key.
        add_option(Options::PIPELINE);
        // This is the Resource Key set by the user to be used to access
        // cloud services.
        add_option(Options::RESOURCE_KEY);
        // The License Key, which redeems Human Confidence.
        add_option(Options::LICENSE_KEY, '');

        // Robots.txt settings
        add_option(Options::ROBOTS_ENABLE, 'off');
        add_option(Options::ROBOTS_ENFORCE, 'off');
        add_option(Options::ROBOTS_REDIRECT_URL, '');
        add_option(Options::ROBOTS_CUSTOM_TOP, '');
        add_option(Options::ROBOTS_CUSTOM_BOTTOM, '');
        add_option(Options::ROBOTS_STANDARD_TDL_SELECTED, array());
        add_option(Options::ROBOTS_CUSTOM_TDL, array());
        add_option(Options::ROBOTS_PLAINTEXT_CACHE, '');
        add_option(Options::PIPELINE_ENABLE, 'on');

        // Register the new settings with wordpress.
        register_setting(
            Options::GROUP_KEY,
            Options::RESOURCE_KEY,
            ['sanitize_callback' => array($this, 'fiftyonedegrees_sanitize_resource_key')]);
        register_setting(
            Options::GROUP_KEY,
            Options::LICENSE_KEY,
            [
                'type' => 'string',
                'sanitize_callback' => array($this, 'fiftyonedegrees_sanitize_license_key'),
                'default' => '',
            ]);

        // Suspicious activity detection settings.
        add_option(Options::SUSPICIOUS_ENABLE, 'off');
        add_option(Options::SUSPICIOUS_REDIRECT_URL, '');
        add_option(Options::SUSPICIOUS_REQUESTS, 5);
        add_option(Options::SUSPICIOUS_WINDOW, 30);

        register_setting(Options::SUSPICIOUS_GROUP_KEY, Options::SUSPICIOUS_ENABLE, [
            'type' => 'string',
            'sanitize_callback' => function ($v) { return $v === 'on' ? 'on' : 'off'; },
            'default' => 'off',
        ]);
        register_setting(Options::SUSPICIOUS_GROUP_KEY, Options::SUSPICIOUS_REDIRECT_URL, [
            'type' => 'string',
            'sanitize_callback' => 'esc_url_raw',
            'default' => '',
        ]);
        register_setting(Options::SUSPICIOUS_GROUP_KEY, Options::SUSPICIOUS_REQUESTS, [
            'type' => 'integer',
            'sanitize_callback' => function ($v) { return max(1, (int) $v); },
            'default' => 5,
        ]);
        register_setting(Options::SUSPICIOUS_GROUP_KEY, Options::SUSPICIOUS_WINDOW, [
            'type' => 'integer',
            'sanitize_callback' => function ($v) { return max(1, min(3600, (int) $v)); },
            'default' => 30,
        ]);

        register_setting(Options::ROBOTS_GROUP_KEY, Options::ROBOTS_ENABLE);
        register_setting(Options::ROBOTS_GROUP_KEY, Options::ROBOTS_ENFORCE);
        register_setting(
            Options::ROBOTS_GROUP_KEY,
            Options::ROBOTS_REDIRECT_URL,
            ['sanitize_callback' => ['FiftyoneService', 'sanitize_robots_redirect_url']]);
        register_setting(
            Options::ROBOTS_GROUP_KEY,
            Options::ROBOTS_CUSTOM_TOP,
            ['sanitize_callback' => ['FiftyoneService', 'sanitize_robots_textarea']]);
        register_setting(
            Options::ROBOTS_GROUP_KEY,
            Options::ROBOTS_CUSTOM_BOTTOM,
            ['sanitize_callback' => ['FiftyoneService', 'sanitize_robots_textarea']]);
        register_setting(
            Options::ROBOTS_GROUP_KEY,
            Options::ROBOTS_ALLOWED_CATEGORIES,
            ['sanitize_callback' => ['FiftyoneService', 'sanitize_categories']]);

        register_setting(
            Options::ROBOTS_GROUP_KEY,
            Options::ROBOTS_STANDARD_TDL_SELECTED,
            ['sanitize_callback' => ['FiftyoneService', 'sanitize_standard_tdl_selected']]);
        register_setting(
            Options::ROBOTS_GROUP_KEY,
            Options::ROBOTS_CUSTOM_TDL,
            ['sanitize_callback' => ['FiftyoneService', 'sanitize_tdl']]);
        register_setting(Options::GROUP_KEY, Options::PIPELINE_ENABLE);

        // PMP (Preference Management Platform) settings.
        add_option(Options::PMP_ENABLE,            'off');
        add_option(Options::PMP_TCF_VENDOR_STRING, '');
        add_option(Options::PMP_ALT_LABEL,         '');
        add_option(Options::PMP_ALT_URL,           '');
        add_option(Options::PMP_BRAND_NAME,        '');
        add_option(Options::PMP_BRAND_LOGO_URL,    '');
        add_option(Options::PMP_BRAND_TERMS_URL,   '');
        add_option(Options::PMP_SHOW_STANDARD,     'off');

        register_setting(Options::PMP_GROUP_KEY, Options::PMP_ENABLE, [
            'type' => 'string',
            'sanitize_callback' => ['FiftyoneService', 'sanitize_pmp_enable'],
            'default' => 'off',
        ]);
        register_setting(Options::PMP_GROUP_KEY, Options::PMP_TCF_VENDOR_STRING, [
            'type' => 'string',
            'sanitize_callback' => ['FiftyoneService', 'sanitize_tcf_vendor_string'],
        ]);
        register_setting(Options::PMP_GROUP_KEY, Options::PMP_ALT_LABEL, [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        ]);
        register_setting(Options::PMP_GROUP_KEY, Options::PMP_ALT_URL, [
            'type' => 'string',
            'sanitize_callback' => 'esc_url_raw',
        ]);
        register_setting(Options::PMP_GROUP_KEY, Options::PMP_BRAND_NAME, [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
        ]);
        register_setting(Options::PMP_GROUP_KEY, Options::PMP_BRAND_LOGO_URL, [
            'type' => 'string',
            'sanitize_callback' => 'esc_url_raw',
        ]);
        register_setting(Options::PMP_GROUP_KEY, Options::PMP_BRAND_TERMS_URL, [
            'type' => 'string',
            'sanitize_callback' => 'esc_url_raw',
        ]);
        register_setting(Options::PMP_GROUP_KEY, Options::PMP_SHOW_STANDARD, [
            'type' => 'string',
            'sanitize_callback' => function ($v) { return $v === 'on' ? 'on' : 'off'; },
            'default' => 'off',
        ]);
    }

    static function sanitize_robots_textarea($value) {
        return sanitize_textarea_field($value);
    }

    static function sanitize_robots_redirect_url($value) {
        return esc_url_raw($value);
    }

    static function sanitize_standard_tdl_selected($value) {
        if (!is_array($value)) {
            return [];
        }
        $valid_ids = array_column(FiftyOneDegreesStandardTdls::load(), 'id');
        return array_values(array_unique(array_intersect($value, $valid_ids)));
    }

    static function sanitize_categories($value) {
        if (!is_array($value)) {
            return [];
        }
        $available = FiftyOneDegreesCloudMetadata::fetch_crawler_usage_values();
        $valid = array_keys($available);
        if (empty($valid)) {
            $valid = ['Index', 'Train', 'Input', 'Search', 'Monitor',
                       'Archiving', 'Preview', 'Security', 'Analytics',
                       'Feed', 'Discovery'];
        }
        return array_values(array_intersect($value, $valid));
    }

    static function sanitize_tdl($value) {
        if (is_string($value)) {
            $lines = explode("\n", $value);
        } elseif (is_array($value)) {
            $lines = $value;
        } else {
            return [];
        }
        $clean = [];
        foreach ($lines as $url) {
            $url = esc_url_raw(trim($url));
            if (!empty($url)) {
                $clean[] = $url;
            }
        }
        return array_values(array_unique($clean));
    }

    /**
     * Sanitizer for Options::PMP_ENABLE. When the caller asks for 'on',
     * verifies that fields without a sensible default are filled in.
     * Missing values force the option back to 'off' and register a
     * settings error listing the missing field labels.
     *
     * @param  string $value the submitted PMP_ENABLE value
     * @return string        'on' if validation passes, 'off' otherwise
     */
    static function sanitize_pmp_enable($value) {
        if ($value !== 'on') {
            return 'off';
        }
        // Terms / Privacy URL plus the two alternative-button fields
        // are required server-side. PMP widget rejects an empty alt
        // button outright, and Terms URL has no runtime fallback. TCF
        // Vendor String and Brand Name stay optional. An empty TCF
        // Vendor String leaves data-tcf-vendor off the tag, and Brand
        // Name falls back to '51Degrees'.
        $required = [
            Options::PMP_BRAND_TERMS_URL => 'Terms / Privacy URL',
            Options::PMP_ALT_LABEL       => 'Alternative Button Label',
            Options::PMP_ALT_URL         => 'Alternative Button URL',
        ];
        $missing = [];
        foreach ($required as $key => $label) {
            $raw = isset($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
            if (trim((string) $raw) === '') {
                $missing[] = $label;
            }
        }
        if (!empty($missing)) {
            add_settings_error(
                Options::PMP_GROUP_KEY,
                'pmp_required_missing',
                sprintf(
                    /* translators: %s is a comma-separated list of field labels. */
                    __('PMP cannot be enabled: missing required field(s): %s.', 'fiftyonedegrees'),
                    implode(', ', $missing)
                ),
                'error'
            );
            return 'off';
        }
        return 'on';
    }

    /**
     * Register the JSON endpoint for the pipeline. This is where the
     * JavaScript will callback to instead of the 51Degrees domain.
     * 
     * @return void
     */
    function fiftyonedegrees_rest_api_init() {	
        register_rest_route('fiftyonedegrees/v4', "json", array(
            'methods' => 'POST',
            'args' => array(),
            'callback' => array('Pipeline','getJSON'),
            'permission_callback' => '__return_true'
        ));
        // A new page id and client script address for Human Confidence.
        register_rest_route('fiftyonedegrees/v4', 'humanconfidence/page', array(
            'methods' => 'POST',
            'args' => array(),
            'callback' => array('Pipeline', 'human_confidence_page_response'),
            'permission_callback' => '__return_true'
        ));
        // The 51Did the page sends, kept in the session cookie.
        register_rest_route('fiftyonedegrees/v4', 'humanconfidence/did', array(
            'methods' => 'POST',
            'args' => array(),
            'callback' => array('Pipeline', 'did_response'),
            'permission_callback' => '__return_true'
        ));
        // The sealed Human Confidence result the page sends back.
        register_rest_route('fiftyonedegrees/v4', 'humanconfidence', array(
            'methods' => 'POST',
            'args' => array(),
            'callback' => array('Pipeline', 'human_confidence_response'),
            'permission_callback' => '__return_true'
        ));
    }

    /**
     * Checks if the Resource Key has been changed, and stores the new one
     * if it has. When the new option has been updated, the pipeline will be
     * rebuilt.
     * 
     * @return void
     */
    function submit_rk_submit_action() {

        if (isset($_POST[Options::RESOURCE_KEY]) &&
            isset($_POST["action"]) &&
            $_POST[Options::RESOURCE_KEY] !==
            get_option(Options::RESOURCE_KEY)) {

            $resource_key = sanitize_text_field(wp_unslash(
                $_POST[Options::RESOURCE_KEY]));
            update_option(Options::RESOURCE_KEY, $resource_key);

            // update_option above triggers a synchronous pipeline rebuild
            // that sets PIPELINE_VALIDATION_ERROR on failure.
            if (!get_option(Options::PIPELINE_VALIDATION_ERROR)) {
                if (get_option(Options::ENABLE_GA) &&
                    get_option(Options::RESOURCE_KEY_UPDATED)) {

                    wp_redirect(get_admin_url() .
                        'options-general.php?page=51Degrees&tab=google-analytics');
                    exit();
                }
            }
            else {
                wp_redirect(get_admin_url() .
                    'options-general.php?page=51Degrees&tab=setup' );
                exit();
            }

        }
    }

    /**
     * Add stylesheet for admin pages.
     * 
     * @return void
     */
    function fiftyonedegrees_admin_enqueue_scripts() {
        wp_enqueue_style(
            "fiftyonedegrees_admin_styles",
            plugin_dir_url(__FILE__) . "../assets/css/fod.css");
        wp_enqueue_style(
            "fiftyonedegrees_admin_styles_icons",
            "https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/css/font-awesome.min.css");
        wp_enqueue_script(
            "fiftyonedegrees_jQuery",
            plugin_dir_url(__FILE__) . '../assets/js/51D.js',
            array('jquery') #dependencies
        );			
    }

    /**
     * After any option is updated, check if the option was something that
     * needs to be taken care of. For Resource Key, the flow data needs to
     * be removed from the session cache, and a new pipeline created.
     * 
     * @return void
     */
    function fiftyonedegrees_update_option($option, $old_value, $new_value) {

        // A new License Key changes what the pipeline sends, so the pipeline
        // is built again with it. The option still holds the old value here.
        if ($option === Options::LICENSE_KEY && $old_value !== $new_value) {
            if (session_status() === PHP_SESSION_ACTIVE &&
                isset($_SESSION["fiftyonedegrees_data"])) {
                unset($_SESSION["fiftyonedegrees_data"]);
            }
            update_option(Options::SESSION_INVALIDATED, time());
            $resource_key = get_option(Options::RESOURCE_KEY);
            if (!empty($resource_key)) {
                self::build_and_save_pipeline($resource_key, $new_value);
            }
        }

        if ($option === Options::RESOURCE_KEY) {

            // Remove the cached flowdata from the session.
            if (session_status() === PHP_SESSION_ACTIVE &&
                isset($_SESSION["fiftyonedegrees_data"])) {
                unset($_SESSION["fiftyonedegrees_data"]);
                update_option(
                    Options::SESSION_INVALIDATED,
                    time());
            }

            // Invalidate cloud metadata transient
            FiftyOneDegreesCloudMetadata::invalidate_all();

            // Stale against the previous key — clear.
            delete_option(Options::ROBOTS_LAST_REFRESH);

            self::build_and_save_pipeline($new_value);

            if ($old_value !== $new_value) {
                update_option(Options::RESOURCE_KEY_UPDATED, true);
                delete_option(Options::GA_DIMENSIONS);
            }
            else {
                delete_option(Options::RESOURCE_KEY_UPDATED);
            }
            
        }

        // GA4 property selection invalidates any saved
        // property->parameter dimension mapping — the new property
        // may not share Custom Dimensions with the old one.
        if ($option === Options::GA_PROPERTY_ID &&
            $old_value !== $new_value) {
            update_option(Options::GA_ID_UPDATED, true);
            delete_option(Options::GA_DIMENSIONS);
        }

        if ($option === Options::GA_SEND_PAGE_VIEW_VAL &&
            $old_value !== $new_value) {
            update_option(Options::GA_SEND_PAGE_VIEW_UPDATED, true);
        }

        if ($option === Options::ROBOTS_ENFORCE &&
            $new_value === 'on' &&
            get_option(Options::PIPELINE_ENABLE, 'on') !== 'on') {
            update_option(Options::PIPELINE_ENABLE, 'on');
            set_transient(
                'fiftyonedegrees_pipeline_auto_enabled',
                'Robots Enforce',
                30);
        }

        if ($option === Options::PIPELINE_ENABLE &&
            $new_value === 'off' &&
            get_option(Options::ROBOTS_ENFORCE, 'off') === 'on') {
            update_option(Options::ROBOTS_ENFORCE, 'off');
        }
    }

    /**
     * Builds the pipeline when the resource key option is first created,
     * e.g. via WP-CLI where update_option hook does not fire.
     *
     * @param string $option the option name
     * @param mixed $value the option value
     * @return void
     */
    function fiftyonedegrees_add_option($option, $value)
    {
        if ($option === Options::RESOURCE_KEY && $value) {
            self::build_and_save_pipeline($value);
        }
        if ($option === Options::LICENSE_KEY && $value) {
            $resource_key = get_option(Options::RESOURCE_KEY);
            if (!empty($resource_key)) {
                self::build_and_save_pipeline($resource_key, $value);
            }
        }
    }

    /**
     * register_setting sanitize_callback for the License Key. A key is one
     * line of text, so tags, line breaks and surrounding spaces are removed.
     *
     * @param mixed $value the submitted License Key
     * @return string the value to keep
     */
    static function fiftyonedegrees_sanitize_license_key($value) {
        if (!is_string($value)) {
            return '';
        }
        return trim(sanitize_text_field($value));
    }

    /**
     * register_setting sanitize_callback for the Resource Key. Runs on every
     * settings save, even when the value is unchanged — which is the only
     * place we can re-validate an unchanged key. WordPress fires
     * updated_option (and the rebuild wired to it in fiftyonedegrees_update_option)
     * only when the value actually changes, so without this an unchanged
     * re-save never re-validates and a stale "rejected" error persists even
     * after its cause is fixed. Changed keys are left to the updated_option
     * path to avoid a duplicate cloud call.
     *
     * @param mixed $value the submitted resource key
     * @return mixed the value to persist (unchanged)
     */
    static function fiftyonedegrees_sanitize_resource_key($value) {
        if ($value === get_option(Options::RESOURCE_KEY)) {
            self::build_and_save_pipeline($value);
        }
        return $value;
    }

    // On error: leave PIPELINE alone, record error string for setup.php.
    private static function build_and_save_pipeline($resource_key, $license_key = null) {
        // Empty key: nothing to validate. Drop all cached state so the setup
        // tab renders clean (no stale red box from a previous failed save).
        if (empty($resource_key)) {
            delete_option(Options::PIPELINE);
            delete_option(Options::PIPELINE_VALIDATION_ERROR);
            return;
        }

        if ($license_key === null) {
            $license_key = get_option(Options::LICENSE_KEY, '');
        }
        $pipeline = Pipeline::make_pipeline($resource_key, (string) $license_key);

        if ($pipeline && !isset($pipeline['error'])) {
            update_option(Options::PIPELINE, $pipeline);
            delete_option(Options::PIPELINE_VALIDATION_ERROR);
            return;
        }

        if (is_array($pipeline) && isset($pipeline['error']) && $pipeline['error'] !== '') {
            update_option(Options::PIPELINE_VALIDATION_ERROR, (string) $pipeline['error']);
        }
    }

    /**
     * Called on admin_init. When returning to the robots settings page after a
     * settings save (WordPress adds settings-updated=true to the URL), triggers
     * an immediate Cloud API call to refresh the cached robots.txt content.
     *
     * @return void
     */
    function fiftyonedegrees_re_generate_robots() {
        if (!isset($_GET['settings-updated'])) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        $tab  = isset($_GET['tab'])  ? sanitize_text_field(wp_unslash($_GET['tab']))  : '';
        if ($page !== '51Degrees' || $tab !== 'robots') {
            return;
        }
        $success = FiftyOneDegreesRobotsTxt::fetch_from_cloud();
        if ($success) {
            set_transient('fiftyonedegrees_robots_generate_success', true, 30);
        }
    }

    /**
     * Displays an admin notice when device detection was automatically enabled
     * because a dependent feature (e.g. Robots Enforce) requires it.
     *
     * @return void
     */
    function fiftyonedegrees_pipeline_autoenable_notice() {
        $feature = get_transient('fiftyonedegrees_pipeline_auto_enabled');
        if ($feature === false) {
            return;
        }
        delete_transient('fiftyonedegrees_pipeline_auto_enabled');
        echo '<div class="notice notice-warning is-dismissible"><p>' .
            '<strong>51Degrees:</strong> Device detection was automatically ' .
            'enabled because ' . esc_html($feature) . ' requires it.' .
            '</p></div>';
    }

    function fiftyonedegrees_suspicious_toggle_failed_notice() {
        $message = get_transient('fiftyonedegrees_suspicious_toggle_failed');
        if ($message === false) {
            return;
        }
        delete_transient('fiftyonedegrees_suspicious_toggle_failed');
        echo '<div class="notice notice-error is-dismissible"><p>' .
            '<strong>51Degrees:</strong> ' . esc_html($message) .
            '</p></div>';
    }

    /**
     * Rebuilds the pipeline when the permalink structure changes.
     * Hooked to 'updated_option' (fires after the DB write) so that
     * rest_url() returns the URL for the new permalink structure.
     *
     * @return void
     */
    function fiftyonedegrees_updated_option($option, $old_value, $new_value) {
        if ($option === 'permalink_structure') {
            $resource_key = get_option(Options::RESOURCE_KEY);
            if ($resource_key) {
                if (session_status() === PHP_SESSION_ACTIVE &&
                    isset($_SESSION["fiftyonedegrees_data"])) {
                    unset($_SESSION["fiftyonedegrees_data"]);
                    update_option(Options::SESSION_INVALIDATED, time());
                }
                self::build_and_save_pipeline($resource_key);
            }
        }
    }

    /**
     * Synchronously rebuild the cached pipeline whenever
     * SUSPICIOUS_ENABLE is toggled. The cached pipeline's engine list is
     * the single source of truth for both engine selection and the
     * query.id.usage evidence decision; keep it in sync on every toggle.
     */
    public function fiftyonedegrees_suspicious_enable_updated($option, $old_value, $value) {
        if ($option !== Options::SUSPICIOUS_ENABLE) {
            return;
        }

        // $rebuilding = false reset via finally because the revert's update_option re-fires this hook; WP dispatcher guarantees the re-entry path.
        static $rebuilding = false;
        if ($rebuilding) {
            return;
        }

        $rebuilding = true;
        try {
            update_option(Options::SESSION_INVALIDATED, time());

            $resource_key = get_option(Options::RESOURCE_KEY);
            if (empty($resource_key)) {
                return;
            }

            delete_option(Options::PIPELINE_VALIDATION_ERROR);
            self::build_and_save_pipeline($resource_key);
            $had_error = (bool) get_option(Options::PIPELINE_VALIDATION_ERROR);

            if ($had_error) {
                update_option(Options::SUSPICIOUS_ENABLE, $old_value);
                delete_option(Options::PIPELINE_VALIDATION_ERROR);
                set_transient(
                    'fiftyonedegrees_suspicious_toggle_failed',
                    'Suspicious activity detection setting could not be applied — the '
                    . '51Degrees cloud was unreachable. Your previous setting was '
                    . 'preserved.',
                    MINUTE_IN_SECONDS * 10
                );
            }
        } finally {
            $rebuilding = false;
        }
    }

    /**
     * Register the options page for the plugin.
     * 
     * @return void
     */
    function fiftyonedegrees_register_options_page() {
        add_options_page(
            '51Degrees',
            '51Degrees',
            'manage_options',
            '51Degrees',
            array($this, 'fiftyonedegrees_admin_page'));
    }


    /**
     * Set the link to settings for this plugin.
     * 
     * @param string[] $links array of links to add to.
     * @return string[] updated array of links.
     */
    function fiftyonedegrees_add_plugin_page_settings_link($links) {
        $links[] = '<a href="' .
            admin_url('options-general.php?page=51Degrees') .
            '">' . __('Settings') . '</a>';
        return $links;
    }

    /**
     * Inlude the admin page for this plugin.
     * 
     * @return void
     */
    function fiftyonedegrees_admin_page() {
        include plugin_dir_path(__FILE__) . "../admin.php";
    }

    /**
     * Add the 51Degrees JavaScript to the page.
     *
     * @return void
     */
    function fiftyonedegrees_javascript() {
        wp_enqueue_script(
            "fiftyonedegrees",
            plugin_dir_url(__FILE__) . "../assets/js/fod.js");
        wp_add_inline_script(
            "fiftyonedegrees",
            Pipeline::getJavaScript(),
            "before");

        if (Pipeline::human_confidence_enabled()) {
            wp_enqueue_script(
                'fiftyonedegrees-human-confidence',
                plugin_dir_url(__FILE__) . '../assets/js/human-confidence.js',
                array('fiftyonedegrees'),
                false,
                true);
            wp_add_inline_script(
                'fiftyonedegrees-human-confidence',
                'window.fiftyonedegreesHumanConfidence = ' . wp_json_encode(array(
                    'page' => Pipeline::getRestEndpoint('humanconfidence/page'),
                    'did' => Pipeline::getRestEndpoint('humanconfidence/did'),
                    'redeem' => Pipeline::getRestEndpoint('humanconfidence'),
                )) . ';',
                'before');
        }

        if (get_option(Options::PMP_ENABLE, 'off') !== 'on') {
            return;
        }
        if (empty(get_option(Options::RESOURCE_KEY))) {
            return;
        }

        $url = self::pmp_resolve_script_url();
        if (empty($url)) {
            return;
        }

        // Issue #61: skip enqueue on the configured alt-button destination and
        // terms/privacy pages — those are special-case for TCF/PMP (the visitor
        // either landed there AS an alternative to PMP, or clicked the popup's
        // own terms link to read them; wrapping such pages with PMP again is a
        // UX/legal contradiction).
        if (self::current_page_is_pmp_exempt()) {
            return;
        }

        // Footer load: PMP attaches its popup container as a sibling of this
        // script tag (see view.ts getRoot()). In <head> that container would
        // be unrenderable (head has display:none).
        wp_register_script('fiftyonedegrees-pmp', $url, [], null, true);
        wp_enqueue_script('fiftyonedegrees-pmp');

        // Publisher-overridable continuation hook. Site owners can use
        // it to bootstrap anything that depends on the visitor's
        // preference -- analytics, Prebid.js initialisation, lazy ad
        // stacks, etc. -- by defining their own window.onPMPCompletion.
        // The default is a no-op.
        wp_add_inline_script(
            'fiftyonedegrees-pmp',
            '(function(){window.onPMPCompletion=window.onPMPCompletion||function(preference){};})();',
            'before'
        );

        add_filter('script_loader_tag', [$this, 'pmp_add_data_attributes'], 10, 3);
    }

    /**
     * Composes the PMP loader address. Returns an empty string when the
     * resource key is missing, and the enqueue path uses that to
     * short-circuit registration.
     *
     * The Resource Key goes in the path and the address ends in '.js',
     * because the loader served from that address works out where to
     * fetch the rest of PMP from by reading its own 'src' attribute,
     * dropping any query string and any '.js' ending, then appending the
     * locale it picked. A query-string form leaves nothing in the path
     * for the loader to carry the key forward with, so the key has to be
     * a path segment. rawurlencode is still the right escape, because
     * the key is now a path segment rather than a query value.
     *
     * The base URL comes from FiftyOneDegreesCloudMetadata, which honours
     * the _51DEGREES_CLOUD_ENDPOINT env var used across the plugin (robots,
     * suspicious, cloud metadata) and falls back to
     * https://cloud.51degrees.com when unset.
     *
     * The locale is chosen in the browser by the loader, which matches
     * navigator.languages against the locales it was built with and
     * falls back to en-us, so no allowlist and no locale handling lives
     * in the plugin.
     *
     * @return string
     */
    private static function pmp_resolve_script_url() {
        $key = get_option(Options::RESOURCE_KEY);
        if (empty($key)) {
            return '';
        }
        return sprintf(
            '%s/api/v4/pmp/%s.js',
            FiftyOneDegreesCloudMetadata::get_cloud_host_url(),
            rawurlencode($key));
    }

    /**
     * Returns true when the current request matches the page configured as
     * PMP_ALT_URL (alternative-button destination) or PMP_BRAND_TERMS_URL
     * (terms/privacy linked from the PMP popup). On those pages the PMP
     * script must not be enqueued — see issue #61.
     *
     * Match strategy mirrors SuspiciousActivity::is_on_redirect_target():
     * post-ID match first (handles internal pages with pretty permalinks),
     * canonical path match as fallback (handles trailing slash, query string,
     * full-URL option storage).
     *
     * Returns false when both options are empty or normalize to '/' — a
     * root-path target would otherwise exempt every page on the site.
     *
     * The result is filterable via 'fiftyonedegrees_pmp_exempt' so sites
     * with i18n plugins (WPML / TranslatePress) can broaden the match
     * across translated slugs.
     */
    private static function current_page_is_pmp_exempt() {
        $targets = array_filter([
            get_option(Options::PMP_ALT_URL),
            get_option(Options::PMP_BRAND_TERMS_URL),
        ]);

        // Drop targets that normalize to root '/' — treating those as
        // configured would exempt every page on the site (foot-gun guard).
        $targets = array_filter($targets, function ($t) {
            $p = trailingslashit(wp_parse_url($t, PHP_URL_PATH) ?: '/');
            return strtolower($p) !== '/';
        });

        if (empty($targets)) {
            return false;
        }

        $current_uri = wp_unslash($_SERVER['REQUEST_URI'] ?? '/');
        $current_path = strtolower(rawurldecode(trailingslashit(strtok($current_uri, '?'))));
        $current_id = function_exists('url_to_postid') && function_exists('home_url')
            ? (int) url_to_postid(home_url($current_uri))
            : 0;

        // Subdir multisite / WP-in-subdir: REQUEST_URI starts with the site's
        // path prefix (e.g. '/blog/terms/'), while an option stored as a path-
        // only value ('/terms') would not. Also expose a stripped variant so
        // both shapes match. Single-site $home_path is '/' and stripping is
        // a no-op.
        $home_path = function_exists('home_url')
            ? strtolower(trailingslashit(wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/'))
            : '/';
        $current_path_stripped = ($home_path !== '/' && str_starts_with($current_path, $home_path))
            ? '/' . substr($current_path, strlen($home_path))
            : $current_path;

        $match = false;
        foreach ($targets as $target) {
            if ($current_id > 0) {
                $target_id = (int) url_to_postid($target);
                if ($target_id > 0 && $current_id === $target_id) {
                    $match = true;
                    break;
                }
            }
            $target_path = strtolower(rawurldecode(trailingslashit(wp_parse_url($target, PHP_URL_PATH) ?: '/')));
            if ($current_path === $target_path || $current_path_stripped === $target_path) {
                $match = true;
                break;
            }
        }

        /**
         * Filter the PMP-exempt decision.
         *
         * @param bool   $match        Whether the current request matches an exempt URL.
         * @param string $current_path Canonical lowercased trailing-slashed path of the current request.
         * @param array  $targets      Non-empty exempt URLs (after the foot-gun filter).
         */
        return (bool) apply_filters('fiftyonedegrees_pmp_exempt', $match, $current_path, $targets);
    }

    /**
     * SHA-256 digest and length of the TCF Vendor String that versions
     * 4.5.15 to 4.5.30 put in the PMP tab's box when the option was
     * empty, so that saving the tab stored it as the site's own value.
     * Only the digest is kept, so the plugin carries no TCF string.
     */
    private const PMP_OLD_DEFAULT_TCF_VENDOR_STRING_SHA256 =
        'ab78304933450246c3c86ab2d1261aa0f10a54cb65921cb61ab86509fa7f822f';
    private const PMP_OLD_DEFAULT_TCF_VENDOR_STRING_LENGTH = 849;

    /**
     * Returns the configured TCF Vendor String, or an empty string when
     * none is set. An empty string leaves data-tcf-vendor off the PMP
     * tag, so PMP is given no TCF string.
     */
    public static function pmp_tcf_vendor_string() {
        $value = get_option(Options::PMP_TCF_VENDOR_STRING, '');
        return is_string($value) ? $value : '';
    }

    /**
     * The URL-safe base64 alphabet a TC string is written in. A
     * character's position is the 6 bit value it encodes.
     */
    private const TCF_BASE64URL =
        'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

    /**
     * Saves the TCF Vendor String only when it is empty, which sends no
     * string, or a TC string with a Core TC String and a Disclosed
     * Vendors segment, which the TCF consent string format requires from
     * version 2.3. Anything else is refused with a settings error saying
     * what to enter, and the stored value is kept.
     *
     * @param  mixed $value the submitted value
     * @return string the value to store
     */
    public static function sanitize_tcf_vendor_string($value) {
        $value = trim(sanitize_text_field((string) $value));
        if ($value === '' || self::has_core_and_disclosed_vendors($value)) {
            return $value;
        }
        add_settings_error(
            Options::PMP_GROUP_KEY,
            'pmp_tcf_vendor_string_refused',
            __('The TCF Vendor String was not saved, because it does not hold a Core TC String followed by a Disclosed Vendors segment, joined by a dot, which version 2.3 and later of the TCF consent string format require. Enter the whole TC string your TCF tool gives you, or leave the box empty to send no string.', 'fiftyonedegrees'),
            'error'
        );
        return self::pmp_tcf_vendor_string();
    }

    /**
     * Whether the value is TC string segments joined by dots, the first a
     * Core TC String and a later one a Disclosed Vendors segment. The
     * first character of a segment holds its first 6 bits. A Core TC
     * String starts with a 6 bit Version of 2, and every later segment
     * with a 3 bit SegmentType, which is 1 for Disclosed Vendors. The
     * rest of each segment is not decoded.
     *
     * @param  string $value the trimmed value
     * @return bool
     */
    private static function has_core_and_disclosed_vendors($value) {
        $segments = explode('.', $value);
        if (count($segments) < 2) {
            return false;
        }
        foreach ($segments as $segment) {
            if ($segment === ''
                || strspn($segment, self::TCF_BASE64URL) !== strlen($segment)) {
                return false;
            }
        }
        if (strpos(self::TCF_BASE64URL, $segments[0][0]) !== 2) {
            return false;
        }
        foreach (array_slice($segments, 1) as $segment) {
            if ((strpos(self::TCF_BASE64URL, $segment[0]) >> 3) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Deletes the stored TCF Vendor String when it is a copy of the old
     * built-in string, and keeps any other value. Hooked on
     * plugins_loaded, so the copy is gone before any page is built. The
     * length is compared first, so the digest is only worked out for a
     * value that could match.
     */
    public static function pmp_remove_old_default_tcf_vendor_string() {
        $value = get_option(Options::PMP_TCF_VENDOR_STRING, '');
        if (is_string($value)
            && strlen($value) === self::PMP_OLD_DEFAULT_TCF_VENDOR_STRING_LENGTH
            && hash('sha256', $value) ===
                self::PMP_OLD_DEFAULT_TCF_VENDOR_STRING_SHA256) {
            delete_option(Options::PMP_TCF_VENDOR_STRING);
        }
    }

    /**
     * Returns the configured Brand Name or '51Degrees' when none is set.
     */
    public static function pmp_brand_name() {
        $value = get_option(Options::PMP_BRAND_NAME);
        return empty($value) ? '51Degrees' : $value;
    }

    /**
     * Returns the configured Brand Logo URL or the bundled 51Degrees logo
     * when none is set.
     */
    public static function pmp_brand_logo_url() {
        $value = get_option(Options::PMP_BRAND_LOGO_URL);
        return empty($value)
            ? FIFTYONEDEGREES_PLUGIN_URL . 'assets/images/logo.png'
            : $value;
    }

    /**
     * Returns the configured Alternative Button Label or 'Remove ads' when
     * none is set.
     */
    public static function pmp_alt_label() {
        $value = get_option(Options::PMP_ALT_LABEL);
        return empty($value) ? 'Remove ads' : $value;
    }

    /**
     * Returns the configured Alternative Button URL or
     * 'https://example.com' when none is set.
     */
    public static function pmp_alt_url() {
        $value = get_option(Options::PMP_ALT_URL);
        return empty($value) ? 'https://example.com' : $value;
    }

    /**
     * Adds PMP data-* attributes to the <script> tag for the
     * fiftyonedegrees-pmp handle. Hooks 'script_loader_tag' because
     * wp_enqueue_script does not support arbitrary HTML attributes.
     *
     * @param  string $tag    the rendered <script> element
     * @param  string $handle the enqueued-script handle
     * @param  string $src    the script src attribute value
     * @return string
     */
    public function pmp_add_data_attributes($tag, $handle, $src) {
        if ($handle !== 'fiftyonedegrees-pmp') {
            return $tag;
        }

        $attrs = [
            'data-tcf-vendor'       => self::pmp_tcf_vendor_string(),
            'data-tcf-vendor-id'    => 51, // Hardcoded for now; randomized rotation is planned at runtime.
            'data-brand-name'       => self::pmp_brand_name(),
            'data-brand-logo'       => self::pmp_brand_logo_url(),
            'data-brand-terms-url'  => get_option(Options::PMP_BRAND_TERMS_URL),
            'data-alt-name'         => self::pmp_alt_label(),
            'data-alt-url'          => self::pmp_alt_url(),
            // Routes the user's choice into window.onPMPCompletion, our
            // publisher-overridable continuation hook (see the inline
            // script registered alongside the PMP handle).
            'data-action-url'       => "javascript:window.onPMPCompletion('{preference}')",
        ];
        if (get_option(Options::PMP_SHOW_STANDARD, 'off') === 'on') {
            $attrs['data-show-standard'] = 'true';
        }

        $attr_html = '';
        foreach ($attrs as $k => $v) {
            if ($v === '' || $v === null) {
                continue;
            }
            $attr_html .= sprintf(' %s="%s"', esc_attr($k), esc_attr($v));
        }
        return str_replace('<script', '<script' . $attr_html, $tag);
    }

    /**
     * Block filter function to replace tokens in the format
     * '{Pipeline::get("engine","property")}'.
     * 
     * @param string $block_content the existing blocb content to parse
     * @param object $block not used in this function
     * @return string the updated block content
     */
    public function fiftyonedegrees_block_filter($block_content, $block) {
        $content = $block_content;
        $pattern = '/\{Pipeline::get\("[A-Za-z]+",[ ]*"[A-Za-z]+"\)\}/';
        preg_match_all(
            $pattern,
            $block_content,
            $matches,
            PREG_PATTERN_ORDER);

        foreach ($matches as $pattern_matches) {
            foreach ($pattern_matches as $match) {
                $args = str_replace("{Pipeline::get(", "", $match);
                $args = str_replace(")}", "", $args);
                $args = str_replace("\"", "", $args);
                $args = str_replace(" ", "", $args);
                $args = explode(",", $args);

                try {
                    $value = Pipeline::get($args[0], $args[1]);
                } catch (\Throwable $exception) {
                    $value = null;
                }

                switch (gettype($value)) {
                    case "string":
                        break;
                    case "boolean":
                        if ($value) {
                            $value = "true";
                        } else {
                            $value = "false";
                        }
                        break;
                    case "array":
                        $value = implode(",", $value);
                        break;
                    default:
                        $value = json_encode($value);
                }

                $content = str_replace($match, $value, $content);
            }
        }
        return $content;
    }
    
    /**
     * Add a '51Degrees' category to the list of block categories
     * available in the editor.
     * 
     * @param array $categories the existing list of categories
     * @return object the updated categories including the 51Degrees category
     */
    function fiftyonedegrees_block_categories($categories) {
        $category_slugs = wp_list_pluck($categories, 'slug');

        return in_array('51Degrees', $category_slugs, true) ?
            $categories :
            array_merge(
                $categories,
                array(
                    array(
                        'slug'  => '51Degrees',
                        'title' => __( '51Degrees', '51D' ),
                        'icon'  => null,
                    ),
                )
        );
    }

    /**
     * Setup everything needed for editing 51Degrees blocks. For example,
     * a list of properties is initialized to be used in a drop down list.
     * 
     * @return void
     */
    function fiftyonedegrees_setup_blocks() {

        wp_register_script(
            'fiftyonedegrees-conditional-group-block',
            plugins_url('../conditional-group-block/build/index.js', __FILE__),
            [
                'wp-i18n',
                'wp-element',
                'wp-blocks',
                'wp-components',
                'wp-editor'
            ],
            '1.0.0'
        );

        wp_register_style(
            'fiftyonedegrees-conditional-group-block',
            plugins_url('../conditional-group-block/src/editor.css', __FILE__),
            [],
            '1.0.0'
        );
            
        register_block_type(
            'fiftyonedegrees/conditional-group-block',
            [
                'editor_script' => 'fiftyonedegrees-conditional-group-block',
                'style'         => 'fiftyonedegrees-conditional-group-block',
            ]
        );
        
        // Add list of properties to select field in editor interface
        $propertySelect = [
            [
                "label" => "Property", 
                "value" => ""
            ]
        ];
        // The list comes from the stored pipeline, as no admin request is
        // processed.
        $storedProperties = Pipeline::stored_engine_properties();
        if ($storedProperties) {
            foreach ($storedProperties as $dataKey => $engineProperties) {
                foreach ($engineProperties as $property) {
                    $propertySelect[] = array(
                        "label" => strtolower(
                            $property["name"] . " (" . $dataKey . ")"),
                        "value" => strtolower(
                            $dataKey . "|" . $property["name"])
                    );
                }
            }

            wp_localize_script(
                "fiftyonedegrees-conditional-group-block",
                'fiftyoneProperties',
                $propertySelect);
        }
    }
    
    /**
     * Handles conditional blocks.
     * Compares the target property value set in the block with the actual
     * property value from the flow data for the requesting device using the
     * operator specified in the block. If the result is true then the block
     * is rendered, otherwise not.
     * 
     * @param string $block_content content of the block to potentially be
     * displayed
     * @param object $block the block itself, containing the options used to
     * determine whether to display the content
     * @return string|null either the value of $block_content if the condition
     * is met, otherwise null
     */
    function fiftyonedegrees_render_block($block_content, $block) {

        if ('fiftyonedegrees/conditional-group-block' === $block['blockName']) {

            if(isset($block["attrs"]["property"]) &&
                !empty($block["attrs"]["property"]) &&
                isset($block["attrs"]["operator"]) &&
                !empty($block["attrs"]["operator"]) &&
                isset($block["attrs"]["value"]) &&
                !empty($block["attrs"]["value"])){

                $property = $block["attrs"]["property"];

                // Split property and engine by pipe
                $engineDataKey = explode("|", $property)[0];
                $propertyName = explode("|", $property)[1];

                // Get property value
                $value = Pipeline::get($engineDataKey, $propertyName);

                // JSON encode to string if not a string already
                if (!is_string($value)) {

                    $value = json_encode($value);
                }

                $compareValue = $block["attrs"]["value"];

                if (empty($compareValue)) {
                    return null;       
                }

                $operator = $block["attrs"]["operator"];

                // Default to not show and then overwrite based on
                // operator rules
                $show = false;

                switch ($operator) {
                    case "is":
                        $show = $value === $compareValue;
                        break;
                    case "not":
                        $show = $value !== $compareValue;
                        break;
                    case "contains":
                        $show = strpos($value, $compareValue) !== false;
                        break;
                }
                
                if (!$show) {
                    return null;
                }

            } else {
                return null;
            }

        }

        return $block_content;
    }

    public function delete_pipeline_options() {
        delete_option(Options::RESOURCE_KEY);
        delete_option(Options::LICENSE_KEY);
        delete_option(Options::PIPELINE);
        delete_option(Options::PIPELINE_ENABLE);
        delete_option(Options::SESSION_INVALIDATED);
        delete_option(Options::PIPELINE_VALIDATION_ERROR);
    }

    public function delete_pmp_options() {
        delete_option(Options::PMP_ENABLE);
        delete_option(Options::PMP_TCF_VENDOR_STRING);
        delete_option(Options::PMP_ALT_LABEL);
        delete_option(Options::PMP_ALT_URL);
        delete_option(Options::PMP_BRAND_NAME);
        delete_option(Options::PMP_BRAND_LOGO_URL);
        delete_option(Options::PMP_BRAND_TERMS_URL);
        delete_option(Options::PMP_SHOW_STANDARD);
    }
}
?>
