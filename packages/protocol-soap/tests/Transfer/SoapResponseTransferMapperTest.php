<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Soap\Transfer;

use Alama\Arazzo\Protocol\Soap\Transfer\SoapResponseTransferMapper;
use DOMDocument;
use GuzzleHttp\Psr7\Response;

it('maps a successful SOAP response to an xml view without fault or error meta', function (): void {
    $body = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soapenv:Body><ns:AddResponse xmlns:ns="urn:calculator"><ns:result>5</ns:result></ns:AddResponse></soapenv:Body>'
        .'</soapenv:Envelope>';
    $response = new Response(200, ['Content-Type' => 'text/xml; charset=utf-8'], $body);

    $transfer = (new SoapResponseTransferMapper())->map($response);

    expect($transfer->status())->toBe(200);
    expect($transfer->hasView('xml'))->toBeTrue();
    expect($transfer->view('xml'))->toBeInstanceOf(DOMDocument::class);
    expect($transfer->meta())->toBe([]);
    expect($transfer->headers()['Content-Type'])->toBe('text/xml; charset=utf-8');
    expect($transfer->rawBody())->toBe($body);
});

it('maps a SOAP 1.1 fault envelope into soap.faultcode and soap.faultstring meta', function (): void {
    $body = '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soapenv:Body><soapenv:Fault><faultcode>soapenv:Client</faultcode>'
        .'<faultstring>Invalid argument a</faultstring></soapenv:Fault></soapenv:Body></soapenv:Envelope>';

    $transfer = (new SoapResponseTransferMapper())->map(new Response(200, [], $body));

    expect($transfer->hasView('xml'))->toBeTrue();
    expect($transfer->meta()['soap.faultcode'])->toBe('soapenv:Client');
    expect($transfer->meta()['soap.faultstring'])->toBe('Invalid argument a');
    expect($transfer->meta())->not->toHaveKey('error');
});

it('maps a SOAP 1.2 fault envelope (Code/Value + Reason/Text)', function (): void {
    $body = '<soap:Envelope xmlns:soap="http://www.w3.org/2003/05/soap-envelope">'
        .'<soap:Body><soap:Fault><soap:Code><soap:Value>soap:Sender</soap:Value></soap:Code>'
        .'<soap:Reason><soap:Text xml:lang="en">Quantity must be positive</soap:Text></soap:Reason></soap:Fault>'
        .'</soap:Body></soap:Envelope>';

    $transfer = (new SoapResponseTransferMapper())->map(new Response(200, [], $body));

    expect($transfer->meta()['soap.faultcode'])->toBe('soap:Sender');
    expect($transfer->meta()['soap.faultstring'])->toBe('Quantity must be positive');
});

it('flags unparsable bodies with a meta error and no xml view', function (): void {
    $transfer = (new SoapResponseTransferMapper())->map(new Response(200, [], 'this is not xml at all'));

    expect($transfer->hasView('xml'))->toBeFalse();
    expect($transfer->meta()['error'])->not->toBeNull();
    expect($transfer->rawBody())->toBe('this is not xml at all');
});

dataset('soap fault envelopes on http 500 and 400', [
    'SOAP 1.1 on HTTP 500' => [
        500,
        '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            .'<soap:Body><soap:Fault><faultcode>soap:Client</faultcode><faultstring>Bad input</faultstring>'
            .'<faultactor>https://soap.example/calculator</faultactor>'
            .'<detail><e:Err xmlns:e="urn:errors">a must be positive</e:Err></detail>'
            .'</soap:Fault></soap:Body></soap:Envelope>',
        [
            'soap.faultcode' => 'soap:Client',
            'soap.faultstring' => 'Bad input',
            'soap.faultactor' => 'https://soap.example/calculator',
            'soap.faultdetail' => '<e:Err xmlns:e="urn:errors">a must be positive</e:Err>',
        ],
    ],
    'SOAP 1.2 Sender on HTTP 400' => [
        400,
        '<env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope">'
            .'<env:Body><env:Fault>'
            .'<env:Code><env:Value>env:Sender</env:Value>'
            .'<env:Subcode><env:Value xmlns:m="urn:errors">m:InvalidQuantity</env:Value></env:Subcode></env:Code>'
            .'<env:Reason><env:Text xml:lang="en">Quantity must be positive</env:Text></env:Reason>'
            .'<env:Role>https://soap.example/role/validator</env:Role>'
            .'<env:Detail><m:Max xmlns:m="urn:errors">10</m:Max></env:Detail>'
            .'</env:Fault></env:Body></env:Envelope>',
        [
            'soap.faultcode' => 'env:Sender',
            'soap.faultstring' => 'Quantity must be positive',
            'soap.faultsubcode' => 'm:InvalidQuantity',
            'soap.faultactor' => 'https://soap.example/role/validator',
            'soap.faultdetail' => '<m:Max xmlns:m="urn:errors">10</m:Max>',
        ],
    ],
    'SOAP 1.2 Receiver on HTTP 500' => [
        500,
        '<env:Envelope xmlns:env="http://www.w3.org/2003/05/soap-envelope">'
            .'<env:Body><env:Fault>'
            .'<env:Code><env:Value>env:Receiver</env:Value></env:Code>'
            .'<env:Reason><env:Text xml:lang="en">Backend exploded</env:Text></env:Reason>'
            .'</env:Fault></env:Body></env:Envelope>',
        [
            'soap.faultcode' => 'env:Receiver',
            'soap.faultstring' => 'Backend exploded',
        ],
    ],
]);

