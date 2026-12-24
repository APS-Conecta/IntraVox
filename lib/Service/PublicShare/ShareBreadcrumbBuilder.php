<?php
declare(strict_types=1);

namespace OCA\IntraVox\Service\PublicShare;

use OCA\IntraVox\Service\Homepage\HomepageResolverService;
use OCA\IntraVox\Service\PageIndexService;
use OCA\IntraVox\Service\Path\HomeCrumbLabel;
use OCA\IntraVox\Service\SetupService;
use OCP\Files\File;

/**
 * Builds the breadcrumb an anonymous share visitor sees, extracted verbatim
 * from PublicShareController (controller split, PR-B).
 *
 * It was 232 lines of filesystem walking, JSON parsing and three-layer
 * fallback sitting in an HTTP controller — the single largest block in either
 * controller, and the clearest case of logic that is not about HTTP at all.
 *
 * Why it cannot reuse PageService::getBreadcrumb: that one answers "where is
 * this page in the site", starting at the language root. A share answers
 * "where is this page inside what was shared", and the visitor must never be
 * told about ancestors above the share scope — not even their names. So the
 * walk starts at the scope root and the language folder is skipped.
 *
 * Contract:
 *   - Paths are Unicode-normalised (NFC) before comparison, when intl is
 *     available. Without it the comparison still runs, just unnormalised.
 *   - Every filesystem read is individually wrapped: a missing or corrupt
 *     navigation.json, home.json or page JSON degrades to a folder-name
 *     breadcrumb instead of failing the request.
 *   - The home entry of a language-root share is the homepage
 *     HomepageResolverService names, labelled by HomeCrumbLabel.
 *   - The language segment is identified by length (2-3 chars) at index 0,
 *     which is how the rest of IntraVox recognises it too.
 *   - A page that IS the scope root returns a single-entry breadcrumb.
 */
final class ShareBreadcrumbBuilder {
    public function __construct(
        private SetupService $setupService,
        private HomepageResolverService $homepageResolver,
        private PageIndexService $pageIndex,
    ) {
    }

