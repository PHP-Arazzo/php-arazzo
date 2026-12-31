<?php

declare(strict_types=1);

arch('protocol-asyncapi is vendor-free and does not depend on protocol-http or runner')
    ->expect('Alama\Arazzo\Protocol\AsyncApi')
    ->not->toUse('Alama\Arazzo\Protocol\Http')
    ->not->toUse('Alama\Arazzo\Runner');

arch('protocol-asyncapi stays vendor-agnostic on observability (ADR-010 Tier 2)')
    ->expect('Alama\Arazzo\Protocol\AsyncApi')
    ->not->toUse('OpenTelemetry')
    ->not->toUse('Psr\EventDispatcher');
