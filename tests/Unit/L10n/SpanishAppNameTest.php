<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Tests\Unit\L10n;

use PHPUnit\Framework\TestCase;

/**
 * The app is «Inicio» for Spanish staff (IntraVox#188): a Spanish text may say «IntraVox» only
 * when the administration page alone shows it, where the project, its licence notice, its export
 * files and its Team folder are named on purpose. The administration page's notices about a
 * saved video server have their Spanish too (IntraVox#200).
 */
class SpanishAppNameTest extends TestCase {
    private const ROOT = __DIR__ . '/../../../';

    /** What builds the administration page, and nothing else. */
    private const ADMINISTRATION = [
        'src/components/AdminSettings.vue',
        'src/components/SupportSettings.vue',
        'src/composables/useSubscriptionNudge.js',
    ];

    /** @return array<string, array{string}> the file the server reads and the one the browser loads */
    public static function translationFiles(): array {
        return ['server' => ['l10n/es.json'], 'browser' => ['l10n/es.js']];
    }

    /** @dataProvider translationFiles */
    public function testNoTextForStaffNamesIntraVox(string $file): void {
        $named = array_filter($this->translations($file), static fn (string|array $text): bool => str_contains(implode((array)$text), 'IntraVox'));
        $this->assertNotEmpty($named, "$file: no text names IntraVox, so this check reads nothing");

        $forStaff = array_filter(array_keys($named), fn (string $source): bool => !$this->isAdministrationOnly($source));

        $this->assertSame([], array_values($forStaff), "$file: say «Inicio» in the Spanish of these texts");
    }

    /** @dataProvider translationFiles */
    public function testTheMissingFolderTextNamesInicio(string $file): void {
        $text = $this->translations($file)['IntraVox folder not found. Please check that you have access to the IntraVox Team folder.'] ?? '';

        $this->assertStringContainsString('Inicio', $text, "$file: the text has its Spanish");
    }

    /** @dataProvider translationFiles */
    public function testTheVideoServerNoticesHaveTheirSpanish(string $file): void {
        foreach ([
            '%s: commercial platform. Consider privacy-friendly alternatives such as PeerTube.' => 'plataforma comercial',
            '%s: this platform has significant tracking and privacy concerns. Consider using PeerTube instead.' => 'rastreo y privacidad',
        ] as $source => $spanish) {
            $text = $this->translations($file)[$source] ?? '';

            $this->assertStringContainsString($spanish, $text, "$file: «{$source}» has its Spanish");
            $this->assertSame(1, substr_count($text, '%s'), "$file: «{$source}» names the server once");
        }
    }

    /** The file's texts by their English source; es.js wraps the same JSON object in a call. */
    private function translations(string $file): array {
        $content = file_get_contents(self::ROOT . $file);
        $object = json_decode(substr($content, strpos($content, '{'), strrpos($content, '}') - strpos($content, '{') + 1), true, 512, JSON_THROW_ON_ERROR);
        return $object['translations'] ?? $object;
    }

    /** Whether the administration page's files are the ones that show $source; a text no file shows is not. */
    private function isAdministrationOnly(string $source): bool {
        $literal = "'" . addcslashes(preg_replace('/^_(.+)_::_.+_$/s', '$1', $source), "'") . "'";
        $files = array_keys(array_filter($this->sources(), static fn (string $code): bool => str_contains($code, $literal)));
        return $files !== [] && array_diff($files, self::ADMINISTRATION) === [];
    }

    /** @return array<string, string> the app's code by path */
    private function sources(): array {
        static $sources = [];
        if ($sources === []) {
            foreach (['src', 'lib', 'templates'] as $folder) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . $folder, \FilesystemIterator::SKIP_DOTS)) as $path => $info) {
                    $sources[substr($path, strlen(self::ROOT))] = file_get_contents($path);
                }
            }
        }
        return $sources;
    }
}
