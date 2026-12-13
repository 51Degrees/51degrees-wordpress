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
 * The one cookie the plugin sets for a visitor, 51D_SessionId. It holds the
 * browser session's random ID, the visitor's 51Did and the HumanConfidence
 * redeemed for it with the time it was kept, in the layout the 51Degrees
 * website uses. The value is encrypted with AES-256-GCM under a key derived
 * from the site's salts, so only the site's servers can read or change it.
 * It is HttpOnly, Secure, SameSite Lax, for the whole site, and ends with
 * the browser session.
 *
 * The value is base64url of the version byte, which is also the associated
 * data, a 12 byte nonce, the ciphertext and a 16 byte tag. The plaintext is
 * the session's ID (16 bytes), the 51Did's length (1 byte, 0 for none) and
 * its bytes, the HumanConfidence code (1 byte) and when it was kept (8
 * bytes, big-endian Unix seconds). Every write uses a new nonce. A value
 * that does not open is treated as no cookie, and reading never throws.
 */
class FiftyOneDegreesSessionCookie
{
    /** The cookie's name. */
    const NAME = '51D_SessionId';

    /** The version of the layout, which is also authenticated. */
    const VERSION = 2;

    /** The most bytes of 51Did held. */
    const MAX_DID_BYTES = 187;

    /** The longest value read, in characters. */
    const MAX_VALUE_CHARACTERS = 400;

    /** The HumanConfidence values, in the order of their codes. */
    const VALUES = ['High', 'Medium', 'Low'];

    /** The sources a HumanConfidence code can hold. */
    const ACTIVE = 'Active';
    const PASSIVE = 'Passive';

    // Names what the key is for, so the salts are never the key itself.
    const KEY_PURPOSE = '51Degrees WordPress plugin session cookie';

    const CIPHER = 'aes-256-gcm';
    const KEY_BYTES = 32;
    const NONCE_BYTES = 12;
    const TAG_BYTES = 16;
    const ID_BYTES = 16;
    const TIME_BYTES = 8;

    // The ID, the 51Did's length, the HumanConfidence and the time.
    const FIXED_PLAIN_BYTES = self::ID_BYTES + 1 + 1 + self::TIME_BYTES;

    // The bits of the HumanConfidence code that say its source, and those
    // that hold the value.
    const ACTIVE_BIT = 0x80;
    const PASSIVE_BIT = 0x40;
    const VALUE_BITS = 0x3F;

    /**
     * The key, derived with HKDF-SHA256 from wp_salt(), which every server
     * of a site shares through wp-config.php, or through the options table
     * where wp-config.php still holds the default phrases.
     *
     * @return string 32 bytes
     */
    public static function key()
    {
        return hash_hkdf('sha256', (string) wp_salt(), self::KEY_BYTES,
            self::KEY_PURPOSE);
    }

