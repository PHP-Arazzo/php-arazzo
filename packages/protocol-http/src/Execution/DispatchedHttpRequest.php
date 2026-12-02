<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Http\Execution;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Transport result pairing a received PSR-7 response with the intercepted request.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class DispatchedHttpRequest
{
    public function __construct(
        public ResponseInterface $response,
        public ?RequestInterface $request,
    ) {}
}
