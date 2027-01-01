<?php

declare(strict_types=1);

use Alama\Arazzo\Arazzo;
use Alama\Arazzo\Cli\Config\CliConfig;
use Alama\Arazzo\Cli\Config\CliConfigLoader;
use Alama\Arazzo\Cli\Config\PolicyPathBinder;
use Alama\Arazzo\Cli\Config\ProtocolPolicyApplier;
use Alama\Arazzo\Cli\Console\Command\RunCommand;
use Alama\Arazzo\Cli\Console\Command\ValidateCommand;
use Alama\Arazzo\Cli\Enum\CliProfile;
use Alama\Arazzo\Cli\Exceptions\CliConfigException;
use Alama\Arazzo\Contracts\Composition\TransportContext;
use Alama\Arazzo\Contracts\Policy\CredentialType;
use Alama\Arazzo\Contracts\Validation\Severity;
use Alama\Arazzo\Protocol\Http\Enum\RateLimitScope;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use Alama\Arazzo\Protocol\Mqtt\Policy\MqttPolicy;
use Alama\Arazzo\Protocol\Rpc\Policy\RpcOutboundSafetyPolicy;
use Alama\Arazzo\Protocol\Soap\Policy\SoapPolicy;
use Alama\Arazzo\Sources\Policy\FetchPolicy;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Tester\CommandTester;

function makeTempConfigDir(string $prefix = 'arazzo_cfg_'): string
{
    $dir = sys_get_temp_dir().'/'.$prefix.bin2hex(random_bytes(6));
    mkdir($dir, 0o777, true);

    return $dir;
}

function removeTempDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $dir.DIRECTORY_SEPARATOR.$entry;
        is_dir($path) ? removeTempDir($path) : @unlink($path);
    }

    @rmdir($dir);
}

/**
 * @param  list<string>  $names
 */
function clearConfigEnv(array $names): void
{
    foreach ($names as $name) {
        putenv($name);
        unset($_ENV[$name]);
    }
}

it('follows exact auto-discovery priority order across php, hidden yaml/yml/json, and visible yaml/yml/json without loading arazzo.validate.php', function (): void {
    $dir = makeTempConfigDir('arazzo_prio_');
    $loader = new CliConfigLoader();

    try {
        file_put_contents($dir.'/arazzo.validate.php', "<?php return ['strict' => false, 'execution' => ['maxSteps' => 10]];");
        expect($loader->load(null, $dir)->runtime->execution->maxSteps())->not->toBe(10);

        file_put_contents($dir.'/arazzo.json', json_encode(['execution' => ['maxSteps' => 20]], JSON_THROW_ON_ERROR));
        expect($loader->load(null, $dir)->runtime->execution->maxSteps())->toBe(20);

        file_put_contents($dir.'/arazzo.yml', "execution:\n  maxSteps: 30\n");
        expect($loader->load(null, $dir)->runtime->execution->maxSteps())->toBe(30);

        file_put_contents($dir.'/arazzo.yaml', "execution:\n  maxSteps: 40\n");
        expect($loader->load(null, $dir)->runtime->execution->maxSteps())->toBe(40);

        file_put_contents($dir.'/.arazzo.json', json_encode(['execution' => ['maxSteps' => 50]], JSON_THROW_ON_ERROR));
        expect($loader->load(null, $dir)->runtime->execution->maxSteps())->toBe(50);

        file_put_contents($dir.'/.arazzo.yml', "execution:\n  maxSteps: 60\n");
        expect($loader->load(null, $dir)->runtime->execution->maxSteps())->toBe(60);

        file_put_contents($dir.'/.arazzo.yaml', "execution:\n  maxSteps: 70\n");
        expect($loader->load(null, $dir)->runtime->execution->maxSteps())->toBe(70);

        file_put_contents($dir.'/arazzo.config.php', "<?php return ['execution' => ['maxSteps' => 80]];");
        expect($loader->load(null, $dir)->runtime->execution->maxSteps())->toBe(80);
    } finally {
        removeTempDir($dir);
    }
});

