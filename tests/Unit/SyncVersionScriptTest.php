<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * scripts/sync-version.js writes and checks the app version in package-lock.json.
 *
 * The script finds its files beside its own folder, so each test runs a copy of it
 * in a throwaway tree. Needs node on PATH, as RateLimitDocsTest does.
 */
class SyncVersionScriptTest extends TestCase {
    private string $root;

    protected function setUp(): void {
        $this->root = sys_get_temp_dir() . '/intravox-sync-version-' . uniqid('', true);
        mkdir($this->root . '/scripts', 0700, true);
        mkdir($this->root . '/appinfo');
        copy(__DIR__ . '/../../scripts/sync-version.js', $this->root . '/scripts/sync-version.js');
        file_put_contents($this->root . '/package.json', '{"version": "3.4.3"}');
        file_put_contents($this->root . '/appinfo/info.xml', '<info><version>3.4.3</version></info>');
        file_put_contents($this->root . '/openapi.json', '{"info": {"version": "3.4.3"}}');
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testSettingAVersionChangesOnlyTheTwoVersionsOfTheApp(): void {
        $this->writeLock($this->lock('"version": "3.4.3",', '"version": "3.4.3",'));

        [$exit, $output] = $this->runScript('3.5.0');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('package-lock.json: 3.5.0', $output);
        $this->assertSame($this->lock('"version": "3.5.0",', '"version": "3.5.0",'), $this->readLock());
        $this->assertSame(0, $this->runScript('--check')[0]);
    }

    /** @dataProvider staleLocks */
    public function testAStaleLockfileFailsTheCheckAndIsNamed(string $root, string $package): void {
        $this->writeLock($this->lock($root, $package));

        [$exit, $output] = $this->runScript('--check');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('package-lock.json', $output);
        $this->assertStringContainsString('out of sync', $this->runScript('')[1]);
    }

    /** @return array<string,array{string,string}> */
    public static function staleLocks(): array {
        return [
            'root version' => ['"version": "3.4.2",', '"version": "3.4.3",'],
            'packages[""] version' => ['"version": "3.4.3",', '"version": "3.4.2",'],
            'no packages[""] version' => ['"version": "3.4.3",', ''],
        ];
    }

    public function testALockfileWithoutBothVersionsIsRefusedAndNothingIsWritten(): void {
        $lock = $this->lock('"version": "3.4.3",', '');
        $this->writeLock($lock);

        [$exit, $output] = $this->runScript('3.5.0');

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('package-lock.json', $output);
        $this->assertSame($lock, $this->readLock());
        $this->assertSame('{"version": "3.4.3"}', file_get_contents($this->root . '/package.json'));
    }

    /**
     * A dependency at the app's own version, and an array on one line, which a
     * parse and write of the whole file would spread over several.
     */
    private function lock(string $rootVersion, string $packageVersion): string {
        return <<<JSON
            {
              "name": "nextcloud-intravox",
              {$rootVersion}
              "lockfileVersion": 3,
              "packages": {
                "": {
                  "name": "nextcloud-intravox",
                  {$packageVersion}
                  "license": "AGPL-3.0"
                },
                "node_modules/same-version": {
                  "version": "3.4.3",
                  "os": ["linux", "darwin"]
                }
              }
            }
            JSON;
    }

    private function writeLock(string $lock): void {
        file_put_contents($this->root . '/package-lock.json', $lock);
    }

    private function readLock(): string {
        return (string)file_get_contents($this->root . '/package-lock.json');
    }

    /** @return array{int,string} exit code and output */
    private function runScript(string $argument): array {
        exec('node ' . escapeshellarg($this->root . '/scripts/sync-version.js') . ' ' . escapeshellarg($argument) . ' 2>&1', $lines, $exit);

        return [$exit, implode("\n", $lines)];
    }
}
