<?php

/**
 * SPDX-FileCopyrightText: 2026 APS Conecta
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\PublicShare;

use OCA\IntraVox\Service\PageIndexService;
use OCA\IntraVox\Service\PublicShare\ShareBreadcrumbBuilder;
use OCA\IntraVox\Service\SetupService;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsCollaboratorFixtures;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use PHPUnit\Framework\TestCase;

/** The first entry of a whole-language share's breadcrumb is the homepage, not the menu's first item. */
class ShareBreadcrumbBuilderTest extends TestCase {

    use BuildsCollaboratorFixtures;

    /**
     * @param string|null $pointer the configured homepage (null = the loose home.json, if any)
     * @param array<string,array> $files path under the IntraVox folder => JSON content
     */
    private function builder(?string $pointer, array $files, string $rowLanguage = 'es'): ShareBreadcrumbBuilder {
        $file = fn(array $data) => $this->makeFile('/IntraVox/x.json', $data);
        $get = function (string $prefix) use ($files, $file) {
            return function (string $path) use ($prefix, $files, $file): File {
                return isset($files[$prefix . $path]) ? $file($files[$prefix . $path]) : throw new NotFoundException($path);
            };
        };
        $language = $this->createMock(Folder::class);
        $language->method('get')->willReturnCallback($get('es/'));
        $root = $this->createMock(Folder::class);
        $root->method('nodeExists')->willReturnCallback(fn(string $path) => isset($files[$path]));
        $root->method('get')->willReturnCallback(fn(string $path) => $path === 'es' ? $language : $get('')($path));
        $setup = $this->createMock(SetupService::class);
        $setup->method('getSharedFolder')->willReturn($root);
        $index = $this->createMock(PageIndexService::class);
        $index->method('findByUniqueId')->willReturnCallback(
            fn(string $id) => $id === 'page-inicio' ? ['title' => 'Inicio', 'language' => $rowLanguage] : null
        );

        return new ShareBreadcrumbBuilder($setup, $this->fakeHomepageResolver($pointer), $index);
    }

    private const MENU = ['es/navigation.json' => ['items' => [['title' => 'Avisos', 'uniqueId' => 'page-avisos']]]];

    public function testTheFirstEntryIsTheHomepageAndTheHomepageItselfIsOneEntry(): void {
        $builder = $this->builder('page-inicio', self::MENU);

        $crumb = $builder->build(['uniqueId' => 'page-x', 'title' => 'X', 'path' => 'es/x'], 'es', 'es');
        $this->assertSame(['Inicio', 'page-inicio', '#page-inicio'], [$crumb[0]['title'], $crumb[0]['uniqueId'], $crumb[0]['url']]);

        $home = $builder->build(['uniqueId' => 'page-inicio', 'title' => 'Inicio', 'path' => 'es/inicio'], 'es', 'es');
        $this->assertCount(1, $home);
        $this->assertTrue($home[0]['current']);
    }

    public function testALooseHomeKeepsItsMenuLabel(): void {
        $builder = $this->builder(null, [
            'es/home.json' => ['uniqueId' => 'page-home', 'title' => 'Bienvenida'],
            'es/navigation.json' => ['items' => [['title' => 'Portada', 'uniqueId' => 'page-home']]],
        ]);

        $crumb = $builder->build(['uniqueId' => 'page-x', 'title' => 'X', 'path' => 'es/x'], 'es', 'es');

        $this->assertSame(['Portada', 'page-home'], [$crumb[0]['title'], $crumb[0]['uniqueId']]);
    }

    public function testANormalisedHomeIsTheFirstEntry(): void {
        $builder = $this->builder(null, [
            'es/home/home.json' => ['uniqueId' => 'page-home', 'title' => 'Bienvenida'],
            'es/navigation.json' => ['items' => [['title' => 'Portada', 'uniqueId' => 'page-home']]],
        ]);

        $crumb = $builder->build(['uniqueId' => 'page-x', 'title' => 'X', 'path' => 'es/x'], 'es', 'es');

        $this->assertSame(['Portada', 'page-home', '#page-home'], [$crumb[0]['title'], $crumb[0]['uniqueId'], $crumb[0]['url']]);
    }

    public function testAMenuTitleThatIsNotAStringIsSkipped(): void {
        $builder = $this->builder('page-inicio', ['es/navigation.json' => ['items' => [['title' => 2027, 'uniqueId' => 'page-inicio']]]]);

        $crumb = $builder->build(['uniqueId' => 'page-x', 'title' => 'X', 'path' => 'es/x'], 'es', 'es');

        $this->assertSame('Inicio', $crumb[0]['title']);
    }

    public function testAnotherLanguagesIndexRowDoesNotNameTheHomepage(): void {
        $builder = $this->builder('page-inicio', self::MENU, 'en');

        $crumb = $builder->build(['uniqueId' => 'page-x', 'title' => 'X', 'path' => 'es/x'], 'es', 'es');

        $this->assertSame(['Home', 'page-inicio'], [$crumb[0]['title'], $crumb[0]['uniqueId']]);
    }

    public function testNoHomepageAtAllIsAnUnlinkedHome(): void {
        $crumb = $this->builder(null, self::MENU)->build(['uniqueId' => 'page-x', 'title' => 'X', 'path' => 'es/x'], 'es', 'es');

        $this->assertSame(['Home', null, null], [$crumb[0]['title'], $crumb[0]['uniqueId'], $crumb[0]['url']]);
    }

    public function testAPageInTheHomepagesFolderNamesTheHomepageOnce(): void {
        $builder = $this->builder('page-inicio', [
            'es/inicio/inicio.json' => ['uniqueId' => 'page-inicio', 'title' => 'Inicio'],
            'es/inicio/area/area.json' => ['uniqueId' => 'page-area', 'title' => 'Área'],
        ]);

        $crumb = $builder->build(['uniqueId' => 'page-x', 'title' => 'X', 'path' => 'es/inicio/area/sin-pagina/x'], 'es', 'es');

        $this->assertSame(['page-inicio', 'page-area', null, 'page-x'], array_column($crumb, 'uniqueId'));
        $this->assertSame(['Inicio', 'Área', 'Sin pagina', 'X'], array_column($crumb, 'title'));
        $this->assertSame(['#page-inicio', '#page-area', null, null], array_column($crumb, 'url'));
    }
}
