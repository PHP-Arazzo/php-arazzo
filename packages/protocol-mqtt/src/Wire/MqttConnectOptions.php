<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Wire;

use SensitiveParameter;

/**
 * Immutable MQTT 3.1.1 CONNECT packet options.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
final readonly class MqttConnectOptions
{
    public function __construct(
        public string $clientId,
        public ?string $username = null,
        #[SensitiveParameter]
        public ?string $password = null,
        public int $keepAlive = 30,
        public bool $cleanSession = true,
    ) {}

    public static function generated(
        ?string $username = null,
        #[SensitiveParameter]
        ?string $password = null,
        int $keepAlive = 30,
    ): self {
        return new self(
            clientId: 'arazzo-mqtt-'.bin2hex(random_bytes(6)),
            username: $username,
            password: $password,
            keepAlive: $keepAlive,
            cleanSession: true,
        );
    }
}