it('interpolates ${ENV_VAR} and ${ENV_VAR:-default} in YAML and JSON and fails exit 2 when unset without default', function (): void {
    $dir = makeTempConfigDir('arazzo_env_');
    $loader = new CliConfigLoader();

    putenv('ARAZZO_TEST_STEPS=42');
    $_ENV['ARAZZO_TEST_SERVER'] = 'https://staging.example';
    putenv('ARAZZO_TEST_EMPTY=');
    clearConfigEnv(['ARAZZO_TEST_UNSET']);

    try {
        file_put_contents($dir.'/.arazzo.yaml', <<<'YAML'
            execution:
              maxSteps: "${ARAZZO_TEST_STEPS}"
              maxWorkflowDepth: "${ARAZZO_TEST_UNSET_DEPTH:-7}"
            fetch:
              blockPrivateNetworks: "${ARAZZO_TEST_EMPTY:-false}"
            sources:
              api:
                server: "${ARAZZO_TEST_SERVER}"
                headers:
                  X-Region: "${ARAZZO_TEST_REGION:-eu-west-1}"
            YAML);

        $config = $loader->load(null, $dir);

        expect($config->runtime->execution->maxSteps())->toBe(42)
            ->and($config->runtime->execution->maxWorkflowDepth())->toBe(7)
            ->and($config->document->fetch->blockPrivateNetworks)->toBeFalse()
            ->and($config->runtime->sources['api']->server())->toBe('https://staging.example')
            ->and($config->runtime->sources['api']->headers['X-Region'])->toBe('eu-west-1');

        // JSON config missing env var without default throws CliConfigException
        $badJson = $dir.'/missing-env.json';
        file_put_contents($badJson, json_encode([
            'sources' => ['api' => ['headers' => ['Authorization' => 'Bearer ${ARAZZO_TEST_UNSET}']]],
        ], JSON_THROW_ON_ERROR));

        expect(fn () => $loader->load($badJson))
            ->toThrow(CliConfigException::class, 'ARAZZO_TEST_UNSET');

        // CLI command returns exit code 2 (Command::INVALID)
        $doc = __DIR__.'/../fixtures/loader/minimal.yaml';
        $tester = new CommandTester(new RunCommand());
        $exit = $tester->execute(['file' => $doc, '--config' => $badJson]);

        expect($exit)->toBe(Command::INVALID)
            ->and($tester->getDisplay())->toContain('ARAZZO_TEST_UNSET');
    } finally {
        clearConfigEnv(['ARAZZO_TEST_STEPS', 'ARAZZO_TEST_SERVER', 'ARAZZO_TEST_EMPTY', 'ARAZZO_TEST_UNSET']);
        removeTempDir($dir);
    }
});

it('loads typed CliConfig and array config from arazzo.config.php', function (): void {
    $dir = makeTempConfigDir('arazzo_php_');
    $loader = new CliConfigLoader();

    try {
        file_put_contents($dir.'/arazzo.config.php', <<<'PHP'
            <?php
            use Alama\Arazzo\Cli\Config\CliConfig;
            use Alama\Arazzo\Cli\Config\DocumentConfig;
            use Alama\Arazzo\Cli\Config\ProtocolConfig;
            use Alama\Arazzo\Cli\Config\RuntimeConfig;
            use Alama\Arazzo\Runner\Policy\ExecutionPolicy;
            use Alama\Arazzo\Sources\Policy\FetchPolicy;

            return CliConfig::default()
                ->withDocument(DocumentConfig::default()->withFetch(FetchPolicy::remoteOnly()))
                ->withRuntime(RuntimeConfig::default()->withExecution(ExecutionPolicy::default()->withMaxSteps(77)))
                ->withProtocol(ProtocolConfig::default()->withOverride('mqtt', 'network.blockPrivateNetworks', false));
            PHP);

        $typed = $loader->load(null, $dir);
        expect($typed->document->fetch->allowedSchemes)->toBe(['http', 'https'])
            ->and($typed->runtime->execution->maxSteps())->toBe(77)
            ->and($typed->protocol->forProtocol('mqtt'))->toBe(['network.blockPrivateNetworks' => false]);

        file_put_contents($dir.'/arazzo.config.php', <<<'PHP'
            <?php
            return [
                'validation' => [
                    'conformance' => true,
                    'severity' => ['doc.unknown_field' => 'warn'],
                ],
            ];
            PHP);

        $arrayConfig = $loader->load(null, $dir);
        expect($arrayConfig->document->validation->severityFor('doc.unknown_field'))->toBe(Severity::Warning)
            ->and($arrayConfig->document->validation->isConformance())->toBeTrue();
    } finally {
        removeTempDir($dir);
    }
});

