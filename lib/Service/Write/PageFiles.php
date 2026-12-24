<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Service\Write;

use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Lock\LockedException;

/** Creates, saves and deletes a page's files while another request may hold Nextcloud's shared file lock on them (#94). */
final class PageFiles {
    /** Tries at a write on a locked page, half a second apart (4.5 s in all). */
    private const ATTEMPTS = 10;

    /** Creates a page JSON in one write: an empty file filled afterwards can be locked by a reader in between. */
    public static function create(Folder $folder, string $name, array $data): File {
        return $folder->newFile($name, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /** retry()d read-change-write: each try reads again (a save that landed is kept), $change returns null to write nothing, $snapshot versions each content replaced. */
    public static function rewrite(File $file, \Closure $change, ?\Closure $snapshot = null): ?array {
        $written = $seen = null;
        self::retry(function () use ($file, $change, $snapshot, &$written, &$seen): void {
            $content = $file->getContent();
            $data = json_decode($content, true);
            $written = is_array($data) ? $change($data) : null;
            if ($written === null) {
                return;
            }
            if ($content !== $seen) {
                // After a save landed, a fresh node: this one still reports the old mtime, which names the version.
                $snapshot?->__invoke($seen === null ? $file : $file->getParent()->get($file->getName()));
                $seen = $content;
            }
            $file->putContent(json_encode($written, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        });
        return $written;
    }

    /** Retries $write while another request's lock holds the file or folder, up to ATTEMPTS tries (matched by type: core's delete() does not declare the lock it throws); $between runs before each retry. */
    public static function retry(\Closure $write, ?\Closure $between = null): void {
        for ($attempt = 1; ; $attempt++) {
            try {
                $write();
                return;
            } catch (\Exception $e) {
                if (!$e instanceof LockedException || $attempt === self::ATTEMPTS) {
                    throw $e;
                }
                usleep(500_000);
                $between?->__invoke();
            }
        }
    }
}
