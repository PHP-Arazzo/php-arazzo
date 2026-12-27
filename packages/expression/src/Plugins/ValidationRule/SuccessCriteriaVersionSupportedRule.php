<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\CriterionType;
use Alama\Arazzo\Contracts\Spec\Enum\ExpressionType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\SuccessCriterion;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Expression\Registries\SelectorPluginRegistry;
use Alama\Arazzo\Expression\Support\CriterionWalker;

/**
 * Guard the Expression Type Object `version` for `xpath` and `jsonpath`
 * criteria across steps, actions, and components.
 *
 * A recognised version that the bound selector plugin cannot actually apply
 * (such as `xpath-20`/`xpath-30`, or `draft-goessner-dispatch-jsonpath-00`
 * under the default RFC 9535 engine) is refused here rather than accepted by
 * validation and then failed at evaluation time.
 *
 * A criterion that omits `version` runs as the bound engine's default.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class SuccessCriteriaVersionSupportedRule implements ValidationRuleInterface
{
    /**
     * Versions the Expression Type Object recognises for XPath criteria.
     *
     * @var list<string>
     */
    private const XPATH_SPEC_VERSIONS = ['xpath-10', 'xpath-20', 'xpath-30', 'xpath-31'];

    /**
     * Versions the Expression Type Object recognises for JSONPath criteria in Arazzo 1.0.
     *
     * @var list<string>
     */
    private const JSONPATH_V1_0_VERSIONS = ['draft-goessner-dispatch-jsonpath-00'];

    /**
     * Versions the Expression Type Object recognises for JSONPath criteria in Arazzo 1.1+.
     *
     * @var list<string>
     */
    private const JSONPATH_V1_1_VERSIONS = ['rfc9535', 'draft-goessner-dispatch-jsonpath-00'];

    /**
     * @param  list<string>|null  $supportedVersions  XPath versions the bound evaluator can apply (null = query SelectorPluginRegistry).
     * @param  list<string>|null  $jsonPathVersions  JSONPath versions the bound evaluator can apply (null = query SelectorPluginRegistry).
     */
    public function __construct(
        private readonly ?array $supportedVersions = null,
        private readonly ?SelectorPluginRegistry $selectorRegistry = null,
        private readonly ?array $jsonPathVersions = null,
        private readonly CriterionWalker $walker = new CriterionWalker(),
    ) {}

    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        $registry = $this->selectorRegistry;
        $implemented = [];

        foreach ($this->walker->walk($doc) as $pointer => $criterion) {
            $type = $criterion->type;
            if ($criterion->version === null || ($type !== CriterionType::XPath && $type !== CriterionType::JsonPath)) {
                continue;
            }

            if (!isset($implemented[$type->value])) {
                $implemented[$type->value] = $this->resolveSupported($type, $registry);
            }

            $this->validateVersion(
                $criterion,
                self::specVersionsFor($type, $doc->specVersion),
                $implemented[$type->value],
                "{$pointer}/type/version",
                $errors,
            );
        }
    }

    public function code(): string
    {
        return 'step.success_criteria_version_supported';
    }

    /**
     * @return list<string>
     */
    private function resolveSupported(CriterionType $type, ?SelectorPluginRegistry &$registry): array
    {
        $override = $type === CriterionType::XPath ? $this->supportedVersions : $this->jsonPathVersions;
        if ($override !== null) {
            return $override;
        }

        $registry ??= SelectorPluginRegistry::make();
        $exprType = $type === CriterionType::XPath ? ExpressionType::XPath : ExpressionType::JsonPath;

        return $registry->supportedVersions($exprType);
    }

    /**
     * @return list<string>
     */
    private static function specVersionsFor(CriterionType $type, SpecVersion $specVersion): array
    {
        if ($type === CriterionType::XPath) {
            return self::XPATH_SPEC_VERSIONS;
        }

        return $specVersion === SpecVersion::V1_0
            ? self::JSONPATH_V1_0_VERSIONS
            : self::JSONPATH_V1_1_VERSIONS;
    }

    /**
     * @param  list<string>  $specVersions
     * @param  list<string>  $implemented
     */
    private function validateVersion(
        SuccessCriterion $criterion,
        array $specVersions,
        array $implemented,
        string $pointer,
        ErrorCollector $errors,
    ): void {
        $version = $criterion->version ?? '';
        $isJsonPath = $criterion->type === CriterionType::JsonPath;
        $type = $isJsonPath ? 'jsonpath' : 'xpath';
        $label = $isJsonPath ? 'JSONPath' : 'XPath';

        if (!in_array($version, $specVersions, true)) {
            $errors->error(
                $this->code(),
                "criterion type '{$type}' version '{$version}' is not a recognised {$label} version (allowed: ".implode(', ', $specVersions).').',
                $pointer,
            );

            return;
        }

        if (!in_array($version, $implemented, true)) {
            $supported = $implemented !== [] ? implode(', ', $implemented) : 'none';
            $errors->error(
                $this->code(),
                "criterion type '{$type}' version '{$version}' is recognised by the specification but not implemented by this evaluator (supports: {$supported}). Pin a supported version, or omit the version to run as the engine default.",
                $pointer,
            );
        }
    }
}
