<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Harness;

/** Background jobs in the unit suite. */
trait LoadsBackgroundJobTypes {
    /**
     * The unit suite's OCP stubs carry no background-job types. The real ones
     * from nextcloud/ocp are small and self-contained (psr/clock is the only
     * outside type), so they are loaded as-is — in dependency order — to let
     * a TimedJob load at all.
     */
    public static function setUpBeforeClass(): void {
        $ocp = __DIR__ . '/../../../../vendor/nextcloud/ocp/OCP/';
        foreach ([
            'BackgroundJob/IJob.php',
            'BackgroundJob/IParallelAwareJob.php',
            'AppFramework/Utility/ITimeFactory.php',
            'BackgroundJob/Job.php',
            'BackgroundJob/TimedJob.php',
        ] as $file) {
            require_once $ocp . $file;
        }
    }
}
