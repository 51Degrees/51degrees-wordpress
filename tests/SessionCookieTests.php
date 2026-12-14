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

require_once(__DIR__ . "/../includes/session-cookie.php");
require_once(__DIR__ . "/../includes/visitor-identity.php");

use Yoast\PHPUnitPolyfills\TestCases\TestCase;
use Brain\Monkey\Functions;
use fiftyone\pipeline\did\FodId;
use SwanCommunity\Owid\Creator;
use SwanCommunity\Owid\Crypto;

/**
 * The session cookie, 51D_SessionId, and the one reader of the session.
 */
class SessionCookieTests extends TestCase {

    const NOW = 1765584000;

    /** @var string the salts wp_salt() gives */
    private $salt = 'the site salts';

    /** @var array the values the cookie was sent with, in order */
    private $sent = [];

    public function set_up() {
        parent::set_up();
        Brain\Monkey\setUp();
        Functions\when('wp_salt')->alias(function () {
            return $this->salt;
        });
        $sent = &$this->sent;
        Patchwork\redefine('FiftyOneDegreesSessionCookie::send',
            function ($value) use (&$sent) {
                $sent[] = $value;
                return true;
            });
        FiftyOneDegreesVisitorIdentity::$clock = function () {
            return self::NOW;
        };
        FiftyOneDegreesVisitorIdentity::reset();
        $_COOKIE = [];
    }

    public function tear_down() {
        $_COOKIE = [];
        FiftyOneDegreesVisitorIdentity::$clock = null;
        FiftyOneDegreesVisitorIdentity::reset();
        Patchwork\undoAll();
        Brain\Monkey\tearDown();
        parent::tear_down();
    }

    /** A probabilistic 51Did made for non-marketing use, signed here. */
    public static function did($matchKey = null, $flags = 0x01) {
        $payload = chr($flags) . "\x00\x00\x00\x07" .
            ($matchKey ?? random_bytes(32));
        return FodId::tryFromBase64(
            (new Creator('test.example', Crypto::new()))
                ->create($payload)->asBase64())->fodId;
    }

    private static function state(array $changes = []) {
        return array_merge([
            'id' => str_repeat("\x11", 16),
            'did' => str_repeat("\x22", 150),
            'code' => FiftyOneDegreesSessionCookie::code('High', 'Active'),
            'kept_at' => self::NOW,
        ], $changes);
    }

