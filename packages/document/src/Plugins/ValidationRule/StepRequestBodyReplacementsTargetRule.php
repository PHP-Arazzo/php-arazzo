<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\PayloadReplacement;
use Alama\Arazzo\Contracts\Spec\RequestBody;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * Validates `requestBody.replacements[*].target` syntax according to the
 * effective `targetSelectorType` (`jsonpointer`, `jsonpath`, or `xpath`).
 *
 * When `targetSelectorType` is omitted, defaults to `xpath` for XML media
 * types (`application/xml`, `text/xml`, `*+xml`) and `jsonpointer` otherwise
 * (Arazzo 1.1 §5.8.15.1).
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class StepRequestBodyReplacementsTargetRule implements ValidationRuleInterface
{
    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        foreach ($doc->workflows as $i => $w) {
            foreach ($w->steps as $j => $s) {
                $body = $s->io->requestBody;
                if ($body === null) {
                    continue;
                }

                $this->checkRequestBody($body, "/workflows/{$i}/steps/{$j}/requestBody/replacements", $errors);
            }
        }
    }

    private function checkRequestBody(RequestBody $body, string $basePath, ErrorCollector $errors): void
    {
        foreach ($body->replacements as $k => $item) {
            $type = self::resolveSelectorType($item, $body->contentType);
            $message = self::validateTarget($item->target, $type);
            if ($message !== null) {
                $errors->error($this->code(), $message, "{$basePath}/{$k}/target");
            }
        }
    }

    private static function resolveSelectorType(PayloadReplacement $item, ?string $contentType): string
    {
        $declared = $item->selectorType();
        if ($declared !== null) {
            return $declared;
        }

        return self::isXmlMediaType($contentType) ? 'xpath' : 'jsonpointer';
    }

    private static function validateTarget(string $target, string $type): ?string
    {
        return match ($type) {
            'jsonpointer' => self::isValidJsonPointer($target)
                ? null
                : "PayloadReplacement target '{$target}' must be a valid RFC 6901 JSON Pointer (empty string or starting with '/').",
            'jsonpath' => self::isValidJsonPath($target)
                ? null
                : "PayloadReplacement target '{$target}' must be a valid JSONPath expression starting with '\$'.",
            'xpath' => trim($target) !== ''
                ? null
                : "PayloadReplacement target '{$target}' must be a non-empty XPath expression.",
            default => null,
        };
    }

    private static function isValidJsonPointer(string $target): bool
    {
        if ($target === '') {
            return true;
        }

        return $target[0] === '/' && preg_match('/~(?![01])/', $target) !== 1;
    }

    private static function isValidJsonPath(string $target): bool
    {
        $trimmed = trim($target);

        return $trimmed !== '' && preg_match('/^\$(?=$|[.\[])/', $trimmed) === 1;
    }

    private static function isXmlMediaType(?string $contentType): bool
    {
        if ($contentType === null) {
            return false;
        }

        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $mediaType === 'application/xml'
            || $mediaType === 'text/xml'
            || str_ends_with($mediaType, '+xml');
    }

    public function code(): string
    {
        return 'step.request_body_replacements_target';
    }
}
