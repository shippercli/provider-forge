<?php

use ShipperCli\ProviderForge\ForgeCapabilitiesClientInterface;
use ShipperCli\ProviderForge\ForgeProvider;

it('rejects unusable Forge credentials and server identities', function (array $override, string $error): void {
    $profile = new class { public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; } };
    $config = [...['api_token' => 'token', 'organization_slug' => 'org', 'server_id' => 7], ...$override];
    expect((new ForgeProvider($config))->validate(new stdClass, $profile))->toBe([$error]);
})->with([
    [['api_token' => '${FORGE_API_TOKEN}'], 'Forge API token contains an unresolved environment variable'],
    [['organization_slug' => '${FORGE_ORGANIZATION_SLUG}'], 'Forge organization slug contains an unresolved environment variable'],
    [['server_id' => '${FORGE_SERVER_ID}'], 'Forge server ID must be a positive integer'],
    [['server_id' => '7a'], 'Forge server ID must be a positive integer'],
    [['server_id' => 0], 'Forge server ID must be a positive integer'],
]);

it('refuses to plan or apply an unresolved domain or database name', function (string $domain, string $database, string $setting): void {
    $client = $this->createMock(ForgeCapabilitiesClientInterface::class);
    foreach (['sites', 'createSite', 'createDatabase', 'databases', 'deploy'] as $method) {
        $client->expects($this->never())->method($method);
    }
    $provider = new ForgeProvider(['api_token' => 'token', 'organization_slug' => 'org', 'server_id' => '7'], $client);
    $project = new class($database) {
        public function __construct(private readonly string $database) {}

        /** @return list<object> */
        public function databases(): array
        {
            return [new class($this->database) {
                public function __construct(private readonly string $database) {}

                public function name(): string { return $this->database; }

                public function user(): string { return '${PROJECT_NAME}_${PROFILE}'; }
            }];
        }
    };
    $profile = new class($domain) {
        public function __construct(private readonly string $domain) {}

        public function get(string $key): mixed { return $key === 'domain' ? $this->domain : null; }
    };

    // "shipper validate" checks preview profiles outside pull request jobs.
    expect($provider->validate($project, $profile))->toBe([]);
    $plan = $provider->plan($project, $profile);
    expect($plan['blocked'])->toBeTrue()
        ->and($plan['actions'][0])->toContain($setting)->toContain('GITHUB_PR_NUMBER')
        ->and($provider->apply($project, $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain($setting)->toContain('GITHUB_PR_NUMBER');
})->with([
    ['pr-${GITHUB_PR_NUMBER}.example.test', 'shop', 'domain'],
    ['shop.example.test', 'shop_${GITHUB_PR_NUMBER}', 'database name'],
]);
