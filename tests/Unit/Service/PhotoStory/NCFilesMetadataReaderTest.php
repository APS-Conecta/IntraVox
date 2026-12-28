<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\PhotoStory;

use OCA\IntraVox\Service\PhotoStory\NCFilesMetadataReader;
use OCP\FilesMetadata\IFilesMetadataManager;
use OCP\FilesMetadata\Model\IFilesMetadata;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Nextcloud's Photos keeps the moment a photo was taken, and beside it the date and the offset as the camera wrote them. */
class NCFilesMetadataReaderTest extends TestCase {
    /** @return array<string, array{0: string, 1: array<string, string>|null, 2: string}> */
    public static function cameraDates(): array {
        return [
            'an offset' => ['2026-12-29T02:30:00+00:00', ['DateTimeOriginal' => '2026:12:28 23:30:00', 'OffsetTimeOriginal' => '-03:00'], '2026-12-28T23:30:00-03:00'],
            'no offset' => ['2026-12-28T23:30:00+00:00', ['DateTimeOriginal' => '2026:12:28 23:30:00'], '2026-12-28T23:30:00+00:00'],
            'an unreadable offset' => ['2026-12-28T23:30:00+00:00', ['DateTimeOriginal' => '2026:12:28 23:30:00', 'OffsetTimeOriginal' => '   :  '], '2026-12-28T23:30:00+00:00'],
            'a date Photos did not take' => ['2026-12-30T15:00:00+00:00', ['DateTimeOriginal' => '0000:00:00 00:00:00', 'OffsetTimeOriginal' => '-03:00'], '2026-12-30T15:00:00+00:00'],
            'an offset with no date' => ['2026-12-30T15:00:00+00:00', ['OffsetTimeOriginal' => '-03:00'], '2026-12-30T15:00:00+00:00'],
            'no camera data' => ['2026-12-30T15:00:00+00:00', null, '2026-12-30T15:00:00+00:00'],
        ];
    }

    /** @dataProvider cameraDates */
    public function testAPhotoKeepsTheMomentOnItsCamerasClock(string $moment, ?array $exif, string $takenAt): void {
        $metadata = $this->createMock(IFilesMetadata::class);
        $metadata->method('getInt')->willReturn(strtotime($moment));
        $metadata->method('getArray')->willReturnCallback(static fn (string $key): array => ($key === 'photos-exif' ? $exif : null) ?? throw new \RuntimeException('no such key'));
        $manager = $this->createConfiguredMock(IFilesMetadataManager::class, ['getMetadataForFiles' => [7 => $metadata]]);

        $photo = (new NCFilesMetadataReader($manager, $this->createMock(LoggerInterface::class)))->readOne(7);

        $this->assertSame($takenAt, $photo['taken_at']->format(DATE_ATOM));
    }
}
