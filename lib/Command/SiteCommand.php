<?php
// SPDX-FileCopyrightText: 2026 APS Conecta
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace OCA\IntraVox\Command;

use OCA\IntraVox\Service\Site\SiteService;
use OCP\IUserManager;
use OCP\IUserSession;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The site command gestion-aio calls on install and every upgrade (spec
 * IntraVox#34, «The site command»). Runs as the Nextcloud admin, whose
 * language must be the content language (es, suite ADR-0014) so the pages
 * land in the Spanish folder. A missing or malformed field exits non-zero
 * naming it, having written nothing.
 *
 * The facts are one JSON object: «establishment» (name, comuna, servicio), «teams» (each id,
 * kind, name, jefatura and, optionally, «folder», the path of the team's shared folder from the
 * Files root, which its page lists, as a string (empty or missing: the team's name), «apps» (the installed Nextcloud app ids; one the command does not know
 * is ignored), «directory» (categories, serviceAccounts) and, optionally, «efemerides», the
 * public ICS link of the Efemérides calendar as a string (empty or missing: «Inicio» has no
 * Efemérides block).
 */
class SiteCommand extends Command {

    public function __construct(
        private SiteService $site,
        private IUserManager $userManager,
        private IUserSession $userSession,
    ) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->setName('intravox:site')
            ->setDescription('Write the site from the establishment\'s facts JSON — the managed content path gestion-aio calls on install and upgrade')
            ->addArgument('facts', InputArgument::REQUIRED, 'Path of the JSON file with the establishment\'s facts');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $user = $this->userManager->get('admin');
        if ($user === null) {
            $output->writeln('<error>User not found: admin</error>');
            return 1;
        }
        $this->userSession->setUser($user);
        try {
            $this->site->apply((string)$input->getArgument('facts'));
        } catch (\InvalidArgumentException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return 1;
        }
        $output->writeln('<info>Site applied from the establishment\'s facts.</info>');
        return 0;
    }
}
