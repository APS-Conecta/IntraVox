<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Exception;

use OCP\Files\NotFoundException;

/**
 * Thrown when the account has no storage root (CONTEXT.md): catch this class, since the
 * message is translated.
 */
final class StorageRootNotFoundException extends NotFoundException {
}
