<?php

namespace TedbowDrupalScripts\Command;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TedbowDrupalScripts\IssueRef;
use TedbowDrupalScripts\ProjectConfig;
use TedbowDrupalScripts\SiteMeta;
use TedbowDrupalScripts\Traits\CoreSiteTrait;
use TedbowDrupalScripts\Traits\GitLabTrait;
use TedbowDrupalScripts\Traits\SiteSetupTrait;

/**
 * Creates a per-ticket dev site in seconds by APFS-cloning a template.
 *
 * `cp -c -R` makes real, independent files whose data blocks are shared
 * copy-on-write with the template, so a 1 GB site costs only what changes
 * (module checkout, sqlite DB, caches). Valet serves the new folder as
 * <site-dir>.test automatically; PhpStorm config is renamed to match.
 *
 * Mirrors site:setup's signature so callers can switch 1:1.
 */
class SiteClone extends CommandBase
{
    use CoreSiteTrait;
    use GitLabTrait;
    use SiteSetupTrait;

    protected static $defaultName = 'site:clone';
    protected static $requireAtRoot = false;
    protected const REQUIRE_CLEAN_GIT = false;

    protected function configure()
    {
        parent::configure();
        $this->setDescription('Create a dev site in seconds by APFS-cloning a template (see site:template)');
        $this->addArgument('site-dir', InputArgument::REQUIRED, 'Directory name for the new site (created under sites_dir)');
        $this->addOption('project', null, InputOption::VALUE_REQUIRED, 'Contrib project machine name, or "drupal" for core itself', 'canvas');
        $this->addOption('issue-url', null, InputOption::VALUE_REQUIRED, 'Issue URL or MR URL — checks out the matching MR branch');
        $this->addOption('branch', null, InputOption::VALUE_REQUIRED, 'Module branch to checkout (default: the template branch)');
        $this->addOption('template', null, InputOption::VALUE_REQUIRED, 'Template name (default: <project>-<MR target branch>)');
        $this->addOption('site-name', null, InputOption::VALUE_REQUIRED, 'Drupal site name (default: "<Project> Dev:<site-dir>")');
        $this->addOption('no-install', null, InputOption::VALUE_NONE, "Keep the template's installed database (drush cr only)");
        $this->addOption('no-open', null, InputOption::VALUE_NONE, 'Do not open the one-time login link in a browser');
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
        if ($this->isUnderTemplates($siteDir)) {
            $this->style->error('Refusing to clone into _templates/. Use site:template build for templates.');
            return self::FAILURE;
        }
        if (str_contains($siteName, '.')) {
            $this->style->error("Site dir '$siteName' must not contain dots: Valet would treat '$siteName.test' as a subdomain.");
            return self::FAILURE;
        }
        if (is_dir($siteDir)) {
            $this->style->error("Directory already exists: $siteDir");
            return self::FAILURE;
        }
        if ($input->getOption('issue-url') && $input->getOption('branch')) {
            $this->style->error('--issue-url and --branch cannot be combined; the MR determines the branch.');
            return self::FAILURE;
        }

        $project = $input->getOption('project');
        $canonicalPath = "project/$project";

        // -------------------------------------------------------------------
        // Resolve MR (same rules as site:setup).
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
                $this->style->error("No merge requests found for $issueUrl. Use --branch=<branch> to clone without an MR.");
                return self::FAILURE;
            }
            if ($mrSelection['canonicalPath'] !== $canonicalPath) {
                $canonicalPath = $mrSelection['canonicalPath'];
                $project = basename($canonicalPath);
                $this->style->info("Using project '$project' derived from the issue fork.");
            }
        }

        // Core sites need the directory prefix that routes them to the core
        // PHP version; the project is only known once the issue is resolved.
        $isCore = ProjectConfig::isCore($project);
        if ($isCore && $this->coreSiteName($siteName) !== $siteName) {
            $siteName = $this->coreSiteName($siteName);
            $siteDir = dirname($siteDir) . '/' . $siteName;
            $this->style->info("Core site: using directory '$siteName' (prefix '{$this->coreSitePrefix()}' selects the core PHP version).");
            if (is_dir($siteDir)) {
                $this->style->error("Directory already exists: $siteDir");
                return self::FAILURE;
            }
        }

        // -------------------------------------------------------------------
        // Pick the template.
        // -------------------------------------------------------------------
        $branchOpt = $input->getOption('branch');
        if ($mrSelection) {
            $targetBranch = $mrSelection['targetBranch'];
        } elseif ($branchOpt) {
            $targetBranch = $branchOpt;
        } else {
            $targetBranch = ProjectConfig::overrides($project)['default_branch']
                ?? $this->getProjectDefaultBranch($canonicalPath);
        }
        if (!$targetBranch) {
            $this->style->error("Could not determine a branch for $canonicalPath; use --branch or --template.");
            return self::FAILURE;
        }

        $templateName = $input->getOption('template') ?? $this->templateName($project, $targetBranch);
        $templateDir = $this->templateDir($templateName);
        if (!is_dir($templateDir)) {
            $buildCmd = sprintf('do.php site:template build --project=%s --branch=%s', $project, $targetBranch);
            $this->style->warning("No template '$templateName' at $templateDir.");
            if (!$this->style->confirm("Build it now with `$buildCmd`? (several minutes, once per branch)", true)) {
                return self::FAILURE;
            }
            $exit = $this->getApplication()->find('site:template')->run(new ArrayInput([
                'command'   => 'site:template',
                'action'    => 'build',
                '--project' => $project,
                '--branch'  => $targetBranch,
            ]), $output);
            if ($exit !== self::SUCCESS || !is_dir($templateDir)) {
                return self::FAILURE;
            }
        }
        $templateMeta = SiteMeta::read($templateDir) ?? [];
        $templateBranch = $templateMeta['branch'] ?? $targetBranch;
        $drupalVersion = $templateMeta['drupal_version'] ?? null;

        if ($isCore) {
            try {
                return $this->cloneCore($input, $siteDir, $siteName, $templateName, $templateDir, $templateBranch, $targetBranch, $mrSelection, $issueUrl);
            } catch (\RuntimeException $e) {
                $this->style->error($e->getMessage());
                return self::FAILURE;
            }
        }
        $moduleDir = "$siteDir/modules/contrib/$project";

        // Branch to end up on.
        $branch = $mrSelection ? $mrSelection['sourceBranch'] : ($branchOpt ?? $templateBranch);

        $this->style->info("Project        : $project");
        $this->style->info("Template       : $templateName" . ($drupalVersion ? " (Drupal $drupalVersion)" : ''));
        $this->style->info("Module branch  : $branch" . ($mrSelection ? " (MR !{$mrSelection['iid']})" : ''));
        $this->style->info("Site dir       : $siteDir");

        $started = microtime(true);

        // -------------------------------------------------------------------
        // APFS clone.
        // -------------------------------------------------------------------
        $this->style->section("Cloning template (cp -c)...");
        $this->runLive(sprintf('cp -c -R %s %s', escapeshellarg($templateDir), escapeshellarg($siteDir)));
        foreach (['core', 'vendor', "modules/contrib/$project/.git"] as $expected) {
            if (!is_dir("$siteDir/$expected")) {
                $this->style->error("Clone is missing $expected — is the template complete?");
                return self::FAILURE;
            }
        }
        @unlink(SiteMeta::path($siteDir));
        $this->style->info(sprintf('Cloned in %.1fs', microtime(true) - $started));

        // -------------------------------------------------------------------
        // Module checkout.
        // -------------------------------------------------------------------
        $templateHead = $this->gitHead($moduleDir);
        // A fresh clone holds no user work: drop any tracked-file drift the
        // template build left (e.g. a rewritten lock file) so checkout succeeds.
        $drift = $this->capture('git status --porcelain --untracked-files=no', $moduleDir);
        if ($drift !== '') {
            $this->style->info("Discarding template build drift in module:\n$drift");
            $this->runLive('git checkout -- .', $moduleDir);
        }
        if ($mrSelection) {
            $this->style->section("Checking out MR !{$mrSelection['iid']} ($branch)...");
            $this->checkoutMrBranch($moduleDir, $mrSelection);
        } elseif ($branch !== $templateBranch) {
            $this->style->section("Checking out $branch...");
            $this->runLive(sprintf('git fetch origin %s', escapeshellarg($branch)), $moduleDir);
            $this->runLive(sprintf('git checkout %s', escapeshellarg($branch)), $moduleDir);
        } else {
            $this->style->section("Updating $branch...");
            $this->runLiveWarn('git pull --ff-only', $moduleDir);
        }

        // -------------------------------------------------------------------
        // Only redo what the branch actually changed vs the template.
        // -------------------------------------------------------------------
        $changed = $this->changedPaths($moduleDir, $templateHead);
        $this->style->info(sprintf('%d module files differ from the template.', count($changed)));
        if (self::touchesComposer($changed)) {
            if (!$drupalVersion) {
                $drupalVersion = $this->detectDrupalVersion($canonicalPath, $targetBranch) ?? '11.3.x';
            }
            $this->style->section('composer.json changed — reinstalling module dev dependencies...');
            try {
                $this->installProjectDevDeps($siteDir, $moduleDir, $project, $drupalVersion);
            } catch (\RuntimeException $e) {
                $this->style->warning('Dev dependency install failed; the site may need manual composer work: ' . $e->getMessage());
            }
            $this->ensureCoreIntact($siteDir, $templateDir);
        }
        // Built assets must match this branch, so compare it with the template
        // tip directly: a branch behind 1.x is just as stale as one ahead.
        $stale = $this->diffPaths($moduleDir, $templateHead);
        if (self::touchesFrontend($stale)) {
            // npm ci would rewrite ~1.6 GB of cloned node_modules; a delta
            // npm install only touches packages whose locked version differs.
            $npmMode = self::touchesNpmDeps($stale) ? 'install' : 'none';
            $this->style->section($npmMode === 'install' ? 'npm manifests differ from template — updating deps and rebuilding frontend...' : 'Frontend sources differ from template — rebuilding...');
            $this->buildFrontend($moduleDir, $project, $npmMode);
        }

        // The clone inherits the template's hooks; this covers a template
        // built before they existed.
        $this->installDepsHooks($moduleDir);

        // -------------------------------------------------------------------
        // Give the clone its own identity.
        // -------------------------------------------------------------------
        $this->writePhpUnitXml($siteDir, $siteName);
        $this->renameIdeaProject($siteDir, basename($templateDir), $siteName);

        // -------------------------------------------------------------------
        // Database.
        // -------------------------------------------------------------------
        $siteTitle = $input->getOption('site-name') ?? ucfirst($project) . " Dev:$siteName";
        if ($input->getOption('no-install')) {
            $this->style->section("Keeping template database; clearing caches...");
            $this->runLiveWarn('vendor/bin/drush cr', $siteDir);
        } else {
            $this->installSite($siteDir, $siteName, $project, $siteTitle);
        }

        $this->writeSiteMeta($siteDir, [
            'role'           => 'site',
            'project'        => $project,
            'canonical_path' => $canonicalPath,
            'branch'         => $branch,
            'target_branch'  => $targetBranch,
            'issue_url'      => $issueUrl,
            'mr_iid'         => $mrSelection['iid'] ?? null,
            'fork_path'      => $mrSelection['forkPath'] ?? null,
            'drupal_version' => $drupalVersion,
            'template'       => $templateName,
            'template_head'  => $templateHead,
            'module_head'    => $this->gitHead($moduleDir),
            'installed'      => !$input->getOption('no-install'),
            'built_by'       => 'site:clone',
        ]);

        $this->style->success(sprintf('Site ready in %.0fs!', microtime(true) - $started));
        $this->printLogin($siteDir, $siteName, !$input->getOption('no-open'));
        $this->style->info("Site:   http://$siteName.test/");
        $this->style->info("Module: $moduleDir");
        return self::SUCCESS;
    }

    /**
     * Clones a Drupal core template: the site directory is the checkout.
     */
    private function cloneCore(
        InputInterface $input,
        string $siteDir,
        string $siteName,
        string $templateName,
        string $templateDir,
        string $templateBranch,
        string $targetBranch,
        ?array $mrSelection,
        ?string $issueUrl
    ): int {
        $branch = $mrSelection ? $mrSelection['sourceBranch'] : ($input->getOption('branch') ?? $templateBranch);
        $php = $this->corePhp();

        $this->style->info('Project        : drupal (core)');
        $this->style->info("Template       : $templateName");
        $this->style->info("Branch         : $branch" . ($mrSelection ? " (MR !{$mrSelection['iid']})" : ''));
        $this->style->info("PHP            : $php");
        $this->style->info("Site dir       : $siteDir");

        $started = microtime(true);

        $this->style->section('Cloning template (cp -c)...');
        $this->runLive(sprintf('cp -c -R %s %s', escapeshellarg($templateDir), escapeshellarg($siteDir)));
        foreach (['core', 'vendor', '.git'] as $expected) {
            if (!is_dir("$siteDir/$expected")) {
                $this->style->error("Clone is missing $expected — is the template complete?");
                return self::FAILURE;
            }
        }
        @unlink(SiteMeta::path($siteDir));
        $this->style->info(sprintf('Cloned in %.1fs', microtime(true) - $started));

        // A fresh clone holds no user work: drop tracked-file drift from the
        // template build so the checkout succeeds.
        $templateHead = $this->gitHead($siteDir);
        $drift = $this->capture('git status --porcelain --untracked-files=no', $siteDir);
        if ($drift !== '') {
            $this->style->info("Discarding template build drift:\n$drift");
            $this->runLive('git checkout -- .', $siteDir);
        }
        $this->writeCoreGitExcludes($siteDir);

        if ($mrSelection) {
            $this->style->section("Checking out MR !{$mrSelection['iid']} ($branch)...");
            $this->checkoutMrBranch($siteDir, $mrSelection);
        } elseif ($branch !== $templateBranch) {
            $this->style->section("Checking out $branch...");
            $this->runLive(sprintf('git fetch origin %s', escapeshellarg($branch)), $siteDir);
            $this->runLive(sprintf('git checkout %s', escapeshellarg($branch)), $siteDir);
        } else {
            $this->style->section("Updating $branch...");
            $this->runLiveWarn('git pull --ff-only', $siteDir);
        }

        // vendor/ must match this branch, whether it is ahead of or behind
        // the template.
        $stale = $this->diffPaths($siteDir, $templateHead);
        $this->style->info(sprintf('%d files differ from the template.', count($stale)));
        if (self::touchesCoreComposer($stale)) {
            $this->style->section('Composer manifests differ from template — reinstalling...');
            $this->coreComposerInstall($siteDir);
        }
        if (array_intersect($stale, ['core/package.json', 'core/yarn.lock'])) {
            $this->style->warning('core/package.json or core/yarn.lock differ from the template: run `yarn install` in core/ before JS work.');
        }

        $this->renameIdeaProject($siteDir, basename($templateDir), $siteName);

        $siteTitle = $input->getOption('site-name') ?? "Core Dev:$siteName";
        if ($input->getOption('no-install')) {
            $this->style->section('Keeping template database; clearing caches...');
            $this->writePhpUnitXml($siteDir, $siteName);
            $this->coreCacheRebuild($siteDir);
        } else {
            $this->installCoreSite($siteDir, $siteName, $siteTitle);
        }

        $this->writeSiteMeta($siteDir, [
            'role'           => 'site',
            'project'        => 'drupal',
            'canonical_path' => 'project/drupal',
            'branch'         => $branch,
            'target_branch'  => $targetBranch,
            'issue_url'      => $issueUrl,
            'mr_iid'         => $mrSelection['iid'] ?? null,
            'fork_path'      => $mrSelection['forkPath'] ?? null,
            'drupal_version' => $targetBranch,
            'template'       => $templateName,
            'template_head'  => $templateHead,
            'module_head'    => $this->gitHead($siteDir),
            'installed'      => !$input->getOption('no-install'),
            'built_by'       => 'site:clone',
        ] + $this->coreSiteMeta($siteDir));

        $this->style->success(sprintf('Core site ready in %.0fs!', microtime(true) - $started));
        $this->printCoreLogin($siteDir, $siteName, !$input->getOption('no-open'));
        $this->style->info("Site: http://$siteName.test/");
        $this->style->info("Repo: $siteDir");
        $this->style->info("PHP:  $php (use it for composer, phpunit and vendor/bin/dr)");
        return self::SUCCESS;
    }

    /**
     * Renames the PhpStorm module file so the clone opens as its own project
     * while keeping the template's interpreter / PHPUnit configuration.
     */
    private function renameIdeaProject(string $siteDir, string $oldName, string $newName): void
    {
        $idea = "$siteDir/.idea";
        if (!is_dir($idea)) {
            return;
        }
        $imls = glob("$idea/*.iml") ?: [];
        $oldIml = "$idea/$oldName.iml";
        if (!file_exists($oldIml) && count($imls) === 1) {
            $oldIml = $imls[0];
        }
        if (file_exists($oldIml)) {
            $oldBase = basename($oldIml, '.iml');
            rename($oldIml, "$idea/$newName.iml");
            $modules = "$idea/modules.xml";
            if (file_exists($modules)) {
                file_put_contents($modules, str_replace("/.idea/$oldBase.iml", "/.idea/$newName.iml", file_get_contents($modules)));
            }
        }
        if (file_exists("$idea/.name")) {
            file_put_contents("$idea/.name", $newName);
        }
        // Per-window state; let PhpStorm start fresh.
        @unlink("$idea/workspace.xml");
        $this->style->info("PhpStorm project renamed to $newName");
    }
}
