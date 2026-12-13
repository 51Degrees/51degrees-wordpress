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

use fiftyone\pipeline\did\FodId;

require_once __DIR__ . '/session-cookie.php';

/**
 * The one place the plugin reads the visitor's session from, being the
 * browser session's ID, the 51Did and the HumanConfidence the session
 * cookie holds. The cookie is read once a request, and a write replaces
 * the answer for the rest of the request.
 */
class FiftyOneDegreesVisitorIdentity
{
    /** How long a HumanConfidence is read after it was kept. */
    const MAX_AGE_SECONDS = 24 * 60 * 60;

    /**
     * How far ahead of the server's clock the time a HumanConfidence was
     * kept may be, to allow for clocks that differ.
     */
    const FUTURE_ALLOWANCE_SECONDS = 5 * 60;

    /** @var null|callable the clock, for tests, giving Unix seconds */
    public static $clock = null;

    /** @var null|array ['state' => state or null] for this request */
    private static $answer = null;

    /** Forgets the request's answer, for a new request in tests. */
    public static function reset()
    {
        self::$answer = null;
    }

    /** @return int the time now in Unix seconds */
    public static function now()
    {
        return self::$clock === null ? time() : (int) (self::$clock)();
    }

    /**
     * The state the session holds, or null where there is none.
     *
     * @return null|array
     */
    public static function state()
    {
        if (self::$answer === null) {
            self::$answer = ['state' => FiftyOneDegreesSessionCookie::read()];
        }
        return self::$answer['state'];
    }

    /** @return bool true when the session holds a 51Did */
    public static function has_did()
    {
        $state = self::state();
        return $state !== null && $state['did'] !== null;
    }

    /**
     * High, Medium or Low, as the cloud redeemed it for the session's
     * 51Did within the last 24 hours, with five minutes allowed for a clock
     * that is ahead, or null.
     *
     * @return null|string
     */
    public static function human_confidence()
    {
        $state = self::state();
        if ($state === null || $state['did'] === null ||
            $state['code'] === 0) {
            return null;
        }
        $age = self::now() - $state['kept_at'];
        if ($age > self::MAX_AGE_SECONDS ||
            $age < -self::FUTURE_ALLOWANCE_SECONDS) {
            return null;
        }
        return FiftyOneDegreesSessionCookie::value($state['code']);
    }

    /**
     * Active or Passive, as the cloud's redemption gave the source of the
     * HumanConfidence held, or null where none is held.
     *
     * @return null|string
     */
    public static function human_confidence_source()
    {
        return self::human_confidence() === null
            ? null
            : FiftyOneDegreesSessionCookie::source(self::state()['code']);
    }

    /**
     * Gives a request with no session a new one, with a random ID, and
     * sets the cookie.
     *
     * @return bool true when the request has a session
     */
    public static function ensure()
    {
        if (self::state() !== null) {
            return true;
        }
        return self::keep([
            'id' => random_bytes(FiftyOneDegreesSessionCookie::ID_BYTES),
            'did' => null,
            'code' => 0,
            'kept_at' => 0,
        ]);
    }

    /**
     * Keeps a 51Did whose signature has verified, making the session when
     * there is none. A 51Did with another MatchKey than the one held clears
     * the HumanConfidence held.
     *
     * @param FodId $did the 51Did
     * @param string $bytes its bytes, as the cloud issued it
     * @return bool false, and nothing kept, for a 51Did the cookie cannot
     *   hold or when the cookie cannot be set
     */
    public static function keep_did(FodId $did, $bytes)
    {
        if (!is_string($bytes) || $bytes === '' ||
            strlen($bytes) > FiftyOneDegreesSessionCookie::MAX_DID_BYTES ||
            !self::ensure()) {
            return false;
        }
        $state = self::state();
        $held = $state['did'] === null
            ? null
            : FodId::tryFromByteArray($state['did']);
        $same = $held !== null && $held->ok &&
            hash_equals($held->fodId->getMatchKey(), $did->getMatchKey());
        $state['did'] = $bytes;
        if (!$same) {
            $state['code'] = 0;
            $state['kept_at'] = 0;
        }
        return self::keep($state);
    }

    /**
     * Keeps a redeemed HumanConfidence and its source for the 51Did the
     * session holds, with the time now.
     *
     * @param mixed $value High, Medium or Low
     * @param mixed $source Passive or Active
     * @return bool false, and nothing kept, when no 51Did is held or the
     *   value is not one that was redeemed
     */
    public static function keep_human_confidence($value, $source)
    {
        $code = FiftyOneDegreesSessionCookie::code($value, $source);
        if (!self::has_did() || $code === 0 ||
            FiftyOneDegreesSessionCookie::source($code) === null) {
            return false;
        }
        $state = self::state();
        $state['code'] = $code;
        $state['kept_at'] = self::now();
        return self::keep($state);
    }

    private static function keep(array $state)
    {
        if (!FiftyOneDegreesSessionCookie::write($state)) {
            return false;
        }
        self::$answer = ['state' => $state];
        return true;
    }
}
