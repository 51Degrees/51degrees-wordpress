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

/**
 * Works with the WP Consent API plugin. The plugin declares that it uses the
 * API, and registers each cookie it or its page scripts set, in the API's
 * category for it, so a consent banner can list them. Without the API
 * installed, none of this runs.
 *
 * Human Confidence, the 51Did and device detection are functional. The PMP
 * choice is functional. Google Analytics is statistics, and the page loads
 * it only with consent for statistics, see Fiftyonedegrees_Tracking_Gtag.
 */
class FiftyOneDegreesConsentApi {

    /**
     * The name the plugin gives as the service that sets each cookie.
     */
    const SERVICE = '51Degrees';

    /**
     * The cookies the 51Degrees page script writes to carry the results it
     * measures in the browser to the next request. They hold device
     * detection results and end with the browser session.
     */
    const PAGE_SCRIPT_COOKIES = [
        '51D_GetHighEntropyValues',
        '51D_HasWebDriver',
        '51D_IsVisible',
        '51D_ThirdPartyCookiesEnabled',
    ];

    /**
     * Declares that the plugin uses the WP Consent API, and registers its
     * cookies once the API has loaded.
     *
     * @param string $plugin the plugin's basename
     * @return void
     */
    public static function setup(string $plugin) {
        add_filter("wp_consent_api_registered_{$plugin}", '__return_true');
        add_action('plugins_loaded', [__CLASS__, 'register_cookies']);
    }

    /**
     * Registers each cookie the plugin's current settings set, in its
     * category. Does nothing where the WP Consent API isn't installed.
     *
     * @return void
     */
    public static function register_cookies() {
        if (!function_exists('wp_add_cookie_info')) {
            return;
        }
        foreach (self::cookies() as $cookie) {
            wp_add_cookie_info(
                $cookie['name'],
                $cookie['service'],
                $cookie['category'],
                $cookie['expires'],
                $cookie['function']);
        }
    }

    /**
     * The cookies the plugin's current settings set, each with its name,
     * service, category, lifetime and what it is for.
     *
     * @return array[]
     */
    public static function cookies() {
        $session = __('Session', 'fiftyonedegrees');
        $days400 = __('400 days', 'fiftyonedegrees');
        $cookies = [];

        if (Pipeline::human_confidence_enabled()) {
            $cookies[] = self::cookie(
                FiftyOneDegreesSessionCookie::NAME,
                self::SERVICE,
                'functional',
                $session,
                __('Keeps the visitor\'s 51Did and Human Confidence for the browser session.', 'fiftyonedegrees'));
        }

        if (get_option(Options::PIPELINE_ENABLE, 'on') !== 'off' &&
            !empty(get_option(Options::RESOURCE_KEY))) {
            foreach (self::PAGE_SCRIPT_COOKIES as $name) {
                $cookies[] = self::cookie(
                    $name,
                    self::SERVICE,
                    'functional',
                    $session,
                    __('Device detection. Carries a result the page measured to the next request.', 'fiftyonedegrees'));
            }
        }

        if (get_option(Options::PMP_ENABLE, 'off') === 'on') {
            $cookies[] = self::cookie(
                '__mtm_pref',
                self::SERVICE,
                'functional',
                $days400,
                __('Keeps the visitor\'s choice in the 51Degrees preference prompt.', 'fiftyonedegrees'));
            $cookies[] = self::cookie(
                '__51d_pmp_share',
                self::SERVICE,
                'functional',
                $days400,
                __('Keeps whether the visitor\'s choice in the 51Degrees preference prompt is shared with other sites.', 'fiftyonedegrees'));
        }

        $measurement_id = (string) get_option(Options::GA_MEASUREMENT_ID);
        if ($measurement_id !== '' && !empty(get_option(Options::GA_JS))) {
            $cookies[] = self::cookie(
                '_ga',
                'Google Analytics',
                'statistics',
                $days400,
                __('Google Analytics. Tells visitors apart.', 'fiftyonedegrees'));
            $cookies[] = self::cookie(
                '_ga_' . preg_replace('/^G-/', '', $measurement_id),
                'Google Analytics',
                'statistics',
                $days400,
                __('Google Analytics. Keeps the state of the visit.', 'fiftyonedegrees'));
        }

        return $cookies;
    }

    /**
     * One cookie's registration.
     *
     * @return array
     */
    private static function cookie($name, $service, $category, $expires, $function) {
        return [
            'name' => $name,
            'service' => $service,
            'category' => $category,
            'expires' => $expires,
            'function' => $function,
        ];
    }
}
