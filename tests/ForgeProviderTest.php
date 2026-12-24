<?php

use ShipperCli\Contracts\CapabilityManifest;
use ShipperCli\ProviderForge\ForgeCapabilitiesClientInterface;
use ShipperCli\ProviderForge\ForgeClientInterface;
use ShipperCli\ProviderForge\ForgeProvider;

it('publishes the current forge capability states', function () {
    $capabilities = (new ForgeProvider())->capabilities();

    expect($capabilities['app_deploy']['state'])->toBe('partial')
        ->and($capabilities['server_lifecycle']['state'])->toBe('unsupported')
        ->and($capabilities['profiles']['state'])->toBe('supported');
});

it('conforms to the shared capability manifest contract', function () {
    expect(CapabilityManifest::from((new ForgeProvider())->capabilities())->toArray())
        ->toBe((new ForgeProvider())->capabilities());
});

it('creates and deploys a site through the client', function () {
    $client = new class implements \ShipperCli\ProviderForge\ForgeClientInterface {
        public array $calls = [];
        public function sites(string $serverId): array { $this->calls[] = ['sites', $serverId]; return []; }
        public function createSite(string $serverId, array $payload): array { $this->calls[] = ['createSite', $serverId, $payload]; return ['id' => 12, 'name' => 'example.test', 'tags' => ['shipper-managed-'.substr(hash('sha256', json_encode(['project', 'profile'], JSON_THROW_ON_ERROR)), 0, 20)]]; }
        public function deploy(string $serverId, string $siteId): void { $this->calls[] = ['deploy', $serverId, $siteId]; }
        public function deleteSite(string $serverId, string $siteId): void { $this->calls[] = ['deleteSite', $serverId, $siteId]; }
    };
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper'], $client);
    $project = new class { public function get(string $key): mixed { return $key === 'repository' ? 'shippercli/example' : null; } };
    $profile = new class { public function get(string $key): mixed { return ['domain' => 'example.test', 'repository' => 'shippercli/example', 'branch' => 'main'][$key] ?? null; } };

    expect($provider->apply($project, $profile))->toBeTrue()
        ->and($client->calls[1][0])->toBe('createSite')
        ->and($client->calls[1][2]['tags'])->toBe(['shipper-managed-'.substr(hash('sha256', json_encode(['project', 'profile'], JSON_THROW_ON_ERROR)), 0, 20)])
        ->and($client->calls[2][0])->toBe('deploy');
});

