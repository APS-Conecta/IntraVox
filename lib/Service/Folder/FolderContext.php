<?php

declare(strict_types=1);

namespace OCA\IntraVox\Service\Folder;

use OCA\IntraVox\Service\Language\LanguageResolver;
use OCA\IntraVox\Service\LanguageService;
use OCA\IntraVox\Service\Locator\PageLocator;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IConfig;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\L10N\IFactory;

/**
 * The explicit folder/location substrate of IntraVox — the ground every page
 * domain stands on.
 *
 * One explicit, injectable object for what PageService's collaborators once
 * reached back into it for.
 *
 * DI-FIRST-CLASS: the substrate atoms are constructor dependencies, so the
 * container builds it and any consumer injects it. It owns the atoms (the mount
 * walk, the user's language, the #75 real-content probe) and the composition on
 * them (read folder, write target, effective language, path helpers).
 *
 * Two test-only seams remain as optional constructor params: an explicit
 * $intraVoxOverride folder (so a fixture injects a fake mount without wiring a
 * real user-folder walk) and the readLanguageFolder/languageFolder closures (so
 * the not-yet-migrated subclasses that override those seams wholesale keep
 * winning). Production/DI passes null for all three → the real mount walk + the
 * owned composition.
 *
 * The user id is deliberately NOT captured once: see userId(). Binding it at
 * construction is correct for HTTP and wrong for everything else, which is how
 * every occ command came to fail with "User not logged in".
 *
 * NEVER owns page lookup for mutation or the #70 permission decision. Its only
 * page-lookup touch is inside the read-only #75 real-content probe, where the
 * homepage pointer resolves via PageLocator::locateViaIndex with
 * findPageByUniqueId as the fallback — one touch, still read-only.
 */
final class FolderContext {

    private string $userId;

    /**
     * Per-scan memo of resolveLanguageHomepageData() results, keyed by the
     * language folder's path. One content-status scan reads the same home.json
     * up to FOUR times — hasHomepage + hasRealContent per language folder, PLUS
     * hasRealContent again from effectiveLanguage()'s candidate walk — each doing
     * a raw getContent()+json_decode. This memo collapses that to ONE read+decode
     * per folder (measured ~2/3 of the endpoint's cold cost).
     *
     * DELIBERATELY NOT a long-lived cache. It is null except while a scan is in
     * flight (beginHomepageProbeScan/endHomepageProbeScan bracket it), so it can
     * never carry a decoded homepage across a mutation within the same request —
     * the failure mode a FolderContext-resident, invalidator-gated cache would
     * have, because the mutation callers that matter invalidate with a non-null
     * pageId and skip the request-cache clear. Values are ?array; a resolved-null
     * homepage is stored as the false sentinel so "resolved to nothing" is not
     * re-read as "not memoised yet".
     *
     * @var array<string, array|false>|null
     */
    private ?array $homepageProbeMemo = null;

    /**
     * @param ?string $userId the current user (null/'' = logged out). Captured at
     *   CONSTRUCTION time, which is too early for any non-HTTP entry point: an occ
     *   command calls IUserSession::setUser() in execute(), long after the DI
     *   container built this object, so the value would be '' forever and every
     *   folder lookup would throw "User not logged in". Pass $userSession as well
     *   and the empty case is re-resolved from the session on each call instead.
     * @param ?IUserSession $userSession late-binding fallback for exactly that
     *   case. Only consulted when $userId is empty, so an explicitly supplied user
     *   (tests, and any caller acting on someone else's behalf) still wins.
     * @param ?Folder $intraVoxOverride test seam: an explicit mount folder that
     *   short-circuits the real user-folder walk. Null in production/DI.
     * @param ?\Closure $readLanguageFolder getReadLanguageFolder seam. FolderContext
     *   owns the SAME composition (readLanguageFolderComposed), but this seam is
     *   honoured when supplied so the subclasses that override getReadLanguageFolder
     *   WHOLESALE keep winning. Null = owned composition.
     * @param ?\Closure $languageFolder getLanguageFolder seam. Same story
     *   (languageFolderComposed). Null = owned composition.
     * @param ?IFactory $l10nFactory Nextcloud's answer to a person's language, asked for the
     *   account $userManager knows. Production/DI passes both; without them (test seams)
     *   the account's own stored language is read.
     */
    public function __construct(
        private IRootFolder $rootFolder,
        ?string $userId,
        private IConfig $config,
        private LanguageService $languageService,
        private LanguageResolver $language,
        private PageLocator $locator,
        private ?Folder $intraVoxOverride = null,
        private ?\Closure $readLanguageFolder = null,
        private ?\Closure $languageFolder = null,
        private ?IUserSession $userSession = null,
        private ?IL10N $l10n = null,
        private ?IFactory $l10nFactory = null,
        private ?IUserManager $userManager = null,
    ) {
        $this->userId = $userId ?? '';
    }

