<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Expression\Xpath;

use Alama\Arazzo\Contracts\Exceptions\SelectorEvaluationException;
use Alama\Arazzo\Expression\Data\XpathBudget;
use Alama\Arazzo\Expression\Xpath\DomXpathEvaluator;
use Alama\Arazzo\Expression\Xpath\Xpath31Evaluator;
use DOMDocument;

test('it_rejects_doctype_and_enforces_xml_and_result_budgets', function (): void {
    $evaluator = new DomXpathEvaluator();

    // 1. Rejects <!DOCTYPE / <!ENTITY (case-insensitive) before DOMDocument::loadXML()
    $xxePayloads = [
        '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><root>&xxe;</root>',
        '<!doctype html><root>hi</root>',
        '<!DoCtYpE lol [<!EnTiTy lol1 "lol">]><root/>',
        '<!ENTITY standalone "val"><root/>',
        "<?xml version=\"1.0\"?><! \tDOCTYPE foo><root/>",
    ];

    foreach ($xxePayloads as $payload) {
        try {
            $evaluator->query($payload, '/root', 'xpath-10');
            expect(true)->toBeFalse();
        } catch (SelectorEvaluationException $e) {
            expect($e->codeId)->toBe('selector.xpath_doctype_forbidden');
        }

        try {
            $evaluator->matches($payload, '/root', 'xpath-10');
            expect(true)->toBeFalse();
        } catch (SelectorEvaluationException $e) {
            expect($e->codeId)->toBe('selector.xpath_doctype_forbidden');
        }
    }

    // 2. Rejects oversized XML payloads (byte-size cap)
    $tightXmlBudget = XpathBudget::defaults()->withMaxXmlBytes(64);
    $tightXmlEvaluator = new DomXpathEvaluator($tightXmlBudget);
    $oversizedXml = '<root>'.str_repeat('a', 100).'</root>';

    try {
        $tightXmlEvaluator->query($oversizedXml, '/root', 'xpath-10');
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('expression.xpath_budget')
            ->and($e->getMessage())->toContain('xmlBytes');
    }

    // 3. Rejects oversized XPath expressions (expression length cap)
    $tightXpathBudget = XpathBudget::defaults()->withMaxXpathLength(20);
    $tightXpathEvaluator = new DomXpathEvaluator($tightXpathBudget);
    $longSelector = '/root/'.str_repeat('a', 25);

    try {
        $tightXpathEvaluator->query('<root/>', $longSelector, 'xpath-10');
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('expression.xpath_budget')
            ->and($e->getMessage())->toContain('xpathLength');
    }

    // 4. Rejects result node sets exceeding maxResultNodes on both query() and matches()
    $tightResultBudget = XpathBudget::defaults()->withMaxResultNodes(3);
    $tightResultEvaluator = new DomXpathEvaluator($tightResultBudget);
    $manyItemsXml = '<root><i/><i/><i/><i/></root>';

    try {
        $tightResultEvaluator->query($manyItemsXml, '//i', 'xpath-10');
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('expression.xpath_budget')
            ->and($e->getMessage())->toContain('resultNodes');
    }

    try {
        $tightResultEvaluator->matches($manyItemsXml, '//i', 'xpath-10');
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('expression.xpath_budget')
            ->and($e->getMessage())->toContain('resultNodes');
    }

    // Within budget succeeds cleanly
    $threeItemsXml = '<root><i>1</i><i>2</i><i>3</i></root>';
    expect($tightResultEvaluator->query($threeItemsXml, '//i', 'xpath-10'))->toBe(['1', '2', '3'])
        ->and($tightResultEvaluator->matches($threeItemsXml, '//i', 'xpath-10'))->toBeTrue();
});

it('rejects UTF-16 NUL-padded DOCTYPE payloads, DOMDocument with doctype, and propagates budgets through Xpath31Evaluator', function (): void {
    $evaluator = new DomXpathEvaluator();

    // NUL-padded UTF-16-like DOCTYPE bypass attempt
    $nulPadded = implode("\0", str_split('<!DOCTYPE foo><root/>'));
    expect(fn () => $evaluator->query($nulPadded, '/root', 'xpath-10'))
        ->toThrow(SelectorEvaluationException::class);

    // Pre-built DOMDocument and child DOMNode carrying a DOCTYPE node
    $docWithDoctype = new DOMDocument();
    $docWithDoctype->loadXML('<!DOCTYPE root><root><item>x</item></root>', LIBXML_NONET);
    try {
        $evaluator->query($docWithDoctype, '//item', 'xpath-10');
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('selector.xpath_doctype_forbidden');
    }

    $childNode = $docWithDoctype->getElementsByTagName('item')->item(0);
    expect($childNode)->not->toBeNull();
    try {
        $evaluator->query($childNode, '.', 'xpath-10');
        expect(true)->toBeFalse();
    } catch (SelectorEvaluationException $e) {
        expect($e->codeId)->toBe('selector.xpath_doctype_forbidden');
    }

    // Xpath31Evaluator inherits DomXpathEvaluator budgets and DOCTYPE rejection
    $xpath31 = new Xpath31Evaluator(new DomXpathEvaluator(
        XpathBudget::defaults()->withMaxResultNodes(2),
    ));

    expect(fn () => $xpath31->query('<!DOCTYPE foo><root/>', '/root', 'xpath-31'))
        ->toThrow(SelectorEvaluationException::class)
        ->and(fn () => $xpath31->query('<root><a/><a/><a/></root>', '//a', 'xpath-31'))
        ->toThrow(SelectorEvaluationException::class)
        ->and($xpath31->query('<root><a>1</a><a>2</a></root>', '//a', 'xpath-31'))
        ->toBe(['1', '2']);
});
