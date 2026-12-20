<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Soap\Execution;

use Alama\Arazzo\Protocol\Soap\Exceptions\SoapEnvelopeException;
use Alama\Arazzo\Protocol\Soap\Execution\SoapEnvelope;
use DOMDocument;

it('builds a SOAP 1.1 envelope carrying the operation element and scalar parameters', function (): void {
    $xml = (string) SoapEnvelope::build(
        operationName: 'Add',
        namespace: 'urn:calculator',
        parameters: ['a' => 5, 'b' => 3],
    );

    expect($xml)->toContain('soapenv:Envelope');
    expect($xml)->toContain('xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"');
    expect($xml)->toContain('<soapenv:Body>');
    expect($xml)->toContain('<tns:Add xmlns:tns="urn:calculator">');
    expect($xml)->toContain('<a>5</a>');
    expect($xml)->toContain('<b>3</b>');
    expect($xml)->toContain('</soapenv:Envelope>');
});

it('serialises booleans in XML lexical form instead of PHP cast form', function (): void {
    $xml = (string) SoapEnvelope::build('Flip', 'urn:flip', ['on' => true, 'off' => false]);

    expect($xml)->toContain('<on>true</on>');
    expect($xml)->toContain('<off>false</off>');
});

it('serialises nested arrays as nested elements', function (): void {
    $xml = (string) SoapEnvelope::build('Order', 'urn:orders', [
        'customer' => ['name' => 'Ada', 'vip' => true],
    ]);

    expect($xml)->toContain('<customer>');
    expect($xml)->toContain('<name>Ada</name>');
    expect($xml)->toContain('<vip>true</vip>');
});

it('emits a correlation element in the header when given', function (): void {
    $xml = (string) SoapEnvelope::build('Add', 'urn:calculator', ['a' => 1], correlationId: 'exec-123');

    expect($xml)->toContain('<soapenv:Header>');
    expect($xml)->toContain('<CorrelationId>exec-123</CorrelationId>');
});

it('switches to the SOAP 1.2 envelope namespace on request', function (): void {
    $xml = (string) SoapEnvelope::build('Add', 'urn:calculator', ['a' => 1], soapVersion: '1.2');

    expect($xml)->toContain('xmlns:soapenv="http://www.w3.org/2003/05/soap-envelope"');
    expect($xml)->not->toContain('schemas.xmlsoap.org/soap/envelope');
});

it('round-trips through DOMDocument::loadXML as well-formed XML', function (): void {
    $xml = (string) SoapEnvelope::build('Add', 'urn:calculator', ['a' => 1], correlationId: 'exec-123');

    $dom = new DOMDocument();
    expect($dom->loadXML($xml))->toBeTrue();
});

test('it_serializes_list_arrays_and_validates_element_names', function (): void {
    $xml = (string) SoapEnvelope::build('AddItems', 'urn:orders', [
        'items' => ['a', 'b'],
        'lines' => [
            ['sku' => 'A1', 'qty' => 2],
            ['sku' => 'B2', 'qty' => 1],
        ],
        'flags' => [true, null, false],
        'empty' => [],
    ]);

    expect($xml)
        ->toContain('<items>a</items><items>b</items>')
        ->toContain('<lines><sku>A1</sku><qty>2</qty></lines><lines><sku>B2</sku><qty>1</qty></lines>')
        ->toContain('<flags>true</flags><flags/><flags>false</flags>')
        ->toContain('<empty/>');

    $dom = new DOMDocument();
    expect($dom->loadXML($xml))->toBeTrue();

    expect(fn () => SoapEnvelope::build('Add', 'urn:calc', ['123bad' => 'v']))
        ->toThrow(SoapEnvelopeException::class, '123bad');
    expect(fn () => SoapEnvelope::build('Add', 'urn:calc', ['bad name' => 'v']))
        ->toThrow(SoapEnvelopeException::class, 'bad name');
    expect(fn () => SoapEnvelope::build('Add', 'urn:calc', ['' => 'v']))
        ->toThrow(SoapEnvelopeException::class);
    expect(fn () => SoapEnvelope::build('Add', 'urn:calc', ['nested' => [1 => 'sparse']]))
        ->toThrow(SoapEnvelopeException::class, '1');
    expect(fn () => SoapEnvelope::build('123Bad', 'urn:calc', ['a' => 1]))
        ->toThrow(SoapEnvelopeException::class, '123Bad');

    $loaded = SoapEnvelope::fromXml('<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><tns:Ping xmlns:tns="urn:ping"/></soapenv:Body></soapenv:Envelope>');
    expect((string) $loaded)->toContain('<tns:Ping');

    expect(fn () => SoapEnvelope::fromXml('   '))
        ->toThrow(SoapEnvelopeException::class, 'well-formed XML');
    expect(fn () => SoapEnvelope::fromXml('<not-well-formed'))
        ->toThrow(SoapEnvelopeException::class, 'well-formed XML');
});
