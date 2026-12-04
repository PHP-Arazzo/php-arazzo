<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression;

use Alama\Arazzo\Expression\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Xpath\DomXpathEvaluator;
use DOMDocument;
use DOMElement;

it('advertises xpath-10 only', function () {
    expect((new DomXpathEvaluator())->supportedVersions())->toBe(['xpath-10']);
});

it('queries XML with XPath 1.0', function () {
    $xml = '<root><item id="1">a</item><item id="2">b</item></root>';
    $result = (new DomXpathEvaluator())->query($xml, '//item[@id="2"]/text()', 'xpath-10');
    expect($result)->toBe('b');
});

it('rejects unsupported version', function () {
    (new DomXpathEvaluator())->query('<r/>', '/r', 'xpath-30');
})->throws(SelectorEvaluationException::class);

it('rejects non-XML input', function () {
    (new DomXpathEvaluator())->query(['not' => 'xml'], '/r', 'xpath-10');
})->throws(SelectorEvaluationException::class);

it('matches namespaced nodes when namespaces are registered', function () {
    $xml = '<ns:root xmlns:ns="http://example.com/ns"><ns:item>widget</ns:item></ns:root>';
    $result = (new DomXpathEvaluator())->query(
        $xml,
        '/ns:root/ns:item',
        'xpath-10',
        ['ns' => 'http://example.com/ns'],
    );
    expect($result)->toBe('widget');
});

test('it_handles_empty_xml_invalid_xpath_and_dom_node_context', function (): void {
    $evaluator = new DomXpathEvaluator();

    // Empty and whitespace-only XML throw SelectorEvaluationException (never \ValueError)
    foreach (['', '   ', "\n\t "] as $empty) {
        try {
            $evaluator->query($empty, '/root', 'xpath-10');
            expect(true)->toBeFalse();
        } catch (SelectorEvaluationException $e) {
            expect($e->codeId)->toBe('selector.xpath_requires_xml');
        }
    }

    // Malformed XML throws SelectorEvaluationException with zero warnings
    try {
        $evaluator->query('<root><unclosed>', '/root', 'xpath-10');
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('selector.xpath_requires_xml');
    }

    // Invalid XPath throws SelectorEvaluationException with zero PHP E_WARNING
    try {
        $evaluator->query('<root><item>a</item></root>', '///invalid[', 'xpath-10');
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('selector.invalid_xpath')
            ->and($e->getMessage())->toContain('///invalid[');
    }

    // Legitimate boolean false XPath returns false (never falsely throws)
    expect($evaluator->query('<root><item>a</item></root>', '1 = 2', 'xpath-10'))->toBeFalse()
        ->and($evaluator->query('<root><item>a</item></root>', 'boolean(//missing)', 'xpath-10'))->toBeFalse();

    // Multiple nodes and empty node list
    expect($evaluator->query('<root><item>a</item><item>b</item></root>', '//item', 'xpath-10'))->toBe(['a', 'b'])
        ->and($evaluator->query('<root><item>a</item></root>', '//missing', 'xpath-10'))->toBeNull();

    // DOMDocument and child DOMNode context honor relative XPath
    $doc = new DOMDocument();
    $doc->loadXML('<root><group id="g1"><name>Alpha</name></group><group id="g2"><name>Beta</name></group></root>');

    expect($evaluator->query($doc, 'count(//group)', 'xpath-10'))->toBe(2.0);

    $secondGroup = $doc->getElementsByTagName('group')->item(1);
    expect($secondGroup)->not->toBeNull();

    expect($evaluator->query($secondGroup, 'name/text()', 'xpath-10'))->toBe('Beta')
        ->and($evaluator->query($secondGroup, './@id', 'xpath-10'))->toBe('g2');

    // Detached DOMNode with null ownerDocument throws SelectorEvaluationException
    $detached = new DOMElement('orphan');
    try {
        $evaluator->query($detached, '.', 'xpath-10');
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('selector.xpath_requires_xml');
    }
});