it('enforces untrusted-CI safety via --no-php-config and ARAZZO_PHP_CONFIG=false', function (): void {
    $dir = makeTempConfigDir('arazzo_nophp_');
    $marker = $dir.'/pwned.txt';
    $warnings = [];

    file_put_contents($dir.'/arazzo.config.php', sprintf(
        "<?php file_put_contents(%s, 'ran'); return ['execution' => ['maxSteps' => 999]];",
        var_export($marker, true),
    ));
    file_put_contents($dir.'/.arazzo.yaml', "execution:\n  maxSteps: 123\n");

    $loader = new CliConfigLoader();

    try {
        // 1. Auto-discovery with noPhpConfig: skips PHP config, emits warning, falls through to YAML
        $config = $loader->load(
            null,
            $dir,
            null,
            true,
            static function (string $msg) use (&$warnings): void {
                $warnings[] = $msg;
            },
        );

        expect(file_exists($marker))->toBeFalse()
            ->and($config->runtime->execution->maxSteps())->toBe(123)
            ->and($warnings)->toHaveCount(1)
            ->and($warnings[0])->toContain('Skipping PHP configuration file');

        // 2. ARAZZO_PHP_CONFIG=FALSE (case-insensitive) and '0' also disable PHP auto-discovery
        putenv('ARAZZO_PHP_CONFIG=FALSE');
        $warningsEnv = [];
        $envConfig = $loader->load(
            null,
            $dir,
            null,
            false,
            static function (string $msg) use (&$warningsEnv): void {
                $warningsEnv[] = $msg;
            },
        );
        expect(file_exists($marker))->toBeFalse()
            ->and($envConfig->runtime->execution->maxSteps())->toBe(123)
            ->and($warningsEnv)->toHaveCount(1);

        // 3. Explicit -c path/to/file.php while disabled fails immediately with exit 2 (Command::INVALID)
        putenv('ARAZZO_PHP_CONFIG=0');
        expect(fn () => $loader->load($dir.'/arazzo.config.php', $dir))
            ->toThrow(CliConfigException::class, 'disabled');

        $tester = new CommandTester(new RunCommand());
        $exit = $tester->execute([
            'file' => __DIR__.'/../fixtures/loader/minimal.yaml',
            '--config' => $dir.'/arazzo.config.php',
            '--no-php-config' => true,
        ]);

        expect($exit)->toBe(Command::INVALID)
            ->and(file_exists($marker))->toBeFalse()
            ->and($tester->getDisplay())->toContain('disabled');
    } finally {
        clearConfigEnv(['ARAZZO_PHP_CONFIG']);
        removeTempDir($dir);
    }
});

it('builds accurate presets for omitted, strict, local, and ci profiles', function (): void {
    $default = CliConfig::forProfile(null);
    expect($default)->toEqual(CliConfig::default())
        ->and($default->profile)->toBeNull();

    $strict = CliConfig::forProfile(CliProfile::Strict);
    expect($strict->profile)->toBe(CliProfile::Strict)
        ->and($strict->runtime->http->safety->network)->toEqual(NetworkPolicy::strict())
        ->and($strict->document->fetch)->toEqual(FetchPolicy::remoteOnly())
        ->and($strict->protocol->forProtocol('soap'))->toMatchArray([
            'network.blockPrivateNetworks' => true,
            'network.blockLinkLocal' => true,
            'network.blockUnresolvable' => true,
        ])
        ->and($strict->protocol->forProtocol('mqtt'))->toMatchArray([
            'network.blockPrivateNetworks' => true,
            'network.blockLinkLocal' => true,
            'network.blockUnresolvable' => true,
        ]);

    $local = CliConfig::forProfile(CliProfile::Local);
    expect($local->profile)->toBe(CliProfile::Local)
        ->and($local->runtime->http->safety->network->blockPrivateNetworks)->toBeFalse()
        ->and($local->runtime->http->strictValidation)->toBeTrue()
        ->and($local->document->fetch->blockPrivateNetworks)->toBeFalse()
        ->and($local->document->fetch->allowedSchemes)->toBe(['http', 'https', 'file'])
        ->and($local->protocol->forProtocol('soap')['network.blockPrivateNetworks'])->toBeFalse()
        ->and($local->protocol->forProtocol('rpc')['network.blockPrivateNetworks'])->toBeFalse()
        ->and($local->protocol->forProtocol('mqtt')['network.blockPrivateNetworks'])->toBeFalse();

    $ci = CliConfig::forProfile(CliProfile::Ci);
    expect($ci->profile)->toBe(CliProfile::Ci)
        ->and($ci->runtime->http->safety->network)->toEqual(NetworkPolicy::strict())
        ->and($ci->document->fetch)->toEqual(FetchPolicy::remoteOnly());
});

