<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Tests\Unit\Service\Harness;

use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Lock\LockedException;

/** Page files under another request's lock (#100). Requires a TestCase host (createMock). */
trait BuildsLockedFiles {
    /**
     * A page JSON refusing its first $refusals writes with a LockedException. $disk->page is what it holds, $disk->tried every content offered;
     * $meanwhile changes it at each refusal, standing in for the other request.
     * The parent folder's get() hands out $disk->fresh when a test sets it, else this same node.
     *
     * @return array{File, \stdClass}
     */
    private function lockedFile(string $path, array $page, int $refusals = 1, ?\Closure $meanwhile = null): array {
        $disk = (object)['page' => $page, 'writes' => 0, 'tried' => []];
        $file = $this->createMock(File::class);
        $file->method('getName')->willReturn(basename($path));
        $parent = $this->createMock(Folder::class);
        $parent->method('get')->willReturnCallback(fn (): File => $disk->fresh ?? $file);
        $file->method('getParent')->willReturn($parent);
        $file->method('getType')->willReturn(FileInfo::TYPE_FILE);
        $file->method('getPath')->willReturn($path);
        $file->method('getId')->willReturn(42);
        $file->method('isUpdateable')->willReturn(true);
        $file->method('getContent')->willReturnCallback(fn (): string => json_encode($disk->page));
        $file->method('putContent')->willReturnCallback(function (string $json) use ($path, $disk, &$refusals, $meanwhile): void {
            $disk->tried[] = json_decode($json, true);
            if ($refusals-- > 0) {
                $meanwhile?->__invoke($disk);
                throw new LockedException($path);
            }
            $disk->page = json_decode($json, true);
            $disk->writes++;
        });
        return [$file, $disk];
    }

    /**
     * A newFile() whose file a reader locks as soon as it exists:
     * only content passed with the creation lands, in $written.
     */
    private function lockedOnceCreated(array &$written): \Closure {
        return function (string $name, $content = null) use (&$written): File {
            if ($content !== null) {
                $written[$name] = json_decode($content, true);
            }
            $file = $this->createMock(File::class);
            $file->method('putContent')->willThrowException(new LockedException($name));
            return $file;
        };
    }
}
