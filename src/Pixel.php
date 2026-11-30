<?php

declare(strict_types=1);

namespace Vidovo\Pixel;

use DateTimeInterface;

/**
 * Sends conversions, refunds and cancellations from your server to the Vidovo pixel.
 */
final class Pixel
{
    /** Where the Vidovo pixel takes events from your server. */
    public const DEFAULT_BASE_URL = 'https://px.vidovo.com';

    private const UUID = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}';

    /**
     * A visitor as the pixel keeps them in a cookie: who they are and their visit, ending in
     * when they were last seen (group 2), then the last Vidovo link they followed with when
     * (group 3, its time in group 4).
     */
    private const VISITOR_COOKIE = '/^(1\.' . self::UUID . '\.[1-9]\d{0,8}\.' . self::UUID . '\.\d{1,9}\.(\d{1,15}))'
        . '(?:\.((?:[mta]\d{1,40}|c[\w-]{1,64})\.(\d{1,15})))?$/D';

    private readonly string $url;

    /**
     * @param string $secretKey The pixel's secret key, the one that starts with vdv_sk_.
     * @param int $timeout How long to wait for an answer, in seconds.
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $secretKey,
        string $baseUrl = self::DEFAULT_BASE_URL,
        private readonly int $timeout = 10,
    ) {
        $this->url = rtrim($baseUrl, '/') . '/v1/server/events';
    }

    /**
     * A sale, a sign-up, a booked call: any event your pixel lists. vidovo is the buyer: what
     * vidovoFromCookies() read, the text vidovo('checkout') gave your page, or the pixel's
     * _vdv_visitor cookie value as it is.
     *
     * @param array{
     *     event_name: string,
     *     order_id?: string|int,
     *     event_id?: string|int,
     *     value?: int|float|string,
     *     currency?: string,
     *     customer_id?: string|int,
     *     discount_codes?: list<string>,
     *     vidovo?: string|null,
     *     visitor_id?: string,
     *     visit_id?: string,
     *     happened_at?: DateTimeInterface|string,
     * } $conversion
     *
     * @throws PixelException
     */
    public function conversion(array $conversion): void
    {
        $this->send([['type' => 'conversion'] + $conversion]);
    }

    /**
     * Money that went back to the buyer of an order you reported. refunded_total is
     * everything refunded on the order so far, not the amount of this one refund.
     *
     * @param array{
     *     order_id: string|int,
     *     refunded_total: int|float|string,
     *     currency?: string,
     *     event_name?: string,
     * } $refund
     *
     * @throws PixelException
     */
    public function refund(array $refund): void
    {
        $this->send([['type' => 'refund'] + $refund]);
    }

    /**
     * An order you reported that was cancelled.
     *
     * @param array{order_id: string|int, event_name?: string} $cancellation
     *
     * @throws PixelException
     */
    public function cancellation(array $cancellation): void
    {
        $this->send([['type' => 'cancellation'] + $cancellation]);
    }

    /**
     * Sends events in one request. Vidovo takes all of them or none.
     *
     * @param list<array<string, mixed>> $events Each with its type: conversion, refund or cancellation.
     *
     * @throws PixelException
     */
    public function send(array $events): void
    {
        foreach ($events as &$event) {
            if (($event['happened_at'] ?? null) instanceof DateTimeInterface) {
                $event['happened_at'] = $event['happened_at']->format(DateTimeInterface::RFC3339_EXTENDED);
            }
            // The pixel's cookie value, passed as it is, gets the time the buyer was last seen in
            // front, as vidovoFromCookies() writes it.
            if (($event['type'] ?? null) === 'conversion' && is_string($event['vidovo'] ?? null)
                && preg_match(self::VISITOR_COOKIE, $event['vidovo'], $kept)) {
                $event['vidovo'] = "{$kept[2]}.{$event['vidovo']}";
            }
        }
        unset($event);

        $retryAfter = null;
        $curl = curl_init($this->url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['events' => $events], JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->secretKey,
                'Content-Type: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$retryAfter): int {
                if (stripos($header, 'Retry-After:') === 0) {
                    $retryAfter = (int) trim(substr($header, 12)) ?: null;
                }

                return strlen($header);
            },
        ]);

        $body = curl_exec($curl);
        if ($body === false) {
            throw new PixelException(curl_error($curl));
        }

        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status >= 200 && $status < 300) {
            return;
        }

        $error = json_decode((string) $body, true)['error'] ?? null;
        throw new PixelException(is_string($error) ? $error : "Vidovo answered {$status}", $status, $retryAfter);
    }

    /**
     * The vidovo field of a conversion, read from the cookies the pixel keeps on your site.
     * Pass the cookies of a request the visitor's browser made to your site, like your
     * checkout. Null when the browser has no visitor, or tracking is off for it.
     *
     * It is the text vidovo('checkout') gives the page, so a page needs no code to send it.
     *
     * @param array<string, mixed> $cookies Like $_COOKIE.
     */
    public static function vidovoFromCookies(array $cookies): ?string
    {
        if (($cookies['_vdv_off'] ?? '') !== '') {
            return null;
        }

        // The pixel keeps the visitor twice, and the second copy can be a page behind. It
        // takes the copy seen last, and the link followed last.
        $newest = $link = null;
        foreach ([$cookies['_vdv_visitor'] ?? null, $cookies['_vdv_kept'] ?? null] as $value) {
            if (! is_string($value) || ! preg_match(self::VISITOR_COOKIE, $value, $kept)) {
                continue;
            }
            if ($newest === null || (int) $kept[2] > (int) $newest[2]) {
                $newest = $kept;
            }
            if (isset($kept[3]) && ($link === null || (int) $kept[4] > (int) $link[4])) {
                $link = $kept;
            }
        }
        if ($newest === null) {
            return null;
        }

        // vidovo('checkout') puts the time it was written in front, by the visitor's clock.
        // The time they were last seen is that time here.
        return "{$newest[2]}.{$newest[1]}" . ($link === null ? '' : ".{$link[3]}");
    }
}
