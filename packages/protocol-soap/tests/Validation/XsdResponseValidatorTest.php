<?php

declare(strict_types=1);

namespace Alama\Arazzo\Tests\Protocol\Soap\Validation;

use Alama\Arazzo\Contracts\Exceptions\SchemaValidationException;
use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Components;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Step;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\StepTarget;
use Alama\Arazzo\Protocol\Soap\Execution\WsdlOperationResolver;
use Alama\Arazzo\Protocol\Soap\Normalizer\WsdlSourceNormalizer;
use Alama\Arazzo\Protocol\Soap\Validation\XsdResponseValidator;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use Alama\Arazzo\Sources\Resolver\Fetchers\LocalFetcher;
use DOMDocument;

const XSD_ORDERS_WSDL = __DIR__.'/../../../sources/tests/fixtures/order-service.wsdl';

function xsdValidator(): XsdResponseValidator
{
    return new XsdResponseValidator(
        new WsdlOperationResolver(fetcher: new LocalFetcher(FetchPolicy::default()->withAllowAbsoluteLocalPaths(true)), normalizer: new WsdlSourceNormalizer()),
    );
}

function xsdValidatorStep(string $operationName, array $sources): array
{
    $document = new ArazzoDocument(
        '1.0.0',
        new Info('T', null, null, '1'),
        $sources,
        [],
        new Components([], [], [], []),
        [],
    );

    return [$document, new Step('get', null, new StepTarget(operationName: $operationName), new StepFlow(), new StepIo())];
}

function xsdResponseEnvelope(string $bodyXml): DOMDocument
{
    $dom = new DOMDocument();
    $dom->loadXML(
        '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soapenv:Body>'.$bodyXml.'</soapenv:Body></soapenv:Envelope>',
    );

    return $dom;
}

function xsdWriteTempFile(string $prefix, string $contents): string
{
    $path = tempnam(sys_get_temp_dir(), $prefix);
    expect($path)->toBeString();
    file_put_contents($path, $contents);

    return $path;
}

function xsdFileUri(string $path): string
{
    return 'file:///'.ltrim(str_replace('\\', '/', $path), '/');
}

function xsdWsdlWithImport(string $namespace, string $schemaLocation): string
{
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<definitions xmlns="http://schemas.xmlsoap.org/wsdl/"
             xmlns:tns="urn:orders"
             xmlns:soap="http://schemas.xmlsoap.org/wsdl/soap/"
             xmlns:xsd="http://www.w3.org/2001/XMLSchema"
             name="OrderService"
             targetNamespace="urn:orders">
    <types>
        <xsd:schema targetNamespace="urn:orders">
            <xsd:import namespace="{$namespace}" schemaLocation="{$schemaLocation}"/>
            <xsd:element name="GetOrder">
                <xsd:complexType>
                    <xsd:sequence>
                        <xsd:element name="orderId" type="xsd:string"/>
                    </xsd:sequence>
                </xsd:complexType>
            </xsd:element>
            <xsd:element name="GetOrderResponse">
                <xsd:complexType>
                    <xsd:sequence>
                        <xsd:element name="status" type="xsd:string"/>
                        <xsd:element name="total" type="xsd:decimal"/>
                    </xsd:sequence>
                </xsd:complexType>
            </xsd:element>
        </xsd:schema>
    </types>
    <message name="GetOrderSoapIn">
        <part name="parameters" element="tns:GetOrder"/>
    </message>
    <message name="GetOrderSoapOut">
        <part name="parameters" element="tns:GetOrderResponse"/>
    </message>
    <portType name="OrderPortType">
        <operation name="GetOrder">
            <input message="tns:GetOrderSoapIn"/>
            <output message="tns:GetOrderSoapOut"/>
        </operation>
    </portType>
    <binding name="OrderBinding" type="tns:OrderPortType">
        <soap:binding style="document" transport="http://schemas.xmlsoap.org/soap/http"/>
        <operation name="GetOrder">
            <soap:operation soapAction="urn:orders:GetOrder" style="document"/>
            <input><soap:body use="literal"/></input>
            <output><soap:body use="literal"/></output>
        </operation>
    </binding>
    <service name="OrderService">
        <port name="OrderPort" binding="tns:OrderBinding">
            <soap:address location="https://orders.example.test/soap"/>
        </port>
    </service>
</definitions>
XML;
}

it('passes a response that conforms to the inline XSD schema', function (): void {
    $validator = xsdValidator();
    [$document, $step] = xsdValidatorStep(
        '$sourceDescriptions.orders.GetOrder',
        [new SourceDescription('orders', XSD_ORDERS_WSDL, SourceType::Wsdl)],
    );

    expect(fn () => $validator->validateResponseSchema(
        $step,
        200,
        'text/xml; charset=utf-8',
        xsdResponseEnvelope('<tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status><total>12.50</total></tns:GetOrderResponse>'),
        $document,
    ))->not->toThrow(SchemaValidationException::class);
});

