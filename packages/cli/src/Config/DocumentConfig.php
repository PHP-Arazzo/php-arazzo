<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Contracts\Interfaces\DocumentInterface;
use Alama\Arazzo\Contracts\Validation\ValidatorPolicy;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use stdClass;

/**
 * Immutable document parsing, validation, and source-fetching policy bundle
 * inside {@see CliConfig}.
 */
final readonly class DocumentConfig
{
    private const string DECODE_POLICY_CLASS = 'Alama\Arazzo\Document\Parser\DecodePolicy';

    private const string YAML_POLICY_CLASS = 'Alama\Arazzo\Document\Parser\YamlPolicy';

    public object $decode;

    public object $yaml;

    public function __construct(
        public ValidatorPolicy $validation = new ValidatorPolicy(),
        ?object $decode = null,
        ?object $yaml = null,
        public FetchPolicy $fetch = new FetchPolicy(),
    ) {
        $this->decode = $decode ?? self::defaultObject(self::DECODE_POLICY_CLASS);
        $this->yaml = $yaml ?? self::defaultObject(self::YAML_POLICY_CLASS);
    }

    public static function default(): self
    {
        return new self();
    }

    public function withValidation(ValidatorPolicy $validation): self
    {
        return $this->with(validation: $validation);
    }

    public function withDecode(object $decode): self
    {
        return $this->with(decode: $decode);
    }

    public function withYaml(object $yaml): self
    {
        return $this->with(yaml: $yaml);
    }

    public function withFetch(FetchPolicy $fetch): self
    {
        return $this->with(fetch: $fetch);
    }

    public function applyDecodePolicy(DocumentInterface $docFacade, string $wither = 'withDecodePolicy'): DocumentInterface
    {
        $decode = $this->decode;
        if (method_exists($decode, 'withYamlPolicy')) {
            $updatedDecode = $decode->withYamlPolicy($this->yaml);
            if (is_object($updatedDecode)) {
                $decode = $updatedDecode;
            }
        }

        if (!method_exists($docFacade, $wither)) {
            return $docFacade;
        }

        $updated = $docFacade->{$wither}($decode);

        return $updated instanceof DocumentInterface ? $updated : $docFacade;
    }

    private function with(
        ?ValidatorPolicy $validation = null,
        ?object $decode = null,
        ?object $yaml = null,
        ?FetchPolicy $fetch = null,
    ): self {
        return new self(
            validation: $validation ?? $this->validation,
            decode: $decode ?? $this->decode,
            yaml: $yaml ?? $this->yaml,
            fetch: $fetch ?? $this->fetch,
        );
    }

    private static function defaultObject(string $className): object
    {
        if (class_exists($className) && method_exists($className, 'default')) {
            $instance = $className::default();
            if (is_object($instance)) {
                return $instance;
            }
        }

        return new stdClass();
    }
}
