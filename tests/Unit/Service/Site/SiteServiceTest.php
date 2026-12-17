<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service\Site;

use OCA\IntraVox\Service\HomepageService;
use OCA\IntraVox\Service\Homepage\HomepageResolverService;
use OCA\IntraVox\Service\Locator\PageLocator;
use OCA\IntraVox\Service\PageIndexService;
use OCA\IntraVox\Service\Site\SiteService;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsCacheFixtures;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsFolderFixtures;
use OCA\IntraVox\Tests\Unit\Service\Harness\BuildsL10n;
use OCP\Files\File;
use OCP\Files\FileInfo;
use OCP\Files\Folder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The site command's first slice (ticket IntraVox#37, spec IntraVox#34 «The
 * site command»): the facts read and validated whole, «Inicio» written into
 * its own page folder, the homepage pointed at it, the loose «Inicio» file
 * gestion-aio wrote removed with its content as the first fingerprint
 * baseline, and the fingerprint of what the run writes recorded for ticket
 * #42. The language folder side is recording doubles (the ManagedTreeImporter
 * pattern: writes are counted, so «writes nothing» is an assertion, not a
 * hope); the homepage pointer side is the real resolver over the harness
 * FolderContext, with a HomepageService mock that holds the pointer like the
 * real one does, so the second run takes the resolver's own already-home
 * short-circuit.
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
        ],
        'apps' => ['files', 'calendar', 'spreed'],
    ];

    /** What gestion-aio's welcome step wrote at the language root before this command existed. */
    private const LOOSE_HOME = '{"uniqueId":"page-aps-00000001-0000-4000-8000-000000000001","title":"Inicio","language":"es","layout":{"rows":[{"columns":1,"widgets":[{"type":"heading","content":"Bienvenida","level":3},{"type":"heading","content":"SUR Chanavayita","level":1},{"type":"text","content":"Iquique · Servicio de Salud Tarapacá"}]}]}}';

    private string $src;
    /** @var array<string,File|Folder> every node by its path */
    private array $nodes = [];
    /** @var array<string,int> putContent() calls per file path */
    private array $writes = [];
    /** @var array<string,int> newFile() calls per file path */
    private array $newFiles = [];
    /** @var array<string,int> newFolder() calls per folder path */
    private array $newFolders = [];
    /** @var array<int,string> delete() calls, by file path */
    private array $deleted = [];
    /** @var array<int,array{string,string}> setAppValue() calls, as [key, value] */
    private array $configWrites = [];
    /** @var array<string,string> the app config the IConfig mock holds */
    private array $configValues = [];
    /** @var array<int,array{string,?string}> setHomepageUniqueId() calls, as [uniqueId, language] */
    private array $pointerWrites = [];
    private ?string $pointer = null;

    protected function setUp(): void {
        $this->src = sys_get_temp_dir() . '/site-' . bin2hex(random_bytes(4));
        mkdir($this->src);
        $this->nodes = [];
        $this->writes = [];
        $this->newFiles = [];
        $this->newFolders = [];
        $this->deleted = [];
        $this->configWrites = [];
        $this->configValues = [];
        $this->pointerWrites = [];
        $this->pointer = null;
    }

    protected function tearDown(): void {
        exec('rm -rf ' . escapeshellarg($this->src));
    }

    /**
     * «Inicio» as the spec writes it: title «Inicio», the establishment's name
     * as its heading, «comuna · servicio de salud» as the line under it.
     */
    private function expectedInicio(): string {
        $e = self::FACTS['establishment'];
        return json_encode([
            'uniqueId' => 'page-inicio',
            'title' => 'Inicio',
            'layout' => ['rows' => [[
                'columns' => 1,
                'widgets' => [
                    ['type' => 'heading', 'column' => 1, 'order' => 1, 'level' => 2, 'content' => $e['name']],
                    ['type' => 'text', 'column' => 1, 'order' => 2, 'content' => $e['comuna'] . ' · ' . $e['servicio']],
                ],
            ]]],
        ], JSON_UNESCAPED_UNICODE);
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
        $file->method('getContent')->willReturnCallback(fn (): string => $this->contents[$path] ?? '');
        $file->method('putContent')->willReturnCallback(function (string $new) use ($path): void {
            $this->contents[$path] = $new;
            $this->writes[$path] = ($this->writes[$path] ?? 0) + 1;
        });
        $file->method('delete')->willReturnCallback(function () use ($path): void {
            unset($this->nodes[$path]);
            $this->deleted[] = $path;
        });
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
            $child = $this->file($path . '/' . $n, (string)$content);
            $this->newFiles[$path . '/' . $n] = ($this->newFiles[$path . '/' . $n] ?? 0) + 1;
            return $child;
        });
        $folder->method('getDirectoryListing')->willReturnCallback(function () use ($path): array {
            $depth = substr_count($path, '/');
            return array_values(array_filter(
                $this->nodes,
                fn ($p): bool => is_string($p) && str_starts_with($p, $path . '/') && substr_count($p, '/') === $depth + 1,
                ARRAY_FILTER_USE_KEY
            ));
        });
        $this->nodes[$path] = $folder;
        return $folder;
    }

    /** The service over the Spanish language folder, with $looseHome at its root when given. */
    private function service(?string $looseHome): SiteService {
        $es = $this->dir('/IntraVox/es');
        if ($looseHome !== null) {
            $this->file('/IntraVox/es/home.json', $looseHome);
        }
        $base = $this->dir('/IntraVox');
        $this->nodes['/IntraVox/es'] = $es;
        $this->nodes['/IntraVox'] = $base;

        $homepageService = $this->createMock(HomepageService::class);       $homepageService->method('getHomepageUniqueId')->willReturnCallback(fn (): ?string => $this->pointer);
        $homepageService->method('setHomepageUniqueId')->willReturnCallback(function (string $uniqueId, ?string $language = null): void {
            $this->pointerWrites[] = [$uniqueId, $language];
            $this->pointer = $uniqueId;
        });

        $config = $this->createMock(IConfig::class);
        $config->method('getAppValue')->willReturnCallback(fn (string $app, string $key, string $default = ''): string => $this->configValues[$key] ?? $default);
        $config->method('setAppValue')->willReturnCallback(function (string $app, string $key, string $value): void {
            $this->configWrites[] = [$key, $value];
            $this->configValues[$key] = $value;
        });

        $folders = $this->fakeFolderContext(intraVox: $base, userLanguage: 'es', primaryLanguage: 'es', languageFolder: $es);

        return new SiteService(
            $folders,
            new HomepageResolverService(
                $homepageService,
                $folders,
                new PageLocator($this->createMock(PageIndexService::class), $this->createMock(LoggerInterface::class)),
                $this->fakeCacheInvalidator(),
                $this->englishL10n()
            ),
            $config
        );
    }

    public function testTheFirstRunWritesInicioIntoItsOwnFolderAndPointsTheHomepageAtIt(): void {
        $this->service(self::LOOSE_HOME)->apply($this->writeFacts(self::FACTS));

        $this->assertStringContainsString('/es/inicio/inicio.json', implode(',', array_keys($this->nodes)), 'Inicio is not in its own page folder');
        $this->assertSame(1, $this->newFolders['/IntraVox/es/inicio'] ?? 0, 'the inicio folder was not created once');
        $this->assertSame(1, $this->newFiles['/IntraVox/es/inicio/inicio.json'] ?? 0, 'the page was not written once');
        $this->assertSame($this->expectedInicio(), $this->contents['/IntraVox/es/inicio/inicio.json'] ?? '', 'the page is not the spec\'s Inicio');
        $this->assertSame(['/IntraVox/es/home.json'], $this->deleted, 'the loose Inicio gestion-aio wrote was not removed');
        $this->assertArrayNotHasKey('/IntraVox/es/home.json', $this->nodes);
        $this->assertSame(
            [['inicio_fingerprint', hash('sha256', $this->expectedInicio())], ['inicio_baseline', hash('sha256', self::LOOSE_HOME)]],
            $this->configWrites,
            'the written page\'s fingerprint is not recorded and the loose content is not the first baseline'
        );
        $this->assertSame([['page-inicio', 'es']], $this->pointerWrites, 'the homepage was not pointed at the new page');
    }

    public function testASecondRunWithTheSameFactsWritesNothing(): void {
        $service = $this->service(self::LOOSE_HOME);
        $service->apply($this->writeFacts(self::FACTS));
        $service->apply($this->src . '/facts.json');

        $this->assertSame(1, $this->newFiles['/IntraVox/es/inicio/inicio.json'] ?? 0, 'the second run wrote the page again');
        $this->assertSame([], array_filter($this->writes), 'the second run overwrote content');
        $this->assertSame(1, $this->newFolders['/IntraVox/es/inicio'] ?? 0, 'the second run created a folder');
        $this->assertSame(['/IntraVox/es/home.json'], $this->deleted, 'the second run deleted something');
        $this->assertSame(2, count($this->configWrites), 'the second run recorded a fingerprint');
        $this->assertSame([['page-inicio', 'es']], $this->pointerWrites, 'the second run moved the homepage pointer');
    }

    public function testFactsChangedRewriteThePageAndItsFingerprint(): void {
        $service = $this->service(self::LOOSE_HOME);
        $service->apply($this->writeFacts(self::FACTS));
        $changed = json_decode(json_encode(self::FACTS, JSON_UNESCAPED_UNICODE), true);
        $changed['establishment']['name'] = 'SAPU Pozo Almonte';
        $changed['establishment']['comuna'] = 'Pozo Almonte';

        $service->apply($this->writeFacts($changed));

        $this->assertSame(1, $this->writes['/IntraVox/es/inicio/inicio.json'] ?? 0, 'the changed facts did not rewrite the page');
        $this->assertSame(1, $this->newFiles['/IntraVox/es/inicio/inicio.json'] ?? 0, 'the rewrite created a second file');
        $this->assertStringContainsString('SAPU Pozo Almonte', $this->contents['/IntraVox/es/inicio/inicio.json'] ?? '', 'the page kept the old establishment');
        $this->assertSame(
            [['inicio_fingerprint', hash('sha256', $this->expectedInicio())], ['inicio_baseline', hash('sha256', self::LOOSE_HOME)], ['inicio_fingerprint', hash('sha256', $this->contents['/IntraVox/es/inicio/inicio.json'])]],
            $this->configWrites,
            'the rewritten page\'s fingerprint was not recorded'
        );
        $this->assertSame([['page-inicio', 'es']], $this->pointerWrites, 'the rewrite moved the homepage pointer');
    }

    public function testAFreshInstallWithoutALooseInicioRecordsNoBaseline(): void {
        $this->service(null)->apply($this->writeFacts(self::FACTS));

        $this->assertSame(1, $this->newFiles['/IntraVox/es/inicio/inicio.json'] ?? 0);
        $this->assertSame([], $this->deleted);
        $this->assertSame([['inicio_fingerprint', hash('sha256', $this->expectedInicio())]], $this->configWrites);
        $this->assertSame([['page-inicio', 'es']], $this->pointerWrites);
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

    /** The tree, the config and the pointer are untouched by a rejected run. */
    private function assertNothingWasWritten(): void {
        $this->assertSame([], $this->newFiles, 'a rejected run wrote a file');
        $this->assertSame([], array_filter($this->writes), 'a rejected run overwrote content');
        $this->assertSame([], $this->newFolders, 'a rejected run created a folder');
        $this->assertSame([], $this->deleted, 'a rejected run deleted the loose file');
        $this->assertSame([], $this->configWrites, 'a rejected run recorded a fingerprint');
        $this->assertSame([], $this->pointerWrites, 'a rejected run moved the homepage pointer');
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
            'missing apps' => [$missingApps, 'Missing field: apps'],
            'invalid apps' => [$badApps, 'Invalid field: apps'],
        ];
    }

    public function testBadJsonIsNamedAndNothingIsWritten(): void {
        $path = $this->writeFacts(null);

        try {
            $this->service(self::LOOSE_HOME)->apply($path);
            $this->fail('invalid JSON was accepted');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame("Not valid JSON: {$path}", $e->getMessage());
        }

        $this->assertNothingWasWritten();
    }

    public function testAnUnreadableFactsFileIsNamed(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Failed to read: ' . $this->src . '/missing.json');
        $this->service(self::LOOSE_HOME)->apply($this->src . '/missing.json');
    }
}
