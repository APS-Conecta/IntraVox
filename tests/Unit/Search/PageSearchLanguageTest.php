<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Search;

use OCA\IntraVox\Search\PageSearchProvider;
use OCA\IntraVox\Service\Listing\PageLister;
use OCA\IntraVox\Service\PageIndexService;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsFolderFixtures;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsPageRead;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsPersonLanguages;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsServiceDoubles;
use OCP\Search\ISearchQuery;
use PHPUnit\Framework\TestCase;

/**
 * The title search asks the index for the language Nextcloud gives the account (IntraVox#154).
 * «ana» has no language of her own and the server gives her Spanish; «bea» has Dutch.
 */
class PageSearchLanguageTest extends TestCase {
    use BuildsFolderFixtures;
    use BuildsPageRead;
    use BuildsPersonLanguages;
    use BuildsServiceDoubles;

    /** The titles $uid's search finds in the index; the full scan finds no page. */
    private function indexedTitles(string $uid): array {
        $titles = ['en' => 'Notice', 'es' => 'Aviso', 'nl' => 'Bericht'];
        $index = $this->createMock(PageIndexService::class);
        $index->method('searchByTitle')->willReturnCallback(
            static fn (string $term, string $language): array => [['unique_id' => "page-$language", 'title' => $titles[$language]]]
        );
        $query = $this->createMock(ISearchQuery::class);
        $query->method('getTerm')->willReturn('i');
        $query->method('getLimit')->willReturn(5);

        $provider = $this->buildOver(
            PageSearchProvider::class,
            $index,
            $this->buildOver(PageLister::class, $this->fakeFolderContextWithNullRead()),
            $this->fakePageReadReturning(['uniqueId' => 'page']),
            $this->config(),
            $this->context($uid, $this->factory(['ana' => 'es_419', 'bea' => 'nl'])),
        );
        return array_column($provider->search($this->person($uid), $query)->getEntries(), 'title');
    }

    public function testTheTitleSearchReadsTheIndexInTheAccountsLanguage(): void {
        $this->assertSame(['Aviso'], $this->indexedTitles('ana'));
        $this->assertSame(['Bericht'], $this->indexedTitles('bea'));
    }
}