    /**
     * @param array<string, mixed> $pageData
     * @return array<int, array<string, mixed>>
     */
    public function build(array $pageData, string $shareScopePath, string $language): array {
        $pagePath = $pageData['path'] ?? '';
        if (empty($pagePath)) {
            return [];
        }

        // Normalize paths for Unicode-safe comparison
        if (function_exists('normalizer_normalize')) {
            $pagePath = \Normalizer::normalize($pagePath, \Normalizer::FORM_C) ?: $pagePath;
            $shareScopePath = \Normalizer::normalize($shareScopePath, \Normalizer::FORM_C) ?: $shareScopePath;
        }

        // shareScopePath is relative path like "nl" or "nl/afdeling" or "nl/afdeling/hr"
        $pathParts = explode('/', $pagePath);

        $breadcrumb = [];

        // Get GroupFolder for system-level page lookup
        $groupFolder = null;
        try {
            $groupFolder = $this->setupService->getSharedFolder();
        } catch (\Exception $e) {
            // Fall back to folder names only
        }

        // Determine if this is a language-root share (scope is just the language, e.g. "en")
        $isLanguageRootShare = !str_contains($shareScopePath, '/');

        if ($isLanguageRootShare) {
            // Language-root share: add actual Home page as first breadcrumb item
            $homepageId = 'home';
            $navData = null;
            if ($groupFolder !== null) {
                try {
                    $langFolder = $groupFolder->get($language);
                    if ($langFolder instanceof \OCP\Files\Folder) {
                        $homepageId = $this->homepageResolver->getHomepageUniqueId($language, $langFolder);
                    }
                } catch (\Exception $e) {
                    // No language folder — no homepage to link
                }
                try {
                    $navPath = $language . '/navigation.json';
                    if ($groupFolder->nodeExists($navPath)) {
                        $navFile = $groupFolder->get($navPath);
                        $navData = $navFile instanceof File ? json_decode($navFile->getContent(), true, 64) : null;
                    }
                } catch (\Exception $e) {
                    // No menu — the homepage's own title labels the entry
                }
            }
            // The index answers with another language's row when this one has none;
            // that title is above the share's scope.
            $row = $this->pageIndex->findByUniqueId($homepageId, $language);
            $homeTitle = HomeCrumbLabel::of(
                $navData,
                $homepageId,
                ($row['language'] ?? null) === $language ? ($row['title'] ?? null) : null
            );
            $homeUniqueId = $homepageId === 'home' ? null : $homepageId;

            // Check if the current page IS the home page
            $isHomePage = ($pagePath === $language || $pagePath === $language . '/home'
                || ($homeUniqueId !== null && ($pageData['uniqueId'] ?? null) === $homeUniqueId));

            $breadcrumb[] = [
                'uniqueId' => $homeUniqueId,
                'title' => $homeTitle,
                'path' => $language,
                'url' => $isHomePage ? null : ($homeUniqueId ? '#' . $homeUniqueId : null),
                'current' => $isHomePage,
            ];

            if ($isHomePage) {
                return $breadcrumb;
            }
        } else {
            // Subfolder share: add the share scope root page as "Home" breadcrumb
            $scopeRootUniqueId = null;
            $scopeFolderName = basename($shareScopePath);
            $scopeRootTitle = ucfirst(str_replace('-', ' ', $scopeFolderName));
            if ($groupFolder !== null) {
                try {
                    $scopeJsonPath = $shareScopePath . '/' . $scopeFolderName . '.json';
                    if ($groupFolder->nodeExists($scopeJsonPath)) {
                        $scopeFile = $groupFolder->get($scopeJsonPath);
                        $scopeContent = $scopeFile->getContent();
                        $scopeData = json_decode($scopeContent, true, 64);
                        if ($scopeData && isset($scopeData['uniqueId'])) {
                            $scopeRootUniqueId = $scopeData['uniqueId'];
                            $scopeRootTitle = $scopeData['title'] ?? $scopeRootTitle;
                        }
                    }
                } catch (\Exception $e) {
                    // Fall through
                }
            }

            // Check if the current page IS the scope root page
            $isScopeRoot = ($pagePath === $shareScopePath);

            $breadcrumb[] = [
                'uniqueId' => $scopeRootUniqueId,
                'title' => $scopeRootTitle,
                'path' => $shareScopePath,
                'url' => $isScopeRoot ? null : ($scopeRootUniqueId ? '#' . $scopeRootUniqueId : null),
                'current' => $isScopeRoot,
            ];

            if ($isScopeRoot) {
                return $breadcrumb;
            }
        }

        // Walk through page path parts, only include items within the share scope
        $accumulatedPath = '';
        $scopeReached = false;

        foreach ($pathParts as $index => $part) {
            if (!empty($accumulatedPath)) {
                $accumulatedPath .= '/';
            }
            $accumulatedPath .= $part;

            // Skip language folder (already covered by root breadcrumb)
            if ($index === 0 && strlen($part) >= 2 && strlen($part) <= 3) {
                continue;
            }

            // For language-root shares, all items after the language are in scope
            // For subfolder shares, wait until we PASS the share scope (root is already in breadcrumb)
            if (!$isLanguageRootShare) {
                if ($accumulatedPath === $shareScopePath) {
                    // This is the scope root, already added as first breadcrumb — skip
                    continue;
                }
                if (!str_starts_with($accumulatedPath, $shareScopePath . '/')) {
                    // Not yet within share scope
                    continue;
                }
            }

            $isLastItem = ($index === count($pathParts) - 1);

            if ($isLastItem) {
                // Current page
                $breadcrumb[] = [
                    'uniqueId' => $pageData['uniqueId'] ?? null,
                    'title' => $pageData['title'] ?? ucfirst(str_replace('-', ' ', $part)),
                    'path' => $pagePath,
                    'url' => null,
                    'current' => true,
                ];
            } else {
                // Parent — try to find the page JSON in the GroupFolder
                $parentPage = null;
                if ($groupFolder !== null) {
                    try {
                        $jsonPath = $accumulatedPath . '/' . $part . '.json';
                        if ($groupFolder->nodeExists($jsonPath)) {
                            $jsonFile = $groupFolder->get($jsonPath);
                            $content = $jsonFile->getContent();
                            $data = json_decode($content, true, 64);
                            if ($data && isset($data['uniqueId'], $data['title'])) {
                                $parentPage = $data;
                            }
                        }
                    } catch (\Exception $e) {
                        // Fall through to folder name fallback
                    }
                }

                if ($parentPage) {
                    $breadcrumb[] = [
                        'uniqueId' => $parentPage['uniqueId'],
                        'title' => $parentPage['title'],
                        'path' => $accumulatedPath,
                        'url' => '#' . $parentPage['uniqueId'],
                        'current' => false,
                    ];
                } else {
                    $breadcrumb[] = [
                        'uniqueId' => null,
                        'title' => ucfirst(str_replace('-', ' ', $part)),
                        'path' => $accumulatedPath,
                        'url' => null,
                        'current' => false,
                    ];
                }
            }
        }

        return $breadcrumb;
    }
}
