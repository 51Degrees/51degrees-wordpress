=== 51Degrees ===

Contributors: 51Degrees
Donate link: https://51degrees.com/?utm_source=github&utm_medium=readme&utm_campaign=51degrees-wordpress&utm_content=readme.txt&utm_term=51degrees
Tags: 51degrees, device detection, location, Google Analytics, device, detect, device type, smartphone, tablet, desktop, mobile, optimize, detection, customizable, personalized, tailored, targeting, responsive, mobile website, mobile friendly, user experience, ecommerce, OpenStreetMap, Digital element, Geolocation
Requires at least: 4.7
Tested up to: 7.0
Requires PHP: 8.2
Stable tag: 0.0.0
License: EUPL

The best plugin for WordPress to send Device properties as Custom Dimensions to Google Analytics to get richer insights of device specifications and capabilities.

== Description ==

Integrating 51Degrees Device Detection with your website will allow you to make informed decisions about what content a user engages with and how it is displayed. Combining the information learned from your analytics data with real-time enhanced device data on your website will empower you to produce a page built for that specific device’s needs. Taking this one step further, you have an additional 280+ device properties available to enhance your user's user experience. The possibilities are endless as to what you can do with the information - it’s remarkably powerful.

This plugin makes use of the 51Degrees Pipeline API to deliver various data intelligence [services](https://51degrees.com/services?utm_source=github&utm_medium=readme&utm_campaign=51degrees-wordpress&utm_content=readme.txt&utm_term=description). You can also add custom dimensions to your Google Analytics solution which will enhance your analytical data. With 51Degrees you can capture data that Google Analytics doesn't readily collect, such as detailed information on specific device hardware.

== Features ==

## Integration With Google Analytics

51Degrees plugin allows you to add the Device Data Properties as Custom Dimensions to Google Analytics in a seamless and useful manner. The integration is super simple and does not require the help of a developer to set up the integration. Once you integrate Google Analytics in WordPress using 51Degrees, you will be able to fetch the Custom Dimensions in the Google Analytics Custom Reports to get the useful insights.

## Suspicious Activity Detection

Detect and redirect visitors who make too many requests in a short time window. Configure the threshold, time window, and redirect URL from the Suspicious tab in Settings > 51Degrees.

## Dynamic Robots.txt with Crawler Detection

Use 51Degrees device detection to intelligently manage your robots.txt file and control crawler access. The plugin automatically detects crawlers and bad bots, then enforces access policies based on crawler type. Protect your site from unwanted scraping and DDoS attempts while allowing legitimate search engines and analytics crawlers to function normally.

## Human Confidence

HumanConfidence is the confidence that the request came from a device being used by a human who is viewing the page. With a Resource Key that includes HumanConfidence and a License Key valid for Human Confidence, from the [Configurator](https://51degrees.com/configure/?utm_source=github&utm_medium=readme&utm_campaign=51degrees-wordpress&utm_content=readme.txt&utm_term=human-confidence), each visitor gets HumanConfidence (`High`, `Medium` or `Low`) and HumanConfidenceSource (`Passive`, where HumanConfidence comes from the request alone, or `Active`, where the browser ran the 51Degrees browser tests). Enter the License Key on the Setup tab. The plugin sends it only to the 51Degrees cloud, and never puts it in a page. The plugin's PHP keeps the visitor's 51Did and the redeemed values in one cookie, `51D_SessionId`, which holds a random ID for the browser session, the 51Did, HumanConfidence, HumanConfidenceSource and when they were kept. Its value is encrypted under a key derived from the site's salts. It is `HttpOnly`, `Secure` and `SameSite=Lax`, has no expiry, so it ends with the browser session, and is never sent to the 51Degrees cloud. Value replacement, conditional blocks, the JavaScript results and Google Analytics have the values from the next page view on, for 24 hours. Browsers keep a `Secure` cookie only on https and `localhost`, so on a plain http site only the response to the request that redeems the values has them.

Where your site sets a Content Security Policy, it must allow `https://cloud.51degrees.com` and `'unsafe-eval'` in `script-src`, `https://cloud.51degrees.com` in `connect-src`, and `blob:` in `worker-src`. Otherwise HumanConfidenceSource stays `Passive`.

## Preference Management Platform (PMP)

Add a 51Degrees consent popup to your site. Visitors choose Standard, Personalized, or a publisher-defined alternative (e.g. "Remove ads"). PMP keeps the choice in a cookie on your site named `__mtm_pref`, and records in a second cookie, `__51d_pmp_share`, whether the visitor shared the choice across sites. The plugin's own PHP keeps no preference on the server, and the only cookie it sets is `51D_SessionId`, for Human Confidence. Turning PMP on adds a script that sets those two cookies. Configure the brand, the alternative button, and the terms/privacy URL from the `PMP` tab.

Publishers can react to the visitor's choice by overriding a single global callback on their page:

`window.onPMPCompletion = function (preference) { /* preference is 'standard', 'personalized' or 'non-marketing' */ };`

The alternative button stores `non-marketing`, not `standard`.

The plugin ships a no-op default, so the popup works out of the box without any custom JavaScript.

## WP Consent API

The plugin works with the [WP Consent API](https://wordpress.org/plugins/wp-consent-api/). Where the API is installed, the plugin registers each cookie its settings set. `51D_SessionId` (Human Confidence and the 51Did), the 51Degrees page script's `51D_GetHighEntropyValues`, `51D_HasWebDriver`, `51D_IsVisible` and `51D_ThirdPartyCookiesEnabled` (device detection) and PMP's `__mtm_pref` and `__51d_pmp_share` are functional. Google Analytics' `_ga` and `_ga_<measurement ID>` are statistics. Google Analytics waits for consent to statistics. The page loads gtag.js and sends the fod event only once `wp_has_consent('statistics')` is true, and starts Google Analytics on the same page, without a reload, when the visitor allows statistics. With no consent banner plugin the API gives consent, and without the API Google Analytics starts once the page has been read.

## Advanced Features and Developer Info

For advanced feature usage, including in-page value replacement and shortcodes, conditional display based on property values, and access to 51Degrees property data from PHP and JavaScript, see the project [GitHub](https://github.com/51Degrees/51degrees-wordpress/) repository.


## Reporting

Please submit any issues or problems to the [GitHub](https://github.com/51Degrees/51degrees-wordpress/) repository issues page.


== Installation ==

Following way can be used to install 51Degrees WordPress Plugin.

= Installation from within WordPress =

1. Visit `Plugins > Add New`.
2. Search for `51Degrees`.
3. Install and activate the 51Degrees plugin.

For instructions on how to install the plugin manually or by uploading a zip file, please see the plugin [GitHub](https://github.com/51Degrees/51degrees-wordpress/) repository.

= After activation =

1. Visit the new `51Degrees` Settings menu.
2. To start using this plugin, you will need to create a `Resource Key`. This enables access to the data you need via the 51Degrees cloud service. You can create a `Resource Key` for free, using the [configuration page](https://51degrees.com/configure/?utm_source=github&utm_medium=readme&utm_campaign=51degrees-wordpress&utm_content=readme.txt&utm_term=after-activation) to select the properties you want.

For a demo video on how to use our configurator, [click here](https://51degrees.com/documentation/_concepts__configurator.html?utm_source=github&utm_medium=readme&utm_campaign=51degrees-wordpress&utm_content=readme.txt&utm_term=after-activation).

= Integration with Google Analytics (GA4) =

The plugin uses Google Analytics 4. If your property still uses the deprecated Universal Analytics, create a GA4 property and a Web data stream in Google Analytics first; Universal Analytics was retired by Google on 2024-07-01 and is no longer reachable by this plugin.

1. Open the `Google Analytics` tab in `Settings > 51Degrees` and click `Connect Google Analytics`. You will be redirected to Google's consent screen — accept the requested permissions to give the 51Degrees plugin access to your GA4 properties (read + the ability to create Custom Dimensions).
2. On return, select your GA4 property from the `Analytics Account/Property` dropdown. The plugin automatically resolves your property's first Web data stream and stores both the Property ID and the Measurement ID (`G-XXXXXXX`).
3. Check `Send Page View` if you want a default Page View event to fire on each page along with the Custom Dimensions event. Skip this if another plugin already sends page views for the same property — otherwise events will duplicate.
4. Click `Save Changes`. The Custom Dimensions screen appears.
5. Review the mapping. Each 51Degrees property gets a default GA4 parameter name (`<engine>_<property>`) plus a dropdown of Custom Dimensions that already exist on the property — pick the default to auto-create, or pick an existing dimension to map onto it.
6. Click `Enable Google Analytics Tracking`. The plugin creates the missing GA4 Custom Dimensions on the property (up to GA4's per-property cap of 50 in the free tier) and starts emitting the inline gtag snippet on every page render. Custom Dimension values arrive as parameters on the `fod` event.

The OAuth redirect is single-site only in this release. Multisite OAuth support is on the roadmap.


== Screenshots ==

1. Google Analytics - Connect with Google Analytics
2. Google Analytics - Permissions Screen
3. Google Analytics - Access Code & Authenticate
4. Google Analytics - Select Property
5. Google Analytics - Enable Tracking

== Frequently Asked Questions ==

= Is the 51Degrees plugin free? =

The 51Degrees plugin is free and open source. However Our [configuration page](https://51degrees.com/configure/?utm_source=github&utm_medium=readme&utm_campaign=51degrees-wordpress&utm_content=readme.txt&utm_term=is-the-51degrees-plugin-free) contains both FREE and PAID properties. The properties you will need to pay for are shown with a dollar icon. You can buy what you need on our [Pricing page](https://51degrees.com/pricing?utm_source=github&utm_medium=readme&utm_campaign=51degrees-wordpress&utm_content=readme.txt&utm_term=is-the-51degrees-plugin-free).

= What happens if I already use another plugin to integrate Google Analytics? =

You can continue using your existing installed plugins to send Custom Dimensions or view Analytics Data along with the 51Degrees plugin.

= Where should I submit my support request? =

If you're experiencing any issues, use the WordPress.org [support forums](https://wordpress.org/support/plugin/51degrees-optimize-by-device-location/). If you have a technical issue with the plugin where you already have more insight on how to fix it, you can also open an issue on [GitHub](https://github.com/51Degrees/51degrees-wordpress/issues).
