<?php

namespace TedbowDrupalScripts\Traits;

use Symfony\Component\Process\Process;
use TedbowDrupalScripts\IssueRef;
use TedbowDrupalScripts\ProjectConfig;
use TedbowDrupalScripts\Settings;
use TedbowDrupalScripts\SiteMeta;

/**
 * Helpers for spinning up a Drupal dev site (ported from canvas_dev scripts).
 *
 * Shared by site:setup (full build), site:template (build/refresh a
 * template) and site:clone (APFS-clone a template). Expects the using class
 * to provide $this->style (FunStyle/SymfonyStyle) and, for the MR helpers,
 * to also use GitLabTrait.
 */
trait SiteSetupTrait
{
    /**
     * Runs a shell command with live output; throws on failure.
     */
    protected function runLive(string $cmd, ?string $cwd = null, array $env = []): void
    {
        if (!$this->runLiveWarn($cmd, $cwd, $env)) {
            throw new \RuntimeException("Command failed: $cmd");
        }
    }

    /**
     * Like runLive(), but warns and returns false instead of throwing.
     */
    protected function runLiveWarn(string $cmd, ?string $cwd = null, array $env = []): bool
    {
        $this->style->writeln("<comment>Running: $cmd</comment>");
        // Process merges the given env over the inherited environment.
        $process = Process::fromShellCommandline($cmd, $cwd, $env ?: null);
        $process->setTimeout(null);
        $process->setTty(Process::isTtySupported());
        $exit = $process->run(function ($type, $buffer) {
            $this->style->write($buffer);
        });
        if ($exit !== 0) {
            $this->style->warning("Command failed (exit $exit): $cmd");
            return false;
        }
        return true;
    }

    /**
     * Runs a command silently and returns its trimmed stdout ('' on failure).
     */
    protected function capture(string $cmd, ?string $cwd = null): string
    {
        $process = Process::fromShellCommandline($cmd, $cwd);
        $process->setTimeout(null);
        $process->run();
        return trim($process->getOutput());
    }

    // -----------------------------------------------------------------------
    // Paths.
    // -----------------------------------------------------------------------

    /**
     * Root directory holding dev sites (settings.yml `sites_dir`, default ~/sites).
     */
    protected function sitesDir(): string
    {
        return rtrim(Settings::getSetting('sites_dir', ($_SERVER['HOME'] ?? getenv('HOME')) . '/sites'), '/');
    }

    protected function templatesDir(): string
    {
        return $this->sitesDir() . '/_templates';
    }

    /**
     * Template directory name for a project + module branch, e.g. "canvas-1.x".
     */
    protected function templateName(string $project, string $branch): string
    {
        return $project . '-' . str_replace('/', '-', $branch);
    }

    protected function templateDir(string $name): string
    {
        return $this->templatesDir() . '/' . $name;
    }

    /**
     * Resolves a site-dir argument to [absolute dir, site name].
     *
     * Accepts a bare name or "_templates/<name>". The site name (basename)
     * doubles as the Valet host (<name>.test) and the PhpStorm module name.
     *
     * @throws \InvalidArgumentException
     */
    protected function resolveSiteDir(string $arg): array
    {
        $arg = trim($arg, '/');
        if (!preg_match('~^(?:_templates/)?[a-zA-Z0-9_\-.]+$~', $arg) || str_contains($arg, '..')) {
            throw new \InvalidArgumentException(
                'Site dir must be a name made of letters, numbers, ".", "_" and "-", optionally under _templates/.'
            );
        }
        return [$this->sitesDir() . '/' . $arg, basename($arg)];
    }

    protected function isUnderTemplates(string $dir): bool
    {
        $real = realpath($dir) ?: $dir;
        return str_starts_with($real . '/', $this->templatesDir() . '/');
    }

    // -----------------------------------------------------------------------
    // Merge request resolution + checkout.
    // -----------------------------------------------------------------------

