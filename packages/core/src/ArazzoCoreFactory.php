<?php

declare(strict_types=1);

namespace Alama\Arazzo;

use Alama\Arazzo\Contracts\Composition\ObservabilityContext;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionInterface;
use Alama\Arazzo\Document\Document;
use Alama\Arazzo\Expression\Expression;
use Alama\Arazzo\Sources\Sources;
use Alama\Arazzo\Sources\SourcesInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;

/**
 * Constructs default core facades and transport/sources instances for {@see ArazzoRuntime}.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class ArazzoCoreFactory
{
    public static function document(): DocumentInterface
    {
        return Document::create();
    }

    public static function expression(ObservabilityContext $observability): ExpressionInterface
    {
        return Expression::create($observability->dispatcher);
    }

    public static function defaultTransport(): TransportContext
    {
        return TransportContext::fromPsrClient(new Client(), new HttpFactory());
    }

    public static function sources(
        TransportContext $transport,
        ObservabilityContext $observability,
    ): SourcesInterface {
        $sources = Sources::create()->withHttpClient(
            $transport->httpClient,
            $transport->requestFactory,
        );

        if ($observability->logger !== null) {
            $sources = $sources->withLogger($observability->logger);
        }

        if ($observability->tracer !== null) {
            $sources = $sources->withTracer($observability->tracer);
        }

        return $sources;
    }
}
