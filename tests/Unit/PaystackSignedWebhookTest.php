<?php

declare(strict_types=1);

namespace Glueful\Extensions\Payvia\Tests\Unit;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Bootstrap\ConfigurationLoader;
use Glueful\Extensions\Payvia\Gateways\PaystackGateway;
use Glueful\Http\Client;
use PHPUnit\Framework\TestCase;

/**
 * Paystack now signs webhooks with `Paystack-Signature: t=<unix>,v1=<key id>:<hex>`, an
 * HMAC-SHA512 of `t . "." . rawBody` keyed with the `whsec_` signing secret, inside a 300-second
 * window. Payvia only checked the legacy `X-Paystack-Signature`, keyed with whatever
 * `webhook_secret`/`secret_key` held -- including a restricted `rk_` key, which Paystack never
 * signs with, so every event failed.
 */
final class PaystackSignedWebhookTest extends TestCase
{
    private const SIGNING_SECRET = 'whsec_test_5f1d2c3b4a';
    private const SECRET_KEY = 'sk_test_0123456789';
    private const BODY = '{"event":"charge.success","data":{"reference":"R1","amount":150}}';

    private function gateway(?string $webhookSecret, ?string $secretKey): PaystackGateway
    {
        $base = sys_get_temp_dir() . '/payvia-paystack-signed-' . uniqid('', true);
        @mkdir($base . '/config', 0777, true);
        file_put_contents($base . '/config/payvia.php', "<?php\nreturn " . var_export([
            'gateways' => [
                'paystack' => [
                    'webhook_secret' => $webhookSecret,
                    'secret_key' => $secretKey,
                ],
            ],
        ], true) . ";\n");
        $context = new ApplicationContext($base, 'testing');
        $context->setConfigLoader(new ConfigurationLoader($base, 'testing', $base . '/config'));

        return new PaystackGateway($this->createMock(Client::class), $context);
    }

    private function signed(string $body, int $t, string $secret = self::SIGNING_SECRET): string
    {
        return hash_hmac('sha512', $t . '.' . $body, $secret);
    }

    public function testAValidV1SignatureIsAccepted(): void
    {
        $t = time();
        $header = "t={$t},v1=whk_abc:" . $this->signed(self::BODY, $t);

        self::assertTrue(
            $this->gateway(self::SIGNING_SECRET, self::SECRET_KEY)
                ->verifyWebhookSignature(self::BODY, ['Paystack-Signature' => $header])
        );
    }

    public function testAnInvalidV1SignatureIsRejected(): void
    {
        $t = time();
        $header = "t={$t},v1=whk_abc:" . $this->signed(self::BODY, $t, 'whsec_someone_else');

        self::assertFalse(
            $this->gateway(self::SIGNING_SECRET, self::SECRET_KEY)
                ->verifyWebhookSignature(self::BODY, ['paystack-signature' => $header])
        );
    }

    public function testAnyMatchingV1AmongSeveralIsAccepted(): void
    {
        // A rotation overlap: one signature per secret, the current one second.
        $t = time();
        $header = "t={$t},v1=whk_old:" . $this->signed(self::BODY, $t, 'whsec_retired')
            . ",v1=whk_new:" . $this->signed(self::BODY, $t);

        self::assertTrue(
            $this->gateway(self::SIGNING_SECRET, self::SECRET_KEY)
                ->verifyWebhookSignature(self::BODY, ['paystack-signature' => $header])
        );
    }

    /** @dataProvider outsideTheWindow */
    public function testATimestampOutsideTheWindowIsRejected(int $offset): void
    {
        $t = time() + $offset;
        $header = "t={$t},v1=whk_abc:" . $this->signed(self::BODY, $t);

        self::assertFalse(
            $this->gateway(self::SIGNING_SECRET, self::SECRET_KEY)
                ->verifyWebhookSignature(self::BODY, ['paystack-signature' => $header])
        );
    }

    /** @return array<string, array{int}> */
    public static function outsideTheWindow(): array
    {
        return ['stale' => [-301], 'from the future' => [301]];
    }

    public function testAReEncodedBodyFailsTheSignature(): void
    {
        $t = time();
        $header = "t={$t},v1=whk_abc:" . $this->signed(self::BODY, $t);
        // What a framework that parses and re-serializes JSON would hand over.
        $reEncoded = json_encode(json_decode(self::BODY, true), JSON_PRETTY_PRINT);

        self::assertFalse(
            $this->gateway(self::SIGNING_SECRET, self::SECRET_KEY)
                ->verifyWebhookSignature((string) $reEncoded, ['paystack-signature' => $header])
        );
    }

    public function testATwiceStampedHeaderIsRejected(): void
    {
        $t = time();
        $header = "t={$t},t=" . ($t - 1000) . ",v1=whk_abc:" . $this->signed(self::BODY, $t);

        self::assertFalse(
            $this->gateway(self::SIGNING_SECRET, self::SECRET_KEY)
                ->verifyWebhookSignature(self::BODY, ['paystack-signature' => $header])
        );
    }

    public function testAFailedSignedHeaderDoesNotFallBackToTheLegacyOne(): void
    {
        // A replayed old event: its stale `t` fails, and a valid legacy signature (which carries
        // no timestamp) must not rescue it.
        $t = time() - 3600;
        $headers = [
            'paystack-signature' => "t={$t},v1=whk_abc:" . $this->signed(self::BODY, $t),
            'x-paystack-signature' => hash_hmac('sha512', self::BODY, self::SECRET_KEY),
        ];

        self::assertFalse(
            $this->gateway(self::SIGNING_SECRET, self::SECRET_KEY)->verifyWebhookSignature(self::BODY, $headers)
        );
    }

    public function testTheLegacyHeaderIsStillAcceptedWithoutASigningSecret(): void
    {
        $t = time();
        $headers = [
            // Present, but there is no whsec_ secret to check it with.
            'paystack-signature' => "t={$t},v1=whk_abc:" . $this->signed(self::BODY, $t),
            'x-paystack-signature' => hash_hmac('sha512', self::BODY, self::SECRET_KEY),
        ];

        self::assertTrue(
            $this->gateway(self::SECRET_KEY, self::SECRET_KEY)->verifyWebhookSignature(self::BODY, $headers)
        );
    }

    public function testAnEventWithOnlyTheLegacyHeaderIsCheckedWithTheSecretKey(): void
    {
        // The signing secret is configured, but this event predates it (or comes from the other
        // mode): the legacy header is checked with the API secret key.
        $headers = ['x-paystack-signature' => hash_hmac('sha512', self::BODY, self::SECRET_KEY)];

        self::assertTrue(
            $this->gateway(self::SIGNING_SECRET, self::SECRET_KEY)->verifyWebhookSignature(self::BODY, $headers)
        );
    }

    public function testARestrictedKeyIsNeverUsedAsTheLegacyWebhookKey(): void
    {
        // Paystack never signs with an rk_ key. Using one could only ever fail -- or, here,
        // accept a signature nobody at Paystack produced.
        $restricted = 'rk_test_restricted';
        $headers = ['x-paystack-signature' => hash_hmac('sha512', self::BODY, $restricted)];

        self::assertFalse($this->gateway($restricted, $restricted)->verifyWebhookSignature(self::BODY, $headers));
        self::assertFalse($this->gateway(null, $restricted)->verifyWebhookSignature(self::BODY, $headers));
    }
}
