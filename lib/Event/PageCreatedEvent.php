<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Event;

use OCP\EventDispatcher\Event;

/** Dispatched once a page is created: the path it is under (null at the language root), its title and uniqueId, and its author's uid. */
class PageCreatedEvent extends Event {
    public function __construct(
        public readonly ?string $parentPath,
        public readonly string $title,
        public readonly string $uniqueId,
        public readonly ?string $authorUid,
    ) {
        parent::__construct();
    }
}
