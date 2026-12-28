<?php
declare(strict_types=1);

namespace OCA\IntraVox\Service;

use OCA\IntraVox\Service\Write\PageFiles;
use OCP\DB\Exception as DBException;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\Folder;
use OCP\IConfig;
use OCP\IUserSession;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use OCP\IGroupManager;
use OCA\IntraVox\Service\Folder\MountName;
use OCA\IntraVox\Service\GroupFolders\GroupFoldersGateway;
use OCA\IntraVox\Service\Language\LanguageResolver;
use OCP\App\IAppManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\Process\Process;

class SetupService {
    private const ADMIN_GROUP = 'IntraVox Admins';
    private const EDITOR_GROUP = 'IntraVox Editors';
    private const USER_GROUP = 'IntraVox Users';
    private const APP_ID = 'intravox';

    /**
     * Marks that first-install provisioning has happened.
     *
     * Everything guarded by this runs once and then leaves the administrator
     * alone: seeding IntraVox Admins from the Nextcloud admins, and adding the
     * admin group and IntraVox's groups to the group folder with their rights.
     * Both used to be re-applied on every app update, which meant a deliberate
     * change could not survive one (#113, and for removed groups gestion-aio#112).
     */
    private const ADMINS_SEEDED_KEY = 'admin_access_provisioned';

    private IRootFolder $rootFolder;
    private IConfig $config;
    private LoggerInterface $logger;
    private IUserSession $userSession;
    private IShareManager $shareManager;
    private IGroupManager $groupManager;
    private LanguageService $languageService;
    private IAppManager $appManager;
    private LanguageResolver $languageResolver;

    /**
     * Per-request memo of groupfolder ids by mount point name.
     * array_key_exists, not isset: "no such folder" must be cached too.
     *
     * @var array<string, int|null>
     */
    private array $groupFolderIdCache = [];
    private GroupFoldersGateway $groupFolders;
    private MountName $mountName;

    public function __construct(
        IRootFolder $rootFolder,
        IConfig $config,
        LoggerInterface $logger,
        IUserSession $userSession,
        IShareManager $shareManager,
        IGroupManager $groupManager,
        LanguageService $languageService,
        IAppManager $appManager,
        LanguageResolver $languageResolver,
        ?GroupFoldersGateway $groupFolders = null,
        ?MountName $mountName = null
    ) {
        $this->rootFolder = $rootFolder;
        $this->config = $config;
        $this->logger = $logger;
        $this->userSession = $userSession;
        $this->shareManager = $shareManager;
        $this->groupManager = $groupManager;
        $this->languageService = $languageService;
        $this->languageResolver = $languageResolver;
        // Optional so the many manual constructions in tests and occ keep working;
        // built on demand from the same dependencies when absent.
        $this->groupFolders = $groupFolders ?? new GroupFoldersGateway($appManager, $logger);
        $this->mountName = $mountName ?? MountName::fromConfig($config);
        $this->appManager = $appManager;
    }

    /**
     * The deployment's default content language (L1-02, M4 es-only KISS).
     *
     * Always 'es': this deployment is Spanish-only by decision — «we will
     * just write in Spanish in es, we do not need the rest of languages».
     * The former nl/en system-language detection mapped a Chilean install
     * to 'en' and fed the phantom-tree generators; detection is dead, the
     * deployment decision wins. Bundled demo data for es does not exist yet
     * (L1-15, deferred post-promotion), so the demo-import branch that
     * defaults here degrades gracefully (hasBundledDemoData('es') is false
     * → warning, no import — DemoDataService never throws for this).
     */
    public function detectDefaultLanguage(): string {
        return 'es';
    }

    /**
     * Check if the GroupFolders app is installed and enabled
     */
    public function isGroupFoldersAppEnabled(): bool {
        return $this->appManager->isEnabledForUser('groupfolders');
    }

