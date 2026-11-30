<?php

declare(strict_types=1);

namespace Vidovo\Pixel\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Vidovo\Pixel\Pixel;
use Vidovo\Pixel\PixelException;

final class PixelTest extends TestCase
{
    private const KEY = 'vdv_sk_0123456789abcdefghijklmnopqrstuvwxyz0123';

    /** @var resource */
    private static $server;

    private static string $base;

    private static string $received;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);

        self::$received = tempnam(sys_get_temp_dir(), 'pixel');
        self::$base = "http://{$address}";
        self::$server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/collector.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['PIXEL_TEST_RECEIVED' => self::$received],
        );

        for ($tries = 0; $tries < 100 && ! @fsockopen('127.0.0.1', (int) explode(':', $address)[1]); $tries++) {
            usleep(20_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        unlink(self::$received);
    }

    /** @return array<string, mixed> */
    private static function received(): array
    {
        return json_decode(file_get_contents(self::$received), true);
    }

    public function testSendsAConversionWithTheSecretKey(): void
    {
        $pixel = new Pixel(self::KEY, self::$base . '/ok/');

        $pixel->conversion([
            'event_name' => 'purchase',
            'order_id' => '5001',
            'value' => 80.5,
            'currency' => 'USD',
            'vidovo' => '1795000600000.1.7c9e6679',
            'happened_at' => new DateTimeImmutable('2026-11-30T18:20:00Z'),
        ]);

        $this->assertSame([
            'method' => 'POST',
            'path' => '/ok/v1/server/events',
            'authorization' => 'Bearer ' . self::KEY,
            'content_type' => 'application/json',
            'body' => ['events' => [[
                'type' => 'conversion',
                'event_name' => 'purchase',
                'order_id' => '5001',
                'value' => 80.5,
                'currency' => 'USD',
                'vidovo' => '1795000600000.1.7c9e6679',
                'happened_at' => '2026-11-30T18:20:00.000+00:00',
            ]]],
        ], self::received());
    }

    public function testSendsARefundAndACancellation(): void
    {
        $pixel = new Pixel(self::KEY, self::$base . '/ok');

        $pixel->refund(['order_id' => 5001, 'refunded_total' => '30.00', 'currency' => 'USD']);
        $this->assertSame(
            ['events' => [['type' => 'refund', 'order_id' => 5001, 'refunded_total' => '30.00', 'currency' => 'USD']]],
            self::received()['body'],
        );

        $pixel->cancellation(['order_id' => '5002']);
        $this->assertSame(
            ['events' => [['type' => 'cancellation', 'order_id' => '5002']]],
            self::received()['body'],
        );
    }

    public function testSendsSeveralEventsInOneRequest(): void
    {
        $pixel = new Pixel(self::KEY, self::$base . '/ok');

        $pixel->send([
            ['type' => 'conversion', 'event_name' => 'sign_up', 'event_id' => 'signup-7', 'customer_id' => '7'],
            ['type' => 'cancellation', 'order_id' => '5002', 'event_name' => 'purchase'],
        ]);

        $this->assertSame(['events' => [
            ['type' => 'conversion', 'event_name' => 'sign_up', 'event_id' => 'signup-7', 'customer_id' => '7'],
            ['type' => 'cancellation', 'order_id' => '5002', 'event_name' => 'purchase'],
        ]], self::received()['body']);
    }

    public function testThrowsWhatVidovoSaysIsWrong(): void
    {
        $pixel = new Pixel(self::KEY, self::$base . '/wrong');

        try {
            $pixel->cancellation(['order_id' => '']);
            $this->fail('No exception');
        } catch (PixelException $e) {
            $this->assertSame('event 0: order_id is missing', $e->getMessage());
            $this->assertSame(400, $e->status);
            $this->assertNull($e->retryAfter);
        }
    }

    public function testSaysHowLongToWaitWhenVidovoIsBusy(): void
    {
        $pixel = new Pixel(self::KEY, self::$base . '/busy');

        try {
            $pixel->cancellation(['order_id' => '5002']);
            $this->fail('No exception');
        } catch (PixelException $e) {
            $this->assertSame('Vidovo answered 503', $e->getMessage());
            $this->assertSame(503, $e->status);
            $this->assertSame(2, $e->retryAfter);
        }
    }

    public function testThrowsWhenNoAnswerComes(): void
    {
        $pixel = new Pixel(self::KEY, 'http://127.0.0.1:1');

        try {
            $pixel->cancellation(['order_id' => '5002']);
            $this->fail('No exception');
        } catch (PixelException $e) {
            $this->assertSame(0, $e->status);
        }
    }

    private const VISITOR = '1.7c9e6679-7425-40de-944b-e07fc1f90ae7.2.1b4e28ba-2fa1-41d2-883f-0016d3cca427.3';

    public function testReadsVidovoFromTheCookiesThePixelKeeps(): void
    {
        $this->assertSame(
            '1795000600000.' . self::VISITOR . '.1795000600000.cSUMMER_ana.1795000500000',
            Pixel::vidovoFromCookies(['theme' => 'dark', '_vdv_visitor' => self::VISITOR . '.1795000600000.cSUMMER_ana.1795000500000']),
        );
        $this->assertSame(
            '1795000600000.' . self::VISITOR . '.1795000600000',
            Pixel::vidovoFromCookies(['_vdv_kept' => self::VISITOR . '.1795000600000']),
        );
    }

    public function testTakesTheCopySeenLastAndTheLinkFollowedLast(): void
    {
        $this->assertSame(
            '1795000700000.' . self::VISITOR . '.1795000700000.m120210000000000001.1795000500000',
            Pixel::vidovoFromCookies([
                '_vdv_visitor' => self::VISITOR . '.1795000700000',
                '_vdv_kept' => self::VISITOR . '.1795000600000.m120210000000000001.1795000500000',
            ]),
        );
    }

    public function testTakesTheCookieValueAsItIs(): void
    {
        $pixel = new Pixel(self::KEY, self::$base . '/ok');
        $cookie = self::VISITOR . '.1795000600000.cSUMMER_ana.1795000500000';
        $checkout = "1795000600000.{$cookie}";

        $pixel->send([
            ['type' => 'conversion', 'event_name' => 'purchase', 'order_id' => '1', 'vidovo' => $cookie],
            ['type' => 'conversion', 'event_name' => 'purchase', 'order_id' => '2', 'vidovo' => $checkout],
            ['type' => 'conversion', 'event_name' => 'purchase', 'order_id' => '3', 'vidovo' => 'not a visitor'],
        ]);

        $this->assertSame(
            [$checkout, $checkout, 'not a visitor'],
            array_column(self::received()['body']['events'], 'vidovo'),
        );
    }

    public function testReadsNothingWhenThereIsNoVisitorOrTrackingIsOff(): void
    {
        $this->assertNull(Pixel::vidovoFromCookies([]));
        $this->assertNull(Pixel::vidovoFromCookies(['_vdv_visitor' => '1.not-a-visitor']));
        $this->assertNull(Pixel::vidovoFromCookies(['_vdv_visitor' => self::VISITOR . ".1795000600000\n"]));
        $this->assertNull(Pixel::vidovoFromCookies(['_vdv_off' => '1.o', '_vdv_visitor' => self::VISITOR . '.1795000600000']));
    }
}