    // Optional IL10N: test seams build this class directly; the factory passes it.
    private function t(string $text): string {
        return $this->l10n?->t($text) ?? $text;
    }

    /**
     * The current user id, resolved as late as possible.
     *
     * The constructor value wins when it is set — that is the HTTP path, and it is
     * also how a caller acts on behalf of a specific user. Only when it is empty do
     * we ask the session, which is what makes occ commands work: they log a user in
     * during execute(), after this object already exists.
     */
    private function userId(): string {
        if ($this->userId !== '') {
            return $this->userId;
        }
        return $this->userSession?->getUser()?->getUID() ?? '';
    }

    /**
     * The group folder's mount name (review L1-01) — the one fact, read from
     * MountName; exposed here so the services that already hold a FolderContext
     * (enricher, metadata) need no second dependency.
     */
    public function mountName(): string {
        return MountName::fromConfig($this->config)->get();
    }

    /**
     * The mounted IntraVox folder (formerly the getIntraVoxFolder seam). Uses the
     * user's mounted folder view so GroupFolder ACLs apply; throws "not logged in"
     * without a user, and a specific "folder not found" when the mount is missing
     * or is not a folder. A test $intraVoxOverride short-circuits the walk.
     */
    public function intraVox(): Folder {
        // The override MUST come first — before the userId guard — so a fixture
        // with an empty userId but an explicit mount returns the fake rather than
        // throwing "not logged in" (matching the old injected seam closure that
        // ignored userId entirely).
        if ($this->intraVoxOverride !== null) {
            return $this->intraVoxOverride;
        }
        $userId = $this->userId();
        if (!$userId) {
            throw new \Exception($this->t('You are not logged in.'));
        }
        $userFolder = $this->rootFolder->getUserFolder($userId);
        try {
            $node = $userFolder->get($this->mountName());
        } catch (NotFoundException $e) {
            throw new \Exception($this->t('IntraVox folder not found. Please check that you have access to the IntraVox Team folder.'));
        }
        if (!$node instanceof Folder) {
            throw new \Exception($this->t('IntraVox folder not found. Please check that you have access to the IntraVox Team folder.'));
        }
        return $node;
    }

    /** The language Nextcloud gives $userId (forced, own, browser's, server default), as a base code; null = the current user. */
    public function userLanguage(?string $userId = null): string {
        $userId ??= $this->userId();
        if (!$userId) {
            return LanguageResolver::DEFAULT_LANGUAGE;
        }
        $lang = $this->l10nFactory?->getUserLanguage($this->userManager?->get($userId))
            ?? $this->config->getUserValue($userId, 'core', 'lang', LanguageResolver::DEFAULT_LANGUAGE);
        // Base-code extraction + malformed-value guard (Phase 9: LanguageResolver).
        return $this->language->baseLanguageCode($lang);
    }

    /** The language Nextcloud gives without an account (forced, else the server's default), as a base code. */
    public function serverLanguage(): string {
        return $this->language->baseLanguageCode($this->l10nFactory?->getUserLanguage());
    }

