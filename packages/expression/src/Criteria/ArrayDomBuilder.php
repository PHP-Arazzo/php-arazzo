<?php

declare(strict_types=1);

namespace Alama\Arazzo\Expression\Criteria;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Projects a PHP array payload into a DOMDocument paired with a canonical
 * node-path map (`DOMNode::getNodePath()` => PHP array path) so XPath
 * evaluators can query array-shaped payloads safely without crashing.
 *
 * @internal stays out of the advertised contract; consumed by XpathPayloadMutator.
 */
final class ArrayDomBuilder
{
    public const SYNTHETIC_ROOT = '_root';

    private DOMDocument $doc;

    /** @var array<string, list<array-key>> */
    private array $pathMap = [];

    /**
     * @param  array<array-key, mixed>  $body
     * @return array{doc: DOMDocument, pathMap: array<string, list<array-key>>, wrapped: bool}|null
     */
    public function build(array $body): ?array
    {
        if ($body === []) {
            return null;
        }

        $this->doc = new DOMDocument();
        $this->pathMap = [];

        if (self::canUseSingleRoot($body)) {
            $rootKey = (string) array_key_first($body);
            $rootEl = $this->doc->createElement($rootKey);
            $this->doc->appendChild($rootEl);
            $this->recordNode($rootEl, [$rootKey]);
            $this->populateElement($rootEl, $body[$rootKey], [$rootKey]);

            return ['doc' => $this->doc, 'pathMap' => $this->pathMap, 'wrapped' => false];
        }

        $rootEl = $this->doc->createElement(self::SYNTHETIC_ROOT);
        $this->doc->appendChild($rootEl);
        $this->populateElement($rootEl, $body, []);

        return $rootEl->childNodes->length > 0
            ? ['doc' => $this->doc, 'pathMap' => $this->pathMap, 'wrapped' => true]
            : null;
    }

    public static function scalarText(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param  array<array-key, mixed>  $body
     */
    private static function canUseSingleRoot(array $body): bool
    {
        if (count($body) !== 1) {
            return false;
        }

        $key = array_key_first($body);
        if (!is_string($key) || !self::isValidTag($key)) {
            return false;
        }

        $val = $body[$key];

        return !(is_array($val) && $val !== [] && array_is_list($val));
    }

    /**
     * @param  list<array-key>  $path
     */
    private function populateElement(DOMElement $element, mixed $value, array $path): void
    {
        if (is_scalar($value)) {
            $element->appendChild($this->doc->createTextNode(self::scalarText($value)));

            return;
        }

        if (!is_array($value)) {
            return;
        }

        foreach ($value as $key => $child) {
            if (!is_string($key)) {
                continue;
            }

            if (str_starts_with($key, '@')) {
                $this->appendAttribute($element, $key, $child, [...$path, $key]);

                continue;
            }

            if (self::isValidTag($key)) {
                $this->appendChild($element, $key, $child, [...$path, $key]);
            }
        }
    }

    /**
     * @param  list<array-key>  $path
     */
    private function appendAttribute(DOMElement $element, string $key, mixed $value, array $path): void
    {
        $attrName = substr($key, 1);
        if (!self::isValidTag($attrName) || !is_scalar($value)) {
            return;
        }

        $attr = $element->setAttribute($attrName, self::scalarText($value));
        $this->recordNode($attr, $path);
    }

    /**
     * @param  list<array-key>  $path
     */
    private function appendChild(DOMElement $parent, string $tag, mixed $value, array $path): void
    {
        if (is_array($value) && $value !== [] && array_is_list($value)) {
            foreach ($value as $idx => $item) {
                $this->createAndPopulate($parent, $tag, $item, [...$path, $idx]);
            }

            return;
        }

        $this->createAndPopulate($parent, $tag, $value, $path);
    }

    /**
     * @param  list<array-key>  $path
     */
    private function createAndPopulate(DOMElement $parent, string $tag, mixed $value, array $path): void
    {
        $el = $this->doc->createElement($tag);
        $parent->appendChild($el);
        $this->recordNode($el, $path);
        $this->populateElement($el, $value, $path);
    }

    /**
     * @param  list<array-key>  $path
     */
    private function recordNode(DOMNode $node, array $path): void
    {
        $nodePath = $node->getNodePath();
        if ($nodePath !== null) {
            $this->pathMap[$nodePath] = $path;
        }
    }

    private static function isValidTag(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*$/', $name) === 1;
    }
}