it('refuses to destroy an unowned site', function () {
    $client = new class implements \ShipperCli\ProviderForge\ForgeClientInterface {
        public function sites(string $serverId): array { return [['id' => 12, 'name' => 'example.test', 'tags' => []]]; }
        public function createSite(string $serverId, array $payload): array { return []; }
        public function deploy(string $serverId, string $siteId): void {}
        public function deleteSite(string $serverId, string $siteId): void {}
    };
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper'], $client);
    $profile = new class { public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; } };

    expect($provider->destroy(new stdClass(), $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain('not owned');
});

it('lists only owned sites for orphaned preview cleanup', function () {
    $client = new class implements \ShipperCli\ProviderForge\ForgeClientInterface {
        public function sites(string $serverId): array
        {
            return [
                ['id' => 12, 'name' => 'preview-owned.test', 'tags' => ['shipper-managed-'.substr(hash('sha256', json_encode(['project', 'profile'], JSON_THROW_ON_ERROR)), 0, 20)]],
                ['id' => 13, 'name' => 'production.test', 'tags' => []],
            ];
        }

        public function createSite(string $serverId, array $payload): array { return []; }
        public function deploy(string $serverId, string $siteId): void {}
        public function deleteSite(string $serverId, string $siteId): void {}
    };
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper'], $client);

    expect($provider->listSites(new stdClass(), new stdClass()))->toBe([
        ['site_id' => 12, 'domain' => 'preview-owned.test'],
    ]);
});

it('deletes only an owned site through orphaned preview cleanup', function () {
    $client = new class implements \ShipperCli\ProviderForge\ForgeClientInterface {
        public array $deleted = [];

        public function sites(string $serverId): array
        {
            return [['id' => 12, 'name' => 'preview-owned.test', 'tags' => ['shipper-managed-'.substr(hash('sha256', json_encode(['project', 'profile'], JSON_THROW_ON_ERROR)), 0, 20)]]];
        }

        public function createSite(string $serverId, array $payload): array { return []; }
        public function deploy(string $serverId, string $siteId): void {}
        public function deleteSite(string $serverId, string $siteId): void { $this->deleted[] = [$serverId, $siteId]; }
    };
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper'], $client);

    expect($provider->deleteSiteWithDatabases(new stdClass(), new stdClass(), 12))->toBeTrue()
        ->and($client->deleted)->toBe([['7', '12']]);
});

it('applies configured Forge capabilities through the extended client', function () {
    $client = new class implements \ShipperCli\ProviderForge\ForgeCapabilitiesClientInterface {
        public array $calls = [];

        public function sites(string $serverId): array { return []; }
        public function createSite(string $serverId, array $payload): array { return ['id' => 12, 'name' => 'example.test', 'tags' => ['shipper-managed-'.substr(hash('sha256', json_encode(['project', 'profile'], JSON_THROW_ON_ERROR)), 0, 20)]]; }
        public function deploy(string $serverId, string $siteId): void { $this->calls[] = ['deploy']; }
        public function deleteSite(string $serverId, string $siteId): void {}
        public function serverDatabaseType(string $serverId): string { return 'mysql84'; }
        public function databases(string $serverId): array { return []; }
        public function createDatabase(string $serverId, array $payload): array { $this->calls[] = ['database', $payload]; return ['id' => 20, 'name' => $payload['name']]; }
        public function deleteDatabase(string $serverId, string $databaseId): void {}
        public function environment(string $serverId, string $siteId): string { return ''; }
        public function updateEnvironment(string $serverId, string $siteId, array $variables): void { $this->calls[] = ['environment', $variables]; }
        public function domains(string $serverId, string $siteId): array { return [['id' => 30, 'name' => 'example.test']]; }
        public function createDomain(string $serverId, string $siteId, array $payload): array { return ['id' => 30, 'name' => $payload['name']]; }
        public function createCertificate(string $serverId, string $siteId, string $domainId, array $payload): void { $this->calls[] = ['certificate', $payload]; }
        public function activeCertificate(string $serverId, string $siteId, string $domainId): ?array { return null; }
        public function backgroundProcesses(string $serverId): array { return []; }
        public function createBackgroundProcess(string $serverId, array $payload): array { $this->calls[] = ['worker', $payload]; return []; }
        public function scheduledJobs(string $serverId): array { return []; }
        public function createScheduledJob(string $serverId, array $payload): array { $this->calls[] = ['cron', $payload]; return []; }
        public function status(string $serverId, string $siteId): array { return []; }
        public function applicationLog(string $serverId, string $siteId): string { return ''; }
    };
    $project = new class {
        public function name(): string { return 'demo'; }
        public function databases(): array { return [new class {
            public function name(): string { return 'demo_db'; }
            public function user(): string { return 'demo'; }
            public function type(): string { return 'mysql'; }
        }]; }
        public function environment(): object { return new class { public function variables(): array { return ['APP_ENV' => 'production']; } }; }
        public function queues(): array { return ['worker' => new class {
            public function enabled(): bool { return true; }
            public function connection(): string { return 'redis'; }
            public function queue(): string { return 'default'; }
            public function processes(): int { return 2; }
            public function timeout(): int { return 60; }
            public function maxTries(): int { return 3; }
            public function sleep(): int { return 10; }
        }]; }
        public function cron(): array { return ['schedule' => new class {
            public function enabled(): bool { return true; }
            public function command(): string { return 'php artisan schedule:run'; }
            public function user(): string { return 'forge'; }
            public function frequency(): string { return '* * * * *'; }
        }]; }
        public function ssl(): object { return new class {
            public function enabled(): bool { return true; }
            public function type(): string { return 'letsencrypt'; }
        }; }
    };
    $profile = new class {
        public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; }
        public function environment(): object { return new class { public function variables(): array { return ['APP_DEBUG' => 'false']; } }; }
    };

    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper'], $client);

    expect($provider->apply($project, $profile))->toBeTrue()
        ->and(array_column($client->calls, 0))->toContain('database', 'environment', 'worker', 'cron', 'certificate', 'deploy');
});

