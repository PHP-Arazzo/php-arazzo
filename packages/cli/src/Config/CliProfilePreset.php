<?php

declare(strict_types=1);

namespace Alama\Arazzo\Cli\Config;

use Alama\Arazzo\Cli\Enum\CliProfile;
use Alama\Arazzo\Contracts\Validation\ValidatorPolicy;
use Alama\Arazzo\Protocol\Http\Policy\HttpPolicy;
use Alama\Arazzo\Protocol\Http\Policy\NetworkPolicy;
use Alama\Arazzo\Protocol\Http\Policy\OutboundSafetyPolicy;
use Alama\Arazzo\Sources\Policy\FetchPolicy;

/**
 * Builds the baseline {@see CliConfig} preset for each {@see CliProfile}.
 *
 * @internal
 */
final readonly class CliProfilePreset
{
    public static function build(?CliProfile $profile): CliConfig
    {
        return match ($profile) {
            null => CliConfig::default(),
            CliProfile::Strict => self::strict(CliProfile::Strict, noPhpConfig: false),
            CliProfile::Ci => self::strict(CliProfile::Ci, noPhpConfig: true),
            CliProfile::Local => self::local(),
        };
    }

    private static function strict(CliProfile $profile, bool $noPhpConfig): CliConfig
    {
        $document = DocumentConfig::default()
            ->withValidation(ValidatorPolicy::default()->withStrict(true))
            ->withFetch(FetchPolicy::remoteOnly());

        $safety = OutboundSafetyPolicy::default()->withNetwork(NetworkPolicy::strict());
        $runtime = RuntimeConfig::default()
            ->withHttp(HttpPolicy::default()->withStrictValidation(true)->withSafety($safety));

        $protocol = self::networkProtocolDefaults(
            blockPrivate: true,
            blockLinkLocal: true,
            blockUnresolvable: true,
        );

        return new CliConfig(
            document: $document,
            runtime: $runtime,
            protocol: $protocol,
            profile: $profile,
            noPhpConfig: $noPhpConfig,
        );
    }

    private static function local(): CliConfig
    {
        $document = DocumentConfig::default()
            ->withValidation(ValidatorPolicy::default()->withStrict(true))
            ->withFetch(FetchPolicy::default()->withBlockPrivateNetworks(false));

        $network = NetworkPolicy::default()->withBlockPrivateNetworks(false);
        $safety = OutboundSafetyPolicy::default()->withNetwork($network);
        $runtime = RuntimeConfig::default()
            ->withHttp(HttpPolicy::default()->withStrictValidation(true)->withSafety($safety));

        $protocol = self::networkProtocolDefaults(
            blockPrivate: false,
            blockLinkLocal: null,
            blockUnresolvable: null,
        );

        return new CliConfig(
            document: $document,
            runtime: $runtime,
            protocol: $protocol,
            profile: CliProfile::Local,
            noPhpConfig: false,
        );
    }

    private static function networkProtocolDefaults(
        bool $blockPrivate,
        ?bool $blockLinkLocal,
        ?bool $blockUnresolvable,
    ): ProtocolConfig {
        $settings = ['network.blockPrivateNetworks' => $blockPrivate];
        if ($blockLinkLocal !== null) {
            $settings['network.blockLinkLocal'] = $blockLinkLocal;
        }
        if ($blockUnresolvable !== null) {
            $settings['network.blockUnresolvable'] = $blockUnresolvable;
        }

        $protocol = ProtocolConfig::default();
        foreach (['soap', 'rpc', 'mqtt'] as $name) {
            $protocol = $protocol->withProtocol($name, $settings);
        }

        return $protocol;
    }
}
