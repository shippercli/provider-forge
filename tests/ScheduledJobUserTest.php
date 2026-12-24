<?php

use ShipperCli\ProviderForge\ForgeCapabilitiesClientInterface;
use ShipperCli\ProviderForge\ForgeProvider;

it('runs a scheduled job without a configured user as the Forge user', function (string $user, string $expected): void {
    $client = $this->createMock(ForgeCapabilitiesClientInterface::class);
    $client->method('scheduledJobs')->willReturn([]);
    $payload = [];
    $client->expects($this->once())->method('createScheduledJob')->willReturnCallback(
        static function (string $server, array $job) use (&$payload): array { $payload = $job; return []; },
    );
    $project = new class($user) {
        public function __construct(private readonly string $user) {}

        /** @return array<string, object> */
        public function cron(): array
        {
            return ['schedule' => new class($this->user) {
                public function __construct(private readonly string $user) {}

                public function command(): string { return 'php artisan schedule:run'; }

                public function user(): string { return $this->user; }
            }];
        }
    };
    (new ReflectionMethod(ForgeProvider::class, 'applyCron'))->invoke(new ForgeProvider, $client, $project, '7');
    expect($payload['user'])->toBe($expected);
})->with(['Shipper CLI default' => ['ploi', 'forge'], 'explicit user' => ['isolated-site', 'isolated-site']]);
