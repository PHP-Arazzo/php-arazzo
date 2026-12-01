<?php

declare(strict_types=1);

arch('criteria does not depend on illuminate framework')
    ->expect('Alama\Arazzo\Expression\Criteria')
    ->not->toUse('Illuminate');

arch('criteria does not leak document/runner internals')
    ->expect('Alama\Arazzo\Expression\Criteria')
    ->not->toUse('Alama\Arazzo\Document')
    ->not->toUse('Alama\Arazzo\Runner')
    ->not->toUse('Alama\Arazzo\Cli');

arch('criteria consumes only the expression public seam')
    ->expect('Alama\Arazzo\Expression\Criteria')
    ->not->toUse('Alama\Arazzo\Expression\Lexer')
    ->not->toUse('Alama\Arazzo\Expression\Ast')
    ->not->toUse('Alama\Arazzo\Expression\Expression');