    /**
     * Setup IntraVox groupfolder
     *
     * @param bool $bare L1-03 bare mode — converge the groupfolder, groups
     *   and grants ONLY: no boilerplate home.json, no _resources/_templates,
     *   no template copies. The seam's managed installs pass --skip-demo
     *   (bare); the admin API endpoint keeps full mode (an explicit admin
     *   action). Language trees arrive with real content via import.
     * @param bool $scan start the background scan; false when the caller ends with rescanGroupfolderSync() (#242)
     * @return array{success: bool, error?: string} Returns success status and optional error key for translation
     */
    public function setupSharedFolder(bool $bare = false, bool $scan = true): array {
        try {
            $this->logger->info('=== STEP 1: Starting IntraVox groupfolder setup ===');

            // Check if GroupFolders app is enabled first
            if (!$this->isGroupFoldersAppEnabled()) {
                $this->logger->error('GroupFolders app is not installed or enabled');
                return [
                    'success' => false,
                    'error' => 'groupfolders_app_not_enabled',
                ];
            }

            // First, ensure the required groups exist
            $this->logger->info('=== STEP 2: Ensuring groups exist ===');
            $this->ensureGroupsExist();
            $this->logger->info('=== STEP 2: Groups exist check completed ===');

            // Create or get groupfolder
            $this->logger->info('=== STEP 3: Creating or getting groupfolder ===');
            $groupfolder = $this->createOrGetGroupfolder();

            if ($groupfolder === null) {
                $this->logger->error('Failed to create or get groupfolder');
                return [
                    'success' => false,
                    'error' => 'groupfolder_creation_failed',
                ];
            }
            ['id' => $folderId, 'created' => $created] = $groupfolder;
            $this->logger->info("=== STEP 3: Groupfolder ID obtained: {$folderId} ===");

            // Configure groupfolder permissions
            $this->logger->info('=== STEP 4: Configuring groupfolder permissions ===');
            $this->configureGroupfolderPermissions($folderId, $created);
            $this->logger->info('=== STEP 4: Permissions configured ===');

            // Get the folder object
            $this->logger->info('=== STEP 5: Getting folder object ===');
            $folder = $this->getGroupfolderObject($folderId);
            $this->logger->info('=== STEP 5: Folder object obtained ===');

            if ($folder === null) {
                $this->logger->error('Failed to access groupfolder');
                return [
                    'success' => false,
                    'error' => 'groupfolder_access_failed',
                ];
            }

            // Create default content — full mode only. Bare (L1-03) leaves
            // the tree to the import: no language folder, no boilerplate
            // home, no _resources/_templates.
            if (!$bare) {
                $this->logger->info('=== STEP 6: Creating default content ===');
                $this->createDefaultContent($folder);
                $this->logger->info('=== STEP 6: Default content created ===');
            } else {
                $this->logger->info('=== STEP 6: Bare mode — no default content (L1-03) ===');
            }

            // Scan folder to update file cache asynchronously
            if ($scan) {
                $this->logger->info('=== STEP 7: Starting async folder scan ===');
                $this->groupFolders->scanAsync($folderId);
                $this->logger->info('=== STEP 7: Async scan initiated ===');
            }

            // Provisioning is done. From here on the administrator owns who is
            // in IntraVox Admins and what the admin group may do in the Team
            // folder; app updates no longer overrule either (#113). Written
            // last on purpose: a run that fails halfway retries in full rather
            // than leaving the install half-provisioned.
            $this->config->setAppValue(self::APP_ID, self::ADMINS_SEEDED_KEY, 'true');

            $this->logger->info('=== SETUP COMPLETE: IntraVox groupfolder setup completed successfully ===');
            return ['success' => true];

        } catch (\Exception $e) {
            $this->logger->error('=== SETUP FAILED: Exception caught ===');
            $this->logger->error('Failed to setup IntraVox groupfolder: ' . $e->getMessage());
            $this->logger->error('Stack trace: ' . $e->getTraceAsString());
            return [
                'success' => false,
                'error' => 'setup_exception',
            ];
        }
    }

    /**
     * Ensure required groups exist and add current user to admin group
     */
    private function ensureGroupsExist(): void {
        foreach ([self::ADMIN_GROUP, self::EDITOR_GROUP, self::USER_GROUP] as $groupId) {
            $this->logger->info("Checking if group exists: {$groupId}");
            if (!$this->groupManager->groupExists($groupId)) {
                $this->logger->info("Group does not exist, creating: {$groupId}");
                $this->groupManager->createGroup($groupId);
                $this->logger->info("Created group: {$groupId}");
            } else {
                $this->logger->info("Group already exists: {$groupId}");
            }
        }

        // Seed IntraVox Admins from the Nextcloud admins — ONCE, at first
        // install, so the app cannot end up unmanageable if whoever installed
        // it leaves.
        //
        // This used to run on every update, which quietly took the decision
        // away from the administrator: removing someone from IntraVox Admins
        // worked until the next app update put them back
        // ([#113](https://github.com/nextcloud/IntraVox/issues/113)). Knowledge
        // management and server administration are different roles, and which
        // people hold which is not ours to keep deciding.
        //
        // Existing installations are unaffected: the marker is written on the
        // first run after upgrading too, so nobody loses access — the
        // overwriting simply stops.
        if ($this->isProvisioned()) {
            $this->logger->info('IntraVox Admins already seeded; leaving group membership to the administrator');
            return;
        }

        $ncAdminGroup = $this->groupManager->get('admin');
        $adminGroup = $this->groupManager->get(self::ADMIN_GROUP);
        if ($ncAdminGroup !== null && $adminGroup !== null) {
            foreach ($ncAdminGroup->getUsers() as $ncAdmin) {
                if (!$adminGroup->inGroup($ncAdmin)) {
                    $adminGroup->addUser($ncAdmin);
                    $this->logger->info("Seeded NC admin '{$ncAdmin->getUID()}' into " . self::ADMIN_GROUP . " group");
                }
            }
        }

        // The marker is written once, at the end of setupSharedFolder(), so
        // that both this and configureGroupfolderPermissions() see the same
        // answer for "is this the first run".
    }

