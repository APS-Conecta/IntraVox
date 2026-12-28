<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Site;

use OCA\IntraVox\Service\Cache\PageCacheService;
use OCA\IntraVox\Service\Homepage\HomepageResolverService;
use OCA\IntraVox\Service\HomepageService;
use OCA\IntraVox\Service\Folder\MountName;
use OCA\IntraVox\Service\Locator\PageLocator;
use OCA\IntraVox\Service\Maintenance\PageMaintenanceService;
use OCA\IntraVox\Service\Media\PageMediaService;
use OCA\IntraVox\Service\NavigationService;
use OCA\IntraVox\Service\PageIndexService;
use OCA\IntraVox\Service\Sanitize\HtmlSanitizer;
use OCA\IntraVox\Service\Site\AvisoPages;
use OCA\IntraVox\Service\Site\FixedPages;
use OCA\IntraVox\Service\Site\InicioHome;
use OCA\IntraVox\Service\Site\InicioPage;
use OCA\IntraVox\Service\Site\SitePages;
use OCA\IntraVox\Service\Site\SiteService;
use OCA\IntraVox\Service\Site\TeamMenu;
use OCA\IntraVox\Service\Site\TeamPage;
use OCA\IntraVox\Service\Site\TeamSite;
use OCA\IntraVox\Service\Util\PageIdUtils;
use OCA\IntraVox\Service\Version\PageVersionService;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsCacheFixtures;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsFolderFixtures;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsL10n;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroup;
use OCP\IGroupManager;
use OCP\IUser;
use OCP\Lock\LockedException;
use OCP\Notification\IManager;
use OCP\Notification\INotification;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The site command (spec IntraVox#34, «The site command»): the facts read and
 * validated whole, «Inicio» written into its own page folder and made the
 * homepage, the loose «Inicio» file removed with its content as the first
 * fingerprint baseline, and the fingerprint of what the run writes recorded
 * for ticket #42. The language folder side is recording doubles (the
 * ManagedTreeImporter pattern: writes are counted, so «writes nothing» is
 * an assertion, not a hope); the homepage side is the real resolver over a
 * HomepageService double that holds the pointer.
 */
class SiteServiceTest extends TestCase {

    use BuildsFolderFixtures;
    use BuildsCacheFixtures;
    use BuildsL10n;

    /** The facts file the command takes: the spec's settled shape, keys in English. */
    private const FACTS = [
        'establishment' => [
            'name' => 'SUR Chanavayita',
            'comuna' => 'Iquique',
            'servicio' => 'Servicio de Salud Tarapacá',
        ],
        'teams' => [
            ['id' => '12', 'kind' => 'sector', 'name' => 'Sector Norte', 'jefatura' => 'Jefe/a de Sector Norte'],
            ['id' => '30', 'kind' => 'programa', 'name' => 'Programa Cardiovascular', 'jefatura' => 'Jefe/a del Programa Cardiovascular'],
            ['id' => '41', 'kind' => 'unidad', 'name' => 'Farmacia', 'jefatura' => 'Jefe/a de Farmacia'],
            ['id' => '50', 'kind' => 'unidad', 'name' => 'Dirección', 'jefatura' => 'Director/a'],
        ],
        'apps' => ['files', 'calendar', 'spreed'],
        'directory' => [
            'categories' => ['cat-clinicos', 'cat-tecnicos', 'cat-administrativos', 'cat-jefaturas', 'cargo-accounts'],
            'serviceAccounts' => 'service-accounts',
        ],
    ];

    /** The loose «Inicio» file gestion-aio's welcome step writes at the language root. */
    private const LOOSE_HOME = "{\n \"uniqueId\": \"page-aps-00000001-0000-4000-8000-000000000001\",\n \"title\": \"Inicio\",\n \"language\": \"es\"\n}\n";

    /** The modification time of a file the run has not written; each write adds a second. */
    private const MTIME = 1700000000;

    private const LOOSE_PATH = '/IntraVox/es/home.json';

    private string $src;
    /** @var array<int,string> page writes and deletes, the baseline write and cache invalidations, in order */
    private array $events = [];
    /** @var array<int,array{string,?string}> setHomepageUniqueId() calls, as [uniqueId, language] */
    private array $pointerWrites = [];
    private ?string $pointer = null;
    /** @var array<int,?string> the language of each navigation read and save */
    private array $navigationLanguages = [];
    /** @var array<int,?string> the language of each homepage pointer read */
    private array $pointerReads = [];
    /** @var int delete() calls still to be refused as locked */
    private int $lockedDeletes = 0;
    /** @var int putContent() calls still to be refused as locked */
    private int $lockedWrites = 0;
    /** What another request does to the file as a putContent() is refused */
    private ?\Closure $atRefusal = null;
    /** The step the run stops before, as «move <path>», «create <path>» or «config <key>» */
    private ?string $stopBefore = null;
    /** @var array<int,array{string,string}> copyPageMedia() calls, as [source path, target path] */
    private array $mediaCopies = [];
    /** @var array<int,array<string,string>> the notifications sent, each as what was set on it */
    private array $sent = [];
    /** @var array<string,File|Folder> every node by its path */
    private array $nodes = [];
    /** @var array<string,int> putContent() calls per file path */
    private array $writes = [];
    /** @var array<string,int> newFile() calls per file path */
    private array $newFiles = [];
    /** @var array<string,int> newFolder() calls per folder path */
    private array $newFolders = [];
    /** @var array<int,array{string,string}> setAppValue() calls, as [key, value] */
    private array $configWrites = [];
    /** @var array<string,string> the app config the IConfig mock holds */
    private array $configValues = [];
    /** @var array the navigation the NavigationService mock holds */
    private array $navigationValue = ['items' => []];
    /** @var int saveNavigation() calls */
    private int $navigationSaves = 0;
    /** @var array<string,array<string,array>> the page index rows, by language and uniqueId */
    private array $indexRows = [];
    /** @var array<int,array{string,string,string,string,?int,?int,?int}> indexPage() calls, as [uniqueId, title, language, path, file id, folder id, modified] */
    private array $indexed = [];

    private InicioPage $inicio;
    /** @var array<string,string> the lazy app config the IAppConfig mock holds */
    private array $lazyValues = [];
    /** @var array<int,string> the content of «Inicio» each time a version of it was made */
    private array $versions = [];
    private bool $versionFails = false;
    /** The node the last version was made of */
    private ?File $versioned = null;
    /** @var int notifications marked processed */
    private int $processed = 0;

