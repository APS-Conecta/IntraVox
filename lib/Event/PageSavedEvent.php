<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Event;

use OCP\EventDispatcher\Event;

/** Dispatched once a page is written by a person: the path it is under (null at the language root), its title and uniqueId, the uid of who wrote it, and the stored status and file id its publication state is read from. */
class PageSavedEvent extends Event {
    public function __construct(
        public readonly ?string $parentPath,
        public readonly string $title,
        public readonly string $uniqueId,
        public readonly ?string $actorUid,
        public readonly ?string $status = null,
        public readonly ?int $fileId = null,
    ) {
        parent::__construct();
    }
}