    /**
     * Resolves an issue or MR reference to the MR to check out.
     *
     * Requires GitLabTrait.
     *
     * @return array{sourceBranch: string, targetBranch: string, forkPath: string, canonicalPath: string, iid: string}|null
     */
    protected function resolveMrSelection(IssueRef $ref, string $canonicalPath): ?array
    {
        if ($ref->mrIid !== null) {
            $mr = $this->getMergeRequest($canonicalPath, $ref->mrIid);
            $fork = $this->getProjectById($mr['source_project_id']);
            return [
                'sourceBranch'  => $mr['source_branch'],
                'targetBranch'  => $mr['target_branch'],
                'forkPath'      => $fork['path_with_namespace'],
                'canonicalPath' => $canonicalPath,
                'iid'           => (string) $mr['iid'],
            ];
        }

        // GitLab-native issues: the related_merge_requests endpoint finds MRs
        // even when the source fork is not named <project>-<issue> (multi-issue
        // forks are common).
        if ($ref->source === IssueRef::SOURCE_GITLAB && $ref->projectPath) {
            try {
                $mrs = $this->getGitLabRelatedMrs($ref->host ?? 'git.drupalcode.org', $ref->projectPath, $ref->number, false);
            } catch (\Exception $e) {
                $mrs = [];
            }
            $selected = $this->chooseOpenMr($mrs, "issue {$ref->number}");
            if ($selected) {
                $fork = $this->getProjectById($selected['source_project_id']);
                return [
                    'sourceBranch'  => $selected['source_branch'],
                    'targetBranch'  => $selected['target_branch'],
                    'forkPath'      => $fork['path_with_namespace'],
                    'canonicalPath' => $canonicalPath,
                    'iid'           => (string) $selected['iid'],
                ];
            }
        }

        // Drupal.org issues (and GitLab issues with no related MRs): find the
        // issue fork by its <project>-<issue> naming convention.
        $forkInfo = $this->getProjectInfo($ref->number, basename($canonicalPath));
        if (!$forkInfo) {
            throw new \RuntimeException("No merge requests or issue fork found for issue {$ref->number}");
        }
        $resolvedCanonical = $this->getCanonicalProjectPath($forkInfo, $ref);
        $mrs = $this->getProjectMrs((string) $forkInfo['id'], false, $resolvedCanonical);
        $selected = $this->chooseOpenMr($mrs, "issue {$ref->number}");
        if (!$selected) {
            return null;
        }
        return [
            'sourceBranch'  => $selected['source_branch'],
            'targetBranch'  => $selected['target_branch'],
            'forkPath'      => $forkInfo['path_with_namespace'],
            'canonicalPath' => $resolvedCanonical,
            'iid'           => (string) $selected['iid'],
        ];
    }

    /**
     * Adds the issue-fork remote (if missing), fetches the MR branch and
     * checks it out, tracking the fork.
     */
    protected function checkoutMrBranch(string $moduleDir, array $mr): void
    {
        $remoteName = basename($mr['forkPath']);
        $branch = $mr['sourceBranch'];
        if ($this->capture(sprintf('git remote get-url %s 2>/dev/null', escapeshellarg($remoteName)), $moduleDir) === '') {
            $this->runLive(sprintf(
                'git remote add %s %s',
                escapeshellarg($remoteName),
                escapeshellarg("git@git.drupal.org:{$mr['forkPath']}.git")
            ), $moduleDir);
        }
        $this->runLive(sprintf('git fetch %s %s', escapeshellarg($remoteName), escapeshellarg($branch)), $moduleDir);

        $hasLocal = $this->capture(sprintf('git branch --list %s', escapeshellarg($branch)), $moduleDir) !== '';
        if ($hasLocal) {
            $this->runLive(sprintf('git checkout %s', escapeshellarg($branch)), $moduleDir);
            $this->runLiveWarn(sprintf('git merge --ff-only %s', escapeshellarg("$remoteName/$branch")), $moduleDir);
        } else {
            $this->runLive(sprintf(
                'git checkout -b %s --track %s',
                escapeshellarg($branch),
                escapeshellarg("$remoteName/$branch")
            ), $moduleDir);
        }
    }

