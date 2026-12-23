<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Service\Write;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Lock\LockedException;

/**
 * The writes on a page's files that meet the shared lock a request reading the
 * pages holds until it ends (#94).
 */
final class PageFiles {
    /** Tries at deleting a locked page folder, half a second apart: longer than a read of the pages takes. */
    private const DELETE_ATTEMPTS = 10;

    /**
     * Creates a page JSON with its content, in one write. Never an empty file filled
     * afterwards: a request reading the pages meanwhile locks it, and the second
     * write fails as "is locked".
     */
    public static function create(Folder $folder, string $name, array $data): File {
        return $folder->newFile($name, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /** Deletes a page folder, waiting out a request that is reading it. */
    public static function delete(Folder $folder): void {
        for ($attempt = 1; ; $attempt++) {
            try {
                $folder->delete();
                return;
            } catch (\Exception $e) {
                // By type here: core's delete() does not declare the lock it throws.
                if (!$e instanceof LockedException || $attempt === self::DELETE_ATTEMPTS) {
                    throw $e;
                }
                usleep(500_000);
            }
        }
    }
}