    /** A value sealed by hand, for layouts the class never writes. */
    private function sealByHand($version, $plain) {
        $key = hash_hkdf('sha256', $this->salt, 32,
            FiftyOneDegreesSessionCookie::KEY_PURPOSE);
        $nonce = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key,
            OPENSSL_RAW_DATA, $nonce, $tag, chr($version), 16);
        return rtrim(strtr(base64_encode(
            chr($version) . $nonce . $cipher . $tag), '+/', '-_'), '=');
    }

    /** Starts the next request with the cookie last sent. */
    private function nextRequest() {
        $_COOKIE = [FiftyOneDegreesSessionCookie::NAME => end($this->sent)];
        FiftyOneDegreesVisitorIdentity::reset();
    }

    public function testRoundTrip() {
        $state = self::state();

        $value = FiftyOneDegreesSessionCookie::seal($state);

        $this->assertSame($state, FiftyOneDegreesSessionCookie::open($value));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $value);
        $this->assertLessThanOrEqual(400, strlen($value));
    }

    public function testRoundTrip_WithNoDidAndNoHumanConfidence() {
        $state = self::state(['did' => null, 'code' => 0, 'kept_at' => 0]);

        $this->assertSame($state, FiftyOneDegreesSessionCookie::open(
            FiftyOneDegreesSessionCookie::seal($state)));
    }

    public function testLayout_IsVersionNonceCipherAndTag() {
        $bytes = base64_decode(strtr(
            FiftyOneDegreesSessionCookie::seal(self::state()), '-_', '+/'));

        $this->assertSame(2, ord($bytes[0]));
        $this->assertSame(1 + 12 + (16 + 1 + 150 + 1 + 8) + 16,
            strlen($bytes));
    }

    public function testEveryWrite_HasANewNonce() {
        $this->assertNotSame(
            FiftyOneDegreesSessionCookie::seal(self::state()),
            FiftyOneDegreesSessionCookie::seal(self::state()));
    }

    public function testAChangedValue_IsNoCookie() {
        $value = FiftyOneDegreesSessionCookie::seal(self::state());
        $at = intdiv(strlen($value), 2);
        $changed = substr($value, 0, $at) .
            ($value[$at] === 'A' ? 'B' : 'A') . substr($value, $at + 1);

        $this->assertNull(FiftyOneDegreesSessionCookie::open($changed));
    }

    public function testAValueCutShort_IsNoCookie() {
        $value = FiftyOneDegreesSessionCookie::seal(self::state());

        $this->assertNull(FiftyOneDegreesSessionCookie::open(
            substr($value, 0, -4)));
        $this->assertNull(FiftyOneDegreesSessionCookie::open(
            substr($value, 0, 20)));
    }

    public function testAValueFromOtherSalts_IsNoCookie() {
        $value = FiftyOneDegreesSessionCookie::seal(self::state());
        $this->salt = 'another site';

        $this->assertNull(FiftyOneDegreesSessionCookie::open($value));
    }

    public function testAnotherVersion_IsNoCookie() {
        $plain = str_repeat("\x11", 16) . "\x00" . "\x01" . pack('J', self::NOW);

        $this->assertNotNull(FiftyOneDegreesSessionCookie::open(
            $this->sealByHand(2, $plain)));
        $this->assertNull(FiftyOneDegreesSessionCookie::open(
            $this->sealByHand(1, $plain)));
        $this->assertNull(FiftyOneDegreesSessionCookie::open(
            $this->sealByHand(3, $plain)));
    }

    public function testAValueLongerThan400Characters_IsNoCookie() {
        $this->assertNull(FiftyOneDegreesSessionCookie::open(
            str_repeat('A', 401)));
    }

    public function testA51DidLongerThan187Bytes_IsNoCookie() {
        $this->assertNull(FiftyOneDegreesSessionCookie::seal(
            self::state(['did' => str_repeat("\x22", 188)])));

        $plain = str_repeat("\x11", 16) . chr(188) .
            str_repeat("\x22", 188) . "\x01" . pack('J', self::NOW);
        $value = $this->sealByHand(2, $plain);
        $this->assertLessThanOrEqual(400, strlen($value));
        $this->assertNull(FiftyOneDegreesSessionCookie::open($value));
    }

    public function testAnInvalidCode_IsNoCookie() {
        $plain = str_repeat("\x11", 16) . "\x00" . chr(0x80 | 0x40 | 1) .
            pack('J', self::NOW);

        $this->assertNull(FiftyOneDegreesSessionCookie::open(
            $this->sealByHand(2, $plain)));
    }

    public function testNotAString_IsNoCookie() {
        $this->assertNull(FiftyOneDegreesSessionCookie::open(null));
        $this->assertNull(FiftyOneDegreesSessionCookie::open(['a']));
        $this->assertNull(FiftyOneDegreesSessionCookie::open('not base64!'));
    }

    public function testCodes() {
        $this->assertSame(0x81, FiftyOneDegreesSessionCookie::code('High', 'Active'));
        $this->assertSame(0x42, FiftyOneDegreesSessionCookie::code('medium', 'passive'));
        $this->assertSame(3, FiftyOneDegreesSessionCookie::code('Low'));
        $this->assertSame(0, FiftyOneDegreesSessionCookie::code('Unknown', 'Active'));
        $this->assertSame('Low', FiftyOneDegreesSessionCookie::value(0x43));
        $this->assertSame('Passive', FiftyOneDegreesSessionCookie::source(0x43));
        $this->assertSame('Active', FiftyOneDegreesSessionCookie::source(0x81));
        $this->assertNull(FiftyOneDegreesSessionCookie::source(2));
        $this->assertNull(FiftyOneDegreesSessionCookie::value(0));
    }

    public function testTheKey_IsDerivedFromTheSaltsAndIsNotThem() {
        $key = FiftyOneDegreesSessionCookie::key();

        $this->assertSame(32, strlen($key));
        $this->assertSame($key, FiftyOneDegreesSessionCookie::key());
        $this->assertStringNotContainsString($this->salt, $key);
        $this->salt = 'another site';
        $this->assertNotSame($key, FiftyOneDegreesSessionCookie::key());
    }

    public function testReader_GivesTheHumanConfidenceKept() {
        $_COOKIE[FiftyOneDegreesSessionCookie::NAME] =
            FiftyOneDegreesSessionCookie::seal(self::state([
                'code' => FiftyOneDegreesSessionCookie::code('Low', 'Passive'),
            ]));

        $this->assertSame('Low', FiftyOneDegreesVisitorIdentity::human_confidence());
        $this->assertSame('Passive',
            FiftyOneDegreesVisitorIdentity::human_confidence_source());
    }

    public function testReader_NothingOlderThan24Hours() {
        $_COOKIE[FiftyOneDegreesSessionCookie::NAME] =
            FiftyOneDegreesSessionCookie::seal(self::state([
                'kept_at' => self::NOW - 24 * 3600,
            ]));
        $this->assertSame('High', FiftyOneDegreesVisitorIdentity::human_confidence());

        FiftyOneDegreesVisitorIdentity::reset();
        $_COOKIE[FiftyOneDegreesSessionCookie::NAME] =
            FiftyOneDegreesSessionCookie::seal(self::state([
                'kept_at' => self::NOW - 24 * 3600 - 1,
            ]));
        $this->assertNull(FiftyOneDegreesVisitorIdentity::human_confidence());
        $this->assertNull(FiftyOneDegreesVisitorIdentity::human_confidence_source());
    }

    public function testReader_AllowsAClockFiveMinutesAhead() {
        $_COOKIE[FiftyOneDegreesSessionCookie::NAME] =
            FiftyOneDegreesSessionCookie::seal(self::state([
                'kept_at' => self::NOW + 300,
            ]));
        $this->assertSame('High', FiftyOneDegreesVisitorIdentity::human_confidence());

        FiftyOneDegreesVisitorIdentity::reset();
        $_COOKIE[FiftyOneDegreesSessionCookie::NAME] =
            FiftyOneDegreesSessionCookie::seal(self::state([
                'kept_at' => self::NOW + 301,
            ]));
        $this->assertNull(FiftyOneDegreesVisitorIdentity::human_confidence());
    }

    public function testReader_NoHumanConfidenceWithoutA51Did() {
        $_COOKIE[FiftyOneDegreesSessionCookie::NAME] =
            FiftyOneDegreesSessionCookie::seal(self::state(['did' => null]));

        $this->assertNull(FiftyOneDegreesVisitorIdentity::human_confidence());
    }

    public function testReader_AValueThatDoesNotOpenIsNoSession() {
        $_COOKIE[FiftyOneDegreesSessionCookie::NAME] = 'changed';

        $this->assertNull(FiftyOneDegreesVisitorIdentity::state());
        $this->assertNull(FiftyOneDegreesVisitorIdentity::human_confidence());
    }

    public function testEnsure_GivesANewSessionOnceAndKeepsIt() {
        $this->assertTrue(FiftyOneDegreesVisitorIdentity::ensure());
        $this->assertCount(1, $this->sent);
        $id = FiftyOneDegreesVisitorIdentity::state()['id'];
        $this->assertSame(16, strlen($id));

        $this->nextRequest();
        $this->assertTrue(FiftyOneDegreesVisitorIdentity::ensure());

        $this->assertCount(1, $this->sent);
        $this->assertSame($id, FiftyOneDegreesVisitorIdentity::state()['id']);
    }

    public function testKeep_TheDidThenTheHumanConfidence() {
        $did = self::did();

        $this->assertTrue(FiftyOneDegreesVisitorIdentity::keep_did(
            $did, $did->asByteArray()));
        $this->assertTrue(FiftyOneDegreesVisitorIdentity::keep_human_confidence(
            'Medium', 'Active'));
        $this->nextRequest();

        $this->assertTrue(FiftyOneDegreesVisitorIdentity::has_did());
        $this->assertSame($did->asByteArray(),
            FiftyOneDegreesVisitorIdentity::state()['did']);
        $this->assertSame('Medium', FiftyOneDegreesVisitorIdentity::human_confidence());
        $this->assertSame('Active',
            FiftyOneDegreesVisitorIdentity::human_confidence_source());
        $this->assertSame(self::NOW, FiftyOneDegreesVisitorIdentity::state()['kept_at']);
    }

    public function testKeep_NoHumanConfidenceWithoutA51Did() {
        FiftyOneDegreesVisitorIdentity::ensure();

        $this->assertFalse(FiftyOneDegreesVisitorIdentity::keep_human_confidence(
            'High', 'Active'));
        $this->assertNull(FiftyOneDegreesVisitorIdentity::human_confidence());
    }

    public function testKeep_NeverAValueThatWasNotRedeemed() {
        $did = self::did();
        FiftyOneDegreesVisitorIdentity::keep_did($did, $did->asByteArray());

        $this->assertFalse(FiftyOneDegreesVisitorIdentity::keep_human_confidence(
            'Medium', null));
        $this->assertFalse(FiftyOneDegreesVisitorIdentity::keep_human_confidence(
            'Unknown', 'Active'));
        $this->assertNull(FiftyOneDegreesVisitorIdentity::human_confidence());
    }

    public function testKeep_TheSame51DidKeepsTheHumanConfidence() {
        $matchKey = random_bytes(32);
        $first = self::did($matchKey);
        FiftyOneDegreesVisitorIdentity::keep_did($first, $first->asByteArray());
        FiftyOneDegreesVisitorIdentity::keep_human_confidence('High', 'Passive');
        $id = FiftyOneDegreesVisitorIdentity::state()['id'];

        $again = self::did($matchKey);
        $this->assertTrue(FiftyOneDegreesVisitorIdentity::keep_did(
            $again, $again->asByteArray()));

        $this->assertSame('High', FiftyOneDegreesVisitorIdentity::human_confidence());
        $this->assertSame($id, FiftyOneDegreesVisitorIdentity::state()['id']);
    }

    public function testKeep_AnotherMatchKeyClearsTheHumanConfidence() {
        $first = self::did();
        FiftyOneDegreesVisitorIdentity::keep_did($first, $first->asByteArray());
        FiftyOneDegreesVisitorIdentity::keep_human_confidence('High', 'Passive');
        $id = FiftyOneDegreesVisitorIdentity::state()['id'];

        $other = self::did();
        $this->assertTrue(FiftyOneDegreesVisitorIdentity::keep_did(
            $other, $other->asByteArray()));

        $this->assertNull(FiftyOneDegreesVisitorIdentity::human_confidence());
        $this->assertSame(0, FiftyOneDegreesVisitorIdentity::state()['kept_at']);
        $this->assertSame($id, FiftyOneDegreesVisitorIdentity::state()['id']);
    }

    public function testKeep_A51DidTooLongForTheCookieIsRefused() {
        $did = self::did();

        $this->assertFalse(FiftyOneDegreesVisitorIdentity::keep_did(
            $did, str_repeat("\x22", 188)));
        $this->assertSame([], $this->sent);
    }
}
