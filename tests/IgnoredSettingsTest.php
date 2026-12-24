<?php

use ShipperCli\ProviderForge\ForgeClientInterface;
use ShipperCli\ProviderForge\ForgeProvider;

function forgeSettingsProject(bool $configured): object
{
    return new class($configured) {
        public function __construct(private readonly bool $configured) {}

        /** @return array<string, object> */
        public function daemons(): array { return $this->configured ? ['horizon' => new stdClass] : []; }

        /** @return array<string, object> */
        public function redirects(): array { return $this->configured ? ['old' => new stdClass] : []; }

        /** @return array<string, object> */
        public function networkRules(): array { return $this->configured ? ['metrics' => new stdClass] : []; }

        public function deployScript(): string { return ''; }

        public function phpVersion(): string { return $this->configured ? '8.4' : ''; }

        public function nginxConfig(): string { return $this->configured ? 'server {}' : ''; }

        public function ssl(): object
        {
            return new class($this->configured) {
                public function __construct(private readonly bool $forceHttps) {}

                public function enabled(): bool { return false; }

                public function forceHttps(): bool { return $this->forceHttps; }
            };
        }
    };
}

function forgeSettingsProfile(bool $configured): object
{
    return new class($configured) {
        public function __construct(private readonly bool $configured) {}

        public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; }

        /** @return list<string> */
        public function aliases(): array { return $this->configured ? ['www.example.test'] : []; }

        public function deployScript(): ?string { return $this->configured ? 'make deploy' : null; }
    };
}

it('names configured settings that Forge deployments do not apply', function (): void {
    $client = $this->createMock(ForgeClientInterface::class);
    $client->method('sites')->willReturn([]);
    $provider = new ForgeProvider(['api_token' => 'token', 'organization_slug' => 'org', 'server_id' => 7], $client);

    expect($provider->plan(forgeSettingsProject(true), forgeSettingsProfile(true))['note'])
        ->toContain('Not applied by the Forge provider: aliases, daemons, deploy_script, network_rules, nginx_config, php_version, redirects, ssl.force_https.')
        ->and($provider->plan(forgeSettingsProject(false), forgeSettingsProfile(false))['note'])
        ->not->toContain('Not applied');
});

it('advertises only implemented features', function (): void {
    $metadata = json_decode(file_get_contents(__DIR__.'/../meta.json'), true, 512, JSON_THROW_ON_ERROR);
    expect($metadata['features'])->not->toContain('Daemon Commands')->toContain('Scheduled Jobs');
});
