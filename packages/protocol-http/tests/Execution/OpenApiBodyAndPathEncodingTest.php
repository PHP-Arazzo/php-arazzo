<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\NormalizedOpenApiOperation;
use Alama\Arazzo\Contracts\Spec\OpenApiPayload;
use Alama\Arazzo\Contracts\Spec\ResolvedOperation;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Protocol\Http\Execution\DefaultOpenApiExecutor;
use Alama\Arazzo\Protocol\Http\Execution\HostResolver;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Http\Policy\TransferPolicy;
use Alama\Arazzo\Protocol\Http\Resolver\OpenApiOperationHandle;
use cebe\openapi\Reader;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Mockery;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

function bodyEncodingTestHostResolver(): HostResolver
{
    return new class() extends HostResolver
    {
        public function resolveIps(string $host): array
        {
            return ['93.184.216.34'];
        }
    };
}

function bodyEncodingTestPolicy(): HttpPolicy
{
    return HttpPolicy::default()->withSafety(
        OutboundSafetyPolicy::default()->withTransfer(
            TransferPolicy::default()->withAllowUnsafeClient(true),
        ),
    );
}

function bodyEncodingTestHandle(NormalizedOpenApiOperation $normalized, string $method = 'get'): OpenApiOperationHandle
{
    $openapiJson = json_encode([
        'openapi' => '3.0.0',
        'info' => ['title' => 'API', 'version' => '1.0'],
        'servers' => [['url' => 'https://api.example.com']],
        'paths' => [$normalized->path => [$method => ['operationId' => 'op']]],
    ], JSON_THROW_ON_ERROR);

    $openApi = Reader::readFromJson($openapiJson);
    $source = new SourceDescription('test', 'test.json', SourceType::Openapi);
    $resolved = new ResolvedOperation(source: $source, normalized: $normalized);
    $pathItem = $openApi->paths->getPath($normalized->path);
    $operation = $method === 'post' ? $pathItem->post : $pathItem->get;

    return new OpenApiOperationHandle($resolved, $openApi, clone $operation);
}

function bodyEncodingCaptureRequest(OpenApiOperationHandle $handle, OpenApiPayload $payload): RequestInterface
{
    $captured = null;
    $client = Mockery::mock(ClientInterface::class);
    $client->shouldReceive('sendRequest')->once()->withArgs(function ($request) use (&$captured) {
        $captured = $request;

        return true;
    })->andReturn(new Response(200));

    $executor = (new DefaultOpenApiExecutor($client, new HttpFactory(), policy: bodyEncodingTestPolicy()))
        ->withHostResolver(bodyEncodingTestHostResolver());
    $executor->execute($handle, $payload, timeoutSeconds: 5.0);

    return $captured;
}

it('encodes json bodies with charset parameters and preserves the declared content type', function (string $mediaType) {
    $normalized = new NormalizedOpenApiOperation(
        path: '/items',
        method: 'post',
        resolvedServerUrl: 'https://api.example.com',
    );

    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized, 'post'),
        new OpenApiPayload(body: ['name' => 'widget'], bodyMediaType: $mediaType),
    );

    expect(json_decode((string) $request->getBody(), true))->toBe(['name' => 'widget'])
        ->and($request->getHeaderLine('Content-Type'))->toBe($mediaType);
})->with([
    'application/json; charset=utf-8',
    'APPLICATION/JSON; Charset=UTF-8',
]);

it('encodes structured plus-json media types as json', function (string $mediaType) {
    $normalized = new NormalizedOpenApiOperation(
        path: '/problems',
        method: 'post',
        resolvedServerUrl: 'https://api.example.com',
    );

    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized, 'post'),
        new OpenApiPayload(body: ['title' => 'Not Found', 'status' => 404], bodyMediaType: $mediaType),
    );

    expect(json_decode((string) $request->getBody(), true))->toBe(['title' => 'Not Found', 'status' => 404])
        ->and($request->getHeaderLine('Content-Type'))->toBe($mediaType);
})->with([
    'application/vnd.api+json',
    'application/problem+json',
    'application/merge-patch+json; charset=utf-8',
]);

it('does not encode bogus plus-json media types as json', function (string $mediaType) {
    $normalized = new NormalizedOpenApiOperation(
        path: '/problems',
        method: 'post',
        resolvedServerUrl: 'https://api.example.com',
    );

    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized, 'post'),
        new OpenApiPayload(body: ['title' => 'Not Found'], bodyMediaType: $mediaType),
    );

    expect((string) $request->getBody())->toBe('title=Not+Found')
        ->and($request->getHeaderLine('Content-Type'))->toBe($mediaType);
})->with([
    'application/+json',
    'application/foo/bar+json',
    'text/plain+json',
]);

