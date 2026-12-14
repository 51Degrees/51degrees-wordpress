<?php
/**
 * Plugin Name: 51Degrees consent test, opt-in
 * Description: For the integration tests. Sets the WP Consent API's consent type to opt-in, as a consent banner plugin set to opt-in does, so a category has consent only once the visitor allows it.
 */

add_filter('wp_get_consent_type', function () {
    return 'optin';
});