it('applies repeatable --policy dot-path overrides and enforces precedence ladder', function (): void {
    $dir = makeTempConfigDir('arazzo_prec_');
    $previousCwd = getcwd() ?: '.';

    file_put_contents($dir.'/arazzo.yaml', <<<'YAML'
        execution:
          maxSteps: 200
          maxWorkflowDepth: 10
          executionTimeout: 120.5
        http:
          network:
            blockPrivateNetworks: true
          rateLimit:
            requestsPerSecond: 5
            maxConcurrent: 2
        fetch:
          allowAbsoluteLocalPaths: false
        YAML);

    try {
        chdir($dir);
        putenv('ARAZZO_PROFILE=strict');
        putenv('ARAZZO_POLICY_EXECUTION_MAX_STEPS=300');
        putenv('ARAZZO_POLICY_FETCH_ALLOW_ABSOLUTE_LOCAL_PATHS=true');

        $command = new RunCommand();
        $input = new ArrayInput([
            'file' => __DIR__.'/../fixtures/loader/minimal.yaml',
            '--profile' => 'local',
            '--policy' => [
                'execution.maxSteps=50',
                'http.network.blockPrivateNetworks=false',
                'mqtt.network.blockPrivateNetworks=false',
                'soap.network.blockLinkLocal=false',
                'rpc.transfer.timeoutSeconds=45',
                'retry.maxAttempts=4',
                'retry.backoffMultiplier=2.5',
                'asyncapi.defaultReceiveTimeoutMs=15000',
                'asyncapi.allowBlockingReceive=false',
                'decode.maxBytes=1048576',
                'yaml.maxAliases=25',
                'http.transfer.maxResponseBytes=2097152',
                'http.transfer.connectTimeout=3.5',
                'http.transfer.totalTimeout=12.5',
                'http.redirect.maxRedirects=3',
                'http.redirect.allowDowngrade=true',
                'http.rateLimit.scope=run',
                'http.rateLimit.failFast=true',
                'http.idempotency.enabled=true',
                'http.idempotency.headerName=X-Idem',
                'validation.conformance=true',
                'sources.api.server=https://override.example',
            ],
        ], $command->getDefinition());

        $config = (new CliConfigLoader())->resolveFromInput($input);

        // Precedence checks:
        // - CLI --profile local beat ARAZZO_PROFILE=strict
        // - Config file set maxWorkflowDepth=10 over default 32
        // - ARAZZO_POLICY_FETCH_ALLOW_ABSOLUTE_LOCAL_PATHS=true beat config file allowAbsoluteLocalPaths=false
        // - --policy execution.maxSteps=50 beat ARAZZO_POLICY_EXECUTION_MAX_STEPS=300 and config 200
        // - --policy http.network.blockPrivateNetworks=false beat config true
        expect($config->profile)->toBe(CliProfile::Local)
            ->and($config->runtime->execution->maxSteps())->toBe(50)
            ->and($config->runtime->execution->maxWorkflowDepth())->toBe(10)
            ->and($config->runtime->execution->executionTimeout())->toBe(120.5)
            ->and($config->runtime->execution->retryPolicy?->maxAttempts)->toBe(4)
            ->and($config->runtime->execution->retryPolicy?->backoffMultiplier)->toBe(2.5)
            ->and($config->document->fetch->allowAbsolute)->toBeTrue()
            ->and($config->document->decode->maxBytes)->toBe(1048576)
            ->and($config->document->yaml->maxAliases)->toBe(25)
            ->and($config->document->validation->isConformance())->toBeTrue()
            ->and($config->runtime->http->safety->network->blockPrivateNetworks)->toBeFalse()
            ->and($config->runtime->http->safety->transfer->maxResponseBytes)->toBe(2097152)
            ->and($config->runtime->http->safety->transfer->connectTimeout)->toBe(3.5)
            ->and($config->runtime->http->safety->transfer->totalTimeout)->toBe(12.5)
            ->and($config->runtime->http->safety->redirects->maxRedirects)->toBe(3)
            ->and($config->runtime->http->safety->redirects->allowDowngrade)->toBeTrue()
            ->and($config->runtime->http->rateLimit->requestsPerSecond)->toBe(5.0)
            ->and($config->runtime->http->rateLimit->maxConcurrent)->toBe(2)
            ->and($config->runtime->http->rateLimit->scope)->toBe(RateLimitScope::Run)
            ->and($config->runtime->http->rateLimit->failFast)->toBeTrue()
            ->and($config->runtime->http->idempotency->enabled)->toBeTrue()
            ->and($config->runtime->http->idempotency->headerName)->toBe('X-Idem')
            ->and($config->runtime->asyncApi->receiveTimeoutMs)->toBe(15000)
            ->and($config->runtime->asyncApi->allowBlocking)->toBeFalse()
            ->and($config->runtime->sources['api']->server())->toBe('https://override.example')
            ->and($config->protocol->forProtocol('mqtt')['network.blockPrivateNetworks'])->toBeFalse()
            ->and($config->protocol->forProtocol('soap')['network.blockLinkLocal'])->toBeFalse()
            ->and($config->protocol->forProtocol('rpc')['transfer.timeoutSeconds'])->toBe(45.0);
    } finally {
        chdir($previousCwd);
        clearConfigEnv(['ARAZZO_PROFILE', 'ARAZZO_POLICY_EXECUTION_MAX_STEPS', 'ARAZZO_POLICY_FETCH_ALLOW_ABSOLUTE_LOCAL_PATHS']);
        removeTempDir($dir);
    }
});

it('rejects unknown --policy keys, invalid types, and invalid --profile with exit code 2 before network IO', function (array $args, string $expectedText): void {
    $tester = new CommandTester(new RunCommand());
    $exit = $tester->execute(array_merge([
        'file' => __DIR__.'/../fixtures/loader/minimal.yaml',
    ], $args));

    expect($exit)->toBe(Command::INVALID)
        ->and($tester->getDisplay())->toContain($expectedText);
})->with([
    'unknown section' => [['--policy' => ['bogus.field=1']], 'Unknown policy path'],
    'unknown http field' => [['--policy' => ['http.doesNotExist=true']], 'Unknown policy path'],
    'invalid integer type' => [['--policy' => ['execution.maxSteps=abc']], 'expected an integer'],
    'invalid bool type' => [['--policy' => ['http.network.blockPrivateNetworks=maybe']], 'expected a boolean'],
    'missing equals syntax' => [['--policy' => ['execution.maxSteps']], 'Expected format'],
    'invalid profile' => [['--profile' => 'staging'], 'Invalid --profile'],
    'nonexistent explicit config' => [['--config' => '/nonexistent/arazzo.yaml'], 'not found'],
]);

