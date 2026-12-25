<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Harness;

use OCA\IntraVox\Service\Folder\FolderContext;
use OCA\IntraVox\Service\Language\LanguageResolver;
use OCA\IntraVox\Service\LanguageService;
use OCA\IntraVox\Service\Locator\PageLocator;
use OCA\IntraVox\Service\PageIndexService;
use OCP\Files\IRootFolder;
use OCP\IConfig;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

/** Accounts, the language Nextcloud gives each one, and the folder context that asks for it. */
trait BuildsPersonLanguages {
    /** No account has a stored language, so an answer can only come from Nextcloud's. */
    protected function config(): IConfig {
        $config = $this->createMock(IConfig::class);
        $config->method('getUserValue')->willReturnArgument(3);
        return $config;
    }

    protected function person(string $uid): IUser {
        $user = $this->createMock(IUser::class);
        $user->method('getUID')->willReturn($uid);
        return $user;
    }

    /** @param array<string, string> $languages uid => what Nextcloud answers for that account */
    protected function factory(array $languages): IFactory {
        $factory = $this->createMock(IFactory::class);
        $factory->method('getUserLanguage')->willReturnCallback(static fn (?IUser $user = null): string => $languages[$user?->getUID()] ?? 'xx');
        return $factory;
    }

    protected function users(): IUserManager {
        $users = $this->createMock(IUserManager::class);
        $users->method('get')->willReturnCallback($this->person(...));
        return $users;
    }

    /** The folder context of a request by $userId (null = no session). */
    protected function context(?string $userId, IFactory $factory, ?IUserSession $session = null): FolderContext {
        return new FolderContext(
            $this->createMock(IRootFolder::class),
            $userId,
            $this->config(),
            $this->createMock(LanguageService::class),
            new LanguageResolver(),
            new PageLocator($this->createMock(PageIndexService::class), $this->createMock(LoggerInterface::class)),
            userSession: $session,
            l10nFactory: $factory,
            userManager: $this->users(),
        );
    }
}
