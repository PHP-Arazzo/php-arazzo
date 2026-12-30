<?php

declare(strict_types=1);

use Alama\Arazzo\Runtime\Telemetry\OtelSetup;

if (!function_exists('otel_owned_streams')) {
    /**
     * @return list<resource>
     */
    function otel_owned_streams(): array
    {
        $reflection = new ReflectionClass(OtelSetup::class);
        $property = $reflection->getProperty('ownedStreams');
        $property->setAccessible(true);

        return $property->getValue() ?? [];
    }
}

beforeEach(function (): void {
    OtelSetup::reset();
});

afterEach(function (): void {
    OtelSetup::reset();
});

it('appends /v1/traces to a bare OTLP endpoint', function (): void {
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318'))->toBe('http://collector:4318/v1/traces');
});

it('appends /v1/traces to an OTLP endpoint with a trailing slash', function (): void {
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318/'))->toBe('http://collector:4318/v1/traces');
});

it('preserves query strings on a bare OTLP endpoint', function (): void {
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318?token=abc'))->toBe('http://collector:4318/v1/traces?token=abc');
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318/?token=abc'))->toBe('http://collector:4318/v1/traces?token=abc');
});

it('preserves query strings on an already-traced endpoint', function (): void {
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318/v1/traces?token=abc'))->toBe('http://collector:4318/v1/traces?token=abc');
});

it('preserves fragments', function (): void {
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318/v1/traces#frag'))->toBe('http://collector:4318/v1/traces#frag');
});

it('preserves an endpoint that already ends with /v1/traces', function (): void {
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318/v1/traces'))->toBe('http://collector:4318/v1/traces');
});

it('preserves explicit OTLP signal paths without double-appending', function (): void {
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318/v1/metrics'))->toBe('http://collector:4318/v1/metrics');
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318/v1/spans'))->toBe('http://collector:4318/v1/spans');
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318/v1/logs'))->toBe('http://collector:4318/v1/logs');
});

it('preserves custom signal paths without double-appending', function (): void {
    expect(OtelSetup::normalizeOtlpEndpoint('http://collector:4318/custom/traces'))->toBe('http://collector:4318/custom/traces');
});

it('opens the console exporter on php://stdout instead of the STDOUT constant', function (): void {
    OtelSetup::initialize(exporter: OtelSetup::EXPORTER_CONSOLE, serviceName: 'arazzo-console-test');

    expect(otel_owned_streams())->toHaveCount(1);
    $handle = otel_owned_streams()[0];
    expect(is_resource($handle))->toBeTrue();
    expect(stream_get_meta_data($handle)['uri'])->toBe('php://stdout');

    OtelSetup::shutdown();
    OtelSetup::shutdown(); // idempotent
    OtelSetup::reset();

    expect(is_resource($handle))->toBeFalse();
    expect(otel_owned_streams())->toBe([]);
});

it('does not leak file-exporter handles across reset cycles', function (): void {
    $savedFile = $_ENV['ARAZZO_OTEL_FILE'] ?? null;
    $savedEndpoint = $_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'] ?? null;

    try {
        for ($i = 0; $i < 3; $i++) {
            $path = sys_get_temp_dir().'/arazzo-otel-test-'.uniqid('', true).'.jsonl';
            $_ENV['ARAZZO_OTEL_FILE'] = $path;

            OtelSetup::initialize(exporter: OtelSetup::EXPORTER_FILE, serviceName: "otel-leak-$i");

            expect(otel_owned_streams())->toHaveCount(1);
            $handle = otel_owned_streams()[0];
            expect(is_resource($handle))->toBeTrue();

            OtelSetup::reset();

            expect(is_resource($handle))->toBeFalse();
            expect(otel_owned_streams())->toBe([]);
            @unlink($path);
        }
    } finally {
        if ($savedFile === null) {
            unset($_ENV['ARAZZO_OTEL_FILE']);
        } else {
            $_ENV['ARAZZO_OTEL_FILE'] = $savedFile;
        }
        if ($savedEndpoint === null) {
            unset($_ENV['OTEL_EXPORTER_OTLP_ENDPOINT']);
        } else {
            $_ENV['OTEL_EXPORTER_OTLP_ENDPOINT'] = $savedEndpoint;
        }
    }
});