it('maps full per-source policies and wires optional SoapPolicy and RpcOutboundSafetyPolicy onto ArazzoFactory', function (): void {
    $dir = makeTempConfigDir('arazzo_sources_');
    $loader = new CliConfigLoader();

    try {
        file_put_contents($dir.'/.arazzo.yaml', <<<'YAML'
            profile: local
            sources:
              billing:
                server: https://billing.local/{env}
                serverVariables:
                  env: v2
                headers:
                  X-Tenant: acme
                timeoutSeconds: 12.5
                strictValidation: false
                credentials:
                  bearerAuth:
                    type: bearer
                    token: secret-token
                  keyAuth:
                    type: apiKey
                    value: key-123
                  basicAuth:
                    type: basic
                    username: admin
                    password: pw
                  oauthAuth:
                    type: oauth2
                    accessToken: oa-token
                    tokenType: MAC
            YAML);

        $config = $loader->load(null, $dir);
        $source = $config->runtime->sources['billing'];

        expect($source->server())->toBe('https://billing.local/{env}')
            ->and($source->serverVariables())->toBe(['env' => 'v2'])
            ->and($source->headers)->toBe(['X-Tenant' => 'acme'])
            ->and($source->timeoutSeconds())->toBe(12.5)
            ->and($source->strictValidation())->toBeFalse()
            ->and($source->credential('bearerAuth')?->type)->toBe(CredentialType::Bearer)
            ->and($source->credential('keyAuth')?->type)->toBe(CredentialType::ApiKey)
            ->and($source->credential('basicAuth')?->type)->toBe(CredentialType::Basic)
            ->and($source->credential('oauthAuth')?->type)->toBe(CredentialType::OAuth2);

        $applier = new ProtocolPolicyApplier();
        $execPolicy = $applier->buildExecutionPolicy($config);
        expect($execPolicy->sourcePolicy('billing'))->toEqual($source);

        // Verify SoapPolicy & RpcOutboundSafetyPolicy wiring dynamically without hard coupling
        $soapClient = new class() implements ClientInterface
        {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(
                    200,
                    ['Content-Type' => 'text/xml; charset=utf-8'],
                    '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body><AddResponse xmlns="urn:calculator"><result>9</result></AddResponse></soap:Body></soap:Envelope>',
                );
            }
        };

        copy(__DIR__.'/../../../protocol-soap/tests/fixtures/calculator.wsdl', $dir.'/calculator.wsdl');
        $soapDoc = $dir.'/soap.yaml';
        file_put_contents($soapDoc, <<<'YAML'
            arazzo: "1.1.0"
            info: { title: Local Profile SOAP, version: "1.0" }
            sourceDescriptions:
              - name: calc
                url: calculator.wsdl
                type: wsdl
            workflows:
              - workflowId: addFlow
                steps:
                  - stepId: add
                    operationName: "$sourceDescriptions.calc.Add"
                    parameters:
                      - { name: a, value: 4 }
                      - { name: b, value: 5 }
                    successCriteria:
                      - condition: "$statusCode == 200"
            YAML);

        // calculator.wsdl targets http://localhost:8080/soap/calculator — --profile local + allowUnsafeClient allows localhost without manual SoapPolicy!
        $tester = new CommandTester(new RunCommand(
            arazzo: Arazzo::make()->withTransport(TransportContext::fromPsrClient($soapClient, new HttpFactory())),
        ));
        $exit = $tester->execute([
            'file' => $soapDoc,
            '--profile' => 'local',
            '--policy' => ['soap.transfer.allowUnsafeClient=true'],
        ]);

        expect($exit)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('addFlow: succeeded');
    } finally {
        removeTempDir($dir);
    }
});

it('supports --profile, --policy, and --no-php-config on ValidateCommand while enforcing exit 2 on invalid config', function (): void {
    $dir = makeTempConfigDir('arazzo_val_cli_');
    $doc = $dir.'/doc.arazzo.yaml';
    file_put_contents($doc, <<<'YAML'
        arazzo: "1.0.0"
        info: { title: Val Test, version: "1.0" }
        unknownField: true
        sourceDescriptions:
          - name: api
            url: http://localhost:8002/docs/api.json
            type: openapi
        workflows:
          - workflowId: wf
            steps:
              - stepId: s1
                operationId: api.op
        YAML);

    try {
        $tester = new CommandTester(new ValidateCommand());

        // --policy validation.strict=false demotes doc.unknown_field to warning -> exit 0
        $okExit = $tester->execute([
            'file' => $doc,
            '--policy' => ['validation.strict=false'],
        ]);
        expect($okExit)->toBe(Command::SUCCESS)
            ->and($tester->getDisplay())->toContain('✔ valid');

        // Unknown --policy on ValidateCommand fails exit 2
        $badExit = $tester->execute([
            'file' => $doc,
            '--policy' => ['validation.nope=1'],
        ]);
        expect($badExit)->toBe(Command::INVALID);
    } finally {
        removeTempDir($dir);
    }
});

