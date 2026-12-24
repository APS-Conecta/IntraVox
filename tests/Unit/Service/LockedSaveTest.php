<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\IntraVox\Service\FooterService;
use OCA\IntraVox\Service\HomepageService;
use OCA\IntraVox\Service\Import\ImportNavigationBuilder;
use OCA\IntraVox\Service\Import\SafeZipExtractor;
use OCA\IntraVox\Service\ImportService;
use OCA\IntraVox\Service\LanguageService;
use OCA\IntraVox\Service\NavigationService;
use OCA\IntraVox\Service\Sanitize\ColorSanitizer;
use OCA\IntraVox\Service\Sanitize\HtmlSanitizer;
use OCA\IntraVox\Service\Sanitize\MediaSanitizer;
use OCA\IntraVox\Service\Sanitize\OwnOrigin;
use OCA\IntraVox\Service\Sanitize\PageShapeSanitizer;
use OCA\IntraVox\Service\Sanitize\UrlSanitizer;
use OCA\IntraVox\Service\SetupService;
use OCA\IntraVox\Service\SystemFileService;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsCacheFixtures;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsFolderFixtures;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsLockedFiles;
use OCA\IntraVox\Tests\Unit\Service\Harness\EnglishL10n;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IUser;
use OCP\IUserSession;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** A write that replaces a whole file waits out another request's lock on it (#140). */
class LockedSaveTest extends TestCase {
    use BuildsCacheFixtures;
    use BuildsFolderFixtures;
    use BuildsLockedFiles;

    public function testTheMenuIsSavedOnceTheLockEnds(): void {
        [$file, $disk] = $this->lockedFile('/IntraVox/en/navigation.json', ['items' => []]);
        $service = new NavigationService(
            $this->createMock(IUserSession::class),
            $this->createMock(SetupService::class),
            $this->createMock(SystemFileService::class),
            $this->createMock(ICacheFactory::class),
            $this->createMock(LanguageService::class),
            $this->fakeFolderContext($this->mountWith(['navigation.json' => $file])),
            'test-user',
        );

        $service->saveNavigation(['items' => [['title' => 'News', 'url' => '#news']]], 'en');

        $this->assertSame('News', $disk->page['items'][0]['title']);
    }

    public function testTheFooterIsSavedOnceTheLockEnds(): void {
        [$file, $disk] = $this->lockedFile('/IntraVox/en/footer.json', ['content' => 'old']);
        $session = $this->createMock(IUserSession::class);
        $session->method('getUser')->willReturn($this->createMock(IUser::class));
        $languages = $this->createMock(LanguageService::class);
        $languages->method('isLanguageEnabled')->willReturn(true);
        $service = new FooterService(
            $session,
            $this->createMock(SetupService::class),
            $this->createMock(SystemFileService::class),
            $languages,
            new HtmlSanitizer(),
            $this->fakeFolderContext($this->mountWith(['footer.json' => $file])),
            'test-user',
        );

        $service->saveFooter('new');

        $this->assertSame('new', $disk->page['content']);
    }

    public function testTheHomepageChoiceIsSavedOnceTheLockEnds(): void {
        [$file, $disk] = $this->lockedFile('/IntraVox/en/homepage.json', ['homepageUniqueId' => 'page-old']);

        $this->homepage($file)->setHomepageUniqueId('page-new', 'en');

        $this->assertSame('page-new', $disk->page['homepageUniqueId']);
    }

    public function testTheHomepageChoiceIsClearedOnceTheLockEnds(): void {
        [$file] = $this->lockedFile('/IntraVox/en/homepage.json', []);
        $tries = 0;
        $file->method('delete')->willReturnCallback(function () use (&$tries): void {
            if (++$tries === 1) {
                throw new \OCP\Lock\LockedException('homepage.json');
            }
        });

        $this->homepage($file)->clearHomepagePointer('en');

        $this->assertSame(2, $tries);
    }