it('encodes array payloads as rfc7578 multipart bodies with crlf-safe field names', function () {
    $normalized = new NormalizedOpenApiOperation(
        path: '/upload',
        method: 'post',
        resolvedServerUrl: 'https://api.example.com',
    );

    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized, 'post'),
        new OpenApiPayload(
            body: [
                'title' => "hello\r\nworld",
                // CRLF, backslashes, and quotes in field *names* are neutralized; values keep their bytes.
                "bad\r\nname" => 'x',
                'say "hi"' => 'y',
                'foo\\' => 'bs',
                'foo\\"' => 'bsq',
                'foo\\"; filename="evil.php' => 'inj',
                'tags' => ['a', 'b'],
                'meta' => ['k' => 'v'],
                'flag_t' => true,
                'flag_f' => false,
                'empty_null' => null,
                'count' => 42,
                'ratio' => 3.5,
                'empty_list' => [],
            ],
            bodyMediaType: 'multipart/form-data',
        ),
    );

    $contentType = $request->getHeaderLine('Content-Type');
    expect($contentType)->toMatch('/^multipart\/form-data; boundary=[0-9a-f]{32}$/');

    preg_match('/boundary=([0-9a-f]+)/', $contentType, $matches);
    $boundary = $matches[1];
    $body = (string) $request->getBody();

    expect(str_starts_with($body, "--{$boundary}\r\n"))->toBeTrue()
        ->and(str_ends_with($body, "--{$boundary}--\r\n"))->toBeTrue()
        // Newlines in field names are stripped and backslashes/quotes escaped, so a crafted
        // name cannot inject extra MIME part headers or break out of quotes.
        ->and($body)->toContain("Content-Disposition: form-data; name=\"badname\"\r\n\r\nx\r\n")
        ->and($body)->not->toContain("name=\"bad\r\n")
        ->and($body)->toContain('name="say \\"hi\\""')
        ->and($body)->toContain('name="foo\\\\"')
        ->and($body)->toContain('name="foo\\\\\\""')
        ->and($body)->toContain('name="foo\\\\\\"; filename=\\"evil.php"')
        // Values are body content and keep their CRLF bytes.
        ->and($body)->toContain("Content-Disposition: form-data; name=\"title\"\r\n\r\nhello\r\nworld\r\n")
        // List values become repeated fields; nested arrays are JSON-encoded.
        ->and(substr_count($body, 'name="tags"'))->toBe(2)
        ->and($body)->toContain("Content-Disposition: form-data; name=\"tags\"\r\n\r\na\r\n")
        ->and($body)->toContain("Content-Disposition: form-data; name=\"tags\"\r\n\r\nb\r\n")
        ->and($body)->toContain("Content-Disposition: form-data; name=\"meta\"\r\n\r\n{\"k\":\"v\"}\r\n")
        // Scalar, boolean, null, and empty list edge cases.
        ->and($body)->toContain("Content-Disposition: form-data; name=\"flag_t\"\r\n\r\ntrue\r\n")
        ->and($body)->toContain("Content-Disposition: form-data; name=\"flag_f\"\r\n\r\nfalse\r\n")
        ->and($body)->toContain("Content-Disposition: form-data; name=\"empty_null\"\r\n\r\n\r\n")
        ->and($body)->toContain("Content-Disposition: form-data; name=\"count\"\r\n\r\n42\r\n")
        ->and($body)->toContain("Content-Disposition: form-data; name=\"ratio\"\r\n\r\n3.5\r\n")
        ->and($body)->not->toContain('name="empty_list"');
});

it('throws JsonException for unencodable nested multipart values', function (mixed $badValue) {
    $normalized = new NormalizedOpenApiOperation(
        path: '/upload',
        method: 'post',
        resolvedServerUrl: 'https://api.example.com',
    );

    $client = Mockery::mock(ClientInterface::class);
    $client->shouldNotReceive('sendRequest');
    $executor = (new DefaultOpenApiExecutor($client, new HttpFactory(), policy: bodyEncodingTestPolicy()))
        ->withHostResolver(bodyEncodingTestHostResolver());

    expect(fn () => $executor->execute(
        bodyEncodingTestHandle($normalized, 'post'),
        new OpenApiPayload(body: ['bad' => $badValue], bodyMediaType: 'multipart/form-data'),
        timeoutSeconds: 5.0,
    ))->toThrow(\JsonException::class);
})->with([
    'INF' => [['v' => INF]],
    'NAN' => [['v' => NAN]],
    'invalid UTF-8' => [['v' => "\xB1\x31"]],
]);