it('exercises all validation, decode, yaml, fetch, http, retry, asyncapi, and source edge branches', function (): void {
    $dir = makeTempConfigDir('arazzo_edges_');
    $loader = new CliConfigLoader();

    try {
        // Test ARAZZO_CONFIG env var & full dot-path coverage
        $yamlPath = $dir.'/custom.yaml';
        file_put_contents($yamlPath, <<<'YAML'
            $schema: https://example.com/schema.json
            validation:
              disabled: [rule.a, rule.b]
              severity:
                rule.c: warn
            decode:
              maxDepth: 32
              maxNodes: 5000
            yaml:
              allowCustomTags: true
              allowObjectDeserialization: false
            fetch:
              maxBytes: 2048
              timeout: 3.5
              connectTimeout: 1.5
              maxRedirects: 2
              allowedBaseDirs: ["/tmp", "/var/tmp"]
              allowedSchemes: [https]
              allowedHosts: [example.com]
              deniedHosts: [evil.example]
              strictReachability: true
            http:
              strictValidation: false
              network:
                blockLinkLocal: false
                blockUnresolvable: true
                allowedSchemes: [http, https]
                allowedHosts: [api.example]
                deniedHosts: [bad.example]
              transfer:
                allowUnsafeClient: true
              rateLimit:
                requestsPerSecond: null
                burst: 3
                maxConcurrent: 6
            execution:
              executionTimeout: null
              preflight: false
              stateTtlSeconds: 3600
              noDeps: true
            sources:
              api:
                extensions:
                  x-custom: 42
            YAML);

        putenv('ARAZZO_CONFIG='.$yamlPath);
        $command = new RunCommand();
        $input = new ArrayInput([
            'file' => __DIR__.'/../fixtures/loader/minimal.yaml',
            '--policy' => [
                'validation.severity.rule.d=error',
                'validation.disabled=rule.e',
                'sources.api.headers.X-Test=abc',
                'sources.api.timeoutSeconds=9.5',
                'sources.api.strictValidation=true',
                'sources.api.server=null',
            ],
        ], $command->getDefinition());

        $config = $loader->resolveFromInput($input);

        expect($config->document->validation->isDisabled('rule.a'))->toBeTrue()
            ->and($config->document->validation->isDisabled('rule.e'))->toBeTrue()
            ->and($config->document->validation->severityFor('rule.c'))->toBe(Severity::Warning)
            ->and($config->document->validation->severityFor('rule.d'))->toBe(Severity::Error)
            ->and($config->document->decode->maxDepth)->toBe(32)
            ->and($config->document->decode->maxNodes)->toBe(5000)
            ->and($config->document->yaml->allowCustomTags)->toBeTrue()
            ->and($config->document->fetch->maxBytes)->toBe(2048)
            ->and($config->document->fetch->strictReachability)->toBeTrue()
            ->and($config->runtime->http->strictValidation)->toBeFalse()
            ->and($config->runtime->http->safety->network->blockUnresolvable)->toBeTrue()
            ->and($config->runtime->http->safety->transfer->allowUnsafeClient)->toBeTrue()
            ->and($config->runtime->http->rateLimit->requestsPerSecond)->toBeNull()
            ->and($config->runtime->http->rateLimit->burst)->toBe(3)
            ->and($config->runtime->execution->executionTimeout())->toBeNull()
            ->and($config->runtime->execution->preflight)->toBeFalse()
            ->and($config->runtime->execution->noDeps)->toBeTrue()
            ->and($config->runtime->sources['api']->headers['X-Test'])->toBe('abc')
            ->and($config->runtime->sources['api']->timeoutSeconds())->toBe(9.5)
            ->and($config->runtime->sources['api']->server())->toBeNull()
            ->and($config->runtime->sources['api']->extension('x-custom'))->toBe(42);

        // Domain validation failures wrap cleanly into CliConfigException
        $binder = new PolicyPathBinder();
        expect(fn () => $binder->apply($config, 'fetch.maxRedirects', -1))->toThrow(CliConfigException::class)
            ->and(fn () => $binder->apply($config, 'http.rateLimit.scope', 'invalid'))->toThrow(CliConfigException::class)
            ->and(fn () => $binder->apply($config, 'retry.maxAttempts', 0))->toThrow(CliConfigException::class)
            ->and(fn () => $binder->apply($config, 'asyncapi.defaultReceiveTimeoutMs', 0))->toThrow(CliConfigException::class)
            ->and(fn () => $binder->apply($config, 'execution.executionTimeout', -1.0))->toThrow(CliConfigException::class)
            ->and(fn () => $binder->apply($config, 'validation.severity.r', 'bogus'))->toThrow(CliConfigException::class)
            ->and(fn () => $binder->apply($config, 'validation.severity.', 'warn'))->toThrow(CliConfigException::class)
            ->and(fn () => $binder->apply($config, 'sources.api.unknown', 'x'))->toThrow(CliConfigException::class);

        // Bad file formats & unknown ARAZZO_POLICY_* env var
        $badYaml = $dir.'/bad.yaml';
        file_put_contents($badYaml, "invalid: [unclosed\n");
        $badJson = $dir.'/bad.json';
        file_put_contents($badJson, '{bad');
        $badPhp = $dir.'/bad.php';
        file_put_contents($badPhp, "<?php return 'nope';");
        $badExt = $dir.'/bad.toml';
        file_put_contents($badExt, 'a = 1');

        expect(fn () => $loader->load($badYaml))->toThrow(CliConfigException::class)
            ->and(fn () => $loader->load($badJson))->toThrow(CliConfigException::class)
            ->and(fn () => $loader->load($badPhp))->toThrow(CliConfigException::class)
            ->and(fn () => $loader->load($badExt))->toThrow(CliConfigException::class);

        putenv('ARAZZO_CONFIG');
        putenv('ARAZZO_POLICY_UNKNOWN_KEY=1');
        $plainInput = new ArrayInput([
            'file' => __DIR__.'/../fixtures/loader/minimal.yaml',
        ], $command->getDefinition());
        expect(fn () => $loader->resolveFromInput($plainInput))->toThrow(CliConfigException::class, 'ARAZZO_POLICY_UNKNOWN_KEY');
    } finally {
        clearConfigEnv(['ARAZZO_CONFIG', 'ARAZZO_POLICY_UNKNOWN_KEY']);
        removeTempDir($dir);
    }
});

