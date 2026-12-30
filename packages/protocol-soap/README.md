# php-arazzo/arazzo-protocol-soap

SOAP vertical slice for php-arazzo/arazzo-core: SOAP executor, `SoapResponseTransfer` mapper, XSD response validator (WSDL parsing ships inside this package). Zero vendor, DOM + PSR-18.

[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE.md)

`arazzo-protocol-soap` executes Arazzo steps bound to WSDL-described SOAP operations. It dispatches as a **specific** protocol executor (`isFallback() === false`) ahead of the generic HTTP fallback, claiming only steps whose source resolves to a WSDL source. SOAP faults (HTTP 200 with a fault envelope) and transport failures become failed `StepExecutionOutcome`s carrying `soap.faultcode` / `soap.faultstring`; success exposes the response transfer as `responseBody['transfer']`.

---

## Installation

```bash
composer require php-arazzo/arazzo-protocol-soap
```

---

## Quickstart

Install the package and let protocol plugin auto-discovery wire it:

```bash
composer require php-arazzo/arazzo-protocol-soap
```

`SoapProtocolExtension` is registered via the package's `extra.arazzo.plugins` manifest and the `#[AsProtocolPlugin]` attribute, so `Arazzo::runner()` auto-discovers it alongside `HttpProtocol`. No manual executor wiring is required.

The protocol claims steps bound to a WSDL source:

```php
use Alama\Arazzo\Contracts\Spec\Enum\OperationProtocol;
use Alama\Arazzo\Protocol\Soap\Plugins\Protocol\SoapProtocolExtension;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;

$protocol = OperationProtocol::Soap->value; // 'soap'
$policy = SoapPolicy::default();

// Apply a SOAP policy directly on the protocol extension; the extension
// registers the SOAP executor and WSDL source normalizer through protocol
// plugin auto-discovery.
$extension = (new SoapProtocolExtension())->withPolicy(SoapPolicy::default());
```

The public executor and response transfer (`supports()`, `preflight()`, `execute()`, `status()`, `headers()`, `view()`, `meta()`) are internal components constructed through the protocol plugin rather than instantiated directly.

---

## Features & Usage

### 1. SOAP execution

The SOAP executor builds SOAP 1.1/1.2 envelopes, dispatches with outbound safety guards, maps responses via the response transfer mapper, and maps faults via the fault mapper.

### 2. WSDL resolution

The WSDL operation resolver resolves a `Step` to a `ResolvedOperation` against a WSDL source. WSDL parsing (`WsdlSourceNormalizer` / `WsdlDomReader`) ships inside `arazzo-protocol-soap` and is registered into `Sources` by `SoapProtocolExtension` via `ProtocolBindings::withSourceNormalizer()`.

### 3. Response validation

`XsdResponseValidator` validates response payloads against XSD schemas when `strictValidation` is enabled. Inject a custom `ResponseValidatorInterface` via `withResponseValidator()`.

### 4. Response transfer

The response transfer exposes `status()`, `headers()`, `rawBody()`, `hasView()`, `view('xml')`, and `meta()['soap.faultcode']` / `meta()['soap.faultstring']` / `meta()['soap.faultsubcode']` / `meta()['soap.faultactor']` / `meta()['soap.faultdetail']` for faults.

### 5. Safety policies

`SoapPolicy::default()`, `SoapNetworkPolicy::default()`, and `SoapTransferPolicy::default()` — immutable `with*()` builders guarding outbound SOAP targets and transfer behaviour.

---

## Architecture Guarantees

- **Zero vendor, DOM + PSR-18**: parses WSDL/SOAP envelopes with `ext-dom` + `ext-libxml`; transports over PSR-18 `ClientInterface`. No SOAP PHP extension, no vendor WSDL toolkit.
- **PHP 8.4+**: `final readonly` DTOs and policies.
- **Protocol-agnostic seam**: implements `OperationExecutorPluginInterface`; the runner never imports `Alama\Arazzo\Protocol\Soap\*`.

## License

MIT — see [`LICENSE.md`](./LICENSE.md).
