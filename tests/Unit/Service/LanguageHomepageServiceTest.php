<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\IntraVox\Service\LanguageHomepageService;
use OCA\IntraVox\Service\SetupService;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsLockedFiles;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class LanguageHomepageServiceTest extends TestCase {
    use BuildsLockedFiles;

    public function testAHomepageIsCreatedWithItsContentSoNoReaderCanLockItEmpty(): void {
        $created = [];
        $language = $this->createMock(Folder::class);
        $language->method('get')->willThrowException(new NotFoundException('home.json'));
        $language->method('newFile')->willReturnCallback($this->lockedOnceCreated($created));
        $root = $this->createMock(Folder::class);
        $root->method('get')->willReturn($language);
        $setup = $this->createMock(SetupService::class);
        $setup->method('getSharedFolder')->willReturn($root);
        $setup->method('getDefaultHomePageContent')->willReturn(['title' => 'Inicio']);

        $result = (new LanguageHomepageService($setup, $this->createMock(LoggerInterface::class)))->createEmptyHomepage('es');

        $this->assertTrue($result['created']);
        $this->assertSame(['home.json' => ['title' => 'Inicio']], $created);
    }
}
