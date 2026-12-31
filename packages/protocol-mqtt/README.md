# php-arazzo/arazzo-protocol-mqtt

Zero-vendor pure-PHP MQTT 3.1.1 wire transport plugin (`mqtt://` / `mqtts://`) for `php-arazzo/arazzo-protocol-asyncapi`, featuring pre-connect SSRF IP pinning, QoS 0/1 publishing and acknowledgment, retained message support, and bounded blocking receive timeouts.

[![PHP](https://img.shields.io/badge/PHP-^8.4-blue.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/License-MIT-blue.svg)](./LICENSE.md)

---

## Installation

```bash
composer require php-arazzo/arazzo-protocol-mqtt
```

---

## Quickstart

`MqttAsyncTransport` is registered via `extra.arazzo.plugins` and `#[AsAsyncTransportPlugin(['mqtt', 'mqtts'])]`, so `Arazzo::make()` and `AsyncApiProtocol::make()` auto-discover it automatically whenever installed.

Configure an explicit `MqttPolicy` via `Arazzo::make()->withProtocolPolicy(...)` or construct the transport directly with `MqttProtocol::make()`:

```php
use Alama\Arazzo\Protocol\Mqtt\MqttProtocol;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;

$policy = MqttPolicy::default()
    ->withBlockPrivateNetworks(true)
    ->withBlockUnresolvable(true)
    ->withMaxBytes(1_048_576)
    ->withConnectTimeoutSeconds(10.0)
    ->withDefaultQos(1);

$transport = MqttProtocol::make($policy)->transport();
```

---

## Features & Security Guarantees

- **Zero external vendor dependencies**: pure-PHP MQTT 3.1.1 binary packet codec over PHP stream sockets (`CONNECT`, `CONNACK`, `PUBLISH`, `PUBACK`, `SUBSCRIBE`, `SUBACK`, `UNSUBSCRIBE`, `UNSUBACK`, `PINGREQ`, `PINGRESP`, `DISCONNECT`).
- **Pre-connect SSRF IP pinning**: `MqttPolicy` / `MqttNetworkPolicy` / `MqttTransferPolicy` reject disallowed schemes, private/loopback/link-local/metadata IPs, IPv6 zone-ID bypasses, octal IPv4 forms, and unresolvable hosts (in `MqttPolicy::strict()`) before opening any socket, pinning the validated IP directly with TLS SNI `peer_name` preservation for `mqtts://`.
- **Bounded memory & receive timeouts**: enforces `maxBytes` during remaining-length header decoding before allocating packet payloads, and honors `AsyncReceiveRequest::$timeoutMs` via `stream_select()` deadlines (returning `null` on timeout).
- **Retained & QoS 1 messages**: handles retained `PUBLISH` frames delivered before or after `SUBACK` and acknowledges QoS 1 deliveries with `PUBACK`.

---

## License

MIT — see [`LICENSE.md`](./LICENSE.md).
