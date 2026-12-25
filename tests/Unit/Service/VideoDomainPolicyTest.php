<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service;

use OCA\IntraVox\Service\VideoDomainPolicy;
use PHPUnit\Framework\TestCase;

/** The notice an administrator reads when saving a video server follows the server's whole host name (IntraVox#177). */
class VideoDomainPolicyTest extends TestCase {
    /** @return array<string, array{string, string, int}> a host, its category and its level */
    public static function hosts(): array {
        return [
            'a recommended platform' => ['video.edu.nl', 'recommended', 1],
            'a subdomain of a recommended one' => ['space-1a.video-dns.com', 'recommended', 1],
            'a commercial platform' => ['vimeo.com', 'commercial', 2],
            'a subdomain of a commercial one' => ['player.vimeo.com', 'commercial', 2],
            'a discouraged platform' => ['youtu.be', 'discouraged', 3],
            'a subdomain of a discouraged one' => ['www.youtube.com', 'discouraged', 3],
            'upper case' => ['WWW.YouTube.com', 'discouraged', 3],
            'a trailing dot' => ['www.youtube.com.', 'discouraged', 3],
            'a server nobody listed' => ['videos.example.org', 'custom', 1],
            'a recommended name in front' => ['peertube.tv.example.org', 'custom', 1],
            'a commercial name at the end, no dot' => ['bloom.com', 'custom', 1],
            'a discouraged name in front' => ['youtube.com.example.org', 'custom', 1],
            'a discouraged name at the end, no dot' => ['videos-x.com', 'custom', 1],
        ];
    }

    /** @dataProvider hosts */
    public function testTheCategoryFollowsTheWholeHostName(string $host, string $category, int $level): void {
        $this->assertSame(['category' => $category, 'level' => $level], (new VideoDomainPolicy())->categorise($host));
    }
}
