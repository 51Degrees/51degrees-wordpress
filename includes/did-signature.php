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

use fiftyone\pipeline\did\DidClient;
use fiftyone\pipeline\did\FodId;
use fiftyone\pipeline\did\IdType;
use fiftyone\pipeline\did\SignatureCheck;
use fiftyone\pipeline\did\Usage;

require_once __DIR__ . '/cloud-metadata.php';

/**
 * Checks a 51Did the page posts before the session keeps it: it must parse,
 * be a probabilistic 51Did made for non-marketing use, and have a signature
 * that verifies against the 51Degrees signing key in force when it was
 * made. The signing keys are fetched with the Resource Key through the
 * WordPress HTTP API, and each answer is kept for an hour, so a check does
 * not ask the cloud on every post.
 */
class FiftyOneDegreesDidSignature
{
    /** The 51Did was accepted and its signature verified. */
    const VERIFIED = 'Verified';

    /** The 51Did is not one the session keeps, or its signature failed. */
    const REFUSED = 'Refused';

    /** The signature could not be checked, such as in a cloud outage. */
    const UNAVAILABLE = 'Unavailable';

    /** How long an answer from the key endpoint is kept, in seconds. */
    const KEY_LIST_SECONDS = 60 * 60;

    /**
     * The 51Did in the text given, when it is one the session keeps, or
     * null.
     *
     * @param mixed $text
     * @return null|FodId
     */
    public static function parse($text)
    {
        if (!is_string($text) ||
            FiftyOneDegreesSessionCookie::did_bytes($text) === null) {
            return null;
        }
        $result = FodId::tryFromBase64(trim($text));
        if (!$result->ok) {
            return null;
        }
        $did = $result->fodId;
        return $did->getType() === IdType::Probabilistic &&
            $did->getUsage() === Usage::NonMarketing
            ? $did
            : null;
    }

    /**
     * Checks the 51Did's signature.
     *
     * @param FodId $did
     * @param string $resourceKey
     * @return string VERIFIED, REFUSED or UNAVAILABLE
     */
    public static function check(FodId $did, $resourceKey)
    {
        try {
            $client = new DidClient((string) $resourceKey, null,
                FiftyOneDegreesCloudMetadata::get_cloud_api_url(),
                [self::class, 'transport']);
            $check = $client->verifySignatureDetailed($did);
        } catch (\Throwable $e) {
            // The message can repeat the cloud's answer, so only the kind
            // of failure is logged.
            error_log('[51Degrees] A 51Did signature could not be checked (' .
                get_class($e) . ').');
            return self::UNAVAILABLE;
        }
        if ($check === SignatureCheck::Verified) {
            return self::VERIFIED;
        }
        return $check === SignatureCheck::Invalid
            ? self::REFUSED
            : self::UNAVAILABLE;
    }

    /**
     * The DidClient transport, through the WordPress HTTP API. Answers of
     * 200 from the key endpoint are kept for an hour under a hash of the
     * address, which holds the Resource Key.
     *
     * @param string $method
     * @param string $url
     * @param string[] $headers
     * @param string $body
     * @return array{status: int, body: string}
     */
    public static function transport($method, $url, array $headers, $body)
    {
        $cache = 'fiftyonedegrees_did_keys_' . substr(hash('sha256', $url), 0, 32);
        if ($method === 'GET') {
            $kept = get_transient($cache);
            if (is_array($kept) && isset($kept['status'], $kept['body'])) {
                return $kept;
            }
        }
        $named = [];
        foreach ($headers as $header) {
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $named[trim($parts[0])] = trim($parts[1]);
            }
        }
        $response = wp_remote_request($url, [
            'method' => $method,
            'headers' => $named,
            'body' => $body === '' ? null : $body,
            'timeout' => 10,
            'redirection' => 0,
        ]);
        if (is_wp_error($response)) {
            throw new \RuntimeException(
                'The cloud could not be reached for the 51Did signing keys.');
        }
        $answer = [
            'status' => (int) wp_remote_retrieve_response_code($response),
            'body' => (string) wp_remote_retrieve_body($response),
        ];
        if ($method === 'GET' && $answer['status'] === 200) {
            set_transient($cache, $answer, self::KEY_LIST_SECONDS);
        }
        return $answer;
    }
}
