<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\AsyncApi\Execution;

use Alama\Arazzo\Contracts\Policy\SourcePolicy;

/**
 * Applies a source-addressed {@see SourcePolicy} server URL and variable
 * substitution to resolved AsyncAPI channel targets.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
readonly class AsyncApiSourcePolicyApplicator
{
    public function resolveTargetUrl(
        string $targetUrl,
        ?string $resolvedServer,
        ?SourcePolicy $policy,
    ): string {
        if ($policy === null) {
            return $targetUrl;
        }

        $override = $policy->server();
        if ($override === null || trim($override) === '') {
            return self::substituteVariables($targetUrl, $policy->serverVariables());
        }

        $baseUrl = rtrim(self::substituteVariables(trim($override), $policy->serverVariables()), '/');
        $relative = self::extractRelativeTarget($targetUrl, $resolvedServer);

        return $relative === '' ? $baseUrl : $baseUrl.'/'.ltrim($relative, '/');
    }

    /**
     * @param  array<string, string>  $variables
     */
    public function substituteServerVariables(string $template, array $variables): string
    {
        return self::substituteVariables($template, $variables);
    }

    private static function extractRelativeTarget(string $targetUrl, ?string $resolvedServer): string
    {
        if ($resolvedServer !== null && $resolvedServer !== '' && $resolvedServer !== $targetUrl) {
            $prefix = rtrim($resolvedServer, '/');
            if (str_starts_with($targetUrl, $prefix)) {
                return ltrim(substr($targetUrl, strlen($prefix)), '/');
            }
        }

        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $targetUrl) === 1) {
            $path = (string) parse_url($targetUrl, PHP_URL_PATH);
            $query = parse_url($targetUrl, PHP_URL_QUERY);

            return is_string($query) && $query !== '' ? ltrim($path, '/').'?'.$query : ltrim($path, '/');
        }

        return ltrim($targetUrl, '/');
    }

    /**
     * @param  array<string, string>  $variables
     */
    private static function substituteVariables(string $template, array $variables): string
    {
        foreach ($variables as $varName => $value) {
            $template = str_replace('{'.$varName.'}', $value, $template);
        }

        return $template;
    }
}