    /**
     * Git hooks that run hooks/site-deps-check in a module checkout.
     *
     * post-merge covers pull and merge, post-checkout a branch switch, and
     * post-rewrite a rebase.
     */
    protected const DEPS_HOOKS = ['post-merge', 'post-checkout', 'post-rewrite'];

    /**
     * Symlinks the warn-only dev dependency hook into a module's git hooks.
     *
     * Idempotent. A hook that exists and is not this link is left alone, with
     * a warning. APFS clones keep the links, so a template passes them on.
     *
     * @see \TedbowDrupalScripts\DevDepsDrift
     */
    protected function installDepsHooks(string $moduleDir): void
    {
        $source = dirname(__DIR__, 2) . '/hooks/site-deps-check';
        // Ask git: .git is a file, not a directory, in a linked worktree.
        $hooksDir = $this->capture('git rev-parse --git-path hooks', $moduleDir);
        if ($hooksDir === '' || !is_file($source)) {
            $this->style->warning("Could not install the dev dependency hooks in $moduleDir.");
            return;
        }
        if (!str_starts_with($hooksDir, '/')) {
            $hooksDir = "$moduleDir/$hooksDir";
        }
        if (!is_dir($hooksDir)) {
            mkdir($hooksDir, 0755, true);
        }
        $installed = 0;
        foreach (self::DEPS_HOOKS as $name) {
            $link = "$hooksDir/$name";
            if (is_link($link) && readlink($link) === $source) {
                continue;
            }
            if (file_exists($link) || is_link($link)) {
                $this->style->warning("$link exists and is not the dev dependency hook; left as is.");
                continue;
            }
            symlink($source, $link);
            $installed++;
        }
        if ($installed) {
            $this->style->info("Installed $installed dev dependency hook(s) in $hooksDir");
        }
    }

    protected function gitHead(string $repoDir): string
    {
        return $this->capture('git rev-parse HEAD', $repoDir);
    }

    /**
     * Paths HEAD changed relative to where it branched off $fromSha.
     *
     * Diffs from the merge-base, not from $fromSha itself: an MR branch that
     * is behind the template tip would otherwise report every upstream
     * change (hundreds of files, often composer.json) as its own.
     *
     * @return string[]
     */
    protected function changedPaths(string $repoDir, string $fromSha): array
    {
        if ($fromSha === '') {
            return [];
        }
        $base = $this->capture(sprintf('git merge-base %s HEAD', escapeshellarg($fromSha)), $repoDir) ?: $fromSha;
        $out = $this->capture(sprintf('git diff --name-only %s..HEAD', escapeshellarg($base)), $repoDir);
        return $out === '' ? [] : explode("\n", $out);
    }

    /**
     * Paths that differ between two commits, regardless of history (used for
     * build artefacts, where a branch *behind* the template is just as stale
     * as one ahead of it).
     *
     * @return string[]
     */
    protected function diffPaths(string $repoDir, string $fromSha, string $toSha = 'HEAD'): array
    {
        if ($fromSha === '') {
            return [];
        }
        $out = $this->capture(sprintf('git diff --name-only %s %s', escapeshellarg($fromSha), escapeshellarg($toSha)), $repoDir);
        return $out === '' ? [] : explode("\n", $out);
    }

