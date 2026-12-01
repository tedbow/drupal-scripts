<?php

namespace TedbowDrupalScripts\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TedbowDrupalScripts\DevDepsDrift;
use TedbowDrupalScripts\ProjectConfig;
use TedbowDrupalScripts\SiteMeta;
use TedbowDrupalScripts\Traits\GitLabTrait;
use TedbowDrupalScripts\Traits\SiteSetupTrait;

/**
 * Brings an existing dev site's composer packages back in line with the
 * module's dev requirements.
 *
 * site:setup and site:clone install the module's `require-dev` once. When the
 * module's composer.json changes afterwards (a pull, a merge, a rebase), the
 * site keeps the old packages: e.g. PHPStan cannot boot because a dev
 * dependency is one minor behind. The git hooks this command installs only
 * warn about that; this command does the install.
 *
 * - site:sync [site-dir]          install when the constraints differ
 * - site:sync [site-dir] --check  report only; exit 1 on drift
 * - site:sync --all --check       report for every site and template
 * - site:sync --all --install-hooks  only (re)install the hooks everywhere
 *
 * @see \TedbowDrupalScripts\DevDepsDrift
 * @see hooks/site-deps-check
 */
class SiteSync extends CommandBase
{
    use GitLabTrait;
    use SiteSetupTrait;

    protected static $defaultName = 'site:sync';
    protected static $requireAtRoot = false;
    protected const REQUIRE_CLEAN_GIT = false;

    protected function configure()
    {
        parent::configure();
        $this->setDescription("Reinstall a dev site's composer packages when the module's dev requirements changed");
        $this->addArgument('site-dir', InputArgument::OPTIONAL, 'Site directory name under sites_dir ("_templates/<name>" allowed; default: the site the current directory is in)');
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Only report differences; exit 1 when a site has drifted');
        $this->addOption('install-hooks', null, InputOption::VALUE_NONE, 'Only install the warn-only git hooks');
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Every site and template under sites_dir (needs --check or --install-hooks)');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        if (self::FAILURE === parent::execute($input, $output)) {
            return self::FAILURE;
        }
        $check = (bool) $input->getOption('check');
        $hooksOnly = (bool) $input->getOption('install-hooks');

        if ($input->getOption('all')) {
            if (!$check && !$hooksOnly) {
                $this->style->error('--all runs composer in no site: combine it with --check or --install-hooks, then sync the drifted sites one by one.');
                return self::FAILURE;
            }
            $siteDirs = $this->allSiteDirs();
        } else {
            $arg = $input->getArgument('site-dir');
            if ($arg) {
                try {
                    [$siteDir] = $this->resolveSiteDir($arg);
                } catch (\InvalidArgumentException $e) {
                    $this->style->error($e->getMessage());
                    return self::FAILURE;
                }
            } else {
                $siteDir = DevDepsDrift::findSiteDir((string) getcwd());
            }
            if (!$siteDir || !is_file(SiteMeta::path($siteDir))) {
                $this->style->error('No dev site found: pass a site-dir, or run this inside a site built by site:setup or site:clone.');
                return self::FAILURE;
            }
            $siteDirs = [$siteDir];
        }

