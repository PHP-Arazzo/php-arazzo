<?php

declare(strict_types=1);

use Alama\Arazzo\Contracts\Interfaces\AiClientInterface;
use Alama\Arazzo\Contracts\Interfaces\BackoffCalculatorInterface;
use Alama\Arazzo\Contracts\Interfaces\CriterionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\ExpressionEvaluatorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\OperationExecutorPluginInterface;
use Alama\Arazzo\Contracts\Interfaces\PluginInterface;
use Alama\Arazzo\Contracts\Interfaces\QueueDriverInterface;
use Alama\Arazzo\Contracts\Interfaces\ReplacementTargetResolverInterface;
use Alama\Arazzo\Contracts\Interfaces\ResponseTransferInterface;
use Alama\Arazzo\Contracts\Interfaces\SourceNormalizerInterface;

it('declares the shared contracts consumers rely on')
    ->expect(interface_exists(BackoffCalculatorInterface::class))
    ->toBeTrue()
    ->and(interface_exists(AiClientInterface::class))
    ->toBeTrue()
    ->and(interface_exists(QueueDriverInterface::class))
    ->toBeTrue();

it('declares the plugin base faces', function (): void {
    expect(interface_exists(PluginInterface::class))->toBeTrue()
        ->and(interface_exists(OperationExecutorPluginInterface::class))->toBeTrue()
        ->and(method_exists(OperationExecutorPluginInterface::class, 'preflight'))->toBeTrue()
        ->and(method_exists(OperationExecutorPluginInterface::class, 'name'))->toBeFalse()
        ->and(interface_exists('Alama\\Arazzo\\Contracts\\Interfaces\\OperationResolverInterface'))->toBeFalse();
});

it('declares the evaluator and replacer plugin faces')
    ->expect(interface_exists(CriterionEvaluatorPluginInterface::class))
    ->toBeTrue()
    ->and(interface_exists(ExpressionEvaluatorPluginInterface::class))
    ->toBeTrue()
    ->and(interface_exists(ReplacementTargetResolverInterface::class))
    ->toBeTrue()
    ->and(is_subclass_of(CriterionEvaluatorPluginInterface::class, PluginInterface::class))
    ->toBeTrue()
    ->and(is_subclass_of(ExpressionEvaluatorPluginInterface::class, PluginInterface::class))
    ->toBeTrue()
    ->and(is_subclass_of(ReplacementTargetResolverInterface::class, PluginInterface::class))
    ->toBeTrue();

it('declares the source normalizer face with sourceType and normalize', function (): void {
    expect(interface_exists(SourceNormalizerInterface::class))->toBeTrue()
        ->and(is_subclass_of(SourceNormalizerInterface::class, PluginInterface::class))->toBeFalse()
        ->and(method_exists(SourceNormalizerInterface::class, 'sourceType'))->toBeTrue()
        ->and(method_exists(SourceNormalizerInterface::class, 'normalize'))->toBeTrue();
});

it('declares the response transfer seam')
    ->expect(interface_exists(ResponseTransferInterface::class))
    ->toBeTrue();
