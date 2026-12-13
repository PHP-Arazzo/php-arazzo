<?php

declare(strict_types=1);

use Alama\Arazzo\Protocol\Http\Execution\RequestCredentialRedactor;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Uri;

it('redacts userinfo passwords, sensitive query keys, and explicit query keys in URLs', function (): void {
    // Plain URL with no query or userinfo passes through unchanged.
    expect(RequestCredentialRedactor::redactUrl(new Uri('https://api.example.com/items')))
        ->toBe('https://api.example.com/items');

    // Userinfo without password is untouched; userinfo with password is redacted.
    expect(RequestCredentialRedactor::redactUrl(new Uri('https://alice@api.example.com/items')))
        ->toBe('https://alice@api.example.com/items')
        ->and(RequestCredentialRedactor::redactUrl(new Uri('https://alice:hunter2@api.example.com/items')))
        ->toBe('https://alice:REDACTED@api.example.com/items');

    // Built-in sensitive query params, explicit custom params, and empty segments are handled safely.
    $uri = new Uri('https://api.example.com/items?limit=10&&api_key=secret1&custom_sig=secret2&flag');
    expect(RequestCredentialRedactor::redactUrl($uri, ['custom_sig', '  ']))
        ->toBe('https://api.example.com/items?limit=10&&api_key=REDACTED&custom_sig=REDACTED&flag');
});

it('redacts raw URLs and encoded or decoded query credential pairs inside error messages', function (): void {
    // URI without query leaves message untouched.
    $plainUri = new Uri('https://api.example.com/items');
    expect(RequestCredentialRedactor::redactMessage('Timed out calling https://api.example.com/items', $plainUri))
        ->toBe('Timed out calling https://api.example.com/items');

    // Full URL replacement and standalone encoded/decoded query-pair scrubbing.
    $secretUri = new Uri('https://api.example.com/items?flag&empty=&limit=5&api_key=top%20secret');
    $msg = 'Failed https://api.example.com/items?flag&empty=&limit=5&api_key=top%20secret (raw api_key=top%20secret, decoded api_key=top secret, limit=5)';

    $redacted = RequestCredentialRedactor::redactMessage($msg, $secretUri, ['api_key']);

    expect($redacted)->not->toContain('top%20secret')
        ->and($redacted)->not->toContain('top secret')
        ->and($redacted)->toContain('api_key=REDACTED')
        ->and($redacted)->toContain('limit=5');
});

it('strips credential headers, query params, and cookies while preserving non-secret request data', function (): void {
    // Request without query or Cookie header handles strip calls cleanly.
    $bare = new Request('GET', 'https://api.example.com/items', ['Authorization' => 'Bearer tok', 'X-Keep' => '1']);
    $strippedBare = RequestCredentialRedactor::stripCredentials($bare, ['Authorization', ''], ['api_key'], ['sid']);

    expect($strippedBare->hasHeader('Authorization'))->toBeFalse()
        ->and($strippedBare->getHeaderLine('X-Keep'))->toBe('1')
        ->and((string) $strippedBare->getUri())->toBe('https://api.example.com/items');

    // Mixed cookies keep non-secret entries and skip empty segments; query strips only target keys.
    $mixed = new Request('GET', 'https://api.example.com/items?limit=10&api_key=secret', [
        'Cookie' => 'theme=dark; ; sid=cookie-secret',
    ]);
    $strippedMixed = RequestCredentialRedactor::stripCredentials($mixed, [], ['api_key', ' '], ['sid', ' ']);

    expect((string) $strippedMixed->getUri())->toBe('https://api.example.com/items?limit=10')
        ->and($strippedMixed->getHeaderLine('Cookie'))->toBe('theme=dark');

    // When all cookies are credentials, the Cookie header is removed completely.
    $onlySecretCookie = new Request('GET', 'https://api.example.com/items', ['Cookie' => 'sid=cookie-secret']);
    $strippedCookie = RequestCredentialRedactor::stripCredentials($onlySecretCookie, [], [], ['sid']);

    expect($strippedCookie->hasHeader('Cookie'))->toBeFalse();
});
