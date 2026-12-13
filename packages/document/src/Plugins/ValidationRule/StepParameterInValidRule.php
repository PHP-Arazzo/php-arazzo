<?php

declare(strict_types=1);

namespace Alama\Arazzo\Document\Plugins\ValidationRule;

use Alama\Arazzo\Contracts\Attributes\AsValidationRulePlugin;
use Alama\Arazzo\Contracts\Interfaces\ValidationRuleInterface;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Enum\ParameterIn;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\Parameter;
use Alama\Arazzo\Contracts\Spec\Reusable;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;
use Alama\Arazzo\Contracts\Validation\SymbolTable;

/**
 * @internal stays out of the advertised contract; not part of the public API surface
 */
#[AsValidationRulePlugin]
final class StepParameterInValidRule implements ValidationRuleInterface
{
    /** @var list<ParameterIn> */
    private const SPEC_V1_0_IN = [ParameterIn::Path, ParameterIn::Query, ParameterIn::Header, ParameterIn::Cookie];

    /** @var list<ParameterIn> */
    private const SPEC_V1_1_IN = [
        ParameterIn::Path,
        ParameterIn::Query,
        ParameterIn::Header,
        ParameterIn::Cookie,
        ParameterIn::Querystring,
    ];

    /** @var list<ParameterIn> */
    private const V1_0_IN = [ParameterIn::Path, ParameterIn::Query, ParameterIn::Header, ParameterIn::Cookie];

    /** @var list<ParameterIn> */
    private const V1_1_IN = [
        ParameterIn::Path,
        ParameterIn::Query,
        ParameterIn::Header,
        ParameterIn::Cookie,
        ParameterIn::Body,
        ParameterIn::Querystring,
        ParameterIn::Metadata,
        ParameterIn::Variable,
    ];

    public function __construct(
        private readonly bool $conformance = false,
    ) {}

    public function check(ArazzoDocument $doc, SymbolTable $symbols, ErrorCollector $errors): void
    {
        $isConformance = $this->conformance || $symbols->conformance;

        foreach ($doc->workflows as $wi => $w) {
            // Workflow-level parameters (Arazzo 1.1)
            foreach ($w->parameters as $pi => $p) {
                $this->checkParameter($p, $doc, $errors, "/workflows/{$wi}/parameters/{$pi}/in", $isConformance);
            }
            foreach ($w->steps as $si => $s) {
                foreach ($s->io->parameters as $pi => $p) {
                    $this->checkParameter($p, $doc, $errors, "/workflows/{$wi}/steps/{$si}/parameters/{$pi}/in", $isConformance);
                }
            }
        }

        foreach ($doc->components->parameters as $name => $p) {
            $this->checkParameter($p, $doc, $errors, "/components/parameters/{$name}/in", $isConformance);
        }
    }

    private function checkParameter(Parameter|Reusable $p, ArazzoDocument $doc, ErrorCollector $errors, string $path, bool $isConformance): void
    {
        if ($p instanceof Reusable || $p->in === null) {
            return;
        }

        if ($isConformance) {
            $this->checkConformance($p, $p->in, $doc, $errors, $path);

            return;
        }

        $allowed = $doc->specVersion === SpecVersion::V1_0 ? self::V1_0_IN : self::V1_1_IN;
        if (in_array($p->in, $allowed, true)) {
            return;
        }

        $message = $p->in === ParameterIn::Querystring
            ? "Parameter 'in' value 'querystring' requires Arazzo 1.1.0."
            : "Parameter 'in' value '{$p->in->value}' is not allowed in Arazzo {$doc->arazzo}.";

        $errors->error($this->code(), $message, $path);
    }

    private function checkConformance(Parameter $p, ParameterIn $in, ArazzoDocument $doc, ErrorCollector $errors, string $path): void
    {
        $raw = $p->rawIn ?? $in->value;
        $isExtension = str_starts_with($raw, 'x-');
        $allowed = $doc->specVersion === SpecVersion::V1_0 ? self::SPEC_V1_0_IN : self::SPEC_V1_1_IN;

        if (!$isExtension && in_array($in, $allowed, true)) {
            return;
        }

        $message = !$isExtension && $in === ParameterIn::Querystring
            ? "Parameter 'in' value 'querystring' requires Arazzo 1.1.0."
            : "Parameter 'in' value '{$raw}' is a non-spec extension and not allowed in strict conformance mode.";

        $errors->error($this->code(), $message, $path);
    }

    public function code(): string
    {
        return 'step.parameter_in_valid';
    }
}