it('honors valid explicit multipart boundaries and falls back on malformed ones', function (string $mediaType, ?string $expectedBoundary) {
    $normalized = new NormalizedOpenApiOperation(
        path: '/upload',
        method: 'post',
        resolvedServerUrl: 'https://api.example.com',
    );

    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized, 'post'),
        new OpenApiPayload(body: ['a' => '1'], bodyMediaType: $mediaType),
    );

    $contentType = $request->getHeaderLine('Content-Type');
    $body = (string) $request->getBody();

    expect($contentType)->not->toContain("\r")
        ->and($contentType)->not->toContain("\n");

    if ($expectedBoundary !== null) {
        expect($contentType)->toBe('multipart/form-data; boundary='.$expectedBoundary)
            ->and($body)->toBe("--{$expectedBoundary}\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--{$expectedBoundary}--\r\n");
    } else {
        expect($contentType)->toMatch('/^multipart\/form-data; boundary=[0-9a-f]{32}$/');
        preg_match('/boundary=([0-9a-f]+)/', $contentType, $matches);
        $generated = $matches[1];
        expect($body)->toBe("--{$generated}\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--{$generated}--\r\n");
    }
})->with([
    'unquoted token' => ['multipart/form-data; boundary=custom-123', 'custom-123'],
    'quoted token' => ['multipart/form-data; boundary="custom-123"', 'custom-123'],
    'unanchored parameter ignored' => ['multipart/form-data; x-boundary=foo', null],
    'quoted crlf injection rejected' => ["multipart/form-data; boundary=\"abc\r\nX-Injected: evil\"", null],
    'quoted space rejected' => ['multipart/form-data; boundary="abc def"', null],
    'unquoted crlf truncated safely' => ["multipart/form-data; boundary=abc\r\nX-Injected: evil", 'abc'],
]);

it('passes pre-serialized multipart string bodies through untouched', function () {
    $normalized = new NormalizedOpenApiOperation(
        path: '/upload',
        method: 'post',
        resolvedServerUrl: 'https://api.example.com',
    );

    $serialized = "--abc123\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n--abc123--\r\n";
    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized, 'post'),
        new OpenApiPayload(body: $serialized, bodyMediaType: 'multipart/form-data; boundary=abc123'),
    );

    expect((string) $request->getBody())->toBe($serialized)
        ->and($request->getHeaderLine('Content-Type'))->toBe('multipart/form-data; boundary=abc123');
});

it('encodes path parameters with rfc 3986 percent encoding', function () {
    $normalized = new NormalizedOpenApiOperation(
        path: '/users/{userId}',
        method: 'get',
        resolvedServerUrl: 'https://api.example.com',
        pathParameters: [
            'userId' => ['name' => 'userId', 'in' => 'path', 'schema' => ['type' => 'string']],
        ],
    );

    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized),
        new OpenApiPayload(path: ['userId' => 'hello world']),
    );

    expect((string) $request->getUri())->toBe('https://api.example.com/users/hello%20world');
});

it('preserves simple style delimiters while percent encoding spaces in path params', function () {
    $normalized = new NormalizedOpenApiOperation(
        path: '/tags/{tags}',
        method: 'get',
        resolvedServerUrl: 'https://api.example.com',
        pathParameters: [
            'tags' => ['name' => 'tags', 'in' => 'path', 'style' => 'simple'],
        ],
    );

    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized),
        new OpenApiPayload(path: ['tags' => ['red blue', 'green']]),
    );

    expect((string) $request->getUri())->toBe('https://api.example.com/tags/red%20blue,green');
});

it('preserves equals delimiters for exploded simple path objects', function () {
    $normalized = new NormalizedOpenApiOperation(
        path: '/color/{color}',
        method: 'get',
        resolvedServerUrl: 'https://api.example.com',
        pathParameters: [
            'color' => ['name' => 'color', 'in' => 'path', 'style' => 'simple', 'explode' => true],
        ],
    );

    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized),
        new OpenApiPayload(path: ['color' => ['R' => '1 00', 'G' => '2 00']]),
    );

    expect((string) $request->getUri())->toBe('https://api.example.com/color/R=1%2000,G=2%2000');
});

it('keeps matrix and label path styles rawurlencoded end to end', function (string $style, string $expectedSuffix) {
    $normalized = new NormalizedOpenApiOperation(
        path: '/items{color}',
        method: 'get',
        resolvedServerUrl: 'https://api.example.com',
        pathParameters: [
            'color' => ['name' => 'color', 'in' => 'path', 'style' => $style],
        ],
    );

    $request = bodyEncodingCaptureRequest(
        bodyEncodingTestHandle($normalized),
        new OpenApiPayload(path: ['color' => 'hello world']),
    );

    expect((string) $request->getUri())->toBe('https://api.example.com/items'.$expectedSuffix);
})->with([
    'matrix' => ['matrix', ';color=hello%20world'],
    'label' => ['label', '.hello%20world'],
]);
