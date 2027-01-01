<?php

declare(strict_types=1);

namespace Alama\Arazzo\Protocol\Mqtt\Transport;

use Alama\Arazzo\Protocol\Mqtt\Security\PinnedBrokerEndpoint;

/**
 * Concrete socket connector opening {@see StreamMqttSocket} connections to
 * pre-validated {@see PinnedBrokerEndpoint} targets.
 *
 * Intentionally non-final so test suites can substitute in-memory socket pairs
 * without introducing a speculative single-implementation interface.
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
class MqttSocketConnector
{
    public function connect(PinnedBrokerEndpoint $endpoint, float $connectTimeout): MqttSocketInterface
    {
        return StreamMqttSocket::connect($endpoint, $connectTimeout);
    }
}
