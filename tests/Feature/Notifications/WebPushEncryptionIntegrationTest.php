<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Models\Member;
use App\Notifications\Push\WebPushNudge;
use App\Providers\WebPushServiceProvider;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Minishlink\WebPush\VAPID;
use OpenSSLAsymmetricKey;
use Tests\TestCase;

/**
 * FakeWebPush stands in for the transport everywhere else and never signs or encrypts, so this is the only
 * send through the transport the app's provider builds from config. A Guzzle MockHandler answers it, so
 * real signing and encryption run with no network.
 */
class WebPushEncryptionIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const SUBJECT = 'https://sns.example.com';

    private const ENDPOINT = 'https://push.example.com/real-device';

    /** DER prefix of a P-256 SubjectPublicKeyInfo, followed by the 65-byte uncompressed point. */
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /**
     * Verified and decrypted with openssl rather than with the JWT library's verifier, so a dependency
     * that breaks both sides the same way still fails (RFC 8292, RFC 8291).
     */
    public function test_the_sent_request_is_signed_by_the_site_key_and_decrypts_with_the_subscriber_key(): void
    {
        $vapid = VAPID::createVapidKeys();
        $mock = $this->realTransport($vapid);

        $subscriber = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $subscriber);
        $ec = openssl_pkey_get_details($subscriber)['ec'];
        $subscriberPoint = "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
        $authSecret = random_bytes(16);

        $member = Member::factory()->create();
        $member->updatePushSubscription(self::ENDPOINT, self::base64Url($subscriberPoint), self::base64Url($authSecret), 'aes128gcm');

        $nudge = new WebPushNudge(['kind' => 'direct_message_received'], null);
        $expectedPayload = json_encode($nudge->toWebPush($member)->toArray(), JSON_THROW_ON_ERROR);
        $member->notify($nudge);

        $request = $mock->getLastRequest();
        $this->assertNotNull($request);

        $this->assertSame(1, preg_match('/^vapid t=([^,]+), k=(.+)$/', $request->getHeaderLine('Authorization'), $vapidHeader));
        [, $jwt, $signingKey] = $vapidHeader;
        $this->assertSame($vapid['publicKey'], $signingKey);

        [$header, $claims, $signature] = explode('.', $jwt);
        $this->assertSame('ES256', json_decode(self::unBase64Url($header), true)['alg']);
        $claimSet = json_decode(self::unBase64Url($claims), true);
        $this->assertSame('https://push.example.com', $claimSet['aud']);
        $this->assertSame(self::SUBJECT, $claimSet['sub']);
        $this->assertGreaterThan(time(), $claimSet['exp']);
        $this->assertLessThanOrEqual(time() + 86400, $claimSet['exp']);
        $this->assertSame(1, openssl_verify(
            "{$header}.{$claims}",
            self::joseToDer(self::unBase64Url($signature)),
            self::p256PublicKey(self::unBase64Url($vapid['publicKey'])),
            OPENSSL_ALGO_SHA256,
        ));

        $this->assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
        $this->assertSame($expectedPayload, self::decryptAes128gcm((string) $request->getBody(), $subscriber, $subscriberPoint, $authSecret));
    }

    /**
     * Re-registered after the config is set because the package binding closes over the config it read
     * at boot.
     *
     * @param  array{publicKey: string, privateKey: string}  $vapid
     */
    private function realTransport(array $vapid): MockHandler
    {
        $mock = new MockHandler([new Response(201)]);
        config([
            'webpush.vapid.subject' => self::SUBJECT,
            'webpush.vapid.public_key' => $vapid['publicKey'],
            'webpush.vapid.private_key' => $vapid['privateKey'],
            'webpush.client_options' => ['handler' => HandlerStack::create($mock)],
        ]);
        $this->app->register(new WebPushServiceProvider($this->app), true);

        return $mock;
    }

    /** A single-record aes128gcm body (RFC 8188) keyed as RFC 8291 section 3.4 derives it. */
    private static function decryptAes128gcm(string $body, OpenSSLAsymmetricKey $subscriber, string $subscriberPoint, string $authSecret): string
    {
        $salt = substr($body, 0, 16);
        $recordSize = unpack('N', substr($body, 16, 4))[1];
        $keyIdLength = ord($body[20]);
        self::assertSame(65, $keyIdLength);
        $senderPoint = substr($body, 21, $keyIdLength);
        $record = substr($body, 21 + $keyIdLength);
        self::assertLessThanOrEqual($recordSize, strlen($record), 'the body is more than one record');

        $sharedSecret = openssl_pkey_derive(self::p256PublicKey($senderPoint), $subscriber);
        self::assertIsString($sharedSecret);
        $ikm = hash_hmac('sha256', "WebPush: info\0{$subscriberPoint}{$senderPoint}\x01", hash_hmac('sha256', $sharedSecret, $authSecret, true), true);
        $prk = hash_hmac('sha256', $ikm, $salt, true);
        $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
        $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);

        $plaintext = openssl_decrypt(substr($record, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($record, -16));
        self::assertIsString($plaintext, 'the body does not decrypt with the subscriber key');

        // The last record ends with the 0x02 delimiter and then zero padding.
        $unpadded = rtrim($plaintext, "\0");
        self::assertSame("\x02", substr($unpadded, -1));

        return substr($unpadded, 0, -1);
    }

    private static function p256PublicKey(string $point): OpenSSLAsymmetricKey
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode(hex2bin(self::P256_SPKI_PREFIX).$point), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        self::assertInstanceOf(OpenSSLAsymmetricKey::class, $key);

        return $key;
    }

    /** JWS carries an ES256 signature as r || s (RFC 7518 section 3.4); openssl wants an ASN.1 SEQUENCE. */
    private static function joseToDer(string $signature): string
    {
        self::assertSame(64, strlen($signature));
        $integer = static function (string $bytes): string {
            $bytes = ltrim($bytes, "\0");
            $bytes = $bytes === '' || (ord($bytes[0]) & 0x80) !== 0 ? "\0".$bytes : $bytes;

            return "\x02".chr(strlen($bytes)).$bytes;
        };
        $sequence = $integer(substr($signature, 0, 32)).$integer(substr($signature, 32));

        return "\x30".chr(strlen($sequence)).$sequence;
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function unBase64Url(string $encoded): string
    {
        return base64_decode(strtr($encoded, '-_', '+/'), true) ?: '';
    }
}