it('throws when the response is missing a required element', function (): void {
    $validator = xsdValidator();
    [$document, $step] = xsdValidatorStep(
        '$sourceDescriptions.orders.GetOrder',
        [new SourceDescription('orders', XSD_ORDERS_WSDL, SourceType::Wsdl)],
    );

    expect(fn () => $validator->validateResponseSchema(
        $step,
        200,
        'text/xml; charset=utf-8',
        xsdResponseEnvelope('<tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status></tns:GetOrderResponse>'),
        $document,
    ))->toThrow(SchemaValidationException::class, "for step 'get'");
});

it('throws with the libxml details when an element has the wrong type', function (): void {
    $validator = xsdValidator();
    [$document, $step] = xsdValidatorStep(
        '$sourceDescriptions.orders.GetOrder',
        [new SourceDescription('orders', XSD_ORDERS_WSDL, SourceType::Wsdl)],
    );

    $caught = null;
    try {
        $validator->validateResponseSchema(
            $step,
            200,
            'text/xml; charset=utf-8',
            xsdResponseEnvelope('<tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status><total>not-a-number</total></tns:GetOrderResponse>'),
            $document,
        );
    } catch (SchemaValidationException $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull();
    expect($caught->violations)->not->toBeEmpty();
    expect($caught->violations[0]['path'])->toContain('line ');
    expect(implode(' ', array_column($caught->violations, 'message')))->toContain('not-a-number');
});

it('passes through when the step does not reference a WSDL source', function (): void {
    $validator = xsdValidator();
    [$document, $step] = xsdValidatorStep(
        '$sourceDescriptions.rest.GetOrder',
        [new SourceDescription('rest', 'https://api.example.test/openapi.json', SourceType::Openapi)],
    );

    expect(fn () => $validator->validateResponseSchema(
        $step,
        200,
        'application/json',
        xsdResponseEnvelope('<nonsense/>'),
        $document,
    ))->not->toThrow(SchemaValidationException::class);
});

it('passes through when the decoded body is not a DOM document', function (): void {
    $validator = xsdValidator();
    [$document, $step] = xsdValidatorStep(
        '$sourceDescriptions.orders.GetOrder',
        [new SourceDescription('orders', XSD_ORDERS_WSDL, SourceType::Wsdl)],
    );

    expect(fn () => $validator->validateResponseSchema(
        $step,
        200,
        'text/xml; charset=utf-8',
        ['parsed' => true],
        $document,
    ))->not->toThrow(SchemaValidationException::class);
});

it('blocks external xsd import fetches', function (): void {
    $validator = xsdValidator();
    $externalXsdPath = xsdWriteTempFile(
        'arazzo_ext_xsd_',
        '<xsd:schema xmlns:xsd="http://www.w3.org/2001/XMLSchema" targetNamespace="urn:ext"><xsd:element name="Secret" type="xsd:string"/></xsd:schema>',
    );
    $fileWsdlPath = xsdWriteTempFile('arazzo_file_wsdl_', xsdWsdlWithImport('urn:ext', xsdFileUri($externalXsdPath)));
    $httpWsdlPath = xsdWriteTempFile('arazzo_http_wsdl_', xsdWsdlWithImport('urn:evil', 'http://169.254.169.254/evil.xsd'));

    $validEnvelope = xsdResponseEnvelope('<tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status><total>12.50</total></tns:GetOrderResponse>');
    $priorLoader = libxml_get_external_entity_loader();

    try {
        // 1. Local file:// import must be refused even when no custom loader is registered.
        libxml_set_external_entity_loader(null);
        [$fileDoc, $fileStep] = xsdValidatorStep(
            '$sourceDescriptions.orders.GetOrder',
            [new SourceDescription('orders', $fileWsdlPath, SourceType::Wsdl)],
        );

        $fileCaught = null;
        try {
            $validator->validateResponseSchema($fileStep, 200, 'text/xml; charset=utf-8', $validEnvelope, $fileDoc);
        } catch (SchemaValidationException $e) {
            $fileCaught = $e;
        }

        expect($fileCaught)->toBeInstanceOf(SchemaValidationException::class);
        expect(implode(' ', array_column($fileCaught->violations, 'message')))->toContain('external entity');

        // 2. Remote http:// import must not invoke any prior loader or perform a network fetch.
        $attemptedUris = [];
        $spyLoader = static function (?string $public, string $system, array $context) use (&$attemptedUris): null {
            $attemptedUris[] = $system;

            return null;
        };
        libxml_set_external_entity_loader($spyLoader);

        [$httpDoc, $httpStep] = xsdValidatorStep(
            '$sourceDescriptions.orders.GetOrder',
            [new SourceDescription('orders', $httpWsdlPath, SourceType::Wsdl)],
        );

        $httpCaught = null;
        try {
            $validator->validateResponseSchema($httpStep, 200, 'text/xml; charset=utf-8', $validEnvelope, $httpDoc);
        } catch (SchemaValidationException $e) {
            $httpCaught = $e;
        }

        expect($attemptedUris)->toBe([]);
        expect($httpCaught)->toBeInstanceOf(SchemaValidationException::class);
        expect(implode(' ', array_column($httpCaught->violations, 'message')))->toContain('http://169.254.169.254/evil.xsd');

        // 3. Remote http:// import is also refused without network I/O when no prior loader is registered.
        libxml_set_external_entity_loader(null);
        expect(fn () => $validator->validateResponseSchema(
            $httpStep,
            200,
            'text/xml; charset=utf-8',
            $validEnvelope,
            $httpDoc,
        ))->toThrow(SchemaValidationException::class);
    } finally {
        libxml_set_external_entity_loader($priorLoader);
        libxml_clear_errors();
        @unlink($externalXsdPath);
        @unlink($fileWsdlPath);
        @unlink($httpWsdlPath);
    }
});

it('restores libxml state after validation', function (): void {
    $validator = xsdValidator();
    [$document, $step] = xsdValidatorStep(
        '$sourceDescriptions.orders.GetOrder',
        [new SourceDescription('orders', XSD_ORDERS_WSDL, SourceType::Wsdl)],
    );
    $httpWsdlPath = xsdWriteTempFile('arazzo_http_state_wsdl_', xsdWsdlWithImport('urn:evil', 'http://169.254.169.254/evil.xsd'));

    $priorLoader = libxml_get_external_entity_loader();
    $priorInternalErrors = libxml_use_internal_errors(false);

    $invocations = 0;
    $customLoader = static function (?string $public, string $system, array $context) use (&$invocations): null {
        $invocations++;

        return null;
    };

    try {
        libxml_set_external_entity_loader($customLoader);
        libxml_clear_errors();

        // Success path: restores custom loader, internal-errors flag, and leaves libxml_get_errors() empty.
        $validator->validateResponseSchema(
            $step,
            200,
            'text/xml; charset=utf-8',
            xsdResponseEnvelope('<tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status><total>12.50</total></tns:GetOrderResponse>'),
            $document,
        );

        expect(libxml_get_external_entity_loader())->toBe($customLoader);
        expect(libxml_use_internal_errors())->toBeFalse();
        expect(libxml_get_errors())->toBe([]);

        // Failure path (invalid response): restores custom loader and clears libxml errors.
        expect(fn () => $validator->validateResponseSchema(
            $step,
            200,
            'text/xml; charset=utf-8',
            xsdResponseEnvelope('<tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status></tns:GetOrderResponse>'),
            $document,
        ))->toThrow(SchemaValidationException::class);

        expect(libxml_get_external_entity_loader())->toBe($customLoader);
        expect(libxml_use_internal_errors())->toBeFalse();
        expect(libxml_get_errors())->toBe([]);

        // Failure path (blocked external import): custom loader was bypassed during validation and restored in finally.
        [$httpDoc, $httpStep] = xsdValidatorStep(
            '$sourceDescriptions.orders.GetOrder',
            [new SourceDescription('orders', $httpWsdlPath, SourceType::Wsdl)],
        );

        expect(fn () => $validator->validateResponseSchema(
            $httpStep,
            200,
            'text/xml; charset=utf-8',
            xsdResponseEnvelope('<tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status><total>12.50</total></tns:GetOrderResponse>'),
            $httpDoc,
        ))->toThrow(SchemaValidationException::class);

        expect($invocations)->toBe(0);
        expect(libxml_get_external_entity_loader())->toBe($customLoader);
        expect(libxml_use_internal_errors())->toBeFalse();
        expect(libxml_get_errors())->toBe([]);

        // Default null loader is also preserved after validation.
        libxml_set_external_entity_loader(null);
        $validator->validateResponseSchema(
            $step,
            200,
            'text/xml; charset=utf-8',
            xsdResponseEnvelope('<tns:GetOrderResponse xmlns:tns="urn:orders"><status>paid</status><total>12.50</total></tns:GetOrderResponse>'),
            $document,
        );

        expect(libxml_get_external_entity_loader())->toBeNull();
        expect(libxml_get_errors())->toBe([]);
    } finally {
        libxml_set_external_entity_loader($priorLoader);
        libxml_use_internal_errors($priorInternalErrors);
        libxml_clear_errors();
        @unlink($httpWsdlPath);
    }
});
