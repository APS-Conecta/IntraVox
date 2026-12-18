<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace OCA\IntraVox\Service\Sanitize;

use OCP\IConfig;

/**
 * The instance's own origin (scheme, host and port of `overwrite.cli.url`, IConfig) —
 * the one ICS address allowed to be http or local (IntraVox#52).
 */
final class OwnOrigin {
    public function __construct(private IConfig $config) {
    }

    /** Whether $url points at the instance's own origin. */
    public function matches(string $url): bool {
        $own = self::originOf(rtrim(trim((string)$this->config->getSystemValue('overwrite.cli.url', '')), '/'));
        return $own !== null && $own === self::originOf($url);
    }

    /** scheme://host[:port] with the scheme's default port dropped; null when $url is not an absolute http(s) URL. */
    private static function originOf(string $url): ?string {
        $host = parse_url($url, PHP_URL_HOST);
        $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || $host === '') {
            return null;
        }
        $host = str_contains($host, ':') ? '[' . strtolower(trim($host, '[]')) . ']' : strtolower($host);
        $port = parse_url($url, PHP_URL_PORT);
        if (is_int($port) && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
            return $scheme . '://' . $host . ':' . $port;
        }
        return $scheme . '://' . $host;
    }
}