    protected function setUp(): void {
        $this->lazyValues = [];
        $this->versions = [];
        $this->versionFails = false;
        $this->versioned = null;
        $this->processed = 0;
        $this->src = sys_get_temp_dir() . '/site-' . bin2hex(random_bytes(4));
        mkdir($this->src);
        $this->nodes = [];
        $this->writes = [];
        $this->newFiles = [];
        $this->newFolders = [];
        $this->configWrites = [];
        $this->configValues = [];
        $this->navigationValue = ['items' => []];
        $this->navigationSaves = 0;
        $this->indexRows = [];
        $this->indexed = [];
        $this->events = [];
        $this->pointerWrites = [];
        $this->pointer = null;
        $this->navigationLanguages = [];
        $this->pointerReads = [];
        $this->lockedDeletes = 0;
        $this->lockedWrites = 0;
        $this->atRefusal = null;
        $this->stopBefore = null;
        $this->mediaCopies = [];
        $this->sent = [];
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->src));
    }

    /**
     * «Inicio» for FACTS' apps (files, calendar, spreed), as the spec lays it out: the
     * accesos row, «Tu día» with the two apps' blocks, «Del establecimiento» with the
     * avisos alone, as no other block's app or source is in the facts.
     */
    private function expectedInicio(): string {
        $tile = static fn (string $text, string $app, string $icon): array => ['text' => $text, 'url' => "/apps/{$app}/", 'icon' => $icon, 'target' => '_self', 'group' => 'Día a día'];
        $block = static fn (int $column, string $widgetId, string $title): array => ['type' => 'app', 'column' => $column, 'order' => 1, 'widgetId' => $widgetId, 'title' => $title, 'count' => 3];
        return json_encode([
            'uniqueId' => 'page-inicio',
            'title' => 'Inicio',
            'layout' => ['rows' => [
                ['columns' => 1, 'widgets' => [['type' => 'links', 'column' => 1, 'order' => 1, 'title' => 'Accesos a las aplicaciones', 'layout' => 'row', 'columns' => 4, 'items' => [
                    $tile('Archivos', 'files', 'folder'),
                    $tile('Calendario', 'calendar', 'calendar'),
                    $tile('Talk', 'spreed', 'chat'),
                ]]]],
                ['columns' => 1, 'widgets' => [
                    ['type' => 'heading', 'column' => 1, 'order' => 1, 'level' => 2, 'content' => 'Tu día'],
                    ['type' => 'text', 'column' => 1, 'order' => 2, 'content' => 'Solo tú ves esta fila.'],
                ]],
                ['columns' => 2, 'widgets' => [
                    $block(1, 'calendar', 'Mis próximas reuniones'),
                    $block(2, 'spreed', 'Mensajes sin leer'),
                ]],
                ['columns' => 1, 'widgets' => [
                    ['type' => 'heading', 'column' => 1, 'order' => 1, 'level' => 2, 'content' => 'Del establecimiento'],
                    ['type' => 'text', 'column' => 1, 'order' => 2, 'content' => 'Lo mismo para todo el personal.'],
                ]],
                ['columns' => 1, 'widgets' => [
                    ['type' => 'news', 'column' => 1, 'order' => 1, 'title' => 'Avisos', 'sourcePath' => 'Avisos', 'limit' => 4, 'sortBy' => 'modified', 'sortOrder' => 'desc'],
                    ['type' => 'links', 'column' => 1, 'order' => 2, 'layout' => 'list', 'columns' => 1, 'items' => [['text' => 'Ver todos los avisos', 'uniqueId' => 'page-avisos', 'url' => '', 'icon' => 'bullhorn']]],
                ]],
            ]],
        ], JSON_UNESCAPED_UNICODE);
    }

    /** @return array<int,array<int,string>> each row's blocks, as «type:what it shows» */
    private function inicioBlocks(array $facts): array {
        $this->service()->apply($this->writeFacts($facts));
        $page = json_decode($this->contents[self::PAGE], true);
        return array_map(static fn (array $row): array => array_map(
            static fn (array $w): string => $w['column'] . ' ' . $w['type'] . ':' . match ($w['type']) {
                'links' => implode(',', array_map(static fn (array $i): string => ($i['group'] ?? '') . '/' . $i['text'], $w['items'])),
                'app' => $w['widgetId'],
                'calendar' => implode(',', $w['externalIcsUrls']),
                'news' => $w['sourcePath'],
                default => $w['content'],
            },
            $row['widgets'],
        ), $page['layout']['rows']);
    }

    public function testInicioShowsEveryInstalledAppAndSourceInItsOrder(): void {
        $ics = 'https://nube.example/remote.php/dav/public-calendars/abc/?export';
        $apps = ['ia', 'recursos_humanos', 'territorio', 'estadistica', 'epidemiologia', 'farmacia', 'activity', 'contacts', 'spreed', 'calendar', 'files', 'unknown'];

        $this->assertSame([
            ['1 links:Día a día/Archivos,Día a día/Calendario,Día a día/Talk,Día a día/Contactos,Clínica y gestión/Farmacia,Clínica y gestión/Epidemiología,Clínica y gestión/Estadística,Clínica y gestión/Territorio,Personal/Recursos Humanos,Personal/IA'],
            ['1 heading:Tu día', '1 text:Solo tú ves esta fila.'],
            ['1 app:calendar', '2 app:spreed', '3 app:activity', '4 app:recursos_humanos-mis-dias'],
            ['1 heading:Del establecimiento', '1 text:Lo mismo para todo el personal.'],
            ['1 news:Avisos', '1 links:/Ver todos los avisos', '2 app:ia-boletines', '2 calendar:' . $ics, '3 app:estadistica-metas'],
        ], $this->inicioBlocks(['apps' => $apps, 'efemerides' => $ics] + self::FACTS));
    }

    public function testInicioLeavesOutWhatAnAbsentAppAndAnEmptySourceWouldShow(): void {
        // Estadística alone: its tile and its block; no «Tu día» and no Efemérides.
        $this->assertSame([
            ['1 links:Clínica y gestión/Estadística'],
            ['1 heading:Del establecimiento', '1 text:Lo mismo para todo el personal.'],
            ['1 news:Avisos', '1 links:/Ver todos los avisos', '2 app:estadistica-metas'],
        ], $this->inicioBlocks(['apps' => ['estadistica'], 'efemerides' => ''] + self::FACTS));
    }

    public function testInicioWithNoAppHasNoAccesosRow(): void {
        $this->assertSame([
            ['1 heading:Del establecimiento', '1 text:Lo mismo para todo el personal.'],
            ['1 news:Avisos', '1 links:/Ver todos los avisos'],
        ], $this->inicioBlocks(['apps' => []] + self::FACTS));
    }

    /** The site is Spanish whatever language the account that runs the command has. */
    public function testAnEmptyStorageRootGetsTheSiteInSpanishWhateverTheAccountsLanguage(): void {
        $this->service(userLanguage: 'en', spanishFolder: false)->apply($this->writeFacts(self::FACTS));

        $this->assertArrayHasKey('/IntraVox/es/inicio/inicio.json', $this->nodes);
        $this->assertArrayNotHasKey('/IntraVox/en', $this->nodes);
        $this->assertSame([['page-inicio', 'es']], $this->pointerWrites);
        $this->assertSame(['es'], array_values(array_unique($this->pointerReads)));
        $this->assertSame(['es'], array_values(array_unique($this->navigationLanguages)));
    }

    public function testTheLooseInicioMenuEntryIsRepointedInTheSpanishMenu(): void {
        $this->navigationValue = ['items' => [['id' => 'home', 'title' => 'Inicio', 'uniqueId' => 'page-aps-00000001-0000-4000-8000-000000000001', 'url' => null, 'target' => null, 'children' => []]]];

        $this->service(self::LOOSE_HOME, userLanguage: 'en')->apply($this->writeFacts(self::FACTS));

        $this->assertSame('page-inicio', $this->navigationValue['items'][0]['uniqueId']);
        $this->assertSame(['es'], array_values(array_unique($this->navigationLanguages)));
    }

    private function writeFacts(?array $facts): string {
        $path = $this->src . '/facts.json';
        file_put_contents($path, $facts === null ? '{"establishment":' : (string)json_encode($facts, JSON_UNESCAPED_UNICODE));
        return $path;
    }

    private function file(string $path, string $content): File {
        $file = $this->createMock(File::class);
        $file->method('getName')->willReturn(basename($path));
        $file->method('getType')->willReturn(FileInfo::TYPE_FILE);
        $file->method('getPath')->willReturn($path);
        $file->method('getId')->willReturn(crc32($path));
        $file->method('getMTime')->willReturnCallback(fn (): int => self::MTIME + ($this->writes[$path] ?? 0));
        $file->method('getContent')->willReturnCallback(fn (): string => $this->contents[$path] ?? '');
        $file->method('putContent')->willReturnCallback(function (string $new) use ($path): void {
            if ($this->lockedWrites-- > 0) {
                $this->atRefusal?->__invoke();
                throw new LockedException($path);
            }
            $this->contents[$path] = $new;
            $this->writes[$path] = ($this->writes[$path] ?? 0) + 1;
        });
        $file->method('delete')->willReturnCallback(function () use ($path): void {
            if ($this->lockedDeletes-- > 0) {
                throw new LockedException($path);
            }
            unset($this->nodes[$path]);
            $this->events[] = 'delete ' . $path;
        });
        $file->method('move')->willReturnCallback(fn (string $to): File => $this->relocate($path, $to));
        $this->nodes[$path] = $file;
        $this->contents[$path] = $content;
        return $file;
    }

    /** @var array<string,string> each file's current content, by path */
    private array $contents = [];

    private function dir(string $path): Folder {
        $folder = $this->createMock(Folder::class);
        $folder->method('getName')->willReturn(basename($path));
        $folder->method('getType')->willReturn(FileInfo::TYPE_FOLDER);
        $folder->method('getPath')->willReturn($path);
        $folder->method('getId')->willReturn(crc32($path));
        $folder->method('isCreatable')->willReturn(true);
        $folder->method('nodeExists')->willReturnCallback(fn ($n): bool => isset($this->nodes[$path . '/' . $n]));
        $folder->method('get')->willReturnCallback(function ($n) use ($path) {
            if (!isset($this->nodes[$path . '/' . $n])) {
                throw new NotFoundException($path . '/' . $n);
            }
            return $this->nodes[$path . '/' . $n];
        });
        $folder->method('newFolder')->willReturnCallback(function ($n) use ($path): Folder {
            $child = $this->dir($path . '/' . $n);
            $this->newFolders[$path . '/' . $n] = ($this->newFolders[$path . '/' . $n] ?? 0) + 1;
            return $child;
        });
        $folder->method('newFile')->willReturnCallback(function ($n, $content) use ($path): File {
            $this->step('create ' . $path . '/' . $n);
            $child = $this->file($path . '/' . $n, (string)$content);
            $this->newFiles[$path . '/' . $n] = ($this->newFiles[$path . '/' . $n] ?? 0) + 1;
            $this->events[] = 'create ' . $path . '/' . $n;
            return $child;
        });
        $folder->method('getDirectoryListing')->willReturnCallback(fn (): array => array_values(array_filter(
            $this->nodes,
            fn (string $p): bool => dirname($p) === $path,
            ARRAY_FILTER_USE_KEY
        )));
        $folder->method('move')->willReturnCallback(fn (string $to): Folder => $this->relocate($path, $to));
        $this->nodes[$path] = $folder;
        return $folder;
    }

    /** Moves the node at $from, and everything under it, to $to; a move onto a node would overwrite it. */
    private function relocate(string $from, string $to): File|Folder {
        $this->step('move ' . $from);
        $this->assertArrayNotHasKey($to, $this->nodes, 'a move overwrote ' . $to);
        $moving = array_filter($this->nodes, fn (string $p): bool => $p === $from || str_starts_with($p, $from . '/'), ARRAY_FILTER_USE_KEY);
        foreach ($moving as $path => $node) {
            $target = $to . substr($path, strlen($from));
            if ($node instanceof File) {
                $this->file($target, $this->contents[$path]);
            } else {
                $this->dir($target);
            }
            unset($this->nodes[$path], $this->contents[$path]);
        }
        $this->events[] = 'move ' . $from . ' ' . $to;
        return $this->nodes[$to];
    }

    private function step(string $step): void {
        if ($step === $this->stopBefore) {
            $this->stopBefore = null;
            $this->stop();
        }
    }

    private function stop(): never {
        throw new \RuntimeException('stopped');
    }

    /** A run that must be stopped half way. */
    private function stoppedRun(SiteService $service, array $facts): void {
        try {
            $service->apply($this->writeFacts($facts));
            $this->fail('the run was not stopped');
        } catch (\RuntimeException $e) {
            // A failed assertion is a RuntimeException too.
            $this->assertSame('stopped', $e->getMessage());
        }
    }

    /**
     * The service over the Spanish language folder, with $looseHome at its root when given,
     * run by an account whose language is $userLanguage. Without $spanishFolder the storage
     * root is empty and the folders are FolderContext's own.
     */
    private function service(?string $looseHome = null, string $userLanguage = 'es', bool $spanishFolder = true): SiteService {
        $es = $spanishFolder ? $this->dir('/IntraVox/es') : null;
        if ($looseHome !== null) {
            $this->file(self::LOOSE_PATH, $looseHome);
        }
        $base = $this->dir('/IntraVox');
        if ($es !== null) {
            $this->nodes['/IntraVox/es'] = $es;
        }
        $this->nodes['/IntraVox'] = $base;

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->configValues[$key] ?? $default);
        $config->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
            $this->step('config ' . $key);
            $this->configWrites[] = [$key, $value];
            $this->configValues[$key] = $value;
            if ($key === 'inicio_baseline') {
                $this->events[] = 'baseline';
            }
        });

        $folders = $this->fakeFolderContext(intraVox: $base, userLanguage: $userLanguage, primaryLanguage: 'es', languageFolder: $es);

        $navigation = $this->createMock(NavigationService::class);
        $navigation->method('getNavigation')->willReturnCallback(function (?string $language = null): array {
            $this->navigationLanguages[] = $language;
            return $this->navigationValue;
        });
        $navigation->method('saveNavigation')->willReturnCallback(function (array $nav, ?string $language = null): array {
            $this->navigationLanguages[] = $language;
            $this->navigationValue = $nav;
            $this->navigationSaves++;
            return $nav;
        });

        $pointer = $this->createMock(HomepageService::class);
        $pointer->method('getHomepageUniqueId')->willReturnCallback(function (?string $language = null): ?string {
            $this->pointerReads[] = $language;
            return $this->pointer;
        });
        $pointer->method('setHomepageUniqueId')->willReturnCallback(function (string $uniqueId, ?string $language = null): void {
            $this->pointerWrites[] = [$uniqueId, $language];
            $this->pointer = $uniqueId;
        });
        // One locator for the run, as the server has: its listings are cached per request.
        $locator = new PageLocator($this->createMock(PageIndexService::class), $this->createMock(LoggerInterface::class));
        $resolver = new HomepageResolverService(
            $pointer,
            $folders,
            $locator,
            $this->fakeCacheInvalidator(),
            $this->englishL10n()
        );
        $cache = $this->createMock(PageCacheService::class);
        $cache->method('clearRequest')->willReturnCallback(function (): void {
            $this->events[] = 'invalidate';
        });

        $groups = $this->createMock(IGroupManager::class);
        $admins = $this->createMock(IGroup::class);
        $admins->method('getUsers')->willReturn(array_map(function (string $uid): IUser {
            $user = $this->createMock(IUser::class);
            $user->method('getUID')->willReturn($uid);
            return $user;
        }, ['admin', 'jefa']));
        $groups->method('get')->willReturnCallback(fn (string $group): ?IGroup => $group === 'admin' ? $admins : null);

        $media = $this->createMock(PageMediaService::class);
        $media->method('copyPageMedia')->willReturnCallback(function (Folder $source, Folder $target): void {
            $this->mediaCopies[] = [$source->getPath(), $target->getPath()];
        });

        $appConfig = $this->createMock(IAppConfig::class);
        $appConfig->method('getValueString')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->lazyValues[$key] ?? $default);
        $appConfig->method('setValueString')->willReturnCallback(function (string $app, string $key, string $value, bool $lazy = false): bool {
            $this->assertTrue($lazy, 'a whole page must not be loaded with every request');
            $this->lazyValues[$key] = $value;
            return true;
        });
        $appConfig->method('deleteKey')->willReturnCallback(function (string $app, string $key): void {
            unset($this->lazyValues[$key]);
        });
        $config->method('deleteAppValue')->willReturnCallback(function (string $app, string $key): void {
            unset($this->configValues[$key]);
        });
        $versions = $this->createMock(PageVersionService::class);
        $versions->method('keepVersion')->willReturnCallback(function (File $file): bool {
            if ($this->versionFails) {
                return false;
            }
            $this->versions[] = $file->getContent();
            $this->versioned = $file;
            return true;
        });
        $this->inicio = new InicioPage($config, $appConfig, $groups, $this->notifications(), $media, $folders, $versions, $this->pageIndex(), $this->fakeCacheInvalidator($cache));

        return new SiteService($folders, $this->inicio, new TeamSite(new TeamPage($this->fakeCacheInvalidator($cache)), new TeamMenu($navigation), new AvisoPages(new SitePages($navigation), $this->fakeCacheInvalidator($cache)), $config), new FixedPages(new SitePages($navigation), $this->fakeCacheInvalidator($cache)), new InicioHome($resolver, $pointer, $navigation, $config, $this->fakeCacheInvalidator($cache)), $config, $this->maintenance($locator));
    }

    private function maintenance(PageLocator $locator): PageMaintenanceService {
        // The sanitizer is the repair walk's, which the site command never runs.
        $sanitizer = (new \ReflectionClass(HtmlSanitizer::class))->newInstanceWithoutConstructor();
        return new PageMaintenanceService($this->pageIndex(), $locator, $sanitizer, new PageIdUtils(), $this->createMock(LoggerInterface::class), new MountName('IntraVox'));
    }

    /** A page index that holds $indexRows and records each indexPage() call. */
    private function pageIndex(): PageIndexService {
        $index = $this->createMock(PageIndexService::class);
        $index->method('getPage')->willReturnCallback(fn (string $uniqueId, string $language): ?array => $this->indexRows[$language][$uniqueId] ?? null);
        $index->method('getPagesByLanguage')->willReturnCallback(fn (string $language): array => array_values($this->indexRows[$language] ?? []));
        $index->method('indexPage')->willReturnCallback(function (array $page, string $language, string $path, ?int $fileId = null, ?int $folderId = null, ?int $modifiedAt = null): void {
            $this->indexed[] = [$page['uniqueId'], $page['title'], $language, $path, $fileId, $folderId, $modifiedAt];
            $this->indexRows[$language][$page['uniqueId']] = ['unique_id' => $page['uniqueId'], 'title' => $page['title'], 'path' => (new MountName('IntraVox'))->stripPrefix($path), 'modified_at' => $modifiedAt ?? time()];
        });
        return $index;
    }

    /** A notification manager that keeps each notification sent as the values set on it. */
    private function notifications(): IManager {
        $manager = $this->createMock(IManager::class);
        $set = new \SplObjectStorage();
        $manager->method('createNotification')->willReturnCallback(function () use ($set): INotification {
            $notification = $this->createMock(INotification::class);
            $set[$notification] = new \ArrayObject();
            foreach (['setApp' => 'app', 'setUser' => 'user', 'setSubject' => 'subject'] as $method => $key) {
                $notification->method($method)->willReturnCallback(function (string $value) use ($set, $notification, $key): INotification {
                    $set[$notification][$key] = $value;
                    return $notification;
                });
            }
            $notification->method('setDateTime')->willReturnSelf();
            $notification->method('setObject')->willReturnSelf();
            return $notification;
        });
        $manager->method('markProcessed')->willReturnCallback(function (): void {
            $this->processed++;
        });
        $manager->method('notify')->willReturnCallback(function (INotification $notification) use ($set): void {
            $this->sent[] = $set[$notification]->getArrayCopy();
        });
        return $manager;
    }

    /** The facts with the establishment's name changed, so the command's «Inicio» is a new version. */
    private function renamed(string $name): array {
        $facts = self::FACTS;
        $facts['establishment']['name'] = $name;
        // «Inicio» does not show the establishment: the Efemérides link is what makes a new one.
        $facts['efemerides'] = $name;
        return $facts;
    }

    /** The notification each administrator gets when a new «Inicio» waits. */
    private const WAITING = [
        ['app' => 'intravox', 'user' => 'admin', 'subject' => 'inicio'],
        ['app' => 'intravox', 'user' => 'jefa', 'subject' => 'inicio'],
    ];

    public function testAnEditedInicioIsKeptAndTheAdministratorsAreToldOncePerNewVersion(): void {
        $page = '/IntraVox/es/inicio/inicio.json';
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->contents[$page] = '{"edited":true}';

        $service->apply($this->writeFacts($this->renamed('SAPU Pozo Almonte')));
        $service->apply($this->src . '/facts.json');

        $this->assertSame('{"edited":true}', $this->contents[$page], 'the edited «Inicio» was overwritten');
        $this->assertSame(hash('sha256', $this->expectedInicio()), $this->configValues['inicio_fingerprint'], 'the fingerprint is not that of what the command last wrote');
        $this->assertSame(self::WAITING, $this->sent, 'not: each administrator told once');

        $service->apply($this->writeFacts($this->renamed('CESFAM Sur')));

        $this->assertSame([...self::WAITING, ...self::WAITING], $this->sent, 'the next version was not announced');
    }

    public function testAnEditedInicioWithNothingNewToOfferNotifiesNobody(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->contents['/IntraVox/es/inicio/inicio.json'] = '{"edited":true}';

        $service->apply($this->src . '/facts.json');

        $this->assertSame('{"edited":true}', $this->contents['/IntraVox/es/inicio/inicio.json']);
        $this->assertSame([], $this->sent, 'a version already written was announced');
    }

    public function testALockedUntouchedInicioIsStillReplaced(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->lockedWrites = 1;

        $service->apply($this->writeFacts($this->renamed('SAPU Pozo Almonte')));

        $this->assertStringContainsString('SAPU Pozo Almonte', $this->contents['/IntraVox/es/inicio/inicio.json']);
        $this->assertSame([], $this->sent, 'an untouched «Inicio» was announced');
    }

    public function testAnEditSavedWhileTheReplacementWaitsForTheLockIsKept(): void {
        $page = '/IntraVox/es/inicio/inicio.json';
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->lockedWrites = 1;
        $this->atRefusal = function () use ($page): void {
            $this->contents[$page] = '{"edited":true}';
        };

        $service->apply($this->writeFacts($this->renamed('SAPU Pozo Almonte')));

        $this->assertSame('{"edited":true}', $this->contents[$page], 'the edit saved during the wait was overwritten');
        $this->assertSame(self::WAITING, $this->sent);
        $this->assertSame(hash('sha256', $this->expectedInicio()), $this->configValues['inicio_fingerprint']);
    }

    private const PAGE = '/IntraVox/es/inicio/inicio.json';

    /** An install whose «Inicio» an editor changed and where a run offered the renamed one. */
    private function waitingInicio(): SiteService {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->contents[self::PAGE] = '{"edited":true}';
        $service->apply($this->writeFacts($this->renamed('SAPU Pozo Almonte')));
        return $service;
    }

    public function testAdoptingReplacesAnEditedInicioAndKeepsTheOldOneAsAVersion(): void {
        $service = $this->waitingInicio();
        $this->assertTrue($this->inicio->waits());
        $this->indexed = [];

        $this->assertTrue($this->inicio->adopt());

        $this->assertStringContainsString('SAPU Pozo Almonte', $this->contents[self::PAGE]);
        $this->assertSame(['{"edited":true}'], $this->versions, 'the old page is not in the versions');
        $this->assertFalse($this->inicio->waits());
        $this->assertSame(1, $this->processed, 'the notification still says a new one waits');
        $this->assertSame([['page-inicio', 'Inicio', 'es', '/IntraVox/es/inicio', crc32(self::PAGE), crc32('/IntraVox/es/inicio'), null]], $this->indexed);

        $writes = $this->writes[self::PAGE];
        $service->apply($this->src . '/facts.json');
        $this->assertSame($writes, $this->writes[self::PAGE], 'the same facts wrote the adopted page');
        $service->apply($this->writeFacts($this->renamed('CESFAM Sur')));
        $this->assertStringContainsString('CESFAM Sur', $this->contents[self::PAGE], 'the adopted page does not count as untouched');
    }

    /** One row would hide every page without one, so adopting adds none. */
    public function testAdoptingInALanguageWithNoIndexRowsAddsNone(): void {
        $this->waitingInicio();
        $this->indexRows = [];
        $this->indexed = [];

        $this->assertTrue($this->inicio->adopt());

        $this->assertSame([], $this->indexed);
    }

    public function testTheLatestOfferedInicioIsAdopted(): void {
        $service = $this->waitingInicio();
        $service->apply($this->writeFacts($this->renamed('CESFAM Sur')));

        $this->inicio->adopt();

        $this->assertStringContainsString('CESFAM Sur', $this->contents[self::PAGE]);
    }

    public function testNothingWaitsOnceARunOffersWhatTheCommandLastWrote(): void {
        $service = $this->waitingInicio();

        $service->apply($this->writeFacts(self::FACTS));

        $this->assertFalse($this->inicio->waits());
        $this->assertFalse($this->inicio->adopt());
        $this->assertSame('{"edited":true}', $this->contents[self::PAGE]);
        $this->assertSame([], $this->versions);
    }

    public function testNothingWaitsAfterARunReplacesAPageReturnedToUntouched(): void {
        $service = $this->waitingInicio();
        $this->contents[self::PAGE] = $this->expectedInicio();

        $service->apply($this->src . '/facts.json');

        $this->assertStringContainsString('SAPU Pozo Almonte', $this->contents[self::PAGE]);
        $this->assertFalse($this->inicio->waits());
    }

    public function testAVersionOfferedBeforeThePageWasKeptWaitsWithoutASecondNotification(): void {
        $service = $this->waitingInicio();
        $this->lazyValues = [];

        $service->apply($this->src . '/facts.json');

        $this->assertTrue($this->inicio->waits());
        $this->assertSame(self::WAITING, $this->sent);
    }

    public function testAVersionThatWaitsASecondTimeIsAnnouncedAgain(): void {
        $service = $this->waitingInicio();
        $service->apply($this->writeFacts(self::FACTS));

        $service->apply($this->writeFacts($this->renamed('SAPU Pozo Almonte')));

        $this->assertTrue($this->inicio->waits());
        $this->assertSame([...self::WAITING, ...self::WAITING], $this->sent);
    }

    /** An install whose protected «Inicio» an administrator adopted. */
    private function adoptedProtectedInicio(): SiteService {
        $service = $this->waitingInicio();
        $this->contents[self::PAGE] = '{"edited":true,"protected":true}';
        $this->inicio->adopt();
        return $service;
    }

    private function assertProtectedInicio(string $name): void {
        $this->assertStringContainsString($name, $this->contents[self::PAGE]);
        $this->assertTrue(json_decode($this->contents[self::PAGE], true)['protected'] ?? false, 'the wall was lowered');
    }

    public function testAProtectedInicioStaysProtectedThroughAnAdoptionAndTheRunsAfterIt(): void {
        $service = $this->adoptedProtectedInicio();
        $this->assertProtectedInicio('SAPU Pozo Almonte');

        $writes = $this->writes[self::PAGE];
        $service->apply($this->src . '/facts.json');
        $this->assertSame($writes, $this->writes[self::PAGE], 'the same facts wrote the adopted page');
        $this->assertFalse($this->inicio->waits());

        $service->apply($this->writeFacts($this->renamed('CESFAM Sur')));
        $this->assertProtectedInicio('CESFAM Sur');
    }

    public function testAnEditedProtectedInicioHasNothingWaitingOnARunWithTheSameFacts(): void {
        $service = $this->adoptedProtectedInicio();
        $this->contents[self::PAGE] = '{"edited":"later","protected":true}';

        $service->apply($this->src . '/facts.json');

        $this->assertSame('{"edited":"later","protected":true}', $this->contents[self::PAGE]);
        $this->assertFalse($this->inicio->waits());
        $this->assertSame(self::WAITING, $this->sent);
    }

    public function testAnEditSavedWhileTheAdoptionWaitsForTheLockIsTheVersionKept(): void {
        $this->waitingInicio();
        $this->lockedWrites = 1;
        $this->atRefusal = fn () => $this->file(self::PAGE, '{"edited":"again"}');

        $this->inicio->adopt();

        $this->assertSame($this->nodes[self::PAGE], $this->versioned, 'the version was named by a node from before the save');
        $this->assertSame('{"edited":"again"}', $this->versions[array_key_last($this->versions)]);
        $this->assertStringContainsString('SAPU Pozo Almonte', $this->contents[self::PAGE]);
    }

    public function testAnInicioThatCannotBeKeptAsAVersionIsNotReplaced(): void {
        $this->waitingInicio();
        $this->versionFails = true;

        try {
            $this->inicio->adopt();
            $this->fail('adopted without a version of the old page');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('version', $e->getMessage());
        }

        $this->assertSame('{"edited":true}', $this->contents[self::PAGE]);
        $this->assertTrue($this->inicio->waits());
    }

    public function testAdoptingAnInicioWithoutAPageFileFails(): void {
        $this->waitingInicio();
        unset($this->nodes[self::PAGE]);

        $this->expectExceptionMessage('no page file');
        $this->inicio->adopt();
    }

    /** @dataProvider editedLooseInicioProvider */
    public function testALooseInicioAnEditorChangedIsKeptAsInicio(string $loose): void {
        $page = '/IntraVox/es/inicio/inicio.json';
        $service = $this->service($loose);

        $service->apply($this->writeFacts(self::FACTS));

        $kept = $this->contents[$page];
        $this->assertSame(['uniqueId' => 'page-inicio'] + json_decode($loose, true), json_decode($kept, true), 'the edited page was not kept');
        $this->assertArrayNotHasKey('inicio_fingerprint', $this->configValues, 'a page the command did not write got its fingerprint');
        $this->assertSame(self::WAITING, $this->sent);
        $this->assertSame([['/IntraVox/es', '/IntraVox/es/inicio']], $this->mediaCopies, 'the page lost its pictures');
        $this->assertArrayNotHasKey(self::LOOSE_PATH, $this->nodes, 'the loose Inicio was not removed');
        $this->assertSame($loose, $this->configValues['inicio_baseline']);

        $service->apply($this->src . '/facts.json');

        $this->assertSame($kept, $this->contents[$page], 'the second run changed the page');
        $this->assertSame(self::WAITING, $this->sent, 'the second run told them again');
    }

    /** @return array<string,array{string}> */
    public static function editedLooseInicioProvider(): array {
        $page = ['uniqueId' => 'page-aps-00000001-0000-4000-8000-000000000001', 'title' => 'Nuestro Inicio', 'language' => 'es'];
        $saved = (string)json_encode($page, JSON_PRETTY_PRINT);
        return [
            'saved by IntraVox' => [$saved],
            'four spaces, final newline' => [$saved . "\n"],
            'one space, no final newline' => [str_replace("\n    ", "\n ", $saved)],
        ];
    }

    public function testALooseInicioInGestionAiosFormIsReplaced(): void {
        $this->service(self::LOOSE_HOME)->apply($this->writeFacts(self::FACTS));

        $this->assertSame($this->expectedInicio(), $this->contents['/IntraVox/es/inicio/inicio.json']);
        $this->assertSame(hash('sha256', $this->expectedInicio()), $this->configValues['inicio_fingerprint']);
        $this->assertSame([], $this->sent);
        $this->assertSame([], $this->mediaCopies);
    }

    public function testALooseFileThatIsNoPageIsNotKept(): void {
        $this->service('not a page')->apply($this->writeFacts(self::FACTS));

        $this->assertSame($this->expectedInicio(), $this->contents['/IntraVox/es/inicio/inicio.json']);
        $this->assertSame([], $this->sent);
    }

    public function testTheFirstRunWritesInicioIntoItsOwnFolder(): void {
        $this->service()->apply($this->writeFacts(self::FACTS));

        $this->assertStringContainsString('/es/inicio/inicio.json', implode(',', array_keys($this->nodes)), 'Inicio is not in its own page folder');
        $this->assertSame(1, $this->newFolders['/IntraVox/es/inicio'] ?? 0, 'the inicio folder was not created once');
        $this->assertSame(1, $this->newFiles['/IntraVox/es/inicio/inicio.json'] ?? 0, 'the page was not written once');
        $this->assertSame($this->expectedInicio(), $this->contents['/IntraVox/es/inicio/inicio.json'] ?? '', 'the page is not the spec\'s Inicio');
        $this->assertSame(
            [['inicio_fingerprint', hash('sha256', $this->expectedInicio())]],
            $this->inicioWrites(),
            'the written page\'s fingerprint is not recorded'
        );
    }

    public function testAFreshInstallPointsTheHomepageAtInicio(): void {
        $this->service()->apply($this->writeFacts(self::FACTS));

        $this->assertSame([['page-inicio', 'es']], $this->pointerWrites, 'the homepage is not «Inicio»');
    }

    public function testTheLooseInicioBecomesTheFirstBaselineAndIsRemovedAfterThePageIsWritten(): void {
        $service = $this->service(self::LOOSE_HOME);
        $this->file('/IntraVox/es/footer.json', '{}');
        $this->pointer = 'page-aps-00000001-0000-4000-8000-000000000001';

        $service->apply($this->writeFacts(self::FACTS));

        $this->assertArrayNotHasKey(self::LOOSE_PATH, $this->nodes, 'the loose Inicio was not removed');
        $this->assertArrayHasKey('/IntraVox/es/footer.json', $this->nodes, 'another file at the language root was removed');
        $this->assertSame(
            ['create /IntraVox/es/inicio/inicio.json', 'baseline', 'delete ' . self::LOOSE_PATH, 'invalidate'],
            array_slice($this->events, 0, 4),
            'not: new page, then baseline, then removal of the loose Inicio'
        );
        $this->assertContains(['inicio_baseline', self::LOOSE_HOME], $this->configWrites, 'the loose content is not the first baseline');
        $this->assertSame([['page-inicio', 'es']], $this->pointerWrites, 'the homepage is not «Inicio»');
        $this->assertSame(5, $this->navigationSaves, 'the menu was saved for more than «Avisos», the teams and the three fixed pages');
    }

    public function testTheMenuEntriesOfTheLooseInicioOpenTheNewPage(): void {
        $entry = fn (string $id, ?string $pageId, array $children = []): array => ['id' => $id, 'title' => $id, 'uniqueId' => $pageId, 'url' => null, 'target' => null, 'children' => $children];
        $loose = 'page-aps-00000001-0000-4000-8000-000000000001';
        $this->navigationValue = ['items' => [$entry('nav_inicio', $loose, [$entry('nav_nested', $loose)]), $entry('nav_other', 'page-other')]];

        $this->service(self::LOOSE_HOME)->apply($this->writeFacts(self::FACTS));

        $this->assertSame(
            [$entry('nav_inicio', 'page-inicio', [$entry('nav_nested', 'page-inicio')]), $entry('nav_other', 'page-other')],
            array_slice($this->navigationValue['items'], 0, 2)
        );
    }

    public function testALooseInicioWithoutAnIdRepointsNoMenuEntry(): void {
        $link = ['id' => 'nav_1', 'title' => 'Web', 'uniqueId' => null, 'url' => 'https://example.org', 'target' => null, 'children' => []];
        $this->navigationValue = ['items' => [$link]];

        $this->service('{"title":"Inicio"}')->apply($this->writeFacts(self::FACTS));

        $this->assertSame($link, $this->navigationValue['items'][0]);
    }

    public function testALockedLooseInicioIsRemovedOnRetry(): void {
        $service = $this->service(self::LOOSE_HOME);
        $this->lockedDeletes = 1;

        $service->apply($this->writeFacts(self::FACTS));

        $this->assertArrayNotHasKey(self::LOOSE_PATH, $this->nodes);
    }

    public function testRemovingTheLooseInicioInvalidatesThePageCaches(): void {
        $service = $this->service(self::LOOSE_HOME);
        $this->pointer = 'page-inicio';

        $service->apply($this->writeFacts(self::FACTS));

        $delete = array_search('delete ' . self::LOOSE_PATH, $this->events, true);
        $this->assertContains('invalidate', array_slice($this->events, $delete + 1), 'the page caches were not invalidated after the removal');
    }

    public function testAHomepageChosenAfterTheFirstRunIsKept(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->pointer = 'page-equipo-12';

        $service->apply($this->src . '/facts.json');

        $this->assertSame('page-equipo-12', $this->pointer, 'the second run moved the homepage');
    }

    private const NORTE_PAGE = '/IntraVox/es/page-equipo-12/page-equipo-12.json';

    public function testEachPublicTeamGetsAPageWithItsFilesAvisosAndJefatura(): void {
        $this->service()->apply($this->writeFacts(self::FACTS));

        $page = json_decode($this->contents[self::NORTE_PAGE] ?? 'null', true);
        $this->assertSame('Sector Norte', $page['title'] ?? null, 'the Sector Norte page is not written');
        $widgets = $page['layout']['rows'][0]['widgets'] ?? [];
        $this->assertSame(['file-story', 'news', 'people'], array_column($widgets, 'type'), 'the page is not archivos recientes, avisos, jefatura');
        $this->assertSame('Jefe/a de Sector Norte', $widgets[2]['filters'][0]['value'] ?? null, 'the people widget is not filtered on the team\'s jefatura');
        $this->assertArrayHasKey('/IntraVox/es/page-equipo-41/page-equipo-41.json', $this->contents, 'the Farmacia page is not written');
    }

    public function testAPrivateUnidadGetsNoPageAndNoEntry(): void {
        $this->service()->apply($this->writeFacts(self::FACTS));

        $this->assertArrayNotHasKey('/IntraVox/es/page-equipo-50/page-equipo-50.json', $this->contents, 'Dirección got a page');
        $this->assertStringNotContainsString('Dirección', json_encode($this->navigationValue, JSON_UNESCAPED_UNICODE), 'Dirección got a navigation entry');
    }

    public function testTheTeamsAreListedUnderEquiposByKind(): void {
        $this->service()->apply($this->writeFacts(self::FACTS));

        $this->assertSame(['Avisos', 'Equipos', ...self::FIXED], array_column($this->navigationValue['items'], 'title'));
        $equipos = $this->navigationValue['items'][1];
        $this->assertSame(['Sectores', 'Programas', 'Unidades'], array_column($equipos['children'], 'title'), 'the kinds are not Sectores, Programas, Unidades');
        $this->assertSame('page-equipo-12', $equipos['children'][0]['children'][0]['uniqueId'] ?? null, 'Sector Norte does not open its page');
        $this->assertSame(['Farmacia'], array_column($equipos['children'][2]['children'], 'title'), 'Unidades is not Farmacia alone');
    }

    public function testTheOtherNavigationEntriesAreKept(): void {
        $inicio = ['id' => 'nav_1', 'title' => 'Inicio', 'uniqueId' => 'page-inicio', 'url' => null, 'target' => null, 'children' => []];
        $this->navigationValue = ['items' => [$inicio]];

        $this->service()->apply($this->writeFacts(self::FACTS));

        $this->assertSame($inicio, $this->navigationValue['items'][0] ?? null, 'the existing entry changed');
        $this->assertSame(['Inicio', 'Avisos', 'Equipos', ...self::FIXED], array_column($this->navigationValue['items'], 'title'), 'the suite entries are not appended');
    }

    public function testATeamPageEditedByStaffIsLeftAsItIs(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $saves = $this->navigationSaves;
        $this->contents[self::NORTE_PAGE] = '{"edited":true}';

        $service->apply($this->src . '/facts.json');

        $this->assertSame('{"edited":true}', $this->contents[self::NORTE_PAGE], 'the edited page was overwritten');
        $this->assertSame(1, $this->newFiles[self::NORTE_PAGE] ?? 0, 'the page was written again');
        $this->assertSame($saves, $this->navigationSaves, 'the second run saved the navigation');
    }

    /** The site header is the establishment's name and its «comuna · servicio» line, written again only when they change. */
    public function testTheSiteHeaderHoldsTheNameAndLineAndFollowsAChangedName(): void {
        $service = $this->service(self::LOOSE_HOME);
        $service->apply($this->writeFacts(self::FACTS));
        $renamed = self::FACTS;
        $renamed['establishment']['name'] = 'CESFAM Norte';
        $service->apply($this->writeFacts($renamed));
        $service->apply($this->src . '/facts.json');

        $line = 'Iquique · Servicio de Salud Tarapacá';
        $this->assertSame([
            ['site_header', json_encode(['name' => 'SUR Chanavayita', 'line' => $line], JSON_UNESCAPED_UNICODE)],
            ['site_header', json_encode(['name' => 'CESFAM Norte', 'line' => $line], JSON_UNESCAPED_UNICODE)],
        ], array_values(array_filter($this->configWrites, fn (array $write): bool => $write[0] === 'site_header')));
    }

    /** The Efemérides link is kept for the order of its block, over an edited «Inicio» too, and written again only when it changes. */
    public function testTheEfemeridesLinkIsKeptAndFollowsTheFacts(): void {
        $ics = 'https://nube.example/remote.php/dav/public-calendars/abc?export';
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->contents[self::PAGE] = '{"edited":true}';

        $service->apply($this->writeFacts(['efemerides' => $ics] + self::FACTS));
        $service->apply($this->src . '/facts.json');
        $this->assertSame('{"edited":true}', $this->contents[self::PAGE], 'the edited «Inicio» was overwritten');
        $service->apply($this->writeFacts(self::FACTS));

        $this->assertSame(
            [['site_efemerides', $ics], ['site_efemerides', '']],
            array_values(array_filter($this->configWrites, fn (array $write): bool => $write[0] === 'site_efemerides')),
        );
    }

    /** The site header replaces the per-page header banner: no page the command writes carries one. */
    public function testNoPageTheCommandWritesHasAHeaderRow(): void {
        $this->service(self::LOOSE_HOME)->apply($this->writeFacts(self::FACTS));

        $this->assertArrayHasKey(self::NORTE_PAGE, $this->contents);
        foreach ($this->contents as $path => $content) {
            $this->assertStringNotContainsString('"headerRow"', $content, $path);
        }
    }

    public function testASecondRunWithTheSameFactsWritesNothing(): void {
        $service = $this->service(self::LOOSE_HOME);
        $service->apply($this->writeFacts(self::FACTS));
        $first = [$this->events, $this->configWrites, $this->pointerWrites, $this->navigationSaves, $this->indexed];
        $service->apply($this->src . '/facts.json');

        $this->assertSame($first, [$this->events, $this->configWrites, $this->pointerWrites, $this->navigationSaves, $this->indexed], 'the second run wrote something');
        $this->assertSame(1, $this->newFiles['/IntraVox/es/inicio/inicio.json'] ?? 0, 'the second run wrote the page again');
        $this->assertSame([], array_filter($this->writes), 'the second run overwrote content');
        $this->assertSame([1], array_values(array_unique($this->newFolders)), 'the second run created a folder');
    }

    public function testFactsChangedRewriteThePageAndItsFingerprint(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $changed = json_decode(json_encode(self::FACTS, JSON_UNESCAPED_UNICODE), true);
        $changed['apps'] = ['files', 'farmacia'];

        $service->apply($this->writeFacts($changed));

        $this->assertSame(1, $this->writes['/IntraVox/es/inicio/inicio.json'] ?? 0, 'the changed facts did not rewrite the page');
        $this->assertSame(1, $this->newFiles['/IntraVox/es/inicio/inicio.json'] ?? 0, 'the rewrite created a second file');
        $this->assertStringContainsString('Farmacia', $this->contents['/IntraVox/es/inicio/inicio.json'] ?? '', 'the page kept the old apps');
        $this->assertSame(
            [['inicio_fingerprint', hash('sha256', $this->expectedInicio())], ['inicio_fingerprint', hash('sha256', $this->contents['/IntraVox/es/inicio/inicio.json'])]],
            $this->inicioWrites(),
            'the rewritten page\'s fingerprint was not recorded'
        );
    }

    /** The facts with the Sector Norte team (stable id 12) changed by $changes. */
    private function norteBecomes(array $changes): array {
        $facts = self::FACTS;
        $facts['teams'][0] = $changes + $facts['teams'][0];
        return $facts;
    }

    private const ORIENTE = ['name' => 'Sector Oriente', 'jefatura' => 'Jefe/a de Sector Oriente'];

    /** The facts without the team at $index. */
    private function without(int $index): array {
        $facts = self::FACTS;
        array_splice($facts['teams'], $index, 1);
        return $facts;
    }

    /** Runs the command with each of $facts in turn. */
    private function runs(array ...$facts): void {
        $service = $this->service();
        foreach ($facts as $run) {
            $service->apply($this->writeFacts($run));
        }
    }

    /** The setAppValue() calls that record «Inicio». */
    private function inicioWrites(): array {
        return array_values(array_filter($this->configWrites, fn (array $write): bool => str_starts_with($write[0], 'inicio_')));
    }

    /** The titles of every navigation entry, depth first. */
    private function titles(?array $entries = null): array {
        $titles = [];
        foreach ($entries ?? $this->navigationValue['items'] as $entry) {
            array_push($titles, $entry['title'], ...$this->titles($entry['children'] ?? []));
        }
        return $titles;
    }

    /** An entry as an editor adds it to the menu. */
    private static function editorEntry(string $title, array $children = []): array {
        return ['id' => 'nav_' . $title, 'title' => $title, 'uniqueId' => null, 'url' => 'https://example.org/', 'target' => null, 'children' => $children];
    }

    public function testARenamedTeamRenamesItsPageAndEntry(): void {
        $this->runs(self::FACTS, $this->norteBecomes(self::ORIENTE));

        $page = json_decode($this->contents[self::NORTE_PAGE], true);
        [$files, $avisos, $jefatura] = $page['layout']['rows'][0]['widgets'];
        $this->assertSame('Sector Oriente', $page['title'], 'the page keeps the old title');
        $this->assertSame('Sector Oriente', $files['config']['folderPath'], 'the file story keeps the old folder');
        $this->assertSame('Avisos/Sector Oriente', $avisos['sourcePath'], 'the avisos block keeps the old folder');
        $this->assertSame('Jefe/a de Sector Oriente', $jefatura['filters'][0]['value'], 'the jefatura block keeps the old cargo');
        $this->assertContains('Sector Oriente', $this->titles());
        $this->assertNotContains('Sector Norte', $this->titles(), 'the old entry is still listed');
    }

    /** @return array<string,string> the index rows' paths by uniqueId */
    private function indexedPaths(): array {
        $paths = array_column($this->indexRows['es'] ?? [], 'path', 'unique_id');
        ksort($paths);
        return $paths;
    }

    /** A language with no rows yet: after the run it holds every page, the editors' too, and no template. */
    public function testEveryPageOfTheLanguageHasItsIndexRowAfterTheRun(): void {
        $service = $this->service(self::LOOSE_HOME);
        $news = $this->dir('/IntraVox/es/noticias');
        $this->file('/IntraVox/es/noticias/noticias.json', '{"uniqueId":"page-noticias","title":"Noticias"}');

        $service->apply($this->writeFacts(self::FACTS));

        $this->assertSame([
            'page-avisos' => 'es/Avisos',
            'page-avisos-equipo-12' => 'es/Avisos/Sector Norte',
            'page-avisos-equipo-30' => 'es/Avisos/Programa Cardiovascular',
            'page-avisos-equipo-41' => 'es/Avisos/Farmacia',
            'page-avisos-establecimiento' => 'es/Avisos/Establecimiento',
            'page-ayuda' => 'es/Ayuda',
            'page-directorio' => 'es/Directorio',
            'page-equipo-12' => 'es/page-equipo-12',
            'page-equipo-30' => 'es/page-equipo-30',
            'page-equipo-41' => 'es/page-equipo-41',
            'page-inicio' => 'es/inicio',
            'page-noticias' => 'es/noticias',
            'page-protocolos' => 'es/Protocolos y normativa',
        ], $this->indexedPaths());
    }

    /** The page list shows the index's time: a page indexed late must not look just edited. */
    public function testAnIndexRowKeepsThePagesOwnModificationTime(): void {
        $service = $this->service();
        $this->dir('/IntraVox/es/noticias');
        $this->file('/IntraVox/es/noticias/noticias.json', '{"uniqueId":"page-noticias","title":"Noticias"}');
        $this->dir('/IntraVox/es/turnos');
        $this->file('/IntraVox/es/turnos/turnos.json', '{"uniqueId":"page-turnos","title":"Turnos","modified":1600000000}');
        $this->dir('/IntraVox/es/wiki');
        $this->file('/IntraVox/es/wiki/wiki.json', '{"uniqueId":"page-wiki","title":"Wiki","modified":"2020-09-13"}');

        $service->apply($this->writeFacts(self::FACTS));

        $modified = array_column($this->indexed, 6, 0);
        $this->assertSame(self::MTIME, $modified['page-noticias']);
        $this->assertSame(1600000000, $modified['page-turnos']);
        $this->assertSame(self::MTIME, $modified['page-wiki'], 'a date as text is not a time');
    }

    public function testARenamedTeamsAvisosHaveTheirNewPathInThePageIndex(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->aviso('Sector Norte', 'corte', '{"uniqueId":"page-corte","title":"Corte de agua"}');
        $service->apply($this->writeFacts(self::FACTS));
        $this->assertSame('es/Avisos/Sector Norte/corte', $this->indexedPaths()['page-corte']);

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $this->assertSame('es/Avisos/Sector Oriente/corte', $this->indexedPaths()['page-corte']);
    }

    public function testTwoFilesWithOneUniqueIdAreNotIndexedOnASecondRun(): void {
        $service = $this->service();
        foreach (['a', 'b'] as $parent) {
            $this->dir("/IntraVox/es/{$parent}");
            $this->dir("/IntraVox/es/{$parent}/n");
            $this->file("/IntraVox/es/{$parent}/n/n.json", '{"uniqueId":"page-n","title":"N"}');
        }
        $service->apply($this->writeFacts(self::FACTS));
        $this->indexed = [];

        $service->apply($this->writeFacts(self::FACTS));

        $this->assertSame([], $this->indexed);
    }

    /** Same title and path, new content: the page list must not keep the old time. */
    public function testARewrittenPageGetsItsNewModificationTimeInTheIndex(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->indexed = [];

        $service->apply($this->writeFacts($this->norteBecomes(['jefatura' => 'Encargado/a de Sector Norte'])));

        $this->assertSame([['page-equipo-12', self::MTIME + 1]], array_map(fn (array $call): array => [$call[0], $call[6]], $this->indexed));
    }

    public function testARenamedTeamIsRenamedInThePageIndex(): void {
        $this->runs(self::FACTS, $this->norteBecomes(self::ORIENTE));

        $this->assertSame('Sector Oriente', $this->indexRows['es']['page-equipo-12']['title']);
    }

    public function testAPageWithEveryValueEditedIsNotWritten(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $page = json_decode($this->contents[self::NORTE_PAGE]);
        $page->title = 'Nuestro sector';
        $widgets = &$page->layout->rows[0]->widgets;
        $widgets[0]->config->folderPath = 'Actas';
        $widgets[1]->sourcePath = 'Avisos/Actas';
        $widgets[2]->filters[0]->value = 'Encargado/a';
        $this->contents[self::NORTE_PAGE] = $edited = json_encode($page);
        $this->events = [];

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $this->assertSame($edited, $this->contents[self::NORTE_PAGE]);
        $this->assertArrayNotHasKey(self::NORTE_PAGE, $this->writes);
        $this->assertCount(1, array_keys($this->events, 'invalidate', true), 'only the moved avisos folder invalidates the page caches');
    }

    public function testARenameKeepsWhatAnEditorChangedOnThePage(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $page = json_decode($this->contents[self::NORTE_PAGE]);
        $page->title = 'Nuestro sector';
        $page->settings = new \stdClass();
        $widgets = &$page->layout->rows[0]->widgets;
        $widgets[0]->config->folderPath = 'Sector Norte/Actas';
        $widgets[] = (object)['type' => 'text', 'content' => 'Sector Norte'];
        $widgets[2]->filters[] = (object)['fieldName' => 'organisation', 'operator' => 'equals', 'value' => 'Jefe/a de Sector Norte'];
        $this->contents[self::NORTE_PAGE] = json_encode($page);

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $widgets[1]->sourcePath = 'Avisos/Sector Oriente';
        $widgets[2]->filters[0]->value = 'Jefe/a de Sector Oriente';
        $this->assertEquals($page, json_decode($this->contents[self::NORTE_PAGE]), 'the rename changed more than the values the command wrote');
        $this->assertStringContainsString('"settings": {}', $this->contents[self::NORTE_PAGE], 'an empty object became a list');
    }

    public function testAChangedJefaturaAloneIsFollowed(): void {
        $this->runs(self::FACTS, $this->norteBecomes(['jefatura' => 'Encargado/a de Sector Norte']));

        $page = json_decode($this->contents[self::NORTE_PAGE], true);
        $this->assertSame('Encargado/a de Sector Norte', $page['layout']['rows'][0]['widgets'][2]['filters'][0]['value']);
        $this->assertSame('Sector Norte', $page['title']);
    }

    private const NESTED = 'Sectores/Sector Norte';

    /** The folder the Sector Norte page's file block lists. */
    private function norteFolder(): string {
        $page = json_decode($this->contents[self::NORTE_PAGE], true);
        return $page['layout']['rows'][0]['widgets'][0]['config']['folderPath'];
    }

    public function testATeamPagesFileBlockListsTheFactsFolder(): void {
        $this->runs($this->norteBecomes(['folder' => self::NESTED]));

        $this->assertSame(self::NESTED, $this->norteFolder());
    }

    public function testAnEmptyFolderStandsForTheTeamsName(): void {
        $this->runs($this->norteBecomes(['folder' => '']));

        $this->assertSame('Sector Norte', $this->norteFolder());
    }

    public function testAChangedFolderAloneIsFollowed(): void {
        $this->runs(self::FACTS, $this->norteBecomes(['folder' => self::NESTED]));

        $this->assertSame(self::NESTED, $this->norteFolder());
        $page = json_decode($this->contents[self::NORTE_PAGE], true);
        $this->assertSame('Avisos/Sector Norte', $page['layout']['rows'][0]['widgets'][1]['sourcePath']);
    }

    /** v3.4.x recorded no folder: its record stands for the name. */
    public function testARecordWithoutAFolderStillMovesAnUntouchedPage(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $record = json_decode($this->configValues['team_pages'], true);
        $this->configValues['team_pages'] = json_encode(array_map(fn (array $team): array => array_diff_key($team, ['folder' => 0]), $record));

        $service->apply($this->writeFacts($this->norteBecomes(['folder' => self::NESTED])));

        $this->assertSame(self::NESTED, $this->norteFolder());
    }

    public function testAFolderStaffChoseStays(): void {
        $service = $this->service();
        $service->apply($this->writeFacts($this->norteBecomes(['folder' => self::NESTED])));
        $this->contents[self::NORTE_PAGE] = str_replace(json_encode(self::NESTED), '"Turnos"', $this->contents[self::NORTE_PAGE]);
        $this->assertSame('Turnos', $this->norteFolder());

        $service->apply($this->writeFacts($this->norteBecomes(['folder' => 'Sectores/Norte'])));

        $this->assertSame('Turnos', $this->norteFolder());
    }

    /**
     * @dataProvider pagesTheRenameLeavesProvider
     */
    public function testAPageTheCommandCannotTellApartIsLeft(bool $written, string $content): void {
        $service = $this->service();
        if ($written) {
            $service->apply($this->writeFacts(self::FACTS));
        } else {
            $this->dir('/IntraVox/es/page-equipo-12');
            $this->file(self::NORTE_PAGE, '');
        }
        $this->contents[self::NORTE_PAGE] = $content;

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $this->assertSame($content, $this->contents[self::NORTE_PAGE]);
    }

    public static function pagesTheRenameLeavesProvider(): array {
        return [
            'no record of what the command wrote' => [false, '{"title":"Sector Norte"}'],
            'not a page' => [true, 'not JSON'],
        ];
    }

    /**
     * @dataProvider placesAnEditorMovesATeamEntryTo
     * @param \Closure(array, array): array $move the menu with the entry put where the editor moves it
     */
    public function testATeamEntryAnEditorMovedIsRenamedWhereItIs(\Closure $move): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $items = $this->navigationValue['items'];
        $norte = array_shift($items[1]['children'][0]['children']);
        $this->navigationValue['items'] = $move($items, $norte);

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        array_shift($items[1]['children']); // «Sectores», left without teams
        $this->assertSame($move($items, array_replace($norte, ['title' => 'Sector Oriente'])), $this->navigationValue['items']);
        $saves = $this->navigationSaves;
        $service->apply($this->src . '/facts.json');
        $this->assertSame($saves, $this->navigationSaves, 'the second run saved the navigation');
    }

    public static function placesAnEditorMovesATeamEntryTo(): array {
        return [
            'the top level' => [static function (array $items, array $entry): array {
                $items[] = $entry;
                return $items;
            }],
            'directly under «Equipos»' => [static function (array $items, array $entry): array {
                $items[1]['children'][] = $entry;
                return $items;
            }],
            'under an editor\'s entry' => [static function (array $items, array $entry): array {
                $items[] = self::editorEntry('Atajos', [$entry]);
                return $items;
            }],
        ];
    }

    public function testALockedPageIsStillRenamed(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->lockedWrites = 1;

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $this->assertSame('Sector Oriente', json_decode($this->contents[self::NORTE_PAGE], true)['title']);
        $this->assertContains('invalidate', $this->events, 'the page caches were not invalidated after the rewrite');
    }

    public function testARemovedTeamLosesItsEntryAndKeepsItsPage(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $page = $this->contents[self::NORTE_PAGE];

        $service->apply($this->writeFacts($this->without(0)));

        $this->assertNotContains('Sector Norte', $this->titles(), 'the removed team is still listed');
        $this->assertNotContains('Sectores', $this->titles(), 'an empty group is left');
        $this->assertSame($page, $this->contents[self::NORTE_PAGE] ?? null, 'the removed team\'s page changed');
    }

    public function testATeamThatComesBackRenamedRenamesItsKeptPage(): void {
        $this->runs(self::FACTS, $this->without(0), $this->norteBecomes(self::ORIENTE));

        $this->assertSame('Sector Oriente', json_decode($this->contents[self::NORTE_PAGE], true)['title']);
        $this->assertContains('Sector Oriente', $this->titles());
    }

    public function testEditorEntriesSurviveARemovalInTheirPlace(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $equipos = &$this->navigationValue['items'][1]['children'];
        $equipos[] = $this->editorEntry('En Equipos');
        $equipos[2]['children'] = [
            $this->editorEntry('Antes'),
            ['children' => [$this->editorEntry('Bajo el equipo')]] + $equipos[2]['children'][0],
            $this->editorEntry('Después'),
        ];

        $service->apply($this->writeFacts($this->without(2)));

        $this->assertSame(
            ['Avisos', 'Equipos', 'Sectores', 'Sector Norte', 'Programas', 'Programa Cardiovascular', 'Unidades', 'Antes', 'Bajo el equipo', 'Después', 'En Equipos', ...self::FIXED],
            $this->titles()
        );
    }

    public function testAnEditorEntryLeftWithoutTeamsStays(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->navigationValue['items'][] = $this->editorEntry('Atajos', [$this->navigationValue['items'][1]['children'][0]['children'][0]]);

        $service->apply($this->writeFacts($this->without(0)));

        $this->assertSame($this->editorEntry('Atajos'), $this->navigationValue['items'][2 + count(self::FIXED)] ?? null);
    }

    public function testATeamThatChangesKindLeavesTheEditorsEntriesUnderIt(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        // «Sectores» promoted to the top level, so the menu holds an entry under its team.
        $sectores = array_shift($this->navigationValue['items'][1]['children']);
        $sectores['children'][0]['children'] = [$this->editorEntry('Bajo el equipo')];
        $this->navigationValue['items'][] = $sectores;

        $service->apply($this->writeFacts($this->norteBecomes(['kind' => 'programa'])));

        $this->assertSame(
            ['Avisos', 'Equipos', 'Programas', 'Programa Cardiovascular', 'Sector Norte', 'Unidades', 'Farmacia', ...self::FIXED, 'Sectores', 'Bajo el equipo'],
            $this->titles()
        );
    }

    public function testATeamThatChangesKindMovesItsEntry(): void {
        $this->runs(self::FACTS, $this->norteBecomes(['kind' => 'programa']));

        $programas = $this->navigationValue['items'][1]['children'][0];
        $this->assertSame('Programas', $programas['title']);
        $this->assertSame(['Programa Cardiovascular', 'Sector Norte'], array_column($programas['children'], 'title'));
        $this->assertSame(1, count(array_keys($this->titles(), 'Sector Norte', true)), 'the entry is listed twice');
    }

    public function testAUnidadThatTurnsPrivateLosesItsEntryAndKeepsItsPage(): void {
        $facts = self::FACTS;
        $facts['teams'][2]['name'] = 'Recursos Humanos';

        $this->runs(self::FACTS, $facts);

        $this->assertNotContains('Farmacia', $this->titles());
        $this->assertNotContains('Recursos Humanos', $this->titles());
        $this->assertSame('Farmacia', json_decode($this->contents['/IntraVox/es/page-equipo-41/page-equipo-41.json'], true)['title']);
    }

    public function testASecondRunAfterARenameWritesNothing(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));
        $first = [$this->events, $this->configWrites, $this->navigationSaves, $this->writes];

        $service->apply($this->src . '/facts.json');

        $this->assertSame($first, [$this->events, $this->configWrites, $this->navigationSaves, $this->writes], 'the second run wrote something');
    }

    private const AVISOS = '/IntraVox/es/Avisos';

    /** The menu entries of the fixed pages, in the spec's order after «Equipos». */
    private const FIXED = ['Protocolos y normativa', 'Directorio', 'Ayuda'];

    public function testTheFixedPagesAreWrittenWithTheirMenuEntries(): void {
        $this->service()->apply($this->writeFacts(self::FACTS));

        $this->assertSame(['Avisos', 'Equipos', ...self::FIXED], array_column($this->navigationValue['items'], 'title'));
        $this->assertSame(['page-protocolos', 'page-directorio', 'page-ayuda'], array_slice(array_column($this->navigationValue['items'], 'uniqueId'), 2));
        $files = $this->widgets('Protocolos y normativa')[0];
        $this->assertSame(['file-story', 'Protocolos y normativa', 'list'], [$files['type'], $files['config']['folderPath'], $files['config']['mode']]);
        $people = $this->widgets('Directorio')[0];
        $this->assertSame([['fieldName' => 'group', 'operator' => 'not_in', 'values' => ['service-accounts']]], $people['filters'], 'service accounts are not left out');
        $this->assertSame(
            [['field' => 'group', 'label' => 'Categoría', 'values' => self::FACTS['directory']['categories']]],
            $people['viewerFilters']['facets']
        );
        $this->assertSame([true, true, true, false], [$people['showFields']['displayName'], $people['showFields']['role'], $people['showFields']['email'], $people['showFields']['department']]);
        $this->assertTrue($people['viewerFilters']['enabled'] && $people['viewerFilters']['searchEnabled']);
    }

    public function testAyudaNamesThePublicUnidadesOnly(): void {
        $facts = self::FACTS;
        $facts['teams'][] = ['id' => '60', 'kind' => 'unidad', 'name' => 'SOME <b>', 'jefatura' => 'Jefe/a de SOME'];
        $this->service()->apply($this->writeFacts($facts));

        $text = implode("\n", array_column($this->widgets('Ayuda'), 'content'));
        $this->assertStringContainsString('las unidades eran Farmacia y SOME &lt;b&gt;.', $text);
        $this->assertStringNotContainsString('@', $text, 'the page holds an address');
    }

    public function testAyudaSaysWhoPostsAndWhoChangesWhat(): void {
        $this->service()->apply($this->writeFacts(self::FACTS));

        $text = implode("\n", array_column($this->widgets('Ayuda'), 'content'));
        $this->assertStringContainsString('Las jefaturas y la Dirección también pueden elegir «Establecimiento»: ese aviso se notifica a todo el personal.', $text);
        $this->assertStringContainsString('La carpeta Recursos Humanos, si existe, también es restringida.', $text);
        $this->assertStringContainsString('En «Intranet», solo las jefaturas y la Dirección cambian «Inicio», los avisos del establecimiento y el menú.', $text);
    }

    public function testEditedFixedPagesAreKeptAndRemovedMenuEntriesStayRemoved(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        foreach (self::FIXED as $name) {
            $this->contents["/IntraVox/es/{$name}/{$name}.json"] = '{"edited":true}';
        }
        $this->navigationValue['items'] = array_slice($this->navigationValue['items'], 0, 2);

        $service->apply($this->writeFacts($this->renamed('SAPU Pozo Almonte')));

        foreach (self::FIXED as $name) {
            $this->assertSame('{"edited":true}', $this->contents["/IntraVox/es/{$name}/{$name}.json"]);
        }
        $this->assertSame([], array_intersect(self::FIXED, $this->titles()), 'an entry the editor removed came back');
    }

    public function testAyudaSaysNothingOfUnidadesWhenThereAreNone(): void {
        $facts = self::FACTS;
        $facts['teams'] = [];
        $this->service()->apply($this->writeFacts($facts));

        $text = implode("\n", array_column($this->widgets('Ayuda'), 'content'));
        $this->assertStringContainsString('donde están las páginas de esta intranet. Las carpetas Dirección', $text);
    }

    public function testAFileUnderAFixedPagesNameIsLeftAndGetsNoEntry(): void {
        $service = $this->service();
        $this->file('/IntraVox/es/Directorio', 'a file of the staff');

        $service->apply($this->writeFacts(self::FACTS));

        $this->assertSame('a file of the staff', $this->contents['/IntraVox/es/Directorio']);
        $this->assertNotContains('Directorio', $this->titles());
    }

    public function testARemovedPageIsWrittenAgainWithoutASecondMenuEntry(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        unset($this->nodes['/IntraVox/es/Ayuda/Ayuda.json']);

        $service->apply($this->src . '/facts.json');

        $this->assertNotNull($this->nodes['/IntraVox/es/Ayuda/Ayuda.json'] ?? null);
        $this->assertSame(1, count(array_keys($this->titles(), 'Ayuda', true)));
    }

    /** The widgets of the fixed page in the folder $name. */
    private function widgets(string $name): array {
        return $this->written("{$name}/{$name}.json")['layout']['rows'][0]['widgets'] ?? [[]];
    }

    /** The page JSON at $path under the language folder, or null. */
    private function written(string $path): ?array {
        return json_decode($this->contents['/IntraVox/es/' . $path] ?? 'null', true);
    }

    /** An aviso a person posted in the team folder $team. */
    private function aviso(string $team, string $name, string $content = 'Corte de agua'): string {
        $path = self::AVISOS . "/{$team}/{$name}";
        $this->dir($path);
        $this->file($path . "/{$name}.json", $content);
        return $path . "/{$name}.json";
    }

    public function testAvisosGetsAFolderForTheEstablishmentAndEachPublicTeam(): void {
        $this->service()->apply($this->writeFacts(self::FACTS));

        foreach (['Avisos', 'Avisos/Establecimiento', 'Avisos/Sector Norte', 'Avisos/Programa Cardiovascular', 'Avisos/Farmacia'] as $folder) {
            $page = $this->written($folder . '/' . basename($folder) . '.json');
            $this->assertSame(basename($folder), $page['title'] ?? null, "{$folder} has no page");
            $this->assertSame([true, false], [$page['settings']['allowReactions'], $page['settings']['allowComments']], "{$folder} does not take reactions and no comments");
            $news = $page['layout']['rows'][0]['widgets'][0];
            $this->assertSame([$folder, 'desc', 'modified'], [$news['sourcePath'], $news['sortOrder'], $news['sortBy']], "{$folder} does not list its avisos, newest first");
        }
        $this->assertNull($this->written('Avisos/Dirección/Dirección.json'), 'a private unidad got an avisos folder');
        $this->assertSame('page-avisos', $this->navigationValue['items'][0]['uniqueId'] ?? null, 'the menu does not open Avisos');
    }

    public function testTheAvisoTemplateHasADateATextAndAnImage(): void {
        $this->service()->apply($this->writeFacts(self::FACTS));

        $template = $this->written('_templates/aviso/aviso.json');
        $this->assertSame('Aviso', $template['title'] ?? null);
        $this->assertSame(['text', 'text', 'image'], array_column($template['layout']['rows'][0]['widgets'], 'type'));
        $this->assertStringStartsWith('Fecha:', $template['layout']['rows'][0]['widgets'][0]['content']);
        $this->assertSame([true, false], [$template['settings']['allowReactions'], $template['settings']['allowComments']]);
    }

    public function testATeamNameWithASlashIsOneFolder(): void {
        $this->service()->apply($this->writeFacts($this->norteBecomes(['name' => 'SOME/OIRS'])));

        $this->assertSame('Avisos/SOME-OIRS', $this->written('Avisos/SOME-OIRS/SOME-OIRS.json')['layout']['rows'][0]['widgets'][0]['sourcePath'] ?? null);
        $this->assertSame('Avisos/SOME-OIRS', $this->written('page-equipo-12/page-equipo-12.json')['layout']['rows'][0]['widgets'][1]['sourcePath'], 'the Team page reads another folder');
    }

    public function testEditedAvisoPagesAreKeptAndARemovedMenuEntryStaysRemoved(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->contents[self::AVISOS . '/Avisos.json'] = '{"edited":true}';
        $this->contents['/IntraVox/es/_templates/aviso/aviso.json'] = '{"edited":true}';
        array_shift($this->navigationValue['items']);

        $service->apply($this->src . '/facts.json');

        $this->assertSame('{"edited":true}', $this->contents[self::AVISOS . '/Avisos.json']);
        $this->assertSame('{"edited":true}', $this->contents['/IntraVox/es/_templates/aviso/aviso.json']);
        $this->assertNotContains('Avisos', $this->titles(), 'the entry the editor removed came back');
    }

    public function testARenamedTeamsAvisosMoveWithItsFolder(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->aviso('Sector Norte', 'corte');

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $this->assertSame('Corte de agua', $this->contents[self::AVISOS . '/Sector Oriente/corte/corte.json'] ?? null, 'the aviso did not move');
        $this->assertSame('Sector Oriente', $this->written('Avisos/Sector Oriente/Sector Oriente.json')['title'] ?? null);
        $this->assertSame('Avisos/Sector Oriente', $this->written('Avisos/Sector Oriente/Sector Oriente.json')['layout']['rows'][0]['widgets'][0]['sourcePath']);
        $this->assertArrayNotHasKey(self::AVISOS . '/Sector Norte', $this->nodes, 'the old folder is left');
    }

    public function testARenameIntoAFolderThatExistsLosesAndOverwritesNoAviso(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->dir(self::AVISOS . '/Sector Oriente');
        $this->file(self::AVISOS . '/Sector Oriente/Sector Oriente.json', '{"edited":true}');
        $this->aviso('Sector Oriente', 'corte', 'el que ya estaba');
        $this->aviso('Sector Norte', 'corte');
        foreach (['Sector Norte', 'Sector Oriente'] as $team) {
            $this->file(self::AVISOS . "/{$team}/nota.txt", "nota de {$team}");
            $this->dir(self::AVISOS . "/{$team}/images");
        }

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $this->assertSame('nota de Sector Oriente', $this->contents[self::AVISOS . '/Sector Oriente/nota.txt']);
        $this->assertSame('nota de Sector Norte', $this->contents[self::AVISOS . '/Sector Oriente/nota.txt-2'] ?? null);
        $this->assertArrayHasKey(self::AVISOS . '/Sector Norte/images', $this->nodes, 'the old folder page lost its images');
        $this->assertSame('el que ya estaba', $this->contents[self::AVISOS . '/Sector Oriente/corte/corte.json']);
        $this->assertSame('Corte de agua', $this->contents[self::AVISOS . '/Sector Oriente/corte-2/corte-2.json'] ?? null, 'the moved aviso is not listed beside it');
        $this->assertSame('{"edited":true}', $this->contents[self::AVISOS . '/Sector Oriente/Sector Oriente.json']);
        $this->assertSame('Sector Norte', $this->written('Avisos/Sector Norte/Sector Norte.json')['title'] ?? null, 'the old folder page is gone');
    }

    public function testARenameIntoAFolderWithoutItsPageMovesThePageThere(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->dir(self::AVISOS . '/Sector Norte/images');
        $this->file(self::AVISOS . '/Sector Norte/images/a.png', 'a');
        $this->dir(self::AVISOS . '/Sector Oriente');

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $holders = array_keys(array_filter(
            array_intersect_key($this->contents, $this->nodes),
            fn (string $content): bool => (json_decode($content)->uniqueId ?? null) === 'page-avisos-equipo-12'
        ));
        $this->assertSame([self::AVISOS . '/Sector Oriente/Sector Oriente.json'], $holders);
        $page = $this->written('Avisos/Sector Oriente/Sector Oriente.json');
        $this->assertSame('Sector Oriente', $page['title']);
        $this->assertSame('Avisos/Sector Oriente', $page['layout']['rows'][0]['widgets'][0]['sourcePath']);
        $this->assertArrayHasKey(self::AVISOS . '/Sector Oriente/images/a.png', $this->nodes);
        $this->assertSame('es/Avisos/Sector Oriente', $this->indexedPaths()['page-avisos-equipo-12']);
        $this->indexed = [];

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $this->assertSame([], $this->indexed, 'a repeat run wrote the index');
    }

    /**
     * @dataProvider interruptedSwapProvider
     */
    public function testTeamsThatSwapNamesSwapTheirAvisos(?string $stopBefore, bool $pageRemoved = false): void {
        $facts = $this->norteBecomes([]);
        $facts['teams'][1]['name'] = 'Sector Sur';
        $swapped = $this->norteBecomes(['name' => 'Sector Sur']);
        $swapped['teams'][1]['name'] = 'Sector Norte';
        $service = $this->service();
        $service->apply($this->writeFacts($facts));
        $this->aviso('Sector Norte', 'del-norte');
        $this->aviso('Sector Sur', 'del-sur');
        if ($pageRemoved) {
            unset($this->nodes[self::AVISOS . '/Sector Norte/Sector Norte.json']);
        }
        if ($stopBefore !== null) {
            $this->stopBefore = $stopBefore;
            $this->stoppedRun($service, $swapped);
        }

        $service->apply($this->writeFacts($swapped));

        $this->assertArrayHasKey(self::AVISOS . '/Sector Sur/del-norte/del-norte.json', $this->nodes);
        $this->assertArrayHasKey(self::AVISOS . '/Sector Norte/del-sur/del-sur.json', $this->nodes);
        $this->assertArrayNotHasKey(self::AVISOS . '/Sector Norte/del-norte/del-norte.json', $this->nodes);
    }

    public static function interruptedSwapProvider(): array {
        return [
            'in one run' => [null],
            'stopped with one folder placed' => ['move ' . self::AVISOS . '/_moving-30'],
            'stopped before the record is saved' => ['config team_pages'],
            'stopped with one folder placed, its page removed by staff' => ['move ' . self::AVISOS . '/_moving-30', true],
        ];
    }

    public function testARenameStoppedAtTheFolderPageTitleIsTakenUp(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->lockedWrites = 1;
        $this->atRefusal = fn () => $this->stop();
        $this->stoppedRun($service, $this->norteBecomes(self::ORIENTE));

        $service->apply($this->writeFacts($this->norteBecomes(self::ORIENTE)));

        $page = $this->written('Avisos/Sector Oriente/Sector Oriente.json');
        $this->assertSame('Sector Oriente', $page['title'] ?? null);
        $this->assertSame('Avisos/Sector Oriente', $page['layout']['rows'][0]['widgets'][0]['sourcePath']);
    }

    public function testARunStoppedAfterTheAvisosPageStillGetsItsMenuEntryOnce(): void {
        $service = $this->service();
        $this->stopBefore = 'create ' . self::AVISOS . '/Establecimiento/Establecimiento.json';
        $this->stoppedRun($service, self::FACTS);

        $service->apply($this->writeFacts(self::FACTS));

        $this->assertSame(1, count(array_keys($this->titles(), 'Avisos', true)));
    }

    public function testALeftoverFolderPageNeverMovesOntoTheFolderOfAnotherRenamedTeam(): void {
        $facts = $this->norteBecomes(self::ORIENTE);
        $facts['teams'][1]['name'] = 'Sector Norte';
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->dir(self::AVISOS . '/Sector Oriente');
        $this->aviso('Sector Norte', 'del-norte');
        $this->aviso('Programa Cardiovascular', 'del-programa');
        // The programme takes «Sector Norte» first, then the sector merges into «Sector Oriente».
        $facts['teams'] = [$facts['teams'][1], $facts['teams'][0]];

        $service->apply($this->writeFacts($facts));

        $this->assertArrayHasKey(self::AVISOS . '/Sector Oriente/del-norte/del-norte.json', $this->nodes);
        $this->assertArrayHasKey(self::AVISOS . '/Sector Norte/del-programa/del-programa.json', $this->nodes);

        $facts['teams'][1]['name'] = 'Sector Poniente';
        $service->apply($this->writeFacts($facts));

        $this->assertArrayHasKey(self::AVISOS . '/Sector Poniente/del-norte/del-norte.json', $this->nodes);
    }

    public function testARenamedTeamWhoseFolderOrPageStaffRemovedStillGetsItsAvisos(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        unset($this->nodes[self::AVISOS . '/Sector Norte/Sector Norte.json'], $this->nodes[self::AVISOS . '/Programa Cardiovascular']);
        $this->aviso('Sector Norte', 'corte');
        $facts = $this->norteBecomes(self::ORIENTE);
        $facts['teams'][1]['name'] = 'Programa Respiratorio';

        $service->apply($this->writeFacts($facts));

        $this->assertArrayHasKey(self::AVISOS . '/Sector Oriente/corte/corte.json', $this->nodes);
        $this->assertSame('Sector Oriente', $this->written('Avisos/Sector Oriente/Sector Oriente.json')['title'] ?? null);
        $this->assertSame('Programa Respiratorio', $this->written('Avisos/Programa Respiratorio/Programa Respiratorio.json')['title'] ?? null);
    }

    public function testFilesUnderTheCommandsFolderNamesAreLeftAlone(): void {
        $service = $this->service();
        $this->file(self::AVISOS, 'un archivo');
        $this->file('/IntraVox/es/_templates', 'otro');

        $service->apply($this->writeFacts(self::FACTS));

        $this->assertSame(['un archivo', 'otro'], [$this->contents[self::AVISOS], $this->contents['/IntraVox/es/_templates']]);
    }

    public function testAnUpgradeAddsAvisosBeforeEquiposOnce(): void {
        $equipos = ['id' => 'site-equipos', 'title' => 'Equipos', 'uniqueId' => null, 'url' => null, 'target' => null, 'children' => []];
        $this->navigationValue = ['items' => [$equipos]];
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        unset($this->nodes[self::AVISOS . '/Avisos.json']);

        $service->apply($this->src . '/facts.json');

        $this->assertSame(['Avisos', 'Equipos', ...self::FIXED], array_column($this->navigationValue['items'], 'title'));
    }

    public function testARemovedTeamsAvisosFolderStaysAndANewTeamGetsOne(): void {
        $service = $this->service();
        $service->apply($this->writeFacts(self::FACTS));
        $this->aviso('Sector Norte', 'corte');
        $facts = $this->without(0);
        $facts['teams'][] = ['id' => '77', 'kind' => 'unidad', 'name' => 'OIRS', 'jefatura' => 'Jefe/a de OIRS'];

        $service->apply($this->writeFacts($facts));

        $this->assertArrayHasKey(self::AVISOS . '/Sector Norte/corte/corte.json', $this->nodes);
        $this->assertSame('OIRS', $this->written('Avisos/OIRS/OIRS.json')['title'] ?? null);
    }

    /**
     * @dataProvider invalidFactsProvider
     */
    public function testInvalidFactsAreNamedAndNothingIsWritten(array $facts, string $message): void {
        $service = $this->service(self::LOOSE_HOME);

        try {
            $service->apply($this->writeFacts($facts));
            $this->fail('invalid facts were accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }

        $this->assertNothingWasWritten();
    }

    /** The tree and the config are untouched by a rejected run. */
    private function assertNothingWasWritten(): void {
        $this->assertSame([], $this->newFiles, 'a rejected run wrote a file');
        $this->assertSame([], array_filter($this->writes), 'a rejected run overwrote content');
        $this->assertSame([], $this->newFolders, 'a rejected run created a folder');
        $this->assertSame([], $this->configWrites, 'a rejected run recorded a fingerprint');
        $this->assertSame([], $this->events, 'a rejected run removed the loose file');
        $this->assertSame([], $this->pointerWrites, 'a rejected run moved the homepage');
    }

    /**
     * @return array<string,array{array,string}>
     */
    public static function invalidFactsProvider(): array {
        $facts = static fn (): array => json_decode(json_encode(self::FACTS, JSON_UNESCAPED_UNICODE), true);
        $broken = $facts();
        unset($broken['establishment']);
        $missingTeams = $facts();
        unset($missingTeams['teams']);
        $teamNotAnArray = $facts();
        $teamNotAnArray['teams'][1] = 'Sector Sur';
        $missingName = $facts();
        unset($missingName['establishment']['name']);
        $missingComuna = $facts();
        unset($missingComuna['establishment']['comuna']);
        $missingServicio = $facts();
        unset($missingServicio['establishment']['servicio']);
        $missingTeamField = $facts();
        unset($missingTeamField['teams'][1]['jefatura']);
        $badKind = $facts();
        $badKind['teams'][0]['kind'] = 'brigada';
        $badFolder = $facts();
        $badFolder['teams'][0]['folder'] = ['Sectores'];
        $nullFolder = $facts();
        $nullFolder['teams'][0]['folder'] = null;
        $missingApps = $facts();
        unset($missingApps['apps']);
        $badApps = $facts();
        $badApps['apps'][1] = 7;

        return [
            'missing establishment' => [$broken, 'Missing field: establishment'],
            'missing teams' => [$missingTeams, 'Missing field: teams'],
            'team not an object' => [$teamNotAnArray, 'Missing field: teams[1]'],
            'missing establishment.name' => [$missingName, 'Missing field: establishment.name'],
            'missing establishment.comuna' => [$missingComuna, 'Missing field: establishment.comuna'],
            'missing establishment.servicio' => [$missingServicio, 'Missing field: establishment.servicio'],
            'missing teams[1].jefatura' => [$missingTeamField, 'Missing field: teams[1].jefatura'],
            'invalid teams[0].kind' => [$badKind, 'Invalid field: teams[0].kind'],
            'folder that is no string' => [$badFolder, 'Invalid field: teams[0].folder'],
            'null folder' => [$nullFolder, 'Invalid field: teams[0].folder'],
            'missing apps' => [$missingApps, 'Missing field: apps'],
            'invalid apps' => [$badApps, 'Invalid field: apps'],
            'efemerides that is no string' => [['efemerides' => ['https://nube.example/a.ics']] + self::FACTS, 'Invalid field: efemerides'],
            'null efemerides' => [['efemerides' => null] + self::FACTS, 'Invalid field: efemerides'],
            'missing directory' => [array_diff_key(self::FACTS, ['directory' => 0]), 'Missing field: directory'],
            'missing directory.categories' => [['directory' => ['serviceAccounts' => 'service-accounts']] + self::FACTS, 'Missing field: directory.categories'],
            'no category' => [['directory' => ['categories' => [], 'serviceAccounts' => 'service-accounts']] + self::FACTS, 'Invalid field: directory.categories'],
            'a category that is no name' => [['directory' => ['categories' => ['cat-clinicos', 7], 'serviceAccounts' => 'service-accounts']] + self::FACTS, 'Invalid field: directory.categories'],
            'missing directory.serviceAccounts' => [['directory' => ['categories' => ['cat-clinicos']]] + self::FACTS, 'Missing field: directory.serviceAccounts'],
        ];
    }

    public function testBadJsonIsNamedAndNothingIsWritten(): void {
        $path = $this->writeFacts(null);

        try {
            $this->service()->apply($path);
            $this->fail('invalid JSON was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame("Not valid JSON: {$path}", $e->getMessage());
        }

        $this->assertNothingWasWritten();
    }

    public function testAnUnreadableFactsFileIsNamed(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Failed to read: ' . $this->src . '/missing.json');
        $this->service()->apply($this->src . '/missing.json');
    }
}
