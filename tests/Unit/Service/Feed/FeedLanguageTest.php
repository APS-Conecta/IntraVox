<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Feed;

use OCA\IntraVox\Service\FeedReaderService;
use OCA\IntraVox\Service\FeedService;
use OCA\IntraVox\Service\Folder\MountName;
use OCA\IntraVox\Service\LanguageService;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsNodeFixtures;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsPersonLanguages;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsServiceDoubles;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The RSS feed and the feed reader use the language Nextcloud gives an account (IntraVox#154);
 * the RSS feed is titled «Inicio» (IntraVox#92) and describes itself by that name (IntraVox#186).
 * «ana» has no language of her own and the server gives her Spanish; «bea» has Dutch, «eva» English.
 */
class FeedLanguageTest extends TestCase {
    use BuildsNodeFixtures;
    use BuildsPersonLanguages;
    use BuildsServiceDoubles;

    private const LANGUAGES = ['ana' => 'es_419', 'bea' => 'nl', 'eva' => 'en'];

    /** A language folder that holds one page titled $title. */
    private function languageFolder(string $language, string $title): Folder {
        $file = $this->makeFile("/$language/page/page.json", ['uniqueId' => "page-$language", 'title' => $title]);
        $file->method('isReadable')->willReturn(true);
        $page = $this->makeFolder("/$language/page", ['page.json' => $file]);
        $page->method('getPermissions')->willReturn(1);
        return $this->makeFolder("/$language", ['page' => $page]);
    }

    /** The $scope feed of $owner, requested by $reader (null = no session). */
    private function feed(string $owner, ?string $reader, string $scope = 'language'): \SimpleXMLElement {
        $mount = new MountName('IntraVox');
        $root = $this->createMock(IRootFolder::class);
        $root->method('getUserFolder')->with($owner)->willReturn($this->makeFolder("/$owner/files", [
            $mount->get() => $this->makeFolder('/IntraVox', [
                'en' => $this->languageFolder('en', 'Notice'),
                'es' => $this->languageFolder('es', 'Aviso'),
                'nl' => $this->languageFolder('nl', 'Bericht'),
            ]),
        ]));
        $languages = $this->createMock(LanguageService::class);
        $languages->method('isLanguageEnabled')->willReturn(true);

        $feeds = $this->buildOver(FeedService::class, $mount, $root, $languages, $this->users(), $this->context($reader, $this->factory(self::LANGUAGES)));
        return simplexml_load_string($feeds->generateFeed($owner, ['scope' => $scope], 'https://nube.example/feed')['xml']);
    }

    /** The page titles in $owner's feed, requested by $reader (null = no session). */
    private function feedTitles(string $owner, ?string $reader): array {
        return array_map(static fn (\SimpleXMLElement $item): string => (string)$item->title, $this->feed($owner, $reader)->xpath('//item'));
    }

    public function testTheRssFeedIsTitledInicio(): void {
        $this->assertSame('Inicio — ES', (string)$this->feed('ana', null)->channel->title);
        $this->assertSame('Inicio', (string)$this->feed('ana', null, 'all')->channel->title);

        // The feed of an account that no longer exists: the empty one.
        $empty = $this->buildOver(FeedService::class, new MountName('IntraVox'))->generateFeed('ana', [], 'https://nube.example/feed')['xml'];
        $this->assertSame('Inicio', (string)simplexml_load_string($empty)->channel->title);
    }

    public function testTheRssFeedDescribesItselfInSpanishByTheNameInicio(): void {
        $this->assertSame('Páginas de Inicio', (string)$this->feed('ana', null)->channel->description);
        // Whatever the language of its owner, like the title.
        $this->assertSame('Páginas de Inicio', (string)$this->feed('eva', null)->channel->description);
    }

    public function testTheRssFeedCarriesThePagesOfItsOwnersLanguage(): void {
        $this->assertSame(['Aviso'], $this->feedTitles('ana', null));
        $this->assertSame(['Bericht'], $this->feedTitles('bea', null));
    }

    public function testTheRssFeedIgnoresTheLanguageOfWhoeverReadsIt(): void {
        $this->assertSame(['Aviso'], $this->feedTitles('ana', 'bea'));
    }

    /** @return array<string, array{?string, string}> */
    public static function readers(): array {
        return [
            'no language of their own: the server\'s' => ['ana', 'es,en;q=0.9'],
            'a language of their own' => ['bea', 'nl,en;q=0.9'],
            'English' => ['eva', 'en'],
            'a public share, whoever is signed in' => [null, 'en'],
        ];
    }

    #[DataProvider('readers')]
    public function testTheFeedReaderAsksASourceForTheAccountsLanguage(?string $userId, string $expected): void {
        $asked = [];
        $client = $this->createMock(IClient::class);
        $client->method('get')->willReturnCallback(function (string $uri, array $options) use (&$asked): IResponse {
            $asked[] = $options['headers']['Accept-Language'];
            return $this->createMock(IResponse::class);
        });
        $clients = $this->createMock(IClientService::class);
        $clients->method('newClient')->willReturn($client);

        $this->buildOver(FeedReaderService::class, $clients, $this->context('bea', $this->factory(self::LANGUAGES)))
            ->fetchFeed('rss', ['url' => 'https://93.184.216.34/feed'], userId: $userId);

        $this->assertSame([$expected], $asked);
    }
}
