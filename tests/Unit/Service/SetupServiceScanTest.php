<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\IntraVox\Command\SetupCommand;
use OCA\IntraVox\Service\DemoDataService;
use OCA\IntraVox\Service\GroupFolders\GroupFoldersGateway;
use OCA\IntraVox\Service\LanguageService;
use OCA\IntraVox\Service\SetupService;
use OCP\App\IAppManager;
use OCP\Comments\ICommentsManager;
use OCP\IConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `occ intravox:setup` ends after the one scan it starts (#242); every other setup leaves its scan in the background.
 *
 * The scan that waits runs a stand-in `occ` in a throwaway server root, which writes its arguments to `scans`.
 * The background scan is the gateway's scanAsync().
 */
class SetupServiceScanTest extends TestCase {
    use Harness\BuildsSetupService;

    private string $root;
    private IConfig $config;
    private IAppManager&MockObject $apps;
    private GroupFoldersGateway&MockObject $gateway;
    /** @var int[] the folders scanned in the background */
    private array $background = [];

    protected function setUp(): void {
        $this->root = sys_get_temp_dir() . '/intravox-scan-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/demo-data/es', 0700, true);
        mkdir($this->root . '/demo-data/templates');
        file_put_contents($this->root . '/demo-data/es/home.json', '{}');
        $this->scanExits(0);

        if (!class_exists('OC')) {
            class_alias((new class {
                public static string $SERVERROOT = '';
                public static ?object $server = null;
            })::class, 'OC');
        }
        \OC::$SERVERROOT = $this->root;

        $store = [];
        $this->config = $this->configRemembering($store);
        $this->gateway = $this->setupGateway(20);
        $this->gateway->method('scanAsync')->willReturnCallback(function (int $folderId): void {
            $this->background[] = $folderId;
        });
        $this->apps = $this->appManagerEnabled();
        $this->apps->method('getAppPath')->willReturn($this->root);
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function scanExits(int $code): void {
        file_put_contents($this->root . '/occ', '<?php file_put_contents(__DIR__ . "/scans", implode(" ", array_slice($argv, 1)) . "\n", FILE_APPEND);'
            . " echo 'the scan output'; exit({$code});");
    }

    private function scans(): string {
        return (string)@file_get_contents($this->root . '/scans');
    }

    private function service(?AbstractLogger $logger = null): SetupService {
        $folders = [];
        $files = [];
        return $this->setupService($this->config, $folders, $files, $this->gateway, $logger, $this->apps);
    }

    private function demoData(SetupService $setup): DemoDataService {
        $languages = $this->createMock(LanguageService::class);
        $languages->method('isLanguageEnabled')->willReturn(true);
        return new DemoDataService($setup, $this->config, new NullLogger(), $this->createMock(ICommentsManager::class), $languages, $this->apps);
    }

    private function runCommand(array $options, ?AbstractLogger $logger = null): CommandTester {
        $setup = $this->service($logger);
        $tester = new CommandTester(new SetupCommand($setup, $this->demoData($setup)));
        $tester->execute($options);
        return $tester;
    }

    /** @return array<string, array{array<string, bool>, string}> */
    public static function modes(): array {
        return [
            'bare' => [['--skip-demo' => true], 'bare mode'],
            'with the demo data' => [[], 'es: 1 items imported'],
        ];
    }

    /** @dataProvider modes */
    public function testTheCommandEndsAfterItsOneScan(array $options, string $shown): void {
        $tester = $this->runCommand($options);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString($shown, $tester->getDisplay());
        self::assertSame([], $this->background);
        self::assertSame("groupfolders:scan 20\n", $this->scans());
    }

    public function testAFailedScanIsTheLastThingLoggedAndTheCommandEndsWell(): void {
        $this->scanExits(1);
        $logger = new class extends AbstractLogger {
            public array $records = [];
            public function log($level, string|\Stringable $message, array $context = []): void {
                $this->records[] = [$level, (string)$message, $context];
            }
        };

        $tester = $this->runCommand([], $logger);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertContains('Starting default templates installation', array_column($logger->records, 1));
        self::assertSame(
            ['warning', '[SetupService] sync groupfolder scan returned non-zero', ['exit' => 1, 'output' => 'the scan output']],
            end($logger->records),
        );
    }

    /** What the admin page, the orphan clean-up (full) and the app's migration (bare) call. */
    public function testASetupOutsideTheCommandScansInTheBackground(): void {
        self::assertTrue($this->service()->setupSharedFolder()['success']);
        self::assertTrue($this->service()->setupSharedFolder(true)['success']);
        self::assertSame([20, 20], $this->background);
        self::assertSame('', $this->scans());
    }

    public function testADemoImportOutsideTheCommandScansInTheBackground(): void {
        self::assertTrue($this->demoData($this->service())->importBundledDemoData('es')['success']);
        self::assertSame([20], $this->background);
        self::assertSame('', $this->scans());
    }

    /** The import that finds no reachable folder runs the setup itself, with its caller's choice of scan. */
    public function testADemoImportThatRunsTheSetupPassesItsScanChoiceOn(): void {
        $scans = [];
        $setup = $this->createMock(SetupService::class);
        $setup->method('isSetupComplete')->willReturn(false);
        $setup->method('setupSharedFolder')->willReturnCallback(function (bool $bare = false, bool $scan = true) use (&$scans): array {
            $scans[] = $scan;
            return ['success' => false];
        });

        $this->demoData($setup)->importBundledDemoData('es');
        $this->demoData($setup)->importBundledDemoData('es', scan: false);

        self::assertSame([true, false], $scans);
    }
}