it('refuses generic or differently scoped ownership tags across mutation paths', function (string $tag): void {
    $client = $this->createMock(\ShipperCli\ProviderForge\ForgeClientInterface::class);
    $client->method('sites')->willReturn([['id' => 12, 'name' => 'example.test', 'tags' => [$tag]]]);
    $client->expects($this->never())->method('createSite');
    $client->expects($this->never())->method('deploy');
    $client->expects($this->never())->method('deleteSite');
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper'], $client);
    $project = new class { public function name(): string { return 'api'; } };
    $profile = new class {
        public function name(): string { return 'production'; }
        public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; }
    };
    expect($provider->apply($project, $profile))->toBeFalse()
        ->and($provider->destroy($project, $profile))->toBeFalse()
        ->and($provider->deleteSiteWithDatabases($project, $profile, 12))->toBeFalse()
        ->and($provider->listSites($project, $profile))->toBe([]);
})->with([
    'shipper-managed',
    'shipper-managed-'.substr(hash('sha256', json_encode(['other', 'production'], JSON_THROW_ON_ERROR)), 0, 20),
    'shipper-managed-'.substr(hash('sha256', json_encode(['api', 'preview'], JSON_THROW_ON_ERROR)), 0, 20),
]);

it('checks the created site domain before deploying', function (mixed $name, bool $valid): void {
    $client = new class($name) implements \ShipperCli\ProviderForge\ForgeClientInterface {
        public int $deploys = 0;
        public function __construct(private mixed $name) {}
        public function sites(string $serverId): array { return []; }
        public function createSite(string $serverId, array $payload): array { return ['id' => 12, 'name' => $this->name]; }
        public function deploy(string $serverId, string $siteId): void { $this->deploys++; }
        public function deleteSite(string $serverId, string $siteId): void { throw new LogicException('Unexpected delete'); }
    };
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper'], $client);
    $project = new class { public function get(string $key): mixed { return $key === 'repository' ? 'shippercli/example' : null; } };
    $profile = new class { public function get(string $key): mixed { return ['domain' => 'example.test', 'branch' => 'main'][$key] ?? null; } };
    expect($provider->apply($project, $profile))->toBe($valid)->and($client->deploys)->toBe($valid ? 1 : 0);
    if ($valid) expect($provider->getLastError())->toBe('');
    else expect($provider->getLastError())->toContain('requested domain');
})->with([['other.test', false], [' example.test', false], ['example.test ', false], ['', false], [null, false], ['EXAMPLE.test', true]]);

it('plans only after ownership inspection and blocks unsafe or unreadable targets', function (string $mode): void {
    $client = new class($mode) implements ForgeClientInterface {
        public array $calls = [];
        public function __construct(private string $mode) {}
        public function sites(string $serverId): array {
            $this->calls[] = 'sites';
            if ($this->mode === 'error') throw new RuntimeException('sensitive API details');
            if ($this->mode === 'new') return [];
            $tag = 'shipper-managed-'.substr(hash('sha256', json_encode(['api', 'preview'], JSON_THROW_ON_ERROR)), 0, 20);
            return [['id' => 12, 'name' => 'example.test', 'tags' => $this->mode === 'owned' ? [$tag] : []]];
        }
        public function createSite(string $serverId, array $payload): array { $this->calls[] = 'create'; return []; }
        public function deploy(string $serverId, string $siteId): void { $this->calls[] = 'deploy'; }
        public function deleteSite(string $serverId, string $siteId): void { $this->calls[] = 'delete'; }
    };
    $project = new class { public function name(): string { return 'api'; } };
    $profile = new class {
        public function name(): string { return 'preview'; }
        public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; }
    };
    $plan = (new ForgeProvider(['server_id' => 7], $client))->plan($project, $profile);
    expect($client->calls)->toBe(['sites'])
        ->and($plan['blocked'])->toBe(in_array($mode, ['unowned', 'error'], true));
    if ($plan['blocked']) {
        expect($plan['actions'])->toHaveCount(1)
            ->and($plan['actions'][0])->toStartWith('BLOCKED:')
            ->not->toContain('sensitive API details');
    } else {
        expect($plan['actions'][0])->toContain($mode === 'owned' ? 'Reuse owned site' : 'Create site');
    }
})->with(['new', 'owned', 'unowned', 'error']);