    /**
     * The write-target language folder for the current user, creating the
     * language (or default) folder on miss. Honours the getLanguageFolder seam
     * closure when supplied (so wholesale subclass overrides win); otherwise runs
     * the owned composition.
     */
    public function languageFolder() {
        if ($this->languageFolder !== null) {
            return ($this->languageFolder)();
        }
        return $this->languageFolderComposed();
    }

    /**
     * The create-on-miss write-target composition, owned here; verbatim from
     * PageService::getLanguageFolder(). Split out so languageFolder() can prefer an
     * injected seam without duplicating the body.
     */
    private function languageFolderComposed() {
        $baseFolder = $this->intraVox();
        $lang = $this->userLanguage();

        try {
            return $baseFolder->get($lang);
        } catch (NotFoundException $e) {
            if ($lang !== LanguageResolver::DEFAULT_LANGUAGE) {
                try {
                    return $baseFolder->get(LanguageResolver::DEFAULT_LANGUAGE);
                } catch (NotFoundException $e2) {
                    return $baseFolder->newFolder(LanguageResolver::DEFAULT_LANGUAGE);
                }
            }
            return $baseFolder->newFolder($lang);
        }
    }

    /**
     * The language a user is actually SHOWN (recommended-language fallback #75),
     * or null when nothing serveable. Composition owned here; verbatim from
     * PageService::resolveEffectiveLanguage().
     */
    public function effectiveLanguage(): ?string {
        $candidates = $this->language->candidateOrder(
            $this->userLanguage(),
            $this->languageService->getPrimaryLanguage()
        );

        $baseFolder = $this->intraVox();
        foreach ($candidates as $code) {
            try {
                $folder = $baseFolder->get($code);
            } catch (NotFoundException $e) {
                continue;
            }
            if ($folder instanceof Folder && $this->hasRealContent($folder)) {
                return $code;
            }
        }
        return null;
    }

    /**
     * The content folder for READING for the current user (#75 own ->
     * recommended -> floor), or NULL when no language folder with real
     * content serves. Reads never create (L2-02): the old fallback to the
     * create-on-miss write target silently materialized an en/ folder on
     * the first read of a contentless install — the read-time twin of the
     * setup boilerplate. NULL means nothing serves THIS reader's chain —
     * not that no content exists: by-id lookups pass it straight to
     * PageLocator, which skips the first choice and still scans every
     * language folder (#90 — a direct, shared or feed link resolves
     * wherever the page lives). Per-language surfaces degrade to their
     * no-content shapes (empty list, empty tree, fallback notice); write
     * flows create via languageFolder() or an explicit ensure. Honours the
     * getReadLanguageFolder seam closure when supplied; otherwise runs the
     * owned composition.
     */
    public function readLanguageFolder(): ?Folder {
        if ($this->readLanguageFolder !== null) {
            return ($this->readLanguageFolder)();
        }
        return $this->readLanguageFolderComposed();
    }

    /**
     * The #75 read-folder composition, owned here; verbatim from
     * PageService::getReadLanguageFolder() except the L2-02 change: no
     * fallback to the write target — nothing serveable reads as null.
     */
    private function readLanguageFolderComposed(): ?Folder {
        $lang = $this->effectiveLanguage();
        if ($lang === null) {
            return null;
        }
        try {
            $folder = $this->intraVox()->get($lang);
            if ($folder instanceof Folder) {
                return $folder;
            }
        } catch (NotFoundException $e) {
            // The probed folder vanished between effectiveLanguage() and
            // here — reads as no content; never fall through to a create.
        }
        return null;
    }

