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
     * GET $url, applying $validate to every address requested.
     *
     * @param array<string, mixed> $options IClient options
     * @param \Closure(string): void $validate the caller's address rule; throws on an address it refuses
     * @throws \InvalidArgumentException when an address must not be fetched
     */
    public static function get(IClient $client, string $url, array $options, \Closure $validate): IResponse {
        $validate($url);
        $options['allow_redirects'] = [
            'max' => self::MAX_REDIRECTS,
            'on_redirect' => static fn ($request, $response, $uri) => $validate((string)$uri),
        ];
        return $client->get($url, $options);
    }
}