it('supports MQTT transfer knobs, scopes protocol fields strictly, and handles coupled timeouts and non-finite floats', function (): void {
    $dir = makeTempConfigDir('arazzo_b2_nb_');
    $loader = new CliConfigLoader();
    $command = new RunCommand();

    try {
        // 1. MQTT transfer knobs via --policy and ARAZZO_POLICY_*
        putenv('ARAZZO_POLICY_MQTT_TRANSFER_KEEP_ALIVE_SECONDS=30');
        $mqttInput = new ArrayInput([
            'file' => __DIR__.'/../fixtures/loader/minimal.yaml',
            '--policy' => [
                'mqtt.transfer.defaultQos=1',
                'mqtt.transfer.verifyPeer=false',
            ],
        ], $command->getDefinition());
        $mqttConfig = $loader->resolveFromInput($mqttInput);

        expect($mqttConfig->protocol->forProtocol('mqtt'))->toMatchArray([
            'transfer.defaultQos' => 1,
            'transfer.keepAliveSeconds' => 30,
            'transfer.verifyPeer' => false,
        ]);

        clearConfigEnv(['ARAZZO_POLICY_MQTT_TRANSFER_KEEP_ALIVE_SECONDS']);

        // 2. Per-protocol field scoping and bounds
        $binder = new PolicyPathBinder();
        $base = CliConfig::default();
        expect(fn () => $binder->apply($base, 'mqtt.transfer.timeoutSeconds', 5))->toThrow(CliConfigException::class, 'Unknown policy path')
            ->and(fn () => $binder->apply($base, 'mqtt.transfer.timeout', 5))->toThrow(CliConfigException::class, 'Unknown policy path')
            ->and(fn () => $binder->apply($base, 'mqtt.transfer.allowUnsafeClient', true))->toThrow(CliConfigException::class, 'Unknown policy path')
            ->and(fn () => $binder->apply($base, 'mqtt.network.timeoutSeconds', 5))->toThrow(CliConfigException::class, 'Unknown policy path')
            ->and(fn () => $binder->apply($base, 'soap.transfer.defaultQos', 1))->toThrow(CliConfigException::class, 'Unknown policy path')
            ->and(fn () => $binder->apply($base, 'soap.transfer.keepAliveSeconds', 30))->toThrow(CliConfigException::class, 'Unknown policy path')
            ->and(fn () => $binder->apply($base, 'soap.transfer.verifyPeer', false))->toThrow(CliConfigException::class, 'Unknown policy path')
            ->and(fn () => $binder->apply($base, 'rpc.transfer.defaultQos', 1))->toThrow(CliConfigException::class, 'Unknown policy path')
            ->and(fn () => $binder->apply($base, 'mqtt.transfer.defaultQos', 2))->toThrow(CliConfigException::class, '0 or 1')
            ->and(fn () => $binder->apply($base, 'mqtt.transfer.keepAliveSeconds', 70000))->toThrow(CliConfigException::class, '65535')
            ->and(fn () => $binder->apply($base, 'mqtt.transfer.maxBytes', 268_435_456))->toThrow(CliConfigException::class, '268435455')
            ->and(fn () => $binder->apply($base, 'mqtt.network.allowedSchemes', ['ws']))->toThrow(CliConfigException::class, 'ws')
            ->and(fn () => $binder->apply($base, 'mqtt.network.allowedHosts', ['.']))->toThrow(CliConfigException::class, 'allowedHosts');

        // 3. Coupled connectTimeout + timeout pairs work in either order for both HTTP and SOAP
        $highConnectInput = new ArrayInput([
            'file' => __DIR__.'/../fixtures/loader/minimal.yaml',
            '--policy' => [
                'http.transfer.connectTimeout=35',
                'http.transfer.totalTimeout=60',
                'soap.transfer.connectTimeout=35',
                'soap.transfer.timeoutSeconds=60',
            ],
        ], $command->getDefinition());
        $highConnectConfig = $loader->resolveFromInput($highConnectInput);

        expect($highConnectConfig->runtime->http->safety->transfer->connectTimeout)->toBe(35.0)
            ->and($highConnectConfig->runtime->http->safety->transfer->totalTimeout)->toBe(60.0);

        $lowTimeoutInput = new ArrayInput([
            'file' => __DIR__.'/../fixtures/loader/minimal.yaml',
            '--policy' => [
                'http.transfer.totalTimeout=5',
                'http.transfer.connectTimeout=2',
                'soap.transfer.timeoutSeconds=5',
                'soap.transfer.connectTimeout=2',
            ],
        ], $command->getDefinition());
        $lowTimeoutConfig = $loader->resolveFromInput($lowTimeoutInput);

        expect($lowTimeoutConfig->runtime->http->safety->transfer->connectTimeout)->toBe(2.0)
            ->and($lowTimeoutConfig->runtime->http->safety->transfer->totalTimeout)->toBe(5.0);

        // 4. Reject NAN / INF in PHP array configs (NB4)
        $nanPhp = $dir.'/nan.php';
        file_put_contents($nanPhp, "<?php return ['execution' => ['executionTimeout' => NAN]];");
        $infPhp = $dir.'/inf.php';
        file_put_contents($infPhp, "<?php return ['execution' => ['executionTimeout' => INF]];");

        expect(fn () => $loader->load($nanPhp))->toThrow(CliConfigException::class, 'finite number')
            ->and(fn () => $loader->load($infPhp))->toThrow(CliConfigException::class, 'finite number');
    } finally {
        clearConfigEnv(['ARAZZO_POLICY_MQTT_TRANSFER_KEEP_ALIVE_SECONDS']);
        removeTempDir($dir);
    }
});