    /**
     * The language folder for a given code — READ-ONLY, no create (L2-02).
     *
     * Every caller is a read flow (homepage resolution, tree build); a
     * missing folder now reads as "no content in this language" (null)
     * instead of silently creating the code — or worse, creating/falling
     * back to the DEFAULT folder and serving its content under a path
     * claiming another language (the silent fallback the tree's permission
     * comment at PageTreeService had to work around). Write flows create
     * through languageFolder() or their own explicit ensure.
     */
    public function languageFolderByCode(string $lang): ?Folder {
        try {
            $folder = $this->intraVox()->get($lang);
        } catch (NotFoundException $e) {
            return null;
        }
        return $folder instanceof Folder ? $folder : null;
    }

    /**
     * The language folder for a WRITE, by code (review L3-04): the one
     * guarded-create every write flow shares. Exists → it; missing and the
     * mount is creatable → created; missing and read-only → NotFound, so a
     * read-only member never triggers a failing newFolder() (issue #70).
     * Reads use languageFolderByCode() (never create, L2-02).
     *
     * @throws NotFoundException when the folder is missing and cannot be created
     */
    public function writeLanguageFolder(string $code): Folder {
        $base = $this->intraVox();
        if ($base->nodeExists($code)) {
            $node = $base->get($code);
            if ($node instanceof Folder) {
                return $node;
            }
            throw new NotFoundException('Language folder is not a folder: ' . $code);
        }
        if (!$base->isCreatable()) {
            throw new NotFoundException('Language folder does not exist and cannot be created: ' . $code);
        }
        return $base->newFolder($code);
    }

    /**
     * Which language content folder $folder sits in, or null. Verbatim from
     * PageService::languageOfFolder() (delegates to PageLocator with the root).
     */
    public function languageOfFolder(Folder $folder): ?string {
        return $this->locator->languageOfFolder($this->intraVox(), $folder);
    }

    /**
     * The IntraVox-root-relative path of $folder. Verbatim from
     * PageService::getRelativePathFromRoot().
     */
    public function relativePathFromRoot($folder): string {
        return $this->locator->relativePathFromRoot($this->intraVox(), $folder);
    }

    /**
     * Whether a language folder holds a REAL (editor-authored) homepage, as
     * opposed to an auto-generated placeholder or no homepage at all — the #75
     * real-content probe (formerly PageService::languageFolderHasRealContent,
     * injected as the hasRealContent closure). Public because getLanguageContentStatus
     * consumes it.
     *
     * A homepage counts as real when it exists, parses, and does NOT carry the
     * `_generated` marker written by LanguageHomepageService / demo-data.
     */
    public function hasRealContent(Folder $langFolder): bool {
        $data = $this->resolveLanguageHomepageData($langFolder);
        if ($data === null) {
            return false;
        }
        return empty($data['_generated']);
    }

    /**
     * Whether a language folder has a homepage AT ALL — real OR an auto/placeholder
     * one (`_generated`). The "active language" signal (formerly
     * PageService::languageFolderHasHomepage). Public because getLanguageContentStatus
     * consumes it.
     */
    public function hasHomepage(Folder $langFolder): bool {
        return $this->resolveLanguageHomepageData($langFolder) !== null;
    }

    /**
     * Resolve the homepage JSON for a language folder regardless of storage form
     * (configurable homepage). Verbatim from PageService::resolveLanguageHomepageData.
     * Checks, in order: (1) a `homepage.json` pointer -> the designated page's JSON;
     * (2) the legacy loose `home.json`; (3) a normalized `home/home.json` folder page.
     * Read-only; the only page-lookup touch (locateViaIndex, falling back to
     * findPageByUniqueId) is via PageLocator.
     */
    private function resolveLanguageHomepageData(Folder $langFolder): ?array {
        // Serve from the per-scan memo when a content-status scan is in flight.
        // Outside a scan ($homepageProbeMemo === null) this is a straight read,
        // so nothing is cached beyond the bracketed scan.
        if ($this->homepageProbeMemo !== null) {
            $memoKey = $langFolder->getPath();
            if (array_key_exists($memoKey, $this->homepageProbeMemo)) {
                $hit = $this->homepageProbeMemo[$memoKey];
                return $hit === false ? null : $hit;
            }
            $data = $this->resolveLanguageHomepageDataUncached($langFolder);
            $this->homepageProbeMemo[$memoKey] = $data ?? false;
            return $data;
        }
        return $this->resolveLanguageHomepageDataUncached($langFolder);
    }

