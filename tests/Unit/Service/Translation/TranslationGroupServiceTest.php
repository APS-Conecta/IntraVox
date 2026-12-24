<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Tests\Unit\Service\Translation;

use OCA\IntraVox\Service\Locator\PageLocator;
use OCA\IntraVox\Service\PageIndexService;
use OCA\IntraVox\Service\Translation\TranslationGroupService;
use OCA\IntraVox\Service\Util\PageIdUtils;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsLockedFiles;
use OCA\IntraVox\Tests\Unit\Service\Harness\EnglishL10n;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class TranslationGroupServiceTest extends TestCase {
    use BuildsLockedFiles;

    public function testAGroupThatMeetsALockIsWrittenOverTheSaveThatLandedMeanwhile(): void {
        [$file, $disk] = $this->lockedFile(
            '/IntraVox/en/about/about.json',
            ['uniqueId' => 'page-about', 'title' => 'About'],
            meanwhile: fn (\stdClass $disk) => $disk->page['title'] = 'Theirs'
        );
        $this->service()->writeGroup(['file' => $file, 'folder' => $this->createMock(Folder::class)], 'tg-1', 'en');

        $this->assertSame(['uniqueId' => 'page-about', 'title' => 'Theirs', 'translationGroup' => 'tg-1'], $disk->page);
    }

    public function testAnUnreadablePageIsRefusedAndNotWritten(): void {
        $file = $this->createMock(File::class);
        $file->method('isUpdateable')->willReturn(true);
        $file->method('getContent')->willReturn('not json');
        $file->expects($this->never())->method('putContent');

        $this->expectException(\InvalidArgumentException::class);
        $this->service()->writeGroup(['file' => $file, 'folder' => $this->createMock(Folder::class)], 'tg-1', 'en');
    }

    private function service(): TranslationGroupService {
        return new TranslationGroupService(
            $this->createMock(PageIndexService::class),
            $this->createMock(PageLocator::class),
            new PageIdUtils(),
            $this->createMock(LoggerInterface::class),
            new EnglishL10n(),
        );
    }
}
