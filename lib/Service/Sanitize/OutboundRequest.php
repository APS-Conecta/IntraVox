<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace OCA\IntraVox\Service\Sanitize;

use OCP\Http\Client\IClient;
use OCP\Http\Client\IResponse;

/** The shared path for feed, feed image and calendar requests. */
final class OutboundRequest {
    public const MAX_REDIRECTS = 5;

    /**
     * GET $url, applying OutboundUrlValidator to every address requested.
     *
     * @param array<string, mixed> $options IClient options
     * @param string[] $allowedSchemes one of the OutboundUrlValidator::SCHEMES_* constants
     * @param ?\Closure(string): bool $isExempt addresses the caller allows without validation
     * @throws \InvalidArgumentException when an address must not be fetched
     */
    public static function get(OutboundUrlValidator $validator, IClient $client, string $url, array $options, array $allowedSchemes = OutboundUrlValidator::SCHEMES_HTTP, string $label = 'URL', ?\Closure $isExempt = null): IResponse {
        $check = static function (string $address) use ($validator, $allowedSchemes, $label, $isExempt): void {
            if ($isExempt === null || !$isExempt($address)) {
                $validator->validate($address, $allowedSchemes, $label);
            }
        };
        $check($url);
        $options['allow_redirects'] = [
            'max' => self::MAX_REDIRECTS,
            'on_redirect' => static fn ($request, $response, $uri) => $check((string)$uri),
        ];
        return $client->get($url, $options);
    }
}