    /**
     * Begin a content-status probe scan: enable the per-scan homepage memo so the
     * hasHomepage/hasRealContent/effectiveLanguage reads of the same home.json
     * share one decode. MUST be paired with endHomepageProbeScan() in a finally so
     * the memo never outlives the scan. Idempotent-safe: a nested begin keeps the
     * outer scan's memo rather than dropping warmed entries.
     */
    public function beginHomepageProbeScan(): void {
        if ($this->homepageProbeMemo === null) {
            $this->homepageProbeMemo = [];
        }
    }

    /** End the scan and discard the per-scan homepage memo. */
    public function endHomepageProbeScan(): void {
        $this->homepageProbeMemo = null;
    }

    /**
     * The raw resolve, unmemoised. Verbatim from PageService::resolveLanguage-
     * HomepageData; resolveLanguageHomepageData() wraps it with the per-scan memo.
     */
    private function resolveLanguageHomepageDataUncached(Folder $langFolder): ?array {
        // 1. Pointer.
        try {
            $pointerFile = $langFolder->nodeExists('homepage.json') ? $langFolder->get('homepage.json') : null;
            if ($pointerFile instanceof File) {
                $ptr = json_decode($pointerFile->getContent(), true);
                $uid = is_array($ptr) ? ($ptr['homepageUniqueId'] ?? null) : null;
                if (is_string($uid) && $uid !== '') {
                    // Index first: the walk below reads every page in the
                    // language tree (302ms on a 429-folder `nl`), and
                    // effectiveLanguage() probes each candidate language, so
                    // every authenticated read paid it before doing any work.
                    //
                    // The hit must sit INSIDE $langFolder: findByUniqueId()
                    // treats language as a tie-break, not a filter, and one id
                    // may exist in two languages — so an unguarded hit could
                    // resolve where the scoped walk finds nothing, flipping
                    // hasRealContent(). The guard keeps the fast path a strict
                    // subset of the walk. locateViaIndex() verifies the uniqueId
                    // against disk, and a throw is contained here so it can
                    // never carry the pointer into the home.json fallback below
                    // — a different page. @see HomepagePointerIndexFallbackTest
                    try {
                        $hit = $this->locator->locateViaIndex(fn(): Folder => $this->intraVox(), $uid, $langFolder);
                    } catch (\Throwable $e) {
                        $hit = null;
                    }
                    $inScope = $hit !== null
                        && str_starts_with($hit['file']->getPath(), $langFolder->getPath() . '/');
                    $target = $inScope ? $hit : $this->locator->findPageByUniqueId($langFolder, $uid);
                    if ($target !== null && isset($target['file'])) {
                        $data = json_decode($target['file']->getContent(), true);
                        if (is_array($data) && isset($data['title'])) {
                            return $data;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // Fall through to loose/normalized forms.
        }

        // 2. Legacy loose home.json.
        try {
            if ($langFolder->nodeExists('home.json')) {
                $homeFile = $langFolder->get('home.json');
                if ($homeFile instanceof File) {
                    $data = json_decode($homeFile->getContent(), true);
                    if (is_array($data) && isset($data['title'])) {
                        return $data;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Fall through.
        }

        // 3. Normalized home/home.json.
        try {
            if ($langFolder->nodeExists('home')) {
                $homeFolder = $langFolder->get('home');
                if ($homeFolder instanceof Folder && $homeFolder->nodeExists('home.json')) {
                    $inner = $homeFolder->get('home.json');
                    if ($inner instanceof File) {
                        $data = json_decode($inner->getContent(), true);
                        if (is_array($data) && isset($data['title'])) {
                            return $data;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // Fall through.
        }

        return null;
    }
}
