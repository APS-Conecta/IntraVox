<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Folder;

use OCA\IntraVox\AppInfo\Application;
use OCA\IntraVox\Service\Folder\FolderContext;
use OCA\IntraVox\Service\Language\LanguageResolver;
use OCA\IntraVox\Service\LanguageService;
use OCA\IntraVox\Service\Locator\PageLocator;
use OCA\IntraVox\Service\PageIndexService;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsPersonLanguages;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A person's language is the one Nextcloud gives them (IFactory::getUserLanguage():
 * forced, else their own, else their browser's, else the server's default), as a base code.
 */
class FolderContextLanguageTest extends TestCase {
    use BuildsPersonLanguages;

    public function testTheLanguageIsTheOneNextcloudGivesTheAccountAsABaseCode(): void {
        $this->assertSame('es', $this->context('ana', $this->factory(['ana' => 'es_419']))->userLanguage());
    }

    public function testANamedAccountGetsItsOwnLanguageAndNotTheReadersOne(): void {
        $factory = $this->factory(['ana' => 'es', 'bea' => 'nl']);

        $this->assertSame('es', $this->context('bea', $factory)->userLanguage('ana'));
        $this->assertSame('es', $this->context(null, $factory)->userLanguage('ana'));
    }

    public function testAnOccCommandAsksForTheAccountItLoggedInLate(): void {
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($this->person('ana'));

        $this->assertSame('es', $this->context(null, $this->factory(['ana' => 'es']), $session)->userLanguage());
    }

    public function testLoggedOutKeepsTheFallbackAndDoesNotAsk(): void {
        $factory = $this->createMock(IFactory::class);
        $factory->expects($this->never())->method('getUserLanguage');

        $this->assertSame('en', $this->context(null, $factory)->userLanguage());
    }

    public function testTheContainerGivesTheFactory(): void {
        $context = new class implements IRegistrationContext {
            /** @var array<string,\Closure> */
            public array $services = [];

            public function __call(string $method, array $arguments): void {
                if ($method === 'registerService') {
                    $this->services[$arguments[0]] = $arguments[1];
                }
            }
        };
        (new Application())->register($context);

        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($this->person('ana'));
        $services = [
            IRootFolder::class => $this->createMock(IRootFolder::class),
            IUserSession::class => $session,
            IConfig::class => $this->config(),
            LanguageService::class => $this->createMock(LanguageService::class),
            LanguageResolver::class => new LanguageResolver(),
            PageLocator::class => new PageLocator($this->createMock(PageIndexService::class), $this->createMock(LoggerInterface::class)),
            IL10N::class => $this->createMock(IL10N::class),
            IFactory::class => $this->factory(['ana' => 'es']),
            IUserManager::class => $this->users(),
        ];
        $container = new class($services) {
            public function __construct(private array $services) {
            }

            public function get(string $name): mixed {
                return $this->services[$name];
            }
        };

        $this->assertSame('es', $context->services[FolderContext::class]($container)->userLanguage());
    }
}
