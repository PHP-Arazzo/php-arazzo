<?php

require "vendor/autoload.php";

use Alama\Arazzo\Contracts\Spec\ArazzoDocument;
use Alama\Arazzo\Contracts\Spec\Info;
use Alama\Arazzo\Contracts\Spec\SourceDescription;
use Alama\Arazzo\Contracts\Spec\Enum\SourceType;
use Alama\Arazzo\Contracts\Spec\Enum\SpecVersion;
use Alama\Arazzo\Contracts\Spec\StepFactory;
use Alama\Arazzo\Contracts\Spec\StepFlow;
use Alama\Arazzo\Contracts\Spec\StepIo;
use Alama\Arazzo\Contracts\Spec\Workflow;
use Alama\Arazzo\Contracts\Validation\SymbolTable;
use Alama\Arazzo\Contracts\Data\KnownOperations;
use Alama\Arazzo\Expression\Plugins\ValidationRule\StepOperationPathResolvesRule;
use Alama\Arazzo\Contracts\Validation\ErrorCollector;

$opPath1 = '{$sourceDescriptions.src.url}#/paths/~1pets/get';

$doc = new ArazzoDocument(
    "1.1.0",
    new Info("Test", null, null, "1.0"),
    [
        new SourceDescription("src", "/u", SourceType::Openapi),
    ],
    [
        new Workflow("w", null, null, null, [], [
            StepFactory::http("a", null, new StepFlow(), new StepIo(), operationPath: $opPath1),
        ], [], [], [], []),
    new \Alama\Arazzo\Contracts\Spec\Components([], [], [], []),
    [],
    null,
    SpecVersion::V1_1,
);

$knownOps = KnownOperations::none()->withSource("src", [
    "/paths/~1pets/get",
]);
$symbols = SymbolTable::build($doc, $knownOps);
$ec = new ErrorCollector();
(new StepOperationPathResolvesRule())->check($doc, $symbols, $ec);

foreach ($ec->errors() as $e) {
    echo $e->code . ": " . $e->message . " at " . $e->path . "\n";
}
if (count($ec->errors()) === 0) {
    echo "No errors!\n";
}
