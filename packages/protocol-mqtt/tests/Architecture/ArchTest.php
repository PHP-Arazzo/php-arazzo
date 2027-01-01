<?php

declare(strict_types=1);

arch('protocol-mqtt is zero-vendor and does not depend on http, document, or runner')
    ->expect('Alama\Arazzo\Protocol\Mqtt')
    ->not->toUse('Alama\Arazzo\Protocol\Http')
    ->not->toUse('Alama\Arazzo\Runner')
    ->not->toUse('Alama\Arazzo\Document');

arch('protocol-mqtt stays vendor-agnostic on observability (ADR-010 Tier 2)')
    ->expect('Alama\Arazzo\Protocol\Mqtt')
    ->not->toUse('OpenTelemetry')
    ->not->toUse('Psr\EventDispatcher');
