<?php

namespace TedbowDrupalScripts\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TedbowDrupalScripts\IssueRef;
use TedbowDrupalScripts\ProjectConfig;
use TedbowDrupalScripts\Traits\GitLabTrait;
use TedbowDrupalScripts\Traits\SiteSetupTrait;

/**
 * Spins up an isolated Drupal dev site using a core clone plus a contrib
 * module clone (ported and generalized from canvas_dev/canvasCoreSetup.php).
 *
 * Clones drupal/drupal at the tag the module's CI uses, then clones the
 * module into modules/contrib/<project>. Matches CI so phpcs/phpstan work.
 *
 * This is the slow, full build. For day-to-day per-ticket sites use
 * site:clone, which APFS-clones a template built by site:template.
 */
class SiteSetup extends CommandBase
{
    use GitLabTrait;
    use SiteSetupTrait;

    protected static $defaultName = 'site:setup';
    protected static $requireAtRoot = false;
    protected const REQUIRE_CLEAN_GIT = false;

    private const DRUPAL_CORE_GIT = 'git@git.drupal.org:project/drupal.git';

    protected function configure()
    {
        parent::configure();
        $this->setDescription('Spin up an isolated Drupal dev site with a contrib module cloned from git (full build)');
        $this->setAliases(['setup-site']);
        $this->addArgument('site-dir', InputArgument::REQUIRED, 'Directory name for the new site (created under sites_dir; "_templates/<name>" allowed)');
        $this->addOption('project', null, InputOption::VALUE_REQUIRED, 'Contrib project machine name', 'canvas');
        $this->addOption('issue-url', null, InputOption::VALUE_REQUIRED, 'Issue URL or MR URL — checks out the matching MR branch');
        $this->addOption('branch', null, InputOption::VALUE_REQUIRED, 'Module branch to checkout (default: project default branch)');
        $this->addOption('drupal-version', null, InputOption::VALUE_REQUIRED, 'Override Drupal version (default: detected from module CI)');
        $this->addOption('modules', null, InputOption::VALUE_REQUIRED, 'Extra modules to require (e.g. drupal/ai,drupal/search_api)');
        $this->addOption('site-name', null, InputOption::VALUE_REQUIRED, 'Drupal site name (default: "<Project> Dev:<site-dir>")');
        $this->addOption('skip-install', null, InputOption::VALUE_NONE, 'Skip drush site-install');
        $this->addOption('deep-clone', null, InputOption::VALUE_NONE, 'Full core git clone instead of --depth=1');
        $this->addOption('no-open', null, InputOption::VALUE_NONE, 'Do not open the one-time login link in a browser');
        $this->addOption('role', null, InputOption::VALUE_REQUIRED, 'Value for .site-meta.json "role" (site|template)', 'site');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        if (self::FAILURE === parent::execute($input, $output)) {
            return self::FAILURE;
        }

        try {
            [$siteDir, $siteName] = $this->resolveSiteDir($input->getArgument('site-dir'));
        } catch (\InvalidArgumentException $e) {
            $this->style->error($e->getMessage());
            return self::FAILURE;
        }

        if ($input->getOption('issue-url') && $input->getOption('branch')) {
            $this->style->error('--issue-url and --branch cannot be combined; the MR determines the branch.');
            return self::FAILURE;
        }

        $project = $input->getOption('project');
        $canonicalPath = "project/$project";

        // -------------------------------------------------------------------
        // Resolve MR from --issue-url (issue URL or MR URL).
        // -------------------------------------------------------------------
        $mrSelection = null;
        $issueUrl = $input->getOption('issue-url');
        if ($issueUrl) {
            try {
                $ref = IssueRef::parse($issueUrl);
            } catch (\InvalidArgumentException $e) {
                $this->style->error($e->getMessage());
                return self::FAILURE;
            }
            // The URL names the canonical project; let it drive --project.
            if ($ref->projectPath) {
                $urlProject = basename($ref->projectPath);
                if ($urlProject !== $project) {
                    $this->style->info("Using project '$urlProject' from --issue-url (overrides '$project').");
                    $project = $urlProject;
                }
                $canonicalPath = $ref->projectPath;
            }
            try {
                $mrSelection = $this->resolveMrSelection($ref, $canonicalPath);
            } catch (\Exception $e) {
                $this->style->error($e->getMessage());
                return self::FAILURE;
            }
            if (!$mrSelection) {
                $this->style->error("No merge requests found for $issueUrl");
                return self::FAILURE;
            }
            // A bare drupal.org/i/N URL carries no project; the fork's
            // upstream project is authoritative.
            if ($mrSelection['canonicalPath'] !== $canonicalPath) {
                $canonicalPath = $mrSelection['canonicalPath'];
                $project = basename($canonicalPath);
                $this->style->info("Using project '$project' derived from the issue fork.");
            }
        }

        $overrides = ProjectConfig::overrides($project);
        $moduleDir = $siteDir . '/modules/contrib/' . $project;
        $siteTitle = $input->getOption('site-name') ?? ucfirst($project) . " Dev:$siteName";

        if (is_dir($siteDir)) {
            $this->style->error("Directory already exists: $siteDir");
            return self::FAILURE;
        }

        // -------------------------------------------------------------------
        // Resolve module branch.
        // -------------------------------------------------------------------
        if ($mrSelection) {
            $branch = $mrSelection['sourceBranch'];
            $targetBranch = $mrSelection['targetBranch'];
        } else {
            $branch = $input->getOption('branch')
                ?? $overrides['default_branch']
                ?? $this->getProjectDefaultBranch($canonicalPath);
            if (!$branch) {
                $this->style->error("Could not determine default branch for $canonicalPath; use --branch.");
                return self::FAILURE;
            }
            $targetBranch = $branch;
        }

        // -------------------------------------------------------------------
        // Detect Drupal version.
        // -------------------------------------------------------------------
        $drupalVersion = $input->getOption('drupal-version');
        if (!$drupalVersion) {
            if ($mrSelection) {
                // The MR branch only exists on the fork; its CI file may
                // differ from the canonical project's.
                $drupalVersion = $this->detectDrupalVersion($mrSelection['forkPath'], $mrSelection['sourceBranch'])
                    ?? $this->detectDrupalVersion($canonicalPath, $mrSelection['targetBranch']);
            } else {
                $drupalVersion = $this->detectDrupalVersion($canonicalPath, $branch);
            }
        }
        if (!$drupalVersion) {
            $drupalVersion = $this->style->ask('Could not detect DRUPAL_CORE from CI. Drupal core version (e.g. 11.3.x)');
            if (!$drupalVersion) {
                return self::FAILURE;
            }
        }

        $this->style->info("Project        : $project");
        $this->style->info("Drupal version : $drupalVersion");
        $this->style->info("Module branch  : $branch" . ($mrSelection ? " (MR !{$mrSelection['iid']})" : ''));
        $this->style->info("Site dir       : $siteDir");

        $composerEnv = ['COMPOSER_ROOT_VERSION' => self::composerRootVersion($drupalVersion)];

        // -------------------------------------------------------------------
        // Clone Drupal core at exact tag/branch.
        // -------------------------------------------------------------------
        $this->style->section("Cloning drupal/drupal at $drupalVersion...");
        $depth = $input->getOption('deep-clone') ? '' : '--depth=1 ';
        if (!is_dir(dirname($siteDir))) {
            mkdir(dirname($siteDir), 0755, true);
        }
        $this->runLive(sprintf(
            'git clone %s--branch %s %s %s',
            $depth,
            escapeshellarg($drupalVersion),
            escapeshellarg(self::DRUPAL_CORE_GIT),
            escapeshellarg($siteDir)
        ));

        // -------------------------------------------------------------------
        // Clone the module (always full — MR checkout needs real refs).
        // -------------------------------------------------------------------
        $this->style->section("Cloning $project module...");
        mkdir(dirname($moduleDir), 0755, true);
        $this->runLive(sprintf(
            'git clone %s %s',
            escapeshellarg("git@git.drupal.org:$canonicalPath.git"),
            escapeshellarg($moduleDir)
        ));
        if ($mrSelection) {
            $this->checkoutMrBranch($moduleDir, $mrSelection);
        } else {
            $this->runLive(sprintf('git checkout %s', escapeshellarg($branch)), $moduleDir);
        }

        // Warn-only hooks: clones of a template inherit them.
        $this->installDepsHooks($moduleDir);

        // -------------------------------------------------------------------
        // Composer: install core deps, pin symfony, require drush.
        // -------------------------------------------------------------------
        $this->style->section('Running composer install for Drupal core...');
        $this->runLive('composer install', $siteDir);

        // 'composer install' uses composer.lock; later 'composer require'
        // calls resolve fresh and can upgrade symfony past what CI uses.
        $this->style->section('Pinning Symfony and Twig packages to lock-file versions...');
        $this->pinLockedPackages($siteDir, 'symfony/');
        // Twig minors have broken core before (3.30.0 vs Drupal 11.3.10).
        $this->pinLockedPackages($siteDir, 'twig/');

        $this->style->section('Requiring drush...');
        $this->runLive('composer require drush/drush --no-interaction', $siteDir, $composerEnv);

        // -------------------------------------------------------------------
        // Module dev dependencies.
        // -------------------------------------------------------------------
        $this->style->section("Installing $project dev dependencies...");
        $this->installProjectDevDeps($siteDir, $moduleDir, $project, $drupalVersion);

        // -------------------------------------------------------------------
        // Extra modules.
        // -------------------------------------------------------------------
        $extraModules = array_filter(explode(',', (string) $input->getOption('modules')));
        if ($extraModules) {
            $this->style->section('Requiring extra modules: ' . implode(', ', $extraModules));
            // No -W here: with all transitive updates allowed, composer can
            // re-resolve drupal/core and flip it from the locked packagist
            // dist to the core/ path repository — uninstalling the dist
            // package then deletes the core/ directory contents.
            $this->runLive(sprintf(
                'composer require %s --no-interaction',
                implode(' ', array_map('escapeshellarg', $extraModules))
            ), $siteDir, $composerEnv);
            $this->saveExtras($siteDir, $project, $extraModules);
        }

        $meta = [
            'role'           => $input->getOption('role'),
            'project'        => $project,
            'canonical_path' => $canonicalPath,
            'branch'         => $branch,
            'target_branch'  => $targetBranch,
            'issue_url'      => $issueUrl,
            'mr_iid'         => $mrSelection['iid'] ?? null,
            'fork_path'      => $mrSelection['forkPath'] ?? null,
            'drupal_version' => $drupalVersion,
            'module_head'    => $this->gitHead($moduleDir),
            'extra_modules'  => array_values($extraModules),
            'built_by'       => 'site:setup',
        ];

        // -------------------------------------------------------------------
        // Site install.
        // -------------------------------------------------------------------
        if ($input->getOption('skip-install')) {
            $this->style->section('Writing settings.php...');
            $this->scaffoldSettings($siteDir);
            $this->writeSiteMeta($siteDir, $meta + ['installed' => false]);
            $this->style->info('Skipped site install (--skip-install). Run manually:');
            $this->style->info("  cd $siteDir");
            $this->style->info('  vendor/bin/drush si --db-url=sqlite://sites/default/files/.ht.sqlite --account-name=admin --account-pass=admin -y');
            $this->style->info("  vendor/bin/drush en $project -y");
            return self::SUCCESS;
        }

        $this->installSite($siteDir, $siteName, $project, $siteTitle);

        // -------------------------------------------------------------------
        // Frontend build.
        // -------------------------------------------------------------------
        $this->buildFrontend($moduleDir, $project);

        $this->writeSiteMeta($siteDir, $meta + ['installed' => true]);

        $this->style->success('Site ready!');
        $this->printLogin($siteDir, $siteName, !$input->getOption('no-open'));
        $this->style->info("Module: $moduleDir");

        return self::SUCCESS;
    }
}
