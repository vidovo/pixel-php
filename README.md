# Vidovo pixel for PHP

Send conversions, refunds and cancellations from your server to the Vidovo pixel.

```bash
composer require vidovo/pixel-php
```

PHP 8.2 or newer, with the curl extension. No dependencies.

## Usage

```php
use Vidovo\Pixel\Pixel;

$pixel = new Pixel(getenv('VIDOVO_PIXEL_SECRET_KEY'));

$pixel->conversion([
    'event_name' => 'purchase',
    'order_id' => '5001',
    'value' => 80.00,
    'currency' => 'USD',
    'vidovo' => $order->vidovo, // the text vidovo('checkout') gave your page
]);

// Everything refunded on the order so far
$pixel->refund(['order_id' => '5001', 'refunded_total' => 30.00, 'currency' => 'USD']);

$pixel->cancellation(['order_id' => '5001']);
```

The `vidovo` field can be read on your server instead. The pixel keeps it in cookies on your site, so read it off a request the visitor's browser makes to your site, like your checkout, and save it with the order:

```php
$order->vidovo = Pixel::vidovoFromCookies($_COOKIE);
```

It is null when the visitor is not tracked. A webhook or a background job has no cookies, so read it while the visitor is there.

Laravel encrypts cookies and empties the ones it did not write. Pass `$_COOKIE`, or add `_vdv_visitor`, `_vdv_kept` and `_vdv_off` to the cookies it leaves alone and pass `$request->cookies->all()`.

Several events in one request:

```php
$pixel->send([
    ['type' => 'conversion', 'event_name' => 'sign_up', 'event_id' => 'signup-7', 'customer_id' => '7', 'vidovo' => $vidovo],
    ['type' => 'cancellation', 'order_id' => '5002'],
]);
```

## Errors

An answer other than success throws a `PixelException`, with the message Vidovo sent. When no answer came, `status` is 0.

```php
use Vidovo\Pixel\PixelException;

try {
    $pixel->conversion($conversion);
} catch (PixelException $e) {
    if ($e->retryAfter) {
        // 429 or 503: send it again after $e->retryAfter seconds
    }
}
```

## Options

```php
new Pixel($secretKey, baseUrl: 'https://px.vidovo.com', timeout: 10);
```
