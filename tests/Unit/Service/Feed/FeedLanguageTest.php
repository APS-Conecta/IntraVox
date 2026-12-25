<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Feed;

use OCA\IntraVox\BackgroundJob\FeedRefreshJob;
use OCA\IntraVox\Service\Feed\FeedArticleStore;
use OCA\IntraVox\Service\Feed\FeedImageProxy;
use OCA\IntraVox\Service\FeedReaderService;
use OCA\IntraVox\Service\FeedService;
use OCA\IntraVox\Service\Folder\MountName;
use OCA\IntraVox\Service\LanguageService;
use OCA\IntraVox\Service\Sanitize\HtmlSanitizer;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsNodeFixtures;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsPersonLanguages;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsServiceDoubles;
use OCA\IntraVox\Tests\Unit\Service\Harness\LoadsBackgroundJobTypes;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The RSS feed and the feed reader use the language Nextcloud gives an account (IntraVox#154);
 * the RSS feed is titled «Inicio» (IntraVox#92) and describes itself by that name (IntraVox#186).
 * The server's language is Spanish: «ana» has none of her own, «bea» has Dutch, «cata» Spanish, «eva» English.
 */
class FeedLanguageTest extends TestCase {
    use BuildsNodeFixtures;
    use BuildsPersonLanguages;
    use BuildsServiceDoubles;
    use LoadsBackgroundJobTypes;

    /** '' is the answer without an account: the server's language. */
    private const LANGUAGES = ['' => 'es_419', 'ana' => 'es_419', 'bea' => 'nl', 'cata' => 'es', 'eva' => 'en'];
    private const SOURCE = 'https://93.184.216.34/feed';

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

    /**
     * A feed reader over $store whose source answers every request in the language asked for;
     * $asked collects those languages. Its one connection is what the refresh job refreshes.
     */
    private function feedReader(array &$asked, array &$store, ?string $shareToken = null): FeedReaderService {
        $client = $this->createMock(IClient::class);
        $client->method('get')->willReturnCallback(function (string $uri, array $options) use (&$asked): IResponse {
            $asked[] = $language = $options['headers']['Accept-Language'];
            $title = ['es' => 'Aviso', 'nl' => 'Bericht', 'en' => 'Notice'][explode(',', $language)[0]];
            $response = $this->createMock(IResponse::class);
            $response->method('getStatusCode')->willReturn(200);
            $response->method('getBody')->willReturn($uri === self::SOURCE
                ? "<rss><channel><title>$title</title><item><guid>1</guid><title>$title</title><description>$title</description></item></channel></rss>"
                : '[]');
            return $response;
        });
        $clients = $this->createMock(IClientService::class);
        $clients->method('newClient')->willReturn($client);
        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturn('[{"id":"c1","type":"custom","authMethod":"none","baseUrl":"https://93.184.216.34"}]');
        $images = $this->createMock(FeedImageProxy::class);
        $images->method('getShareToken')->willReturn($shareToken);

        return $this->buildOver(
            FeedReaderService::class,
            $clients,
            $config,
            $images,
            $this->arrayCacheFactory($store),
            new FeedArticleStore(new HtmlSanitizer(), $this->arrayCache($store)),
            $this->context('bea', $this->factory(self::LANGUAGES)),
        );
    }

    /** @return array<string, array{?string, string, 2?: string}> */
    public static function readers(): array {
        return [
            'no language of their own: the server\'s' => ['ana', 'es,en;q=0.9'],
            'a language of their own' => ['bea', 'nl,en;q=0.9'],
            'English' => ['eva', 'en'],
            'a public share, whoever is signed in' => [null, 'en', 'token'],
        ];
    }

    #[DataProvider('readers')]
    public function testTheFeedReaderAsksASourceForTheAccountsLanguage(?string $userId, string $expected, ?string $shareToken = null): void {
        $asked = $store = [];

        $this->feedReader($asked, $store, $shareToken)->fetchFeed('rss', ['url' => self::SOURCE], userId: $userId);

        $this->assertSame([$expected], $asked);
    }

    public function testEachAccountReadsASourceInItsOwnLanguageAskedForOncePerLanguage(): void {
        $asked = $store = [];
        $reader = $this->feedReader($asked, $store);
        $config = ['url' => self::SOURCE];

        foreach (['bea' => 'Bericht', 'ana' => 'Aviso', 'eva' => 'Notice', 'cata' => 'Aviso'] as $userId => $title) {
            $this->assertSame($title, $reader->fetchFeed('rss', $config, userId: $userId)['items'][0]['title'], $userId);
            $this->assertSame($title, $reader->fetchArticle('rss', $config, '1', $userId), $userId);
        }

        $this->assertSame(['nl,en;q=0.9', 'es,en;q=0.9', 'en'], $asked);
    }

    public function testTheRefreshJobAsksForTheServersLanguageAndLeavesAnAccountItsOwn(): void {
        $asked = $store = [];
        $reader = $this->feedReader($asked, $store);

        $job = $this->buildOver(FeedRefreshJob::class, $reader, $this->arrayCacheFactory($store));
        (new \ReflectionMethod($job, 'run'))->invoke($job, null);

        $this->assertSame(['es,en;q=0.9'], $asked);
        $this->assertSame('Aviso', $reader->fetchFeed('rss', ['url' => self::SOURCE], userId: 'ana')['items'][0]['title']);
        $this->assertSame('Bericht', $reader->fetchFeed('rss', ['url' => self::SOURCE], userId: 'bea')['items'][0]['title']);
    }
}
