<?php
declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\IntraVox\Event;

/** The first save of a page: its actor is the page's author. */
class PageCreatedEvent extends PageSavedEvent {
}