    /**
     * The value for the state given, or null when its 51Did is longer than
     * the cookie holds.
     *
     * @param array $state ['id' => 16 bytes, 'did' => bytes or null,
     *   'code' => HumanConfidence code, 'kept_at' => Unix seconds]
     * @return null|string
     */
    public static function seal(array $state)
    {
        $did = (string) ($state['did'] ?? '');
        if (strlen($did) > self::MAX_DID_BYTES ||
            strlen((string) $state['id']) !== self::ID_BYTES) {
            return null;
        }
        $plain = $state['id'] . chr(strlen($did)) . $did .
            chr((int) $state['code']) . pack('J', (int) $state['kept_at']);
        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, self::key(),
            OPENSSL_RAW_DATA, $nonce, $tag, chr(self::VERSION),
            self::TAG_BYTES);
        if ($cipher === false) {
            return null;
        }
        return rtrim(strtr(base64_encode(
            chr(self::VERSION) . $nonce . $cipher . $tag), '+/', '-_'), '=');
    }

    /**
     * The state a value holds, or null when it does not open, being
     * changed, cut short, sealed with other salts, of another version, too
     * long or not of the layout.
     *
     * @param mixed $value
     * @return null|array the state, as seal() takes it
     */
    public static function open($value)
    {
        if (!is_string($value) || $value === '' ||
            strlen($value) > self::MAX_VALUE_CHARACTERS ||
            preg_match('/^[A-Za-z0-9_-]+$/', $value) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);
        if ($bytes === false ||
            strlen($bytes) < 1 + self::NONCE_BYTES + self::FIXED_PLAIN_BYTES +
                self::TAG_BYTES ||
            ord($bytes[0]) !== self::VERSION) {
            return null;
        }
        $cipher = substr($bytes, 1 + self::NONCE_BYTES,
            strlen($bytes) - 1 - self::NONCE_BYTES - self::TAG_BYTES);
        $plain = openssl_decrypt($cipher, self::CIPHER, self::key(),
            OPENSSL_RAW_DATA, substr($bytes, 1, self::NONCE_BYTES),
            substr($bytes, -self::TAG_BYTES), chr(self::VERSION));
        if (!is_string($plain)) {
            return null;
        }
        $didLength = ord($plain[self::ID_BYTES]);
        if ($didLength > self::MAX_DID_BYTES ||
            strlen($plain) !== self::FIXED_PLAIN_BYTES + $didLength) {
            return null;
        }
        $code = ord($plain[self::ID_BYTES + 1 + $didLength]);
        if (!self::is_valid($code)) {
            return null;
        }
        return [
            'id' => substr($plain, 0, self::ID_BYTES),
            'did' => $didLength === 0
                ? null
                : substr($plain, self::ID_BYTES + 1, $didLength),
            'code' => $code,
            'kept_at' => unpack('J',
                substr($plain, self::ID_BYTES + 2 + $didLength))[1],
        ];
    }

    /**
     * The state in the request's cookie, or null.
     *
     * @return null|array
     */
    public static function read()
    {
        return self::open($_COOKIE[self::NAME] ?? null);
    }

    /**
     * Sets the cookie to the state. A later write in the same request
     * replaces an earlier one, so the response sets the cookie once.
     *
     * @param array $state
     * @return bool false, and nothing set, when the state cannot be sealed
     *   or the headers have gone
     */
    public static function write(array $state)
    {
        $value = self::seal($state);
        if ($value === null) {
            return false;
        }
        return self::send($value);
    }

    /**
     * Sends the Set-Cookie header for the value, in place of one sent
     * earlier in the request.
     *
     * @param string $value
     * @return bool
     */
    public static function send($value)
    {
        if (headers_sent()) {
            return false;
        }
        $others = [];
        $replaced = false;
        foreach (headers_list() as $header) {
            if (stripos($header, 'Set-Cookie:') !== 0) {
                continue;
            }
            if (strpos(ltrim(substr($header, 11)), self::NAME . '=') === 0) {
                $replaced = true;
            } else {
                $others[] = $header;
            }
        }
        if ($replaced) {
            header_remove('Set-Cookie');
            foreach ($others as $header) {
                header($header, false);
            }
        }
        return setcookie(self::NAME, $value, [
            'expires' => 0,
            'path' => '/',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * The HumanConfidence code for a value and its source, 0 when the value
     * is not High, Medium or Low. The low bits hold one more than the
     * value's index, and the top two say whether the source was Active or
     * Passive, neither when it is not known.
     *
     * @param mixed $value
     * @param mixed $source
     * @return int
     */
    public static function code($value, $source = null)
    {
        $index = self::index($value);
        if ($index === null) {
            return 0;
        }
        $bits = 0;
        if (is_string($source) && strcasecmp($source, self::ACTIVE) === 0) {
            $bits = self::ACTIVE_BIT;
        } elseif (is_string($source) &&
            strcasecmp($source, self::PASSIVE) === 0) {
            $bits = self::PASSIVE_BIT;
        }
        return ($index + 1) | $bits;
    }

    /**
     * The value a HumanConfidence code holds, or null.
     *
     * @param int $code
     * @return null|string
     */
    public static function value($code)
    {
        return self::is_valid($code) && ($code & self::VALUE_BITS) > 0
            ? self::VALUES[($code & self::VALUE_BITS) - 1]
            : null;
    }

    /**
     * The source a HumanConfidence code holds, Active or Passive, or null.
     *
     * @param int $code
     * @return null|string
     */
    public static function source($code)
    {
        if (self::value($code) === null) {
            return null;
        }
        if ($code & self::ACTIVE_BIT) {
            return self::ACTIVE;
        }
        return ($code & self::PASSIVE_BIT) ? self::PASSIVE : null;
    }

    /**
     * True for 0, and for a code that holds a value and at most one source.
     *
     * @param int $code
     * @return bool
     */
    public static function is_valid($code)
    {
        if ($code === 0) {
            return true;
        }
        $index = $code & self::VALUE_BITS;
        return $index >= 1 && $index <= count(self::VALUES) &&
            ($code & (self::ACTIVE_BIT | self::PASSIVE_BIT)) !==
                (self::ACTIVE_BIT | self::PASSIVE_BIT);
    }

    /**
     * The bytes of a 51Did in either base64 alphabet, or null when it is
     * not base64 or has more bytes than the cookie holds.
     *
     * @param mixed $did
     * @return null|string
     */
    public static function did_bytes($did)
    {
        if (!is_string($did) || trim($did) === '') {
            return null;
        }
        $bytes = base64_decode(strtr(trim($did), '-_', '+/'), true);
        return $bytes === false || $bytes === '' ||
            strlen($bytes) > self::MAX_DID_BYTES
            ? null
            : $bytes;
    }

    private static function index($value)
    {
        if (!is_string($value)) {
            return null;
        }
        foreach (self::VALUES as $index => $known) {
            if (strcasecmp($known, $value) === 0) {
                return $index;
            }
        }
        return null;
    }
}
