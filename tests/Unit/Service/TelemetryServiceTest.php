<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\IntraVox\BackgroundJob\LicenseUsageJob;
use OCA\IntraVox\BackgroundJob\TelemetryJob;
use OCA\IntraVox\Service\LanguageService;
use OCA\IntraVox\Service\LicenseService;
use OCA\IntraVox\Service\SetupService;
use OCA\IntraVox\Service\TelemetryService;
use OCA\IntraVox\Service\UserCountService;
use OCA\IntraVox\Tests\Unit\Service\Harness\LoadsBackgroundJobTypes;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\IURLGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The usage report to VoxCloud leaves the server only when an administrator turned it on (IntraVox#215). */
class TelemetryServiceTest extends TestCase {
    use LoadsBackgroundJobTypes;

    /** @var list<string> the addresses the HTTP client was asked for */
    private array $requested = [];

    /** @return array<string, array{array<string, string>}> what the server stores for the app */
    public static function serversWhereNobodyTurnedItOn(): array {
        return [
            'a new server' => [[]],
            'a server that reported while on was the default' => [['telemetry_last_report' => '1798000000']],
        ];
    }

    /** @param array<string, string> $stored */
    #[DataProvider('serversWhereNobodyTurnedItOn')]
    public function testNoRequestLeavesUntilAnAdministratorTurnsItOn(array $stored): void {
        [$telemetry, $licences] = $this->runBothJobs($stored);
        // What the settings page reads when it opens.
        $licences->getStats();

        $this->assertSame([], $this->requested);
        $this->assertFalse($telemetry->isEnabled(), 'the switch shows off');
    }

    public function testAServerWhoseAdministratorTurnedItOnKeepsReporting(): void {
        [$telemetry] = $this->runBothJobs(['telemetry_enabled' => 'true']);

        $this->assertSame(['https://licenses.voxcloud.nl/api/telemetry/report'], $this->requested);
        $this->assertTrue($telemetry->isEnabled(), 'the switch shows on');
    }

    /**
     * Runs the two background jobs that can reach the licence server, over the real services.
     *
     * @param array<string, string> $stored
     * @return array{TelemetryService, LicenseService}
     */
    private function runBothJobs(array $stored): array {
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')
            ->willReturnCallback(static fn (string $app, string $key, string $default = ''): string => $stored[$key] ?? $default);
        $config->method('getSystemValue')
            ->willReturnCallback(static fn (string $key, $default = '') => $default);
        $response = $this->createMock(IResponse::class);
        $response->method('getStatusCode')->willReturn(200);
        $client = $this->createMock(IClient::class);
        foreach (['get', 'post'] as $method) {
            $client->method($method)->willReturnCallback(function (string $uri) use ($response): IResponse {
                $this->requested[] = $uri;
                return $response;
            });
        }
        $clients = $this->createMock(IClientService::class);
        $clients->method('newClient')->willReturn($client);
        $logger = $this->createMock(LoggerInterface::class);
        $users = $this->createMock(UserCountService::class);
        $time = $this->createMock(ITimeFactory::class);

        $licences = new LicenseService(
            $this->createMock(SetupService::class),
            $config,
            $clients,
            $logger,
            $this->createMock(LanguageService::class),
            $this->createMock(IURLGenerator::class),
            $users,
        );
        $telemetry = new TelemetryService($clients, $config, $logger, $licences, $users);
        $this->runJob(new TelemetryJob($time, $telemetry, $config, $logger));
        $this->runJob(new LicenseUsageJob($time, $licences, $config, $logger));

        return [$telemetry, $licences];
    }
}