it('plan blocks an unmarked existing Forge database and discloses exact-scope adoption', function (bool $consent): void {
    $client = $this->createMock(ForgeCapabilitiesClientInterface::class);
    $client->method('serverDatabaseType')->willReturn('mysql84');
    $client->method('sites')->willReturn([['id' => '55', 'name' => 'api.example.com', 'tags' => ['shipper-managed-'.substr(hash('sha256', json_encode(['api', 'production'], JSON_THROW_ON_ERROR)), 0, 20)]]]);
    $client->method('databases')->willReturn([['id' => 9, 'name' => 'api_production']]);
    $client->method('environment')->willReturn("DB_HOST=127.0.0.1\nDB_DATABASE=api_production\nDB_USERNAME=api_production\nDB_PASSWORD=synthetic-secret");
    $project = new class {
        public function name(): string { return 'api'; }
        public function databases(): array { return [new class { public function name(): string { return 'api_production'; } public function user(): string { return 'api_production'; } }]; }
    };
    $profile = new class($consent) {
        public function __construct(private bool $consent) {}
        public function name(): string { return 'production'; }
        public function get(string $key): mixed { return match ($key) { 'domain' => 'api.example.com', 'forge' => $this->consent ? ['adopt_existing_databases' => [['project' => 'api', 'profile' => 'production', 'name' => 'api_production']]] : null, default => null }; }
    };
    $plan = (new ForgeProvider(['server_id' => 7], $client))->plan($project, $profile);
    expect($plan['blocked'])->toBe(! $consent);
    if ($consent) expect($plan['actions'])->toContain('Adopt existing Forge database: api_production');
})->with([false, true]);

it('never exposes a malformed stored environment value while planning', function (string $content): void {
    $client = (new ReflectionClass(\ShipperCli\ProviderForge\ForgeApiClient::class))->newInstanceWithoutConstructor();
    $tag = 'shipper-managed-'.substr(hash('sha256', '["shop","production"]'), 0, 20);
    $json = static fn (array $data): \GuzzleHttp\Psr7\Response => new \GuzzleHttp\Psr7\Response(200, [], json_encode($data, JSON_THROW_ON_ERROR));
    $http = new \GuzzleHttp\Client(['handler' => static function (\Psr\Http\Message\RequestInterface $request) use ($json, $tag, $content) {
        $path = $request->getUri()->getPath();
        $response = match (true) {
            str_ends_with($path, '/environment') => $json(['data' => ['attributes' => ['content' => $content]]]),
            str_ends_with($path, '/sites') => $json(['data' => [['id' => '55', 'type' => 'sites', 'attributes' => ['name' => 'shop.example.com', 'tags' => [$tag]]]], 'meta' => ['next_cursor' => null]]),
            str_ends_with($path, '/servers/7') => $json(['data' => ['id' => '7', 'type' => 'servers', 'attributes' => ['name' => 'web', 'database_type' => 'mysql8']]]),
            default => $json(['data' => [], 'meta' => ['next_cursor' => null]]),
        };

        return \GuzzleHttp\Promise\Create::promiseFor($response);
    }]);
    (new ReflectionProperty($client, 'forge'))->setValue($client, new \ShipperCli\ProviderForge\ForgeInventoryClient('token', $http));
    (new ReflectionProperty($client, 'organizationSlug'))->setValue($client, 'org');
    $project = new class {
        public function name(): string { return 'shop'; }
        public function databases(): array
        {
            return [new class {
                public function name(): string { return 'shop'; }
                public function user(): string { return 'shop'; }
                public function type(): string { return 'mysql'; }
            }];
        }
    };
    $profile = new class {
        public function name(): string { return 'production'; }
        public function get(string $key): mixed { return $key === 'domain' ? 'shop.example.com' : null; }
    };
    $provider = new \ShipperCli\ProviderForge\ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'org'], $client);

    try {
        $provider->plan($project, $profile);
        $message = 'no failure';
    } catch (Throwable $exception) {
        $message = $exception->getMessage();
    }
    expect($message)->toBe('Application environment input is incomplete or malformed.');
})->with(["APP_KEY=synthetic secret value\n", "APP_KEY=\"synthetic-secret"]);
