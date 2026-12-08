<?php

namespace App\Services\DemoContent;

use Illuminate\Http\Client\Response;
use RuntimeException;

final class SourceRateLimited extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly int $retryAt, public readonly string $channel)
    {
        parent::__construct('Source suspended until Retry-After expires.');
    }

    public static function enforce(Response $response, string $channel): void
    {
        $status = $response->status();
        $header = trim($response->header('Retry-After') ?? '');
        if (! config('demo_content.expanded_capture') || ($status !== 429 && ($status !== 503 || $header === ''))) {
            return;
        }
        $now = time();
        $retryAt = ctype_digit($header) ? $now + (int) $header : strtotime($header);

        throw new self($status, max($now + 5, $retryAt === false ? $now + 300 : $retryAt), $channel);
    }
}
