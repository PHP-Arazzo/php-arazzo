<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Data;

/**
 * Admission budget for XML DOM parsing and XPath evaluation.
 *
 * Bounds XML payload byte size, XPath expression length, and result node-list
 * size so untrusted XML or XPath expressions cannot exhaust worker CPU or memory.
 *
 * @internal stays out of the advertised contract; consumed by DomXpathEvaluator.
 */
final readonly class XpathBudget
{
    public const int DEFAULT_MAX_XML_BYTES = 1_048_576;

    public const int DEFAULT_MAX_XPATH_LEN = 1_000;

    public const int DEFAULT_MAX_RESULT_NODES = 1_000;

    public function __construct(
        public int $maxXmlBytes = self::DEFAULT_MAX_XML_BYTES,
        public int $maxXpathLength = self::DEFAULT_MAX_XPATH_LEN,
        public int $maxResultNodes = self::DEFAULT_MAX_RESULT_NODES,
    ) {}

    public static function defaults(): self
    {
        return new self();
    }

    public function withMaxXmlBytes(int $maxXmlBytes): self
    {
        return $this->with(maxXmlBytes: $maxXmlBytes);
    }

    public function withMaxXpathLength(int $maxXpathLength): self
    {
        return $this->with(maxXpathLength: $maxXpathLength);
    }

    public function withMaxResultNodes(int $maxResultNodes): self
    {
        return $this->with(maxResultNodes: $maxResultNodes);
    }

    private function with(
        ?int $maxXmlBytes = null,
        ?int $maxXpathLength = null,
        ?int $maxResultNodes = null,
    ): self {
        return new self(
            maxXmlBytes: $maxXmlBytes ?? $this->maxXmlBytes,
            maxXpathLength: $maxXpathLength ?? $this->maxXpathLength,
            maxResultNodes: $maxResultNodes ?? $this->maxResultNodes,
        );
    }
}
