<?php

declare(strict_types=1);

namespace Vidovo\Pixel;

/**
 * An answer from Vidovo other than success, or no answer at all.
 */
final class PixelException extends \RuntimeException
{
    /**
     * @param int $status The HTTP status Vidovo answered with, or 0 when no answer came.
     * @param int|null $retryAfter On a 429 or a 503, the seconds to wait before sending the same request again.
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status);
    }
}