    /** Whether first-install provisioning has happened (ADMINS_SEEDED_KEY). */
    private function isProvisioned(): bool {
        return $this->config->getAppValue(self::APP_ID, self::ADMINS_SEEDED_KEY, 'false') === 'true';
    }

    /** @return array{id: int, created: bool}|null the groupfolder's ID and whether this call created it */
    private function createOrGetGroupfolder(): ?array {
        return $this->createOrGetGroupfolderByName($this->mountName->get());
    }

    /**
     * Give the group folder IntraVox's groups and their rights, on the first
     * provisioning run or when this run created the folder. Safe on every install
     * and update: otherwise it leaves the folder's groups alone.
     *
     * Fails loud (L1-04): a permission write that cannot be completed now
     * propagates to setupSharedFolder()'s catch, which returns success:false —
     * so the seam's FATAL guard can fire. The previous log-and-swallow shipped
     * half-configured installs (groupfolder exists, nobody has a mount) with
     * green logs and success=true — the silent-green class gestion exists
     * never to repeat. Only the duplicate-group DBException is tolerated,
     * because a first run may meet a folder set up before: by a run that failed
     * halfway, or before the marker existed.
     */
    private function configureGroupfolderPermissions(int $folderId, bool $created): void {
        // Both halves of #113 read the same marker, and it is written only
        // after all of setupSharedFolder() succeeds -- so a run that fails
        // halfway is retried in full rather than half-provisioned.
        //
        // Once provisioned, a group folder that was already there keeps the groups
        // and rights the administrator left it: re-adding a removed group gives it
        // Groupfolders' default, every permission (gestion-aio#112). A folder this
        // run created gets IntraVox's groups and rights, or nobody could reach it.
        if ($this->isProvisioned() && !$created) {
            $this->logger->info('IntraVox already provisioned; leaving the group folder\'s groups to the administrator');
            return;
        }

        $this->logger->info("Getting FolderManager for permissions configuration...");
        // Setup-only group wiring: addApplicableGroup/setGroupPermissions have
        // no gateway wrapper because nothing else calls them. Reached through
        // the gateway's escape hatch so there is still exactly one place that
        // resolves FolderManager (GFG-0).
        $groupfolderManager = $this->groupFolders->folderManager();

        // Define groups to configure
        $groupsToAdd = [
            ['name' => 'admin', 'permissions' => \OCP\Constants::PERMISSION_ALL],
            ['name' => self::ADMIN_GROUP, 'permissions' => \OCP\Constants::PERMISSION_ALL],
            ['name' => self::EDITOR_GROUP, 'permissions' => \OCP\Constants::PERMISSION_READ | \OCP\Constants::PERMISSION_UPDATE | \OCP\Constants::PERMISSION_CREATE],
            ['name' => self::USER_GROUP, 'permissions' => \OCP\Constants::PERMISSION_READ],
        ];

        foreach ($groupsToAdd as $groupConfig) {
            $groupName = $groupConfig['name'];
            $permissions = $groupConfig['permissions'];

            // Try to add group - ignore duplicate entry errors (idempotent)
            try {
                $this->logger->info("Adding group '{$groupName}' to groupfolder {$folderId}...");
                $groupfolderManager->addApplicableGroup($folderId, $groupName);
                $this->logger->info("Group '{$groupName}' added successfully");
            } catch (DBException $e) {
                if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
                    // Group already exists: a run that failed halfway, or a folder set up before the marker
                    $this->logger->info("Group '{$groupName}' already exists in groupfolder (set up before)");
                } else {
                    // Re-throw other exceptions
                    throw $e;
                }
            }

            $this->logger->info("Setting permissions for '{$groupName}'...");
            $groupfolderManager->setGroupPermissions($folderId, $groupName, $permissions);

            $permissionType = ($permissions === \OCP\Constants::PERMISSION_ALL) ? 'full' : 'read';
            $this->logger->info("Granted {$permissionType} permissions to: {$groupName}");
        }
    }

    /**
     * Get the groupfolder's `files` Folder object.
     *
     * Preferred: resolve through a member's MOUNTED view — the same mechanism the
     * whole runtime uses (PageService::getIntraVoxFolder(), Navigation/Footer/
     * HomepageService). This is storage-backend agnostic, so it works with primary
     * object storage, where the internal `/__groupfolders/{id}/files` path is not a
     * resolvable node on the root view (issue #71). The returned node's getPath()
     * NOTE: the returned node's getPath() is the MOUNT path
     * (`/<uid>/files/<mountPoint>/...`), NOT the internal
     * `/__groupfolders/{id}/files/...` path. An earlier version of this comment
     * claimed the opposite; verified false against the live groupfolder on dev,
     * where getSharedFolder()->getPath() returns `/Femke/files/IntraVox`. Only
     * the raw fallback below yields the internal path. Path-parsing callers
     * must therefore not assume `__groupfolders` appears in the path — see
     * tests/Integration/GroupFolderResolutionTest.
     *
     * Fallback: the legacy raw storage walk. It works on LOCAL primary storage and
     * is kept so no currently-working install can regress.
     *
     * @return \OCP\Files\Folder|null The groupfolder `files` folder, or null.
     */
    private function getGroupfolderObject(int $folderId) {
        // Preferred: mounted view of a member user (object-storage safe).
        $uid = $this->resolveGroupfolderMemberUser();
        if ($uid !== null) {
            try {
                $userFolder = $this->rootFolder->getUserFolder($uid);
                $node = $userFolder->get($this->mountName->get());
                if ($node instanceof Folder) {
                    $this->logger->info("Resolved IntraVox groupfolder via mounted view of user '{$uid}'");
                    return $node;
                }
                $this->logger->warning("Mounted '" . $this->mountName->get() . "' node for user '{$uid}' is not a folder; falling back to raw path");
            } catch (\Exception $e) {
                $this->logger->warning("Could not resolve groupfolder via user '{$uid}': " . $e->getMessage() . ' — falling back to raw path');
            }
        } else {
            $this->logger->warning('No member user available to mount the IntraVox groupfolder; falling back to raw path');
        }

        // Fallback: legacy raw storage walk (__groupfolders/<id>/files). Works on
        // local primary storage; preserves existing behaviour there.
        try {
            $groupfoldersRoot = $this->rootFolder->get('__groupfolders');
            $groupfolderMeta = $groupfoldersRoot->get((string)$folderId);
            $folder = $groupfolderMeta->get('files');
            $this->logger->info('Resolved IntraVox groupfolder via raw __groupfolders path (fallback)');
            return $folder;
        } catch (\Exception $e) {
            $this->logger->error('Failed to get groupfolder object (mount unavailable and raw path not accessible): ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Pick a user who is a member of the IntraVox groupfolder, so its mount exists
     * in that user's filesystem view. Prefers a WRITE member (Admins/Editors) since
     * setup and demo import need to write.
     *   1. The current session user, if it is a member (web-UI demo import).
     *   2. Any enabled member of 'IntraVox Admins', then 'IntraVox Editors' (OCC /
     *      repair-step context, where there is no session user).
     * Returns null if none can be found (caller falls back to the raw path).
     *
     * `protected` only to give unit tests a seam; no runtime behaviour depends on it.
     */
    protected function resolveGroupfolderMemberUser(): ?string {
        // 1. Session user (web request) — must be a member so the mount is present.
        $sessionUser = $this->userSession->getUser();
        if ($sessionUser !== null && $this->isGroupfolderMember($sessionUser->getUID())) {
            return $sessionUser->getUID();
        }

        // 2. First available enabled member of the write-capable groups (OCC).
        foreach ([self::ADMIN_GROUP, self::EDITOR_GROUP] as $groupId) {
            $group = $this->groupManager->get($groupId);
            if ($group === null) {
                continue;
            }
            foreach ($group->getUsers() as $member) {
                if ($member->isEnabled()) {
                    return $member->getUID();
                }
            }
        }
        return null;
    }

    /**
     * Whether a user belongs to any IntraVox groupfolder group (Admins/Editors/Users).
     * These app groups are exactly the folder's applicable groups (bound in
     * configureGroupfolderPermissions()), so membership here means the mount exists.
     *
     * `protected` only to give unit tests a seam.
     */
    protected function isGroupfolderMember(string $uid): bool {
        foreach ([self::ADMIN_GROUP, self::EDITOR_GROUP, self::USER_GROUP] as $groupId) {
            if ($this->groupManager->isInGroup($uid, $groupId)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get the IntraVox groupfolder
     */
    public function getSharedFolder() {
        return $this->getGroupfolderByName($this->mountName->get());
    }

    /**
     * Resolve a groupfolder id by mount point name, once per request.
     *
     * getAllFolders() is three unbounded queries plus an object per row, and
     * getSharedFolder() has 37 call sites across controllers and services —
     * several of them on the page-render path. Walking every groupfolder on
     * the instance that many times per request is the enterprise blocker; on
     * an instance with thousands of team folders it dominates page load.
     *
     * Only the id lookup is memoised. The Folder node it resolves to is
     * deliberately NOT cached: that object is user-view dependent, and this
     * service is used both from request scope and from occ.
     *
     * @return int|null Highest matching folder id, or null if there is none.
     */
    private function groupFolderIdByName(string $folderName): ?int {
        if (array_key_exists($folderName, $this->groupFolderIdCache)) {
            return $this->groupFolderIdCache[$folderName];
        }

        // The walk itself lives in GroupFoldersGateway (SE-1). This local cache
        // stays because callers here also memoise "not found" between setup steps.
        $folderId = $this->groupFolders->findFolderIdByMountPoint($folderName);

        $this->groupFolderIdCache[$folderName] = $folderId;

        return $folderId;
    }

    /**
     * Get a groupfolder by name (generic)
     */
    private function getGroupfolderByName(string $folderName) {
        try {
            $folderId = $this->groupFolderIdByName($folderName);

            if ($folderId === null) {
                throw new \Exception("Groupfolder '{$folderName}' not found.");
            }

            // Note: getGroupfolderObject() resolves primarily via the member's
            // mounted view (get by MOUNT-POINT NAME == the groupfolder name). In the
            // pathological case of two groupfolders both named 'IntraVox', the mounted
            // view may resolve a different one than the highest-id chosen above. We
            // intentionally prefer the mounted view, because every runtime page/nav/
            // footer operation resolves the same way — keeping setup consistent with
            // reads. $folderId is still used by the raw-path fallback.
            $result = $this->getGroupfolderObject($folderId);
            if ($result === null) {
                throw new \Exception("Groupfolder '{$folderName}' not accessible.");
            }
            return $result;

        } catch (\Exception $e) {
            throw new \Exception("Groupfolder '{$folderName}' not accessible: " . $e->getMessage());
        }
    }

    /**
     * Create default content in the IntraVox folder
     *
     * @param Folder $folder The IntraVox groupfolder
     * @param string|null $language If provided, only create content for this language. If null, uses detected default language.
     */
    private function createDefaultContent($folder, ?string $language = null): void {
        try {
            $languages = $language !== null ? [$language] : [$this->detectDefaultLanguage()];

            foreach ($languages as $lang) {
                try {
                    $langFolder = $folder->get($lang);
                    $this->logger->info("Language folder '{$lang}' already exists");
                } catch (NotFoundException $e) {
                    $langFolder = $folder->newFolder($lang);
                    $this->logger->info("Created language folder: {$lang}");
                }

                // Create default homepage for each language
                try {
                    $langFolder->get('home.json');
                    $this->logger->info("home.json already exists in {$lang}, skipping");
                } catch (NotFoundException $e) {
                    $this->createDefaultHomePageViaAPI($langFolder, $lang);
                }

                // Create _resources folder for shared media
                try {
                    $langFolder->get('_resources');
                    $this->logger->info("_resources folder already exists in {$lang}");
                } catch (NotFoundException $e) {
                    $langFolder->newFolder('_resources');
                    $this->logger->info("Created _resources folder in {$lang}");
                }

                // Create _templates folder for page templates
                try {
                    $langFolder->get('_templates');
                    $this->logger->info("_templates folder already exists in {$lang}");
                } catch (NotFoundException $e) {
                    $langFolder->newFolder('_templates');
                    $this->logger->info("Created _templates folder in {$lang}");
                }
            }

            $this->logger->info('Created default content in IntraVox folder');
        } catch (\Exception $e) {
            $this->logger->warning('Could not create default content: ' . $e->getMessage());
            // Non-fatal, continue anyway
        }
    }

    /**
     * Create default homepage via Nextcloud Files API
     */
    private function createDefaultHomePageViaAPI($folder, string $lang): void {
        $content = $this->getDefaultHomePageContent($lang);

        // Create file via Nextcloud Files API to ensure filecache is updated
        PageFiles::create($folder, 'home.json', $content);
        $this->logger->info("Created default homepage for language: {$lang}");
    }

    /**
     * Get default homepage content for a specific language.
     *
     * THE single source of the welcome boilerplate (L1-14): LanguageHomepageService
     * delegates here — its former verbatim copy is deleted. The '_generated'
     * marker stays: FolderContext::hasRealContent() treats a marked home as
     * non-real, so this boilerplate can never outrank seeded content.
     */
    public function getDefaultHomePageContent(string $lang): array {
        $translations = [
            'nl' => [
                'title' => 'Welkom bij IntraVox',
                'heading' => 'Welkom bij IntraVox',
                'intro' => 'Dit is je organisatie intranet. Deze folder is een groupfolder waar admins standaard toegang toe hebben. Je kunt via Groepsmappen beheer andere groepen toegang geven.',
                'getting_started' => 'Aan de slag',
                'instructions' => '1. Klik op "Bewerken" om deze pagina aan te passen\n2. Klik op "+ Nieuwe Pagina" om meer pagina\'s toe te voegen\n3. Gebruik widgets om content toe te voegen\n4. Sleep widgets om je layout aan te passen\n\nDeze folder is niet gekoppeld aan een gebruikersaccount maar is een echte systeemfolder!'
            ],
            'en' => [
                'title' => 'Welcome to IntraVox',
                'heading' => 'Welcome to IntraVox',
                'intro' => 'This is your organization intranet. This folder is a group folder where admins have access by default. You can grant access to other groups via Group folders management.',
                'getting_started' => 'Getting Started',
                'instructions' => '1. Click "Edit" to modify this page\n2. Click "+ New Page" to add more pages\n3. Use widgets to add content\n4. Drag widgets to adjust your layout\n\nThis folder is not linked to a user account but is a real system folder!'
            ],
            'de' => [
                'title' => 'Willkommen bei IntraVox',
                'heading' => 'Willkommen bei IntraVox',
                'intro' => 'Dies ist Ihr Organisations-Intranet. Dieser Ordner ist ein Gruppenordner, auf den Administratoren standardmäßig Zugriff haben. Sie können anderen Gruppen über die Gruppenordnerverwaltung Zugriff gewähren.',
                'getting_started' => 'Erste Schritte',
                'instructions' => '1. Klicken Sie auf "Bearbeiten", um diese Seite anzupassen\n2. Klicken Sie auf "+ Neue Seite", um weitere Seiten hinzuzufügen\n3. Verwenden Sie Widgets, um Inhalte hinzuzufügen\n4. Ziehen Sie Widgets, um Ihr Layout anzupassen\n\nDieser Ordner ist nicht mit einem Benutzerkonto verknüpft, sondern ein echter Systemordner!'
            ],
            'fr' => [
                'title' => 'Bienvenue sur IntraVox',
                'heading' => 'Bienvenue sur IntraVox',
                'intro' => 'Ceci est l\'intranet de votre organisation. Ce dossier est un dossier de groupe auquel les administrateurs ont accès par défaut. Vous pouvez accorder l\'accès à d\'autres groupes via la gestion des dossiers de groupe.',
                'getting_started' => 'Pour commencer',
                'instructions' => '1. Cliquez sur "Modifier" pour modifier cette page\n2. Cliquez sur "+ Nouvelle page" pour ajouter plus de pages\n3. Utilisez des widgets pour ajouter du contenu\n4. Faites glisser les widgets pour ajuster votre mise en page\n\nCe dossier n\'est pas lié à un compte utilisateur mais est un véritable dossier système!'
            ]
        ];

        $t = $translations[$lang] ?? $translations[$this->languageResolver::DEFAULT_LANGUAGE];

        return [
            'id' => 'home',
            'title' => $t['title'],
            'layout' => [
                'columns' => 2,
                'rows' => [
                    [
                        'widgets' => [
                            [
                                'type' => 'heading',
                                'content' => $t['heading'],
                                'level' => 1,
                                'column' => 1,
                                'order' => 1
                            ],
                            [
                                'type' => 'text',
                                'content' => $t['intro'],
                                'column' => 1,
                                'order' => 2
                            ],
                            [
                                'type' => 'heading',
                                'content' => $t['getting_started'],
                                'level' => 2,
                                'column' => 2,
                                'order' => 1
                            ],
                            [
                                'type' => 'text',
                                'content' => $t['instructions'],
                                'column' => 2,
                                'order' => 2
                            ]
                        ]
                    ]
                ]
            ],
            // '_generated' => true — the same marker this method writes on every
            // generated home. FolderContext::hasRealContent() treats a marked home as
            // non-real, so this boilerplate can never outrank seeded content (verified
            // live: a fresh `intravox:setup --language es` outranked the seeded es home
            // for en-default users until the marker existed on every generator).
            '_generated' => true,
            'created' => time(),
            'modified' => time()
        ];
    }

    /**
     * Fire-and-forget rescan of the IntraVox groupfolder (L1-11).
     *
     * The one fire-and-forget `occ groupfolders:scan <id> &` shell-out lives in
     * GroupFoldersGateway::scanAsync(); this wrapper resolves the folder id
     * and delegates — pairing with rescanGroupfolderSync() the same way the
     * old private scanFolder() did, but as the single shared entry point
     * ImportService, DemoDataService and OrphanedDataService consume (they
     * used to each carry their own verbatim copy).
     */
    public function rescanGroupfolderAsync(): void {
        try {
            $this->groupFolders->scanAsync($this->getGroupFolderId());
        } catch (\Throwable $e) {
            // Best-effort, same contract the old private copies had: a scan
            // trigger failure logs and never fails the surrounding operation.
            $this->logger->warning('[SetupService] failed to trigger async groupfolder scan: ' . $e->getMessage());
        }
    }

    /**
     * Synchronously rescan the IntraVox groupfolder so file-cache changes (a
     * just-added or just-removed language folder) are reflected in every user's
     * mounted view immediately. Unlike GroupFoldersGateway::scanAsync(), this
     * waits for the scan to finish. Best-effort: logs and returns on any failure.
     *
     * A storage-level scan from a user's jailed mount does NOT reliably update
     * the groupfolder mount cache, so we run the same `groupfolders:scan` the
     * demo-data import relies on.
     */
    public function rescanGroupfolderSync(): void {
        try {
            $folderId = $this->getGroupFolderId();
            $command = sprintf(
                'php %s/occ groupfolders:scan %d 2>&1',
                escapeshellarg(\OC::$SERVERROOT),
                $folderId
            );
            exec($command, $output, $returnCode);
            if ($returnCode !== 0) {
                $this->logger->warning('[SetupService] sync groupfolder scan returned non-zero', [
                    'exit' => $returnCode,
                    'output' => implode("\n", $output ?? []),
                ]);
            }
        } catch (\Throwable $e) {
            $this->logger->warning('[SetupService] sync groupfolder scan failed: ' . $e->getMessage());
        }
    }

    /**
     * Get the IntraVox groupfolder ID
     * @throws \Exception if groupfolder not found
     */
    public function getGroupFolderId(): int {
        if (!$this->groupFolders->isAvailable()) {
            throw new \Exception('Failed to get groupfolder ID: Groupfolders app is not enabled');
        }

        // Same resolution as everywhere else, through the one chokepoint (SE-1).
        $folderId = $this->groupFolders->findFolderIdByMountPoint($this->mountName->get());

        if ($folderId === null) {
            throw new \Exception('Failed to get groupfolder ID: IntraVox groupfolder not found');
        }

        return $folderId;
    }

    /**
     * The group folder's mount name — MountName's value (review L1-01). The
     * delegate for classes that hold a SetupService and nothing closer.
     */
    public function getGroupFolderName(): string {
        return $this->mountName->get();
    }

    /**
     * Get a specific language folder within the IntraVox groupfolder
     *
     * @param string $language Language code (e.g., 'en', 'nl', 'de')
     * @return \OCP\Files\Folder The language folder
     * @throws \OCP\Files\NotFoundException If the language folder doesn't exist
     */
    public function getLanguageFolder(string $language): \OCP\Files\Folder {
        $sharedFolder = $this->getSharedFolder();

        if (!$sharedFolder->nodeExists($language)) {
            throw new \OCP\Files\NotFoundException("Language folder '{$language}' not found");
        }

        $langFolder = $sharedFolder->get($language);
        if (!($langFolder instanceof \OCP\Files\Folder)) {
            throw new \OCP\Files\NotFoundException("Language path '{$language}' is not a folder");
        }

        return $langFolder;
    }

    /**
     * Check if setup is complete (GroupFolder exists and is accessible)
     */
    public function isSetupComplete(): bool {
        try {
            $this->getSharedFolder();
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    /** @return array{id: int, created: bool}|null the named groupfolder's ID and whether this call created it */
    private function createOrGetGroupfolderByName(string $folderName): ?array {
        try {
            if (!$this->groupFolders->isAvailable()) {
                $this->logger->error('Groupfolders app is not enabled');
                return null;
            }

            // Resolution through the one chokepoint (SE-1).
            $existingFolderId = $this->groupFolders->findFolderIdByMountPoint($folderName);

            if ($existingFolderId !== null) {
                $this->logger->info("Using existing groupfolder '{$folderName}' with ID: {$existingFolderId}");
                return ['id' => $existingFolderId, 'created' => false];
            }

            $folderId = $this->groupFolders->createFolder($folderName);

            // Setup runs in the same request that may already have looked this
            // name up and memoised "not found"; drop both caches so the folder we
            // just created is visible to getSharedFolder() below.
            unset($this->groupFolderIdCache[$folderName]);

            $this->logger->info("Created groupfolder '{$folderName}' with ID: " . var_export($folderId, true));
            return $folderId === null ? null : ['id' => $folderId, 'created' => true];
        } catch (\Exception $e) {
            $this->logger->error("Exception in createOrGetGroupfolderByName('{$folderName}'): " . $e->getMessage());
            return null;
        }
    }

    /**
     * Ensure a named subfolder ('_resources' | '_templates') exists inside
     * every admin-enabled language folder that exists on disk. Idempotent:
     * safe to run multiple times. L1-05: replaces the two copy-paste twins
     * (the migrate*Folders() pair, one per subfolder), which differed only in
     * the subfolder name.
     *
     * Iterates only over admin-enabled languages. The `catch
     * (NotFoundException) { continue; }` skips languages whose folder never
     * existed, so a 1.5.x install upgrades without new folders being silently
     * created (upgrade-safety contract preserved verbatim from the twins).
     */
    public function ensureLanguageSubfolder(string $subfolder): bool {
        try {
            $this->logger->info("Ensuring '{$subfolder}' folders exist in every enabled language");

            // Get the IntraVox groupfolder
            $folder = $this->getSharedFolder();

            foreach ($this->languageService->getEnabledLanguages() as $lang) {
                try {
                    $langFolder = $folder->get($lang);
                    $this->logger->info("Checking language folder: {$lang}");

                    try {
                        $langFolder->get($subfolder);
                        $this->logger->info("{$subfolder} folder already exists in {$lang}");
                    } catch (NotFoundException $e) {
                        $langFolder->newFolder($subfolder);
                        $this->logger->info("Created {$subfolder} folder in {$lang}");
                    }
                } catch (NotFoundException $e) {
                    $this->logger->warning("Language folder {$lang} not found, skipping");
                    continue;
                }
            }

            $this->logger->info("{$subfolder} folder check completed successfully");
            return true;

        } catch (\Exception $e) {
            $this->logger->error("{$subfolder} folder check failed: " . $e->getMessage());
            $this->logger->error('Stack trace: ' . $e->getTraceAsString());
            return false;
        }
    }

    /**
     * Install default templates from demo-data/templates
     * Idempotent: skips templates that already exist
     *
     * @return array{success: bool, installed: int, skipped: int, error?: string}
     */
    public function installDefaultTemplates(): array {
        try {
            $this->logger->info('Starting default templates installation');

            $folder = $this->getSharedFolder();
            $appPath = $this->appManager->getAppPath('intravox');
            $templatesSourcePath = $appPath . '/demo-data/templates';

            if (!is_dir($templatesSourcePath)) {
                $this->logger->warning('Templates source folder not found: ' . $templatesSourcePath);
                return [
                    'success' => false,
                    'installed' => 0,
                    'skipped' => 0,
                    'error' => 'Templates source folder not found'
                ];
            }

            // Get list of template JSON files
            $templateFiles = glob($templatesSourcePath . '/*.json');
            if (empty($templateFiles)) {
                $this->logger->info('No template files found in source folder');
                return [
                    'success' => true,
                    'installed' => 0,
                    'skipped' => 0
                ];
            }

            $installed = 0;
            $skipped = 0;

            // Install templates only for languages that have a folder
            // Iterate only over admin-enabled languages. The existing
            // `catch (NotFoundException) { continue; }` skips languages whose
            // folder never existed, so a 1.5.x install upgrades without any
            // new folders being silently created.
            foreach ($this->languageService->getEnabledLanguages() as $lang) {
                try {
                    $langFolder = $folder->get($lang);

                    // Ensure _templates folder exists
                    try {
                        $templatesFolder = $langFolder->get('_templates');
                    } catch (NotFoundException $e) {
                        $templatesFolder = $langFolder->newFolder('_templates');
                        $this->logger->info("Created _templates folder in {$lang}");
                    }

                    // Install each template
                    foreach ($templateFiles as $templateFile) {
                        $templateId = basename($templateFile, '.json');

                        // Skip if template folder already exists
                        if ($templatesFolder->nodeExists($templateId)) {
                            $this->logger->debug("Template {$templateId} already exists in {$lang}, skipping");
                            $skipped++;
                            continue;
                        }

                        // Read and parse template JSON
                        $templateContent = file_get_contents($templateFile);
                        $templateData = json_decode($templateContent, true);

                        if (!$templateData) {
                            $this->logger->warning("Invalid JSON in template file: {$templateFile}");
                            continue;
                        }

                        // Update template metadata for this language
                        $templateData['language'] = $lang;
                        $templateData['uniqueId'] = 'template-' . $templateId . '-' . $lang;

                        // Create template folder
                        $templateFolder = $templatesFolder->newFolder($templateId);

                        // Create template JSON file
                        $templateFolder->newFile($templateId . '.json', json_encode($templateData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                        // Copy _media folder if exists
                        $sourceMediaPath = $templatesSourcePath . '/_media';
                        if (is_dir($sourceMediaPath)) {
                            try {
                                $mediaFolder = $templateFolder->newFolder('_media');

                                // Get image references from template
                                $imageRefs = $this->extractImageReferencesFromTemplate($templateData);

                                // Copy only referenced images
                                foreach ($imageRefs as $imageName) {
                                    $sourceImage = $sourceMediaPath . '/' . $imageName;
                                    if (file_exists($sourceImage)) {
                                        $mediaFolder->newFile($imageName, file_get_contents($sourceImage));
                                    }
                                }
                            } catch (\Exception $e) {
                                $this->logger->warning("Failed to copy media for template {$templateId}: " . $e->getMessage());
                            }
                        }

                        $this->logger->info("Installed template {$templateId} in {$lang}");
                        $installed++;
                    }
                } catch (NotFoundException $e) {
                    $this->logger->warning("Language folder {$lang} not found, skipping");
                    continue;
                }
            }

            $this->logger->info("Default templates installation completed: {$installed} installed, {$skipped} skipped");
            return [
                'success' => true,
                'installed' => $installed,
                'skipped' => $skipped
            ];

        } catch (\Exception $e) {
            $this->logger->error('Default templates installation failed: ' . $e->getMessage());
            $this->logger->error('Stack trace: ' . $e->getTraceAsString());
            return [
                'success' => false,
                'installed' => 0,
                'skipped' => 0,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Extract image references from template data
     * Looks for 'src' properties in image widgets
     *
     * @param array $templateData
     * @return array List of image filenames
     */
    private function extractImageReferencesFromTemplate(array $templateData): array {
        $images = [];

        // Check layout rows
        if (isset($templateData['layout']['rows'])) {
            foreach ($templateData['layout']['rows'] as $row) {
                if (isset($row['widgets'])) {
                    foreach ($row['widgets'] as $widget) {
                        if (isset($widget['type']) && $widget['type'] === 'image' && isset($widget['src'])) {
                            $images[] = $widget['src'];
                        }
                    }
                }
            }
        }

        // Check side columns
        if (isset($templateData['layout']['sideColumns'])) {
            foreach ($templateData['layout']['sideColumns'] as $side) {
                if (isset($side['widgets'])) {
                    foreach ($side['widgets'] as $widget) {
                        if (isset($widget['type']) && $widget['type'] === 'image' && isset($widget['src'])) {
                            $images[] = $widget['src'];
                        }
                    }
                }
            }
        }

        return array_unique($images);
    }

}
