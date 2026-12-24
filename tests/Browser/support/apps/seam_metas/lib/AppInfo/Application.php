<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\SeamMetas\AppInfo;

use OCA\SeamMetas\Metas;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {

	public function __construct() {
		parent::__construct('seam_metas');
	}

	public function register(IRegistrationContext $context): void {
		$context->registerDashboardWidget(Metas::class);
	}

	public function boot(IBootContext $context): void {
	}
}
