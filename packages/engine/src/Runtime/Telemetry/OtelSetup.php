<?php

declare(strict_types=1);

namespace Alama\Arazzo\Runtime\Telemetry;

use Alama\Arazzo\Engine\Exceptions\TelemetrySetupException;
use ErrorException;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Instrumentation\Configurator;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator as ApiTraceContextPropagator;
use OpenTelemetry\API\Trace\TracerInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use OpenTelemetry\Contrib\Otlp\OtlpHttpTransportFactory;
use OpenTelemetry\Contrib\Otlp\SpanExporter as OtlpSpanExporter;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Export\Stream\StreamTransportFactory;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SamplerInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\ConsoleSpanExporter;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;

/**
 * Bootstraps OpenTelemetry tracing for the Arazzo runner.
 *
 * Exporters:
 *  - 'console'  JSON spans to php://stdout
 *  - 'file'     JSON-lines spans to a file (CLI runs, no collector needed)
 *  - 'otlp'     OTLP/HTTP against OTEL_EXPORTER_OTLP_ENDPOINT (default localhost:4318)
 *  - 'memory'   In-memory buffer (tests can read the spans back)
 *  - 'none'     no-op providers; zero overhead
 *
 * Environment knobs:
 *  - ARAZZO_OTEL_EXPORTER       one of the names above (default 'none')
 *  - ARAZZO_OTEL_FILE           target path for the 'file' exporter
 *  - OTEL_EXPORTER_OTLP_ENDPOINT base endpoint for the 'otlp' exporter
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final class OtelSetup
{
    public const EXPORTER_OTLP = 'otlp';

    public const EXPORTER_CONSOLE = 'console';

    public const EXPORTER_FILE = 'file';

    public const EXPORTER_MEMORY = 'memory';

    public const EXPORTER_NONE = 'none';

    public const OTLP_TRACE_PATH = '/v1/traces';

    private static bool $initialized = false;

    /** @internal injectable in-memory exporter so tests can assert on exported spans */
    public static ?InMemoryExporter $testExporter = null;

    /**
     * @var list<resource> file and php://stdout handles opened by this class;
     *                     closed on shutdown()/reset() so file descriptors never leak across resets
     */
    private static array $ownedStreams = [];

    /**
     * @param  array<string, string|int|float|bool>  $attributes
     */
    public static function initialize(
        ?string $exporter = null,
        string $serviceName = 'arazzo-runner',
        array $attributes = [],
        ?SamplerInterface $sampler = null,
        ?InMemoryExporter $exporterOverride = null,
    ): void {
        if (self::$initialized) {
            return;
        }

        if ($exporterOverride !== null) {
            self::$testExporter = $exporterOverride;
            $exporter = self::EXPORTER_MEMORY;
        } else {
            $exporter ??= self::envString('ARAZZO_OTEL_EXPORTER', self::EXPORTER_NONE);
        }

        try {
            $spanExporter = match ($exporter) {
                self::EXPORTER_OTLP => self::otlpExporter(),
                self::EXPORTER_CONSOLE => self::streamExporter(self::stdoutHandle()),
                self::EXPORTER_FILE => self::fileExporter(),
                self::EXPORTER_MEMORY => self::$testExporter ?? new InMemoryExporter(),
                default => null,
            };

            $resource = ResourceInfoFactory::defaultResource()->merge(
                ResourceInfo::create(Attributes::create(array_merge(
                    ['service.name' => $serviceName],
                    $attributes,
                ))),
            );

            $builder = (new TracerProviderBuilder())
                ->setResource($resource)
                ->setSampler($sampler ?? new ParentBased(new AlwaysOnSampler()));

            if ($spanExporter !== null) {
                $builder = $builder->addSpanProcessor(new SimpleSpanProcessor($spanExporter));
            }

            $tracerProvider = $builder->build();

            Globals::registerInitializer(static fn (Configurator $configurator): Configurator => $configurator
                ->withTracerProvider($tracerProvider)
                ->withPropagator(self::propagator()));

            self::$initialized = true;
        } catch (\Throwable $e) {
            // A stream may have been opened before the failure; close it so a
            // failed initialization never leaks a file descriptor or leaves a
            // closed handle behind for the next attempt.
            self::closeOwnedStreams();
            throw $e;
        }
    }

    public static function isInitialized(): bool
    {
        return self::$initialized;
    }

    /** @internal resets bootstrapped state between tests */
    public static function reset(): void
    {
        if (self::$initialized) {
            self::shutdown();
        } else {
            self::closeOwnedStreams();
        }

        Globals::reset();
        self::$initialized = false;
        self::$testExporter = null;
    }

    public static function getTracer(string $name = 'alama.arazzo.runner'): TracerInterface
    {
        return Globals::tracerProvider()->getTracer($name);
    }

    public static function propagator(): TextMapPropagatorInterface
    {
        return ApiTraceContextPropagator::getInstance();
    }

    /**
     * Flushes and shuts down the tracer provider so buffered spans reach the
     * exporter before process exit. Safe to call repeatedly.
     */
    public static function shutdown(): void
    {
        $provider = Globals::tracerProvider();

        if (method_exists($provider, 'shutdown')) {
            try {
                $provider->shutdown();
            } catch (\Throwable) {
                // best-effort flush at exit
            }
        }

        self::closeOwnedStreams();
    }

    private static function envString(string $key, string $fallback): string
    {
        $value = $_ENV[$key] ?? getenv($key);

        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private static function otlpExporter(): SpanExporterInterface
    {
        $endpoint = self::normalizeOtlpEndpoint(self::envString('OTEL_EXPORTER_OTLP_ENDPOINT', 'http://localhost:4318/v1/traces'));

        return new OtlpSpanExporter((new OtlpHttpTransportFactory())->create($endpoint, 'application/x-protobuf'));
    }

    /**
     * @param  resource|string  $stream
     *
     * @throws ErrorException
     */
    private static function streamExporter($stream): SpanExporterInterface
    {
        return new ConsoleSpanExporter(new StreamTransportFactory()->create($stream, 'application/json'));
    }

    private static function fileExporter(): SpanExporterInterface
    {
        $path = self::envString('ARAZZO_OTEL_FILE', 'storage/arazzo-traces.jsonl');
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $handle = @fopen($path, 'ab');
        if ($handle === false) {
            throw TelemetrySetupException::traceFileOpenFailed($path);
        }
        self::$ownedStreams[] = $handle;

        return self::streamExporter($handle);
    }

    /**
     * Opens `php://stdout` for the console exporter so it works under both CLI
     * and web SAPI (the CLI-only output constant crashes web SAPI).
     * The returned handle is owned by this class and closed on shutdown/reset.
     *
     * @return resource
     */
    private static function stdoutHandle()
    {
        $handle = fopen('php://stdout', 'wb');
        if ($handle === false) {
            throw TelemetrySetupException::stdoutOpenFailed();
        }
        self::$ownedStreams[] = $handle;

        return $handle;
    }

    /**
     * Normalizes `OTEL_EXPORTER_OTLP_ENDPOINT` so a bare base endpoint such as
     * `http://collector:4318` (or with a trailing slash) gets `/v1/traces`
     * appended, while endpoints carrying an explicit path, query string, or
     * fragment are preserved verbatim.
     *
     * Only endpoints whose path is empty or just `/` are considered bare base
     * endpoints; anything else (including explicit OTLP signal paths such as
     * `/v1/spans`, `/v1/metrics`, `/v1/logs`, or custom paths) is returned
     * unchanged so query strings and fragments are never corrupted.
     */
    public static function normalizeOtlpEndpoint(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        if ($parts === false || !isset($parts['host'])) {
            return $endpoint;
        }

        $path = $parts['path'] ?? '';
        if ($path !== '' && $path !== '/') {
            return $endpoint;
        }

        $suffixPos = strcspn($endpoint, '?#');
        $base = rtrim(substr($endpoint, 0, $suffixPos), '/');
        $suffix = substr($endpoint, $suffixPos);

        return $base.self::OTLP_TRACE_PATH.$suffix;
    }

    /**
     * Closes every stream handle opened by this class (file exporter and
     * php://stdout) and clears the tracking list, so file descriptors never
     * leak across shutdown()/reset() cycles.
     */
    private static function closeOwnedStreams(): void
    {
        foreach (self::$ownedStreams as $handle) {
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }
        self::$ownedStreams = [];
    }

    /** @internal exposed for tests that assert on exported spans */
    public static function memoryExporter(): InMemoryExporter
    {
        return new InMemoryExporter();
    }
}
