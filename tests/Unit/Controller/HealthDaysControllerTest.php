<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Controller;

use OCA\IntraVox\Controller\HealthDaysController;
use OCA\IntraVox\Service\HealthDaysService;
use OCP\AppFramework\Http;
use OCP\IRequest;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** The button's request: the session's account and nothing else. */
class HealthDaysControllerTest extends TestCase {
	public function testNoSessionAnswers401(): void {
		$service = $this->createMock(HealthDaysService::class);
		$service->expects($this->never())->method('addFor');
		$controller = new HealthDaysController('intravox', $this->createMock(IRequest::class), $service, $this->createMock(LoggerInterface::class), null);

		$this->assertSame(Http::STATUS_UNAUTHORIZED, $controller->add()->getStatus());
	}

	/** Nextcloud's message for a link without a calendar holds the link's token. */
	public function testAFailureAnswers500AndLogsNoToken(): void {
		$service = $this->createMock(HealthDaysService::class);
		$service->method('addFor')->with('ana')->willThrowException(new \RuntimeException("Node with name 'AbC123' could not be found"));
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning')->with(
			$this->logicalNot($this->stringContains('AbC123')),
			$this->callback(static fn (array $context): bool => !str_contains(json_encode($context), 'AbC123')),
		);
		$controller = new HealthDaysController('intravox', $this->createMock(IRequest::class), $service, $logger, 'ana');

		$answer = $controller->add();

		$this->assertSame(Http::STATUS_INTERNAL_SERVER_ERROR, $answer->getStatus());
		$this->assertStringNotContainsString('AbC123', json_encode($answer->getData()));
	}
}