    public function testAnImportOverwritesLockedPagesAndMediaOnceTheLocksEnd(): void {
        [$home, $homeDisk] = $this->lockedFile('/IntraVox/en/home.json', ['title' => 'Old']);
        [$about, $aboutDisk] = $this->lockedFile('/IntraVox/en/about/about.json', ['title' => 'Old']);
        [$media, $mediaDisk] = $this->lockedFile('/IntraVox/en/_media/data.json', ['v' => 'old']);
        $mediaFolder = $this->folderWith(['data.json' => $media]);
        $language = $this->folderWith([
            'home.json' => $home,
            '_media' => $mediaFolder,
            'about' => $this->folderWith(['about.json' => $about, '_media' => $mediaFolder]),
        ]);
        $setup = $this->createMock(SetupService::class);
        $setup->method('getSharedFolder')->willReturn($this->folderWith(['en' => $language]));

        $zipPath = tempnam(sys_get_temp_dir(), 'iv140');
        $zip = new \ZipArchive();
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $zip->addFromString('export.json', json_encode(['exportVersion' => '1.2', 'language' => 'en', 'pages' => [
            ['uniqueId' => 'page-home', '_exportPath' => 'home', 'content' => ['uniqueId' => 'page-home', 'title' => 'New home']],
            ['uniqueId' => 'page-about', '_exportPath' => 'about', 'content' => ['uniqueId' => 'page-about', 'title' => 'New about']],
        ]]));
        $zip->addFromString('en/_media/data.json', '{"v":"new"}');
        $zip->close();
        $tempDir = $zipPath . '.d';
        mkdir($tempDir);
        $temp = $this->createMock(ITempManager::class);
        $temp->method('getTemporaryFolder')->willReturn($tempDir);

        $logger = $this->createMock(LoggerInterface::class);
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnArgument(2);
        $config->method('getSystemValue')->willReturnArgument(1);
        $builder = $this->createMock(ImportNavigationBuilder::class);
        $builder->method('sortPagesByHierarchy')->willReturnArgument(0);
        $service = new ImportService(
            $this->fakeCacheInvalidator(),
            $setup,
            $this->createMock(\OCA\IntraVox\Service\CommentService::class),
            $this->createMock(NavigationService::class),
            $this->createMock(FooterService::class),
            $temp,
            $logger,
            $this->createMock(\OCA\IntraVox\Service\MetaVoxImportService::class),
            $this->createMock(\OCP\IDBConnection::class),
            $this->createMock(\OCA\IntraVox\Service\PageIndexService::class),
            new PageShapeSanitizer($config, $logger, new HtmlSanitizer($config), new UrlSanitizer(), new OwnOrigin($config), new ColorSanitizer(), new EnglishL10n()),
            new SafeZipExtractor($logger),
            $builder,
            new MediaSanitizer($logger, new EnglishL10n()),
        );

        $stats = $service->importFromZip(file_get_contents($zipPath), false, true);
        unlink($zipPath);

        $this->assertSame('New home', $homeDisk->page['title']);
        $this->assertSame('New about', $aboutDisk->page['title']);
        $this->assertSame('new', $mediaDisk->page['v']);
        $this->assertSame([2, 1], [$stats['pagesImported'], $stats['mediaFilesImported']]);
    }

    private function homepage(File $pointer): HomepageService {
        $languages = $this->createMock(LanguageService::class);
        $languages->method('isLanguageEnabled')->willReturn(true);

        return new HomepageService(
            $this->createMock(IUserSession::class),
            $languages,
            $this->createMock(SystemFileService::class),
            $this->createMock(ICacheFactory::class),
            $this->fakeFolderContext($this->mountWith(['homepage.json' => $pointer])),
        );
    }

    /** The IntraVox mount with one language folder, en, holding $files. */
    private function mountWith(array $files): Folder {
        return $this->folderWith(['en' => $this->folderWith($files)]);
    }

    private function folderWith(array $children): Folder {
        $folder = $this->createMock(Folder::class);
        $folder->method('getStorage')->willReturn(new \stdClass());
        $folder->method('nodeExists')->willReturnCallback(fn (string $name): bool => isset($children[$name]));
        $folder->method('get')->willReturnCallback(fn (string $name) => $children[$name] ?? throw new \OCP\Files\NotFoundException($name));
        return $folder;
    }
}
