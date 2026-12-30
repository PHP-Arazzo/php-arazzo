<?php

declare(strict_types=1);

use Alama\Arazzo\Sources\Exceptions\HttpFetchSafetyException;
use Alama\Arazzo\Sources\Exceptions\InvalidAsyncApiSourceException;
use Alama\Arazzo\Sources\Exceptions\InvalidFetchPolicyException;
use Alama\Arazzo\Sources\Exceptions\InvalidOpenApiSourceException;
use Alama\Arazzo\Sources\Exceptions\InvalidSourceReferenceException;
use Alama\Arazzo\Sources\Exceptions\LocalFetchSafetyException;
use Alama\Arazzo\Sources\Exceptions\SourceFetchException;
use Alama\Arazzo\Sources\Exceptions\SourceParseException;
use Alama\Arazzo\Sources\Exceptions\SourceResolutionException;
use Alama\Arazzo\Sources\Exceptions\UnresolvableReferenceException;

test('sources domain exception factories construct typed exceptions', function (): void {
    $cause = new RuntimeException('network error');

    expect(SourceFetchException::schemeDisallowed('ftp')->getMessage())->toContain('ftp')
        ->and(SourceFetchException::resolutionFailed('api', $cause)->getPrevious())->toBe($cause)
        ->and(SourceFetchException::fileReadFailed('/missing.yaml')->getMessage())->toContain('/missing.yaml')
        ->and(SourceFetchException::httpConnectionFailed('https://example.test', $cause)->getPrevious())->toBe($cause)
        ->and(SourceFetchException::httpErrorStatus('https://example.test', 503)->getMessage())->toContain('503')
        ->and(SourceFetchException::responseTooLarge('https://example.test', 1024)->getMessage())->toContain('1024')
        ->and(SourceFetchException::relativeUrlRequiresHttpBase('spec.yaml')->getMessage())->toContain('spec.yaml')
        ->and(SourceFetchException::noFetcherForScheme('s3')->getMessage())->toContain('s3')
        ->and(SourceParseException::parseFailed('api', $cause)->getPrevious())->toBe($cause)
        ->and(SourceParseException::rootMustBeArray('api')->getMessage())->toContain('array')
        ->and(UnresolvableReferenceException::circularReference('api')->sourceName)->toBe('api')
        ->and(InvalidSourceReferenceException::missingOperationTarget('s1'))->toBeInstanceOf(SourceResolutionException::class)
        ->and(InvalidSourceReferenceException::invalidOperationPath('s1')->getMessage())->toContain('operationPath')
        ->and(InvalidSourceReferenceException::invalidOperationId('s1')->getMessage())->toContain('operationId')
        ->and(InvalidSourceReferenceException::ambiguousPlainOperationId('getPet', 's1')->getMessage())->toContain('getPet')
        ->and(InvalidAsyncApiSourceException::invalidJson())->toBeInstanceOf(SourceResolutionException::class)
        ->and(InvalidAsyncApiSourceException::channelNotFound('/events')->getMessage())->toContain('/events')
        ->and(InvalidAsyncApiSourceException::missingChannels()->getMessage())->toContain('channels')
        ->and(InvalidAsyncApiSourceException::invalidFormat('bad format')->getMessage())->toContain('bad format')
        ->and(InvalidOpenApiSourceException::invalidJson())->toBeInstanceOf(InvalidArgumentException::class)
        ->and(InvalidOpenApiSourceException::unsupportedVersion()->getMessage())->toContain('version')
        ->and(InvalidOpenApiSourceException::pathNotFound('/pets')->getMessage())->toContain('/pets')
        ->and(InvalidOpenApiSourceException::methodNotFound('post', '/pets')->getMessage())->toContain('post')
        ->and(InvalidFetchPolicyException::nonPositiveConnectTimeout())->toBeInstanceOf(InvalidArgumentException::class)
        ->and(InvalidFetchPolicyException::nonPositiveTimeout()->getMessage())->toContain('timeout')
        ->and(InvalidFetchPolicyException::nonPositiveMaxBytes()->getMessage())->toContain('maxBytes')
        ->and(InvalidFetchPolicyException::negativeMaxRedirects()->getMessage())->toContain('maxRedirects')
        ->and(HttpFetchSafetyException::hostDisallowed('http://127.0.0.1/', '127.0.0.1'))->toBeInstanceOf(SourceFetchException::class)
        ->and(HttpFetchSafetyException::resolvedIpDisallowed('https://a.test/', 'a.test', '127.0.0.1')->getMessage())->toContain('127.0.0.1')
        ->and(HttpFetchSafetyException::redirectLimitExceeded('https://a.test/', 5)->getMessage())->toContain('5')
        ->and(HttpFetchSafetyException::redirectLoopDetected('https://a.test/')->getMessage())->toContain('Redirect loop')
        ->and(HttpFetchSafetyException::missingRedirectLocation('https://a.test/', 302)->getMessage())->toContain('302')
        ->and(LocalFetchSafetyException::absolutePathDisallowed('/etc/passwd'))->toBeInstanceOf(SourceFetchException::class)
        ->and(LocalFetchSafetyException::absolutePathDisallowed('/etc/passwd')->getMessage())->toContain('/etc/passwd')
        ->and(LocalFetchSafetyException::pathOutsideAllowedBaseDirs('../secret.json')->getMessage())->toContain('../secret.json')
        ->and(LocalFetchSafetyException::fileTooLarge(1024)->getMessage())->toContain('1024')
        ->and(LocalFetchSafetyException::nullByteInPath()->getMessage())->toContain('Null byte')
        ->and(LocalFetchSafetyException::invalidFileUri('file://evil.example/etc/passwd')->getMessage())->toContain('evil.example')
        ->and(
            $duplicate = SourceResolutionException::duplicateSelfUri(
                'https://example.com/doc.arazzo',
                'https://cache-a.example.com/doc.arazzo',
                'https://cache-b.example.com/doc.arazzo',
            ),
        )->toBeInstanceOf(SourceResolutionException::class)
        ->and($duplicate->selfUri)->toBe('https://example.com/doc.arazzo')
        ->and($duplicate->existingRetrievalUri)->toBe('https://cache-a.example.com/doc.arazzo')
        ->and($duplicate->newRetrievalUri)->toBe('https://cache-b.example.com/doc.arazzo')
        ->and($duplicate->getMessage())->toContain('https://example.com/doc.arazzo')
        ->and($duplicate->getMessage())->toContain('https://cache-a.example.com/doc.arazzo')
        ->and($duplicate->getMessage())->toContain('https://cache-b.example.com/doc.arazzo');
});
