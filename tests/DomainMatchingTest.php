<?php

use ShipperCli\ProviderForge\ForgeClientInterface;
use ShipperCli\ProviderForge\ForgeProvider;

it('finds its site when the configured domain differs only in letter case', function (): void {
    $client = new class implements ForgeClientInterface {
        /** @var array<int, array<string, mixed>> */
        public array $sites = [];

        public function sites(string $serverId): array { return array_values($this->sites); }

        // Apply accepts a created site whose confirmed domain differs in letter case.
        public function createSite(string $serverId, array $payload): array
        {
            $id = count($this->sites) + 12;

            return $this->sites[$id] = ['id' => $id, 'name' => strtolower($payload['domain']), 'tags' => $payload['tags']];
        }

        public function deploy(string $serverId, string $siteId): void {}

        public function deleteSite(string $serverId, string $siteId): void { unset($this->sites[(int) $siteId]); }
    };
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'org'], $client);
    $project = new class { public function name(): string { return 'shop'; } };
    $profile = new class {
        public function name(): string { return 'production'; }

        public function get(string $key): mixed { return $key === 'domain' ? 'Shop.Example.com' : null; }
    };

    expect($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
        ->and($provider->plan($project, $profile)['actions'][0])->toBe('Reuse owned site for domain: Shop.Example.com')
        ->and($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
        ->and($client->sites)->toHaveCount(1)
        ->and($provider->destroy($project, $profile))->toBeTrue($provider->getLastError())
        ->and($client->sites)->toBe([]);
});

it('reuses a site domain record for certificates regardless of letter case', function (): void {
    $domains = (new ReflectionMethod(ForgeProvider::class, 'domainByName'))
        ->invoke(new ForgeProvider, [['id' => 1, 'name' => 'other.example.com'], ['id' => 2, 'name' => 'shop.example.com']], 'Shop.Example.com');
    expect($domains['id'])->toBe(2);
});
