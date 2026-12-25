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

/** An in-memory Forge site that owns "old", adopted "shared", and shares its server with unmarked "foreign". */
function forgeReconciliationClient(): \ShipperCli\ProviderForge\ForgeCapabilitiesClientInterface
{
    return new class implements \ShipperCli\ProviderForge\ForgeCapabilitiesClientInterface {
        public array $calls = [];
        public array $names = [1 => 'main', 2 => 'old', 3 => 'shared', 4 => 'foreign'];
        public array $variables = ['DB_HOST' => '127.0.0.1', 'DB_DATABASE' => 'main', 'DB_USERNAME' => 'api', 'DB_PASSWORD' => 'secret'];
        public bool $failDelete = false;
        public bool $failEnvironment = false;

        public function __construct() {
            foreach (['main' => 'created', 'old' => 'created', 'shared' => 'adopted'] as $name => $state) {
                $this->variables[$this->key($name)] = $state.':'.hash('sha256', json_encode(['api', 'production', $name], JSON_THROW_ON_ERROR));
            }
        }
        public function key(string $name): string { return 'SHIPPERCLI_DATABASE_'.strtoupper(substr(hash('sha256', $name), 0, 24)); }
        public function sites(string $serverId): array { return [['id' => 12, 'name' => 'example.test', 'tags' => ['shipper-managed-'.substr(hash('sha256', json_encode(['api', 'production'], JSON_THROW_ON_ERROR)), 0, 20)]]]; }
        public function createSite(string $serverId, array $payload): array { throw new LogicException('Unexpected site'); }
        public function deploy(string $serverId, string $siteId): void { $this->calls[] = 'deploy'; }
        public function deleteSite(string $serverId, string $siteId): void { $this->calls[] = 'delete site'; }
        public function serverDatabaseType(string $serverId): string { return 'mysql84'; }
        public function databases(string $serverId): array { return array_map(static fn (int $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($this->names), $this->names); }
        public function createDatabase(string $serverId, array $payload): array { $this->names[9] = $payload['name']; return ['id' => 9, 'name' => $payload['name']]; }
        public function deleteDatabase(string $serverId, string $databaseId): void {
            if ($this->failDelete) throw new RuntimeException('synthetic refusal');
            $this->calls[] = 'delete '.$this->names[(int) $databaseId];
            unset($this->names[(int) $databaseId]);
        }
        public function environment(string $serverId, string $siteId): string { if ($this->failEnvironment) throw new RuntimeException('synthetic unreadable environment'); return implode("\n", array_map(static fn (string $key, string $value): string => $key.'='.$value, array_keys($this->variables), $this->variables)); }
        public function updateEnvironment(string $serverId, string $siteId, array $variables): void { $this->variables = [...$this->variables, ...$variables]; }
        public function domains(string $serverId, string $siteId): array { return []; }
        public function createDomain(string $serverId, string $siteId, array $payload): array { return []; }
        public function createCertificate(string $serverId, string $siteId, string $domainId, array $payload): void {}
        public function activeCertificate(string $serverId, string $siteId, string $domainId): ?array { return null; }
        public function backgroundProcesses(string $serverId): array { return []; }
        public function createBackgroundProcess(string $serverId, array $payload): array { return []; }
        public function scheduledJobs(string $serverId): array { return []; }
        public function createScheduledJob(string $serverId, array $payload): array { return []; }
        public function status(string $serverId, string $siteId): array { return []; }
        public function applicationLog(string $serverId, string $siteId): string { return ''; }
    };
}

it('deletes undeclared Shipper-created databases only when opted in', function (bool $reconcile, bool $declared): void {
    $client = forgeReconciliationClient();
    $project = new class($declared) {
        public function __construct(private bool $declared) {}
        public function name(): string { return 'api'; }
        public function databases(): array { return $this->declared ? [new class {
            public function name(): string { return 'main'; }
            public function user(): string { return 'api'; }
        }] : []; }
    };
    $profile = new class {
        public function name(): string { return 'production'; }
        public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; }
    };
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper', 'reconcile_databases' => $reconcile], $client);
    $undeclared = $declared ? ['old'] : ['main', 'old'];

    $actions = $provider->plan($project, $profile)['actions'];
    expect(array_values(array_filter($actions, static fn (string $action): bool => str_contains($action, 'no longer declared'))))->toBe(array_map(
        static fn (string $name): string => $reconcile
            ? 'Delete database and its data, no longer declared: '.$name
            : 'Keep database, no longer declared: '.$name.' (set reconcile_databases: true to delete it)',
        $undeclared,
    ));
    expect($client->calls)->toBe([]);

    expect($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
        ->and($client->calls)->toBe(['deploy', ...($reconcile ? array_map(static fn (string $name): string => 'delete '.$name, $undeclared) : [])])
        ->and($client->variables[$client->key('old')] === '')->toBe($reconcile);

    // A database recreated by hand under the old name is not Shipper's to delete.
    $client->names[2] = 'old';
    $client->calls = [];
    expect($provider->apply($project, $profile))->toBeTrue($provider->getLastError())
        ->and($client->calls)->toBe(['deploy']);
})->with([[false, true], [true, true], [false, false], [true, false]]);

it('keeps the ownership marker when an undeclared database cannot be deleted', function (): void {
    $client = forgeReconciliationClient();
    $client->failDelete = true;
    $project = new class { public function name(): string { return 'api'; } };
    $profile = new class {
        public function name(): string { return 'production'; }
        public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; }
    };
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper', 'reconcile_databases' => true], $client);

    expect($provider->apply($project, $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain('deployment finished', 'synthetic refusal')
        ->and($client->variables[$client->key('main')])->toStartWith('created:');

    $invalid = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper', 'reconcile_databases' => 'yes'], $client);
    expect($invalid->validate($project, $profile))->toContain('Forge reconcile_databases must be true or false');
});

it('destroys declared Shipper-created databases before the site and keeps the rest', function (bool $reconcile): void {
    $client = forgeReconciliationClient();
    $project = new class {
        public function name(): string { return 'api'; }
        public function databases(): array {
            return array_map(static fn (string $name): object => new class($name) {
                public function __construct(private string $name) {}
                public function name(): string { return $this->name; }
            }, ['main', 'shared', 'foreign']);
        }
    };
    $profile = new class {
        public function name(): string { return 'production'; }
        public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; }
    };
    $provider = new ForgeProvider(['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper', 'reconcile_databases' => $reconcile], $client);

    $client->failDelete = true;
    expect($provider->destroy($project, $profile))->toBeFalse()
        ->and($provider->getLastError())->toContain('site was kept', 'synthetic refusal')
        ->and($client->calls)->toBe([]);

    $client->failDelete = false;
    expect($provider->destroy($project, $profile))->toBeTrue($provider->getLastError())
        ->and($client->calls)->toBe(['delete main', ...($reconcile ? ['delete old'] : []), 'delete site']);
})->with([false, true]);

it('destroys a site without declared databases without reading its environment', function (): void {
    $client = forgeReconciliationClient();
    $client->failEnvironment = true;
    $project = new class { public function name(): string { return 'api'; } };
    $profile = new class {
        public function name(): string { return 'production'; }
        public function get(string $key): mixed { return $key === 'domain' ? 'example.test' : null; }
    };
    $config = ['api_token' => 'token', 'server_id' => 7, 'organization_slug' => 'shipper'];

    expect((new ForgeProvider([...$config, 'reconcile_databases' => true], $client))->destroy($project, $profile))->toBeFalse()
        ->and($client->calls)->toBe([]);
    $provider = new ForgeProvider($config, $client);
    expect($provider->destroy($project, $profile))->toBeTrue($provider->getLastError())
        ->and($client->calls)->toBe(['delete site']);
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