test('it_parses_soap_11_and_12_faults_on_http_500_and_400', function (int $status, string $body, array $expectedMeta): void {
    $transfer = (new SoapResponseTransferMapper())->map(new Response($status, ['Content-Type' => 'text/xml'], $body));

    expect($transfer->status())->toBe($status);
    expect($transfer->hasView('xml'))->toBeTrue();
    expect($transfer->view('xml'))->toBeInstanceOf(DOMDocument::class);
    expect($transfer->meta())->toBe($expectedMeta);
    expect($transfer->hasFailure())->toBeTrue();
    expect($transfer->failureCategory())->toBe('soap-fault');
})->with('soap fault envelopes on http 500 and 400');

it('keeps non-XML HTTP 500 and 400 bodies classified as transport errors', function (int $status, string $body): void {
    $transfer = (new SoapResponseTransferMapper())->map(new Response($status, ['Content-Type' => 'text/html'], $body));

    expect($transfer->status())->toBe($status);
    expect($transfer->hasView('xml'))->toBeFalse();
    expect($transfer->meta())->toHaveKey('error');
    expect($transfer->meta())->not->toHaveKey('soap.faultcode');
    expect($transfer->failureCategory())->toBe('transport');
})->with([
    'HTML HTTP 500' => [500, '<html><body>Internal Server Error'],
    'HTML HTTP 400' => [400, '<html><body>Bad Request'],
    'empty HTTP 500' => [500, ''],
]);

it('keeps XML HTTP 500 bodies without a SOAP Fault classified as transport errors', function (): void {
    $body = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><Oops/></soap:Body></soap:Envelope>';

    $transfer = (new SoapResponseTransferMapper())->map(new Response(500, [], $body));

    expect($transfer->hasView('xml'))->toBeFalse();
    expect($transfer->meta())->toHaveKey('error');
    expect($transfer->failureCategory())->toBe('transport');
});

it('does not classify SOAP Fault envelopes on other non-2xx statuses as soap faults', function (): void {
    $body = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><soap:Fault><faultcode>soap:Server</faultcode><faultstring>Bad gateway</faultstring></soap:Fault></soap:Body></soap:Envelope>';

    $transfer = (new SoapResponseTransferMapper())->map(new Response(502, [], $body));

    expect($transfer->hasView('xml'))->toBeFalse();
    expect($transfer->failureCategory())->toBe('transport');
});

it('ignores Fault elements that are not direct children of the SOAP Body', function (): void {
    $body = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><ns:Result xmlns:ns="urn:x"><ns:Fault><faultcode>nope</faultcode></ns:Fault></ns:Result></soap:Body></soap:Envelope>';

    $transfer = (new SoapResponseTransferMapper())->map(new Response(200, [], $body));

    expect($transfer->hasView('xml'))->toBeTrue();
    expect($transfer->meta())->toBe([]);
});

it('leaves no libxml errors behind after parsing a malformed HTTP 500 body', function (): void {
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();

    try {
        (new SoapResponseTransferMapper())->map(new Response(500, [], '<soap:Envelope><unclosed>'));

        expect(libxml_get_errors())->toBe([]);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
});

it('falls back to a transport error when an HTTP 500 SOAP Fault lacks a faultcode', function (): void {
    $body = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><soap:Fault><faultstring>No code</faultstring></soap:Fault></soap:Body></soap:Envelope>';

    $transfer = (new SoapResponseTransferMapper())->map(new Response(500, [], $body));

    expect($transfer->hasView('xml'))->toBeFalse();
    expect($transfer->failureCategory())->toBe('transport');
    expect($transfer->meta())->toHaveKey('error');
});

it('omits empty optional fault detail elements on SOAP Fault envelopes', function (): void {
    $body = '<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><soap:Fault><faultcode>soap:Server</faultcode><faultstring>Boom</faultstring><detail>   </detail></soap:Fault></soap:Body></soap:Envelope>';

    $transfer = (new SoapResponseTransferMapper())->map(new Response(500, [], $body));

    expect($transfer->failureCategory())->toBe('soap-fault');
    expect($transfer->meta())->toBe([
        'soap.faultcode' => 'soap:Server',
        'soap.faultstring' => 'Boom',
    ]);
});