        if ($hooksOnly) {
            foreach ($siteDirs as $siteDir) {
                $moduleDir = $this->moduleDir($siteDir);
                if ($moduleDir) {
                    $this->installDepsHooks($moduleDir);
                }
            }
            return self::SUCCESS;
        }
        if ($check) {
            return $this->report($siteDirs, $input, $output);
        }
        return $this->sync($siteDirs[0]);
    }

    /**
     * Reports drift without changing anything.
     *
     * @param list<string> $siteDirs
     */
    private function report(array $siteDirs, InputInterface $input, OutputInterface $output): int
    {
        $rows = [];
        $drifted = 0;
        foreach ($siteDirs as $siteDir) {
            $project = SiteMeta::read($siteDir)['project'] ?? null;
            if ($project && ProjectConfig::isCore($project)) {
                // No module, so nothing can drift.
                continue;
            }
            $drift = $project ? DevDepsDrift::drift($siteDir, $project) : null;
            if ($drift) {
                $drifted++;
            }
            $rows[] = [
                'site'   => $this->siteLabel($siteDir),
                'status' => $drift === null ? 'unknown' : ($drift ? 'drift' : 'in sync'),
                'drift'  => $drift ? DevDepsDrift::describe($drift) : [],
            ];
        }
        if ($this->outputJson($input)) {
            $output->writeln(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->style->table(['site', 'status', 'module asks for'], array_map(
                static fn (array $row): array => [$row['site'], $row['status'], implode("\n", $row['drift'])],
                $rows
            ));
        }
        return $drifted ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Reinstalls the module's dev dependencies when they drifted.
     */
    private function sync(string $siteDir): int
    {
        $meta = SiteMeta::read($siteDir) ?? [];
        $project = $meta['project'] ?? null;
        if ($project && ProjectConfig::isCore($project)) {
            $this->style->success($this->siteLabel($siteDir) . ' is a core site: there are no module dev dependencies to sync. Run `composer install` with the PHP in .site-meta.json instead.');
            return self::SUCCESS;
        }
        $moduleDir = $this->moduleDir($siteDir);
        if (!$project || !$moduleDir) {
            $this->style->error("$siteDir has no usable .site-meta.json (project missing) or no module checkout.");
            return self::FAILURE;
        }
        // Also when nothing drifted: this is how an older site gets its hooks.
        $this->installDepsHooks($moduleDir);

        $drift = DevDepsDrift::drift($siteDir, $project);
        if ($drift === null) {
            $this->style->error("Could not read composer.json in $siteDir or in $moduleDir.");
            return self::FAILURE;
        }
        if (!$drift) {
            $this->style->success("$project dev dependencies are in sync with " . $this->siteLabel($siteDir) . '.');
            return self::SUCCESS;
        }
        $this->style->title('Syncing ' . $this->siteLabel($siteDir));
        $this->style->listing(DevDepsDrift::describe($drift));

        $drupalVersion = $this->installedDrupalVersion($siteDir) ?? $meta['drupal_version'] ?? null;
        if (!$drupalVersion) {
            $this->style->error("Could not determine the Drupal core version of $siteDir.");
            return self::FAILURE;
        }
        try {
            $this->installProjectDevDeps($siteDir, $moduleDir, $project, $drupalVersion);
        } catch (\RuntimeException $e) {
            $this->style->error('Dev dependency install failed; the site may need manual composer work: ' . $e->getMessage());
            return self::FAILURE;
        } finally {
            // composer require -W can delete core/: restore it from the
            // template the site was cloned from, when there is one.
            $templateDir = isset($meta['template']) ? $this->templateDir($meta['template']) : null;
            if ($templateDir && is_dir("$templateDir/core") && realpath($templateDir) !== realpath($siteDir)) {
                $this->ensureCoreIntact($siteDir, $templateDir);
            }
        }
        if (!file_exists("$siteDir/core/lib/Drupal.php")) {
            $this->style->error("composer removed core/ in $siteDir and no template is available to restore it from.");
            return self::FAILURE;
        }

        $remaining = DevDepsDrift::drift($siteDir, $project) ?? [];
        SiteMeta::write($siteDir, ['deps_synced_at' => date(DATE_ATOM), 'module_head' => $this->gitHead($moduleDir)]);
        if ($remaining) {
            $this->style->warning("Still different after the install:\n" . implode("\n", DevDepsDrift::describe($remaining)));
            return self::FAILURE;
        }
        $this->runLiveWarn('vendor/bin/drush cr', $siteDir);
        $this->style->success("$project dev dependencies synced.");
        return self::SUCCESS;
    }

    /**
     * Every directory under sites_dir and _templates with a .site-meta.json.
     *
     * @return list<string>
     */
    private function allSiteDirs(): array
    {
        $dirs = array_merge(
            glob($this->sitesDir() . '/*', GLOB_ONLYDIR) ?: [],
            glob($this->templatesDir() . '/*', GLOB_ONLYDIR) ?: []
        );
        return array_values(array_filter($dirs, static fn (string $dir): bool => is_file(SiteMeta::path($dir))));
    }

    private function moduleDir(string $siteDir): ?string
    {
        $project = SiteMeta::read($siteDir)['project'] ?? null;
        $moduleDir = "$siteDir/modules/contrib/$project";
        return $project && is_dir($moduleDir) ? $moduleDir : null;
    }

    /**
     * The site's path relative to sites_dir, e.g. "_templates/canvas-1.x".
     */
    private function siteLabel(string $siteDir): string
    {
        $prefix = $this->sitesDir() . '/';
        return str_starts_with($siteDir, $prefix) ? substr($siteDir, strlen($prefix)) : $siteDir;
    }

    /**
     * The core version on disk; .site-meta.json can be older than the site.
     */
    private function installedDrupalVersion(string $siteDir): ?string
    {
        $file = "$siteDir/core/lib/Drupal.php";
        if (is_file($file) && preg_match("/const VERSION = '([^']+)'/", (string) file_get_contents($file), $matches)) {
            return $matches[1];
        }
        return null;
    }
}
