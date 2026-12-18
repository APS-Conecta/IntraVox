<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Harness;

use OCP\IConfig;

/**
 * IConfig as the instance whose own origin (IntraVox#52, OwnOrigin) is
 * `overwrite.cli.url`: that key answers the configured origin, and every other
 * system value falls back to the caller's default. A mock, so a fixture can
 * keep stubbing further keys on the returned double (PageShapeSanitizer's
 * getAppValue).
 */
trait BuildsOwnOriginConfig {
    protected function ownOriginConfig(?string $origin): IConfig {
        $config = $this->createMock(IConfig::class);
        $config->method('getSystemValue')->willReturnCallback(
            static fn (string $key, $default = '') => $key === 'overwrite.cli.url' ? $origin : $default
        );
        return $config;
    }
}