it('applies MqttPolicy via ProtocolPolicyApplier and RunCommand with --policy and --profile local', function (): void {
    $dir = makeTempConfigDir('arazzo_mqtt_cli_');
    $loader = new CliConfigLoader();
    $command = new RunCommand();

    try {
        $input = new ArrayInput([
            'file' => __DIR__.'/../fixtures/loader/minimal.yaml',
            '--policy' => [
                'mqtt.network.blockPrivateNetworks=false',
                'mqtt.network.blockLinkLocal=false',
                'mqtt.network.blockUnresolvable=true',
                'mqtt.network.allowedSchemes=mqtt,mqtts',
                'mqtt.network.allowedHosts=127.0.0.1,broker.example.com',
                'mqtt.network.deniedHosts=evil.invalid',
                'mqtt.transfer.maxBytes=2048',
                'mqtt.transfer.connectTimeout=4.5',
                'mqtt.transfer.defaultQos=1',
                'mqtt.transfer.keepAliveSeconds=45',
                'mqtt.transfer.verifyPeer=false',
            ],
        ], $command->getDefinition());

        $config = $loader->resolveFromInput($input);
        $factory = (new ProtocolPolicyApplier())->applyToFactory($config, Arazzo::make());
        $bindingsRef = (new ReflectionClass($factory))->getProperty('policies');
        /** @var array<class-string, object> $policies */
        $policies = $bindingsRef->getValue($factory);

        $mqttPolicy = $policies[MqttPolicy::class] ?? null;
        expect($mqttPolicy)->toBeInstanceOf(MqttPolicy::class)
            ->and($mqttPolicy?->blockPrivateNetworks)->toBeFalse()
            ->and($mqttPolicy?->blockLinkLocal)->toBeFalse()
            ->and($mqttPolicy?->blockUnresolvable)->toBeTrue()
            ->and($mqttPolicy?->allowedSchemes)->toBe(['mqtt', 'mqtts'])
            ->and($mqttPolicy?->allowedHosts)->toBe(['127.0.0.1', 'broker.example.com'])
            ->and($mqttPolicy?->deniedHosts)->toBe(['evil.invalid'])
            ->and($mqttPolicy?->maxBytes)->toBe(2048)
            ->and($mqttPolicy?->connectTimeout)->toBe(4.5)
            ->and($mqttPolicy?->defaultQos)->toBe(1)
            ->and($mqttPolicy?->keepAliveSeconds)->toBe(45)
            ->and($mqttPolicy?->verifyPeer)->toBeFalse();
    } finally {
        removeTempDir($dir);
    }
});
