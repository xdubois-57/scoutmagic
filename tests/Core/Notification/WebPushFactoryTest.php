<?php

declare(strict_types=1);

namespace Tests\Core\Notification;

use Core\Notification\VapidKeyPairFactory;
use Core\Notification\WebPushFactory;
use GuzzleHttp\Client;
use Minishlink\WebPush\WebPush;
use PHPUnit\Framework\TestCase;

/**
 * The Web Push client both entry points build (issue #1490).
 *
 * `public/index.php` bounded the outbound push request and `public/cron.php`
 * did not — and the cron is the only path that really sends. A push service
 * that accepts the connection and then goes silent would have held the pass,
 * its lock and every task already claimed. The delays are now the factory's,
 * so the two entry points cannot disagree about them.
 */
final class WebPushFactoryTest extends TestCase
{
    /** @return array<string, mixed> what a Guzzle client was built with */
    private static function configOf(Client $client): array
    {
        $config = (new \ReflectionProperty(Client::class, 'config'))->getValue($client);
        self::assertIsArray($config);

        return $config;
    }

    public function testTheHttpClientGivesUpOnAConnectionThatDoesNotOpen(): void
    {
        $this->assertSame(5, self::configOf(WebPushFactory::httpClient())['connect_timeout']);
    }

    public function testTheHttpClientGivesUpOnAnEndpointThatNeverAnswers(): void
    {
        $this->assertSame(10, self::configOf(WebPushFactory::httpClient())['timeout']);
    }

    /** The two numbers have names, so a test and a reader can say what they are. */
    public function testTheDelaysAreTheOnesTheFactoryAnnounces(): void
    {
        $config = self::configOf(WebPushFactory::httpClient());

        $this->assertSame(WebPushFactory::CONNECT_TIMEOUT_SECONDS, $config['connect_timeout']);
        $this->assertSame(WebPushFactory::TIMEOUT_SECONDS, $config['timeout']);
    }

    /**
     * What `create()` hands back is the library's client with THOSE delays:
     * a factory whose `httpClient()` was bounded and whose `create()` forgot
     * to pass it would satisfy the three tests above and bound nothing.
     */
    public function testTheClientTheLibraryUsesIsTheBoundedOne(): void
    {
        $keys = VapidKeyPairFactory::createValid();

        $webPush = WebPushFactory::create('mailto:chef@unite.be', $keys['publicKey'], $keys['privateKey']);

        $this->assertInstanceOf(WebPush::class, $webPush);
        $used = (new \ReflectionProperty(WebPush::class, 'client'))->getValue($webPush);
        $this->assertInstanceOf(Client::class, $used);
        $config = self::configOf($used);
        $this->assertSame(WebPushFactory::CONNECT_TIMEOUT_SECONDS, $config['connect_timeout']);
        $this->assertSame(WebPushFactory::TIMEOUT_SECONDS, $config['timeout']);
    }

    /** The entry points' one-line form: the secrets array, read as the entry points hold it. */
    public function testTheSecretsFormBuildsTheSameBoundedClient(): void
    {
        $keys = VapidKeyPairFactory::createValid();

        $webPush = WebPushFactory::fromSecrets('mailto:chef@unite.be', [
            'vapid_public_key' => $keys['publicKey'],
            'vapid_private_key' => $keys['privateKey'],
            'something_else' => 'ignored',
        ]);

        $used = (new \ReflectionProperty(WebPush::class, 'client'))->getValue($webPush);
        $this->assertInstanceOf(Client::class, $used);
        $this->assertSame(WebPushFactory::TIMEOUT_SECONDS, self::configOf($used)['timeout']);
    }

    /** No keys at all is « no push », which the entry points' catch turns into a null client. */
    public function testMissingKeysThrowRatherThanBuildAnUnusableClient(): void
    {
        $this->expectException(\Throwable::class);

        WebPushFactory::fromSecrets('mailto:chef@unite.be', []);
    }

    /**
     * Both entry points wrap the call in a try/catch and fall back to « no
     * push, everything else still runs » (§8.17): the factory must keep
     * throwing on keys the library refuses, not swallow it.
     */
    public function testKeysTheLibraryRefusesStillThrow(): void
    {
        $this->expectException(\Throwable::class);

        WebPushFactory::create('mailto:chef@unite.be', 'not-a-key', 'not-a-key');
    }
}