    protected static function touchesComposer(array $paths): bool
    {
        foreach ($paths as $path) {
            if (in_array($path, ['composer.json', 'composer.lock'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * npm dependency manifests changed: node_modules must be reinstalled.
     */
    protected static function touchesNpmDeps(array $paths): bool
    {
        foreach ($paths as $path) {
            if (preg_match('~(^|/)package(-lock)?\.json$~', $path)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Frontend sources or manifests changed: assets must be rebuilt.
     */
    protected static function touchesFrontend(array $paths): bool
    {
        if (self::touchesNpmDeps($paths)) {
            return true;
        }
        foreach ($paths as $path) {
            if (preg_match('~^ui/|^packages/~', $path)) {
                return true;
            }
        }
        return false;
    }

    // -----------------------------------------------------------------------
    // Build steps.
    // -----------------------------------------------------------------------

    /**
     * Detects the Drupal core version a project's CI targets by parsing the
     * DRUPAL_CORE variable from its .gitlab-ci.yml.
     *
     * Returns null when the file is missing or has no DRUPAL_CORE variable.
     * Requires the using class to also use GitLabTrait (getRawProjectFile).
     */
    protected function detectDrupalVersion(string $projectPath, string $branch): ?string
    {
        $this->style->info("Fetching .gitlab-ci.yml from $projectPath@$branch to detect Drupal version...");
        $contents = $this->getRawProjectFile($projectPath, $branch, '.gitlab-ci.yml');
        if ($contents === null) {
            return null;
        }
        if (!preg_match('/^\s*DRUPAL_CORE:\s*([^\s#\r\n]+)/m', $contents, $matches)) {
            return null;
        }
        return $matches[1];
    }

    /**
     * Pin locked packages matching $prefix to their minor-version range.
     *
     * After 'composer install' from a lock file, subsequent 'composer require'
     * calls resolve fresh and can upgrade packages (e.g. symfony 7.3→7.4),
     * introducing deprecations that break phpstan. Pinning to ~X.Y.0 prevents
     * minor-version upgrades while still allowing patch updates.
     */
    protected function pinLockedPackages(string $siteDir, string $prefix): void
    {
        $lockFile = $siteDir . '/composer.lock';
        if (!file_exists($lockFile)) {
            return;
        }

        $lock = json_decode(file_get_contents($lockFile), true);
        if ($lock === null) {
            throw new \RuntimeException("Could not parse $lockFile");
        }

        $constraints = [];
        foreach ($lock['packages'] as $pkg) {
            if (str_starts_with($pkg['name'], $prefix)) {
                // ~X.Y.0 allows patch updates within the minor but blocks minor upgrades.
                $ver   = ltrim($pkg['version'], 'v');
                $parts = explode('.', $ver);
                $tilde = '~' . $parts[0] . '.' . ($parts[1] ?? '0') . '.0';
                $constraints[] = escapeshellarg($pkg['name'] . ':' . $tilde);
            }
        }

        if (empty($constraints)) {
            return;
        }

        // --no-update: add constraints to composer.json without triggering
        // installs. Subsequent 'composer require' calls respect these.
        $this->runLive(sprintf(
            'composer require %s --no-update --no-interaction',
            implode(' ', $constraints)
        ), $siteDir);
    }

    /**
     * Install a module's require-dev dependencies into the Drupal root.
     *
     * When $split is true (canvas), uses 4 separate composer require calls to
     * avoid solver interactions:
     * 1. drupal/core-dev alone — heaviest dep, drives most constraint resolution
     * 2. remaining module deps (drupal/ai, etc.)
     * 3. $extraDevRequires (e.g. drupal/coder:^8.3) — installed alone, last,
     *    so the solver picks the latest match without interference
     * 4. phpstan-family packages — installing with large Drupal deps causes
     *    silent drops
     *
     * When $split is false, everything installs in one composer require.
     */
    protected function installDevDeps(string $siteDir, string $moduleDir, string $drupalVersion, bool $split, array $extraDevRequires = []): void
    {
        $env = ['COMPOSER_ROOT_VERSION' => self::composerRootVersion($drupalVersion)];

        $moduleComposer = json_decode(file_get_contents($moduleDir . '/composer.json'), true);
        if ($moduleComposer === null) {
            throw new \RuntimeException("Could not parse $moduleDir/composer.json");
        }

        $requireDev = $moduleComposer['require-dev'] ?? [];
        if (empty($requireDev) && empty($extraDevRequires)) {
            $this->style->info('No require-dev in module composer.json — skipping.');
            return;
        }

        $phpstanPackages = [];
        $otherPackages   = [];
        foreach ($requireDev as $package => $version) {
            // Skip platform requirements (php, ext-*, lib-*) — no slash in name.
            if (!str_contains($package, '/')) {
                continue;
            }
            // Packages the caller pins explicitly are handled separately.
            if (isset($extraDevRequires[$package])) {
                continue;
            }
            $entry = escapeshellarg($package . ':' . $version);
            if (str_starts_with($package, 'phpstan/')  ||
                str_starts_with($package, 'phpat/')    ||
                str_starts_with($package, 'jangregor/') ||
                str_starts_with($package, 'mglaman/')  ||
                str_starts_with($package, 'shipmonk/')
            ) {
                $phpstanPackages[] = $entry;
            } else {
                $otherPackages[] = $entry;
            }
        }

        $extraEntries = [];
        foreach ($extraDevRequires as $package => $version) {
            $extraEntries[] = escapeshellarg($package . ':' . $version);
        }

        if (!$split) {
            $all = array_merge($otherPackages, $phpstanPackages, $extraEntries);
            if (empty($all)) {
                return;
            }
            $this->style->info('Installing module dev dependencies...');
            $this->runLive(sprintf(
                'composer require %s --dev --no-interaction -W',
                implode(' ', $all)
            ), $siteDir, $env);
            return;
        }

        $coreMajorMinor = implode('.', array_slice(explode('.', $env['COMPOSER_ROOT_VERSION']), 0, 2));

        $this->style->info('Installing drupal/core-dev...');
        $this->runLive(sprintf(
            'composer require %s --dev --no-interaction -W',
            escapeshellarg("drupal/core-dev:^$coreMajorMinor")
        ), $siteDir, $env);

        if (!empty($otherPackages)) {
            $this->style->info('Installing module Drupal dependencies...');
            // No -W here: with all transitive updates allowed, composer
            // re-resolves drupal/core from the locked packagist dist to the
            // core/ path repository, and uninstalling the dist package
            // deletes core/ (same reason as site:setup's extra modules).
            // -w leaves root requirements such as drupal/core alone, but can
            // move other locked packages: core-dev 11.4 locks
            // webmozart/assert 2.x and league/openapi-psr7-validator needs 1.x.
            $this->runLive(sprintf(
                'composer require %s --dev --no-interaction -w',
                implode(' ', $otherPackages)
            ), $siteDir, $env);
        }

        if (!empty($extraEntries)) {
            $this->style->info('Installing pinned dev packages: ' . implode(' ', array_keys($extraDevRequires)));
            $this->runLive(sprintf(
                'composer require %s --dev --no-interaction',
                implode(' ', $extraEntries)
            ), $siteDir, $env);
        }

        if (!empty($phpstanPackages)) {
            $this->style->info('Installing static analysis dependencies...');
            $this->runLive(sprintf(
                'composer require %s --dev --no-interaction -W',
                implode(' ', $phpstanPackages)
            ), $siteDir, $env);
        }
    }

    /**
     * Installs the module's dev dependencies using the project's overrides.
     */
    protected function installProjectDevDeps(string $siteDir, string $moduleDir, string $project, string $drupalVersion): void
    {
        $overrides = ProjectConfig::overrides($project);
        $this->allowComposerPlugins($siteDir, $overrides['allow_plugins'] ?? []);
        $this->installDevDeps(
            $siteDir,
            $moduleDir,
            $drupalVersion,
            $overrides['split_dev_deps'] ?? false,
            $overrides['extra_dev_requires'] ?? []
        );
    }

    /**
     * Adds Composer plugins to the site root's `config.allow-plugins`.
     *
     * A plugin the root does not list makes `composer require
     * --no-interaction` fail outright, taking the whole dev dependency
     * install with it. Idempotent.
     *
     * @param string[] $plugins
     */
    protected function allowComposerPlugins(string $siteDir, array $plugins): void
    {
        foreach ($plugins as $plugin) {
            // --no-plugins: editing the config must not load plugins itself.
            $this->runLive(sprintf(
                'composer config --no-plugins %s true',
                escapeshellarg("allow-plugins.$plugin")
            ), $siteDir);
        }
    }

    /**
     * COMPOSER_ROOT_VERSION requires semver — "11.4.x" → "11.4.0".
     */
    protected static function composerRootVersion(string $drupalVersion): string
    {
        return preg_replace('/\.x$/', '.0', $drupalVersion);
    }

    /**
     * drush si on sqlite, test-module discovery, phpunit.xml, enable module.
     *
     * Safe to run on an already-installed site: drush si -y drops and
     * recreates the tables.
     */
    protected function installSite(string $siteDir, string $siteName, string $project, string $siteTitle): void
    {
        $this->scaffoldSettings($siteDir);

        $this->style->section('Installing Drupal...');
        $this->runLive(sprintf(
            'vendor/bin/drush si --db-url=%s --site-name=%s --account-name=admin --account-pass=admin -y',
            escapeshellarg('sqlite://sites/default/files/.ht.sqlite'),
            escapeshellarg($siteTitle)
        ), $siteDir);

        // Required for hidden test modules to be discoverable.
        $this->appendSettingsLine($siteDir, "\$settings['extension_discovery_scan_tests'] = TRUE;");

        $this->style->section('Writing core/phpunit.xml for functional tests...');
        $this->writePhpUnitXml($siteDir, $siteName);

        $this->style->section("Enabling $project...");
        $this->runLiveWarn("vendor/bin/drush en $project -y", $siteDir);
    }

    /**
     * Returns "npm run build" when the module has a package.json build script.
     */
    protected function detectNpmBuild(string $moduleDir): ?string
    {
        $packageFile = $moduleDir . '/package.json';
        if (!file_exists($packageFile)) {
            return null;
        }
        $package = json_decode(file_get_contents($packageFile), true);
        return isset($package['scripts']['build']) ? 'npm run build' : null;
    }

    /**
     * npm install + the project's build command (canvas: workspace build;
     * generic: only when package.json defines a build script).
     *
     * Returns false when the module has no frontend build.
     */
    protected function buildFrontend(string $moduleDir, string $project, string $npmMode = 'ci'): bool
    {
        $npmBuild = ProjectConfig::overrides($project)['npm_build'] ?? $this->detectNpmBuild($moduleDir);
        if (!$npmBuild) {
            return false;
        }
        if ($npmMode === 'ci') {
            // Clean install from the lock file (what CI does). Rewrites all of
            // node_modules, so clones avoid it.
            $this->style->section('Installing JS dependencies (npm ci)...');
            $this->runLiveWarn(file_exists("$moduleDir/package-lock.json") ? 'npm ci' : 'npm install', $moduleDir);
        } elseif ($npmMode === 'install') {
            // Delta install on top of the existing node_modules: only packages
            // whose locked version differs are touched. npm may rewrite the
            // lock; revert that so the tree stays clean for later checkouts.
            $this->style->section('Updating JS dependencies (npm install)...');
            $this->runLiveWarn('npm install', $moduleDir);
            $this->runLiveWarn('git checkout -- package.json package-lock.json 2>/dev/null || true', $moduleDir);
        }
        $this->style->section('Building frontend...');
        $this->runLiveWarn($npmBuild, $moduleDir);
        return true;
    }

    /**
     * Prints (and optionally opens) a one-time login link.
     */
    protected function printLogin(string $siteDir, string $siteName, bool $open): void
    {
        $siteUrl = "http://$siteName.test/";
        // --no-browser: drush uli opens the browser by default; we open it
        // ourselves so the URL is also printed.
        $loginUrl = $this->capture(sprintf(
            'vendor/bin/drush uli --uri=%s --no-browser 2>/dev/null',
            escapeshellarg($siteUrl)
        ), $siteDir);
        if ($loginUrl) {
            $this->style->info("One-time login: $loginUrl");
            if ($open) {
                $this->runLiveWarn(sprintf('open %s', escapeshellarg($loginUrl)));
            }
        }
    }

    /**
     * composer require -W can re-resolve drupal/core from the dist package to
     * the core/ path repository and delete core/ while doing so. Restore it
     * from the template when that happens.
     */
    protected function ensureCoreIntact(string $siteDir, string $templateDir): void
    {
        if (file_exists("$siteDir/core/lib/Drupal.php")) {
            return;
        }
        $this->style->warning('composer removed core/ — restoring it from the template.');
        $this->runLiveWarn(sprintf('rm -rf %s', escapeshellarg("$siteDir/core")));
        $this->runLive(sprintf('cp -c -R %s %s', escapeshellarg("$templateDir/core"), escapeshellarg("$siteDir/core")));
        $this->runLiveWarn('composer dump-autoload', $siteDir);
    }

    /**
     * Deletes a site directory. drush si leaves sites/default read-only, so a
     * plain rm -rf fails halfway; make everything writable first.
     */
    protected function removeSiteDir(string $siteDir): void
    {
        $this->runLiveWarn(sprintf('chmod -R u+w %s', escapeshellarg($siteDir)));
        $this->runLive(sprintf('rm -rf %s', escapeshellarg($siteDir)));
    }

    /**
     * Writes .site-meta.json (merging over any existing values).
     */
    protected function writeSiteMeta(string $siteDir, array $meta): void
    {
        SiteMeta::write($siteDir, $meta);
        $this->style->info('Wrote ' . SiteMeta::FILE);
    }

    protected function writePhpUnitXml(string $siteDir, string $siteName): void
    {
        $distFile = $siteDir . '/core/phpunit.xml.dist';
        $xmlFile  = $siteDir . '/core/phpunit.xml';

        if (!file_exists($distFile)) {
            $this->style->info('core/phpunit.xml.dist not found — skipping phpunit.xml generation.');
            return;
        }

        $contents = file_get_contents($distFile);
        $baseUrl  = "http://{$siteName}.test/";
        $dbUrl    = 'sqlite://localhost/sites/default/files/.ht.sqlite';

        $contents = preg_replace(
            '/(<env name="SIMPLETEST_BASE_URL"\s+value=")[^"]*(")/m',
            '${1}' . $baseUrl . '${2}',
            $contents
        );
        $contents = preg_replace(
            '/(<env name="SIMPLETEST_DB"\s+value=")[^"]*(")/m',
            '${1}' . $dbUrl . '${2}',
            $contents
        );

        file_put_contents($xmlFile, $contents);
        $this->style->info("Written: $xmlFile");
        $this->style->info("  SIMPLETEST_BASE_URL=$baseUrl");
        $this->style->info("  SIMPLETEST_DB=$dbUrl");
    }

    /**
     * Append a settings.php line if not already present.
     * $webRoot is the directory that contains sites/ (i.e. the Drupal web root).
     */
    protected function appendSettingsLine(string $webRoot, string $line): void
    {
        $settingsFile = $webRoot . '/sites/default/settings.php';
        if (!file_exists($settingsFile) || str_contains(file_get_contents($settingsFile), $line)) {
            return;
        }
        // drush si sets settings.php to 444; make it writable temporarily.
        chmod($settingsFile, 0644);
        file_put_contents($settingsFile, "\n" . $line . "\n", FILE_APPEND);
        chmod($settingsFile, 0444);
    }

    /**
     * Ensures sites/default has settings.php and a writable files dir.
     */
    protected function scaffoldSettings(string $siteDir): void
    {
        $defaultDir   = $siteDir . '/sites/default';
        $settingsFile = $defaultDir . '/settings.php';

        if (!is_dir($defaultDir)) {
            mkdir($defaultDir, 0755, true);
        }
        if (!file_exists($settingsFile) && file_exists($defaultDir . '/default.settings.php')) {
            copy($defaultDir . '/default.settings.php', $settingsFile);
        }
        $filesDir = $defaultDir . '/files';
        if (!is_dir($filesDir)) {
            mkdir($filesDir, 0777, true);
        }
    }

    /**
     * Records extra modules in .site-extras.json so they can be re-required
     * after a git reset on core.
     */
    protected function saveExtras(string $siteDir, string $project, array $modules): void
    {
        $path     = $siteDir . '/.site-extras.json';
        $existing = file_exists($path) ? json_decode(file_get_contents($path), true) : [];
        $existing['project'] = $project;
        $existing['modules'] = array_values(array_unique(array_merge($existing['modules'] ?? [], $modules)));
        file_put_contents($path, json_encode($existing, JSON_PRETTY_PRINT) . "\n");
        $this->style->info('Extras saved to .site-extras.json');
    }
}
