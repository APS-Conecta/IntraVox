<?php
declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;

/**
 * es is the deployment's default language, and --skip-demo means NO content
 * (L1-02 + L1-03).
 *
 * The phantom-tree generators this pins shut: setup used to special-case
 * nl/en detection (a Chilean install detected 'en') and create a boilerplate
 * tree in the detected language even under --skip-demo, so a fresh managed
 * install had a language folder full of English boilerplate before the seed
 * ever ran — content the developer never chose. Bare mode: the groupfolder,
 * groups and grants converge, and the tree is left to the import.
 */
class SetupServiceBareModeTest extends TestCase {

    use Harness\BuildsSetupService;

    private const MARKER = 'admin_access_provisioned';

    public function testDetectionIsEsRegardlessOfSystemLanguage(): void {
        $folders = [];
        $files = [];
        $store = ['system_default_language' => 'nl'];
        $service = $this->setupService($this->configRemembering($store), $folders, $files);

        self::assertSame('es', $service->detectDefaultLanguage(), 'a Dutch system language must not map to nl');

        $store['system_default_language'] = 'es_CL';
        self::assertSame('es', $service->detectDefaultLanguage(), 'es is the default regardless of detection');
    }

    public function testBareSetupCreatesNoContent(): void {
        $store = [];
        $folders = [];
        $files = [];
        $service = $this->setupService($this->configRemembering($store), $folders, $files);

        $result = $service->setupSharedFolder(true);

        self::assertTrue($result['success'], 'bare setup must still converge infrastructure');
        self::assertSame([], $folders, 'bare setup must create no language folder and no _resources/_templates');
        self::assertSame([], $files, 'bare setup must write no home.json');
        self::assertSame('true', $store[self::MARKER] ?? null, 'bare setup still completes provisioning (the marker is written)');
    }

    public function testFullSetupCreatesTheEsBoilerplateTree(): void {
        $store = [];
        $folders = [];
        $files = [];
        $service = $this->setupService($this->configRemembering($store), $folders, $files);

        $result = $service->setupSharedFolder();

        self::assertTrue($result['success']);
        self::assertContains('es', $folders, 'full mode lands the boilerplate tree in es (L1-02), never en');
        self::assertNotContains('en', $folders);
        self::assertContains('home.json', $files);
        self::assertSame($service->getDefaultHomePageContent('es')['title'], $this->written['home.json']['title'] ?? null);
        self::assertContains('_resources', $folders);
        self::assertContains('_templates', $folders);
    }
}
