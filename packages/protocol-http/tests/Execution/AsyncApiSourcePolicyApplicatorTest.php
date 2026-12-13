<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Http\Execution;

use Alama\Arazzo\Contracts\Policy\Credential;
use Alama\Arazzo\Contracts\Policy\SourcePolicy;
use Alama\Arazzo\Protocol\Http\Execution\AsyncApiSourcePolicyApplicator;
use GuzzleHttp\Psr7\Request;

it('resolves AsyncAPI target URLs across server overrides, template variables, direct URLs, and relative channels', function (): void {
    $applicator = new AsyncApiSourcePolicyApplicator();

    // Null policy passes through unchanged
    expect($applicator->resolveTargetUrl('https://api.events.test/hub/rides', 'https://api.events.test/hub', null))
        ->toBe('https://api.events.test/hub/rides');

    // Server variables substituted without server override
    $varsOnly = SourcePolicy::default()->withServerVariables(['env' => 'qa']);
    expect($applicator->resolveTargetUrl('https://{env}.events.test/rides', null, $varsOnly))
        ->toBe('https://qa.events.test/rides');

    // Server override replaces resolved server prefix cleanly
    $override = SourcePolicy::default()
        ->withServer('https://{env}.override.test/v2/')
        ->withServerVariables(['env' => 'staging']);
    expect($applicator->resolveTargetUrl('https://api.events.test/hub/rides/created', 'https://api.events.test/hub', $override))
        ->toBe('https://staging.override.test/v2/rides/created');

    // Direct HTTP URL keeps path and query under server override
    expect($applicator->resolveTargetUrl('https://broker.local/publish/rides?v=2', 'https://broker.local/publish/rides?v=2', $override))
        ->toBe('https://staging.override.test/v2/publish/rides?v=2');

    // Direct HTTP URL with empty path keeps override base URL without trailing slash
    expect($applicator->resolveTargetUrl('https://broker.local', 'https://broker.local', $override))
        ->toBe('https://staging.override.test/v2');

    // Relative channel without spec server gets combined with override base URL
    expect($applicator->resolveTargetUrl('orders/created', null, $override))
        ->toBe('https://staging.override.test/v2/orders/created');
});

it('applies static headers and all credential types while collecting injected API-key header names', function (): void {
    $applicator = new AsyncApiSourcePolicyApplicator();
    $base = new Request('POST', 'https://broker.example.com/publish', ['X-Existing' => 'step']);

    expect($applicator->applyToRequest($base, null))->toBe($base)
        ->and($applicator->injectedHeaderNames(null))->toBe([]);

    $basicPolicy = SourcePolicy::default()
        ->withHeader('X-Tenant', 'acme')
        ->withHeader('X-Existing', 'ignored')
        ->withCredential('basicAuth', Credential::basic('alice', 'secret'))
        ->withCredential('X-API-Key', Credential::apiKey('key-42'))
        ->withCredential('   ', Credential::apiKey('ignored-blank'));

    $basicRequest = $applicator->applyToRequest($base, $basicPolicy);
    expect($basicRequest->getHeaderLine('X-Tenant'))->toBe('acme')
        ->and($basicRequest->getHeaderLine('X-Existing'))->toBe('step')
        ->and($basicRequest->getHeaderLine('Authorization'))->toBe('Basic '.base64_encode('alice:secret'))
        ->and($basicRequest->getHeaderLine('X-API-Key'))->toBe('key-42')
        ->and($applicator->injectedHeaderNames($basicPolicy))->toBe(['X-API-Key']);

    $oauthPolicy = SourcePolicy::default()
        ->withCredential('oauth', Credential::oauth2('tok-99', 'DPoP'));

    $oauthRequest = $applicator->applyToRequest($base, $oauthPolicy);
    expect($oauthRequest->getHeaderLine('Authorization'))->toBe('DPoP tok-99')
        ->and($applicator->injectedHeaderNames($oauthPolicy))->toBe([]);
});
