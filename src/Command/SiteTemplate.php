<?php

namespace TedbowDrupalScripts\Command;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TedbowDrupalScripts\ProjectConfig;
use TedbowDrupalScripts\SiteMeta;
use TedbowDrupalScripts\Traits\CoreSiteTrait;
use TedbowDrupalScripts\Traits\GitLabTrait;
use TedbowDrupalScripts\Traits\SiteSetupTrait;

/**
 * Manages template sites under <sites_dir>/_templates/<project>-<branch>.
 *
 * A template is a normal site built by site:setup (module at the branch's
 * tip). site:clone APFS-clones it per ticket, so the slow build happens
 * once per project+branch.
 *
 *   site:template build  --project=canvas --branch=1.x
 *   site:template build  --project=drupal --branch=main   (core itself)
 *   site:template list
 *   site:template refresh canvas-1.x | --all
 */
class SiteTemplate extends CommandBase
{
    use CoreSiteTrait;
    use GitLabTrait;
    use SiteSetupTrait;

    protected static $defaultName = 'site:template';
    protected static $requireAtRoot = false;
    protected const REQUIRE_CLEAN_GIT = false;

    protected function configure()
    {
        parent::configure();
        $this->setDescription('Build, list or refresh template sites used by site:clone');
        $this->addArgument('action', InputArgument::REQUIRED, 'build | list | refresh');
        $this->addArgument('name', InputArgument::OPTIONAL, 'Template name for refresh (e.g. canvas-1.x)');
        $this->addOption('project', null, InputOption::VALUE_REQUIRED, 'Contrib project machine name, or "drupal" for core itself (build)', 'canvas');
        $this->addOption('branch', null, InputOption::VALUE_REQUIRED, 'Module branch (build; default: project default branch)');
        $this->addOption('drupal-version', null, InputOption::VALUE_REQUIRED, 'Override Drupal version (build)');
        $this->addOption('modules', null, InputOption::VALUE_REQUIRED, 'Extra modules to require (build)');
        $this->addOption('all', null, InputOption::VALUE_NONE, 'Refresh every template');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        if (self::FAILURE === parent::execute($input, $output)) {
            return self::FAILURE;
        }
        return match ($input->getArgument('action')) {
            'build'   => $this->build($input, $output),
            'list'    => $this->list($input, $output),
            'refresh' => $this->refresh($input),
            default   => $this->usage(),
        };
    }

    private function usage(): int
    {
        $this->style->error('Action must be one of: build, list, refresh');
        return self::FAILURE;
    }

    /**
     * Builds a template by delegating to site:setup.
     */
    private function build(InputInterface $input, OutputInterface $output): int
    {
        $project = $input->getOption('project');
        $branch = $input->getOption('branch')
            ?? ProjectConfig::overrides($project)['default_branch']
            ?? $this->getProjectDefaultBranch("project/$project");
        if (!$branch) {
            $this->style->error("Could not determine default branch for project/$project; use --branch.");
            return self::FAILURE;
        }
        $name = $this->templateName($project, $branch);
        $dir = $this->templateDir($name);
        if (is_dir($dir)) {
            $this->style->error("Template already exists: $dir (use `site:template refresh $name`).");
            return self::FAILURE;
        }

        if (ProjectConfig::isCore($project)) {
            return $this->buildCore($name, $dir, $branch);
        }

        $this->style->title("Building template $name");
        $args = [
            'command'     => 'site:setup',
            'site-dir'    => "_templates/$name",
            '--project'   => $project,
            '--branch'    => $branch,
            '--site-name' => "Template $name",
            '--no-open'   => true,
            '--role'      => 'template',
        ];
        if ($input->getOption('drupal-version')) {
            $args['--drupal-version'] = $input->getOption('drupal-version');
        }
        if ($input->getOption('modules')) {
            $args['--modules'] = $input->getOption('modules');
        }
        $exit = $this->getApplication()->find('site:setup')->run(new ArrayInput($args), $output);
        if ($exit !== self::SUCCESS) {
            return $exit;
        }
        $this->writeSiteMeta($dir, ['role' => 'template', 'template' => $name, 'refreshed_at' => date(DATE_ATOM)]);
        $this->style->success("Template ready: $dir");
        $this->style->info("Clone it per ticket with: do.php site:clone <site-dir> --issue-url=<url>");
        return self::SUCCESS;
    }

    /**
     * Builds a Drupal core template: a full clone of the branch, installed.
     */
    private function buildCore(string $name, string $dir, string $branch): int
    {
        $this->style->title("Building core template $name");
        try {
            $this->cloneCoreRepo($dir, $branch);
            $this->writeCoreGitExcludes($dir);
            $this->style->section('Running composer install...');
            $this->coreComposerInstall($dir);
            $this->installCoreSite($dir, $name, "Template $name");
        } catch (\RuntimeException $e) {
            $this->style->error($e->getMessage());
            return self::FAILURE;
        }
        $this->writeSiteMeta($dir, [
            'role'           => 'template',
            'template'       => $name,
            'project'        => 'drupal',
            'canonical_path' => 'project/drupal',
            'branch'         => $branch,
            'target_branch'  => $branch,
            'drupal_version' => $branch,
            'module_head'    => $this->gitHead($dir),
            'installed'      => true,
            'built_by'       => 'site:template',
            'refreshed_at'   => date(DATE_ATOM),
        ] + $this->coreSiteMeta($dir));
        $this->style->success("Template ready: $dir");
        $this->style->info('Clone it per issue with: do.php site:clone <site-dir> --issue-url=<url>');
        return self::SUCCESS;
    }

    /**
     * Fast-forwards a core template and reinstalls it.
     */
    private function refreshCore(string $name, string $dir, string $branch): void
    {
        if (!is_dir("$dir/.git")) {
            throw new \RuntimeException("Core repo missing: $dir");
        }
        $this->style->title("Refreshing core template $name");
        $before = $this->gitHead($dir);
        $this->runLive(sprintf('git checkout %s', escapeshellarg($branch)), $dir);
        $this->runLive('git pull --ff-only', $dir);
        $after = $this->gitHead($dir);
        $changed = $this->changedPaths($dir, $before);
        $this->style->info(sprintf('%s → %s (%d files changed)', substr($before, 0, 10), substr($after, 0, 10), count($changed)));

        $this->writeCoreGitExcludes($dir);
        if (self::touchesCoreComposer($changed)) {
            $this->style->section('Composer manifests changed — reinstalling...');
            $this->coreComposerInstall($dir);
        }
        $this->installCoreSite($dir, $name, "Template $name");

        $this->writeSiteMeta($dir, [
            'role'         => 'template',
            'template'     => $name,
            'module_head'  => $after,
            'refreshed_at' => date(DATE_ATOM),
            'installed'    => true,
        ] + $this->coreSiteMeta($dir));
        $this->style->success("Template $name refreshed. Existing clones are unaffected.");
    }

    /**
     * @return array<string, array> name => meta
     */
    private function templates(): array
    {
        $templates = [];
        foreach (glob($this->templatesDir() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
            $templates[basename($dir)] = SiteMeta::read($dir) ?? [];
        }
        return $templates;
    }

    private function list(InputInterface $input, OutputInterface $output): int
    {
        $templates = $this->templates();
        if (!$templates) {
            $this->style->warning('No templates in ' . $this->templatesDir() . '. Build one with `site:template build`.');
            return self::SUCCESS;
        }
        $rows = [];
        foreach ($templates as $name => $meta) {
            $dir = $this->templateDir($name);
            $rows[] = [
                'name'           => $name,
                'project'        => $meta['project'] ?? '?',
                'branch'         => $meta['branch'] ?? '?',
                'drupal_version' => $meta['drupal_version'] ?? '?',
                'module_head'    => substr($meta['module_head'] ?? '', 0, 10),
                'refreshed_at'   => $meta['refreshed_at'] ?? $meta['created_at'] ?? '?',
                'size'           => $this->capture(sprintf('du -sh %s | cut -f1', escapeshellarg($dir))),
            ];
        }
        if ($this->outputJson($input)) {
            $output->writeln(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return self::SUCCESS;
        }
        $this->style->table(array_keys($rows[0]), $rows);
        return self::SUCCESS;
    }

    private function refresh(InputInterface $input): int
    {
        $templates = $this->templates();
        $name = $input->getArgument('name');
        if ($input->getOption('all')) {
            $targets = array_keys($templates);
        } elseif ($name) {
            if (!isset($templates[$name])) {
                $this->style->error("Unknown template '$name'. Known: " . implode(', ', array_keys($templates)));
                return self::FAILURE;
            }
            $targets = [$name];
        } else {
            $this->style->error('refresh needs a template name or --all');
            return self::FAILURE;
        }

        $exit = self::SUCCESS;
        foreach ($targets as $target) {
            try {
                $this->refreshOne($target, $templates[$target]);
            } catch (\Exception $e) {
                $this->style->error("Refresh of $target failed: " . $e->getMessage());
                $exit = self::FAILURE;
            }
        }
        return $exit;
    }

    private function refreshOne(string $name, array $meta): void
    {
        $dir = $this->templateDir($name);
        $project = $meta['project'] ?? null;
        $branch = $meta['branch'] ?? null;
        if (!$project || !$branch) {
            throw new \RuntimeException("$dir has no usable .site-meta.json (project/branch missing)");
        }
        if (ProjectConfig::isCore($project)) {
            $this->refreshCore($name, $dir, $branch);
            return;
        }
        $canonicalPath = $meta['canonical_path'] ?? "project/$project";
        $moduleDir = "$dir/modules/contrib/$project";
        if (!is_dir("$moduleDir/.git")) {
            throw new \RuntimeException("Module repo missing: $moduleDir");
        }

        $this->style->title("Refreshing template $name");

        // A core version bump means a new template, not an in-place refresh:
        // the core clone is shallow at a fixed tag.
        $detected = $this->detectDrupalVersion($canonicalPath, $branch);
        if ($detected && isset($meta['drupal_version']) && $detected !== $meta['drupal_version']) {
            $this->style->warning(sprintf(
                "CI now targets Drupal %s (template has %s). Build a new template instead:\n  do.php site:template build --project=%s --branch=%s",
                $detected,
                $meta['drupal_version'],
                $project,
                $branch
            ));
            return;
        }

        $before = $this->gitHead($moduleDir);
        $this->style->section("Updating $project@$branch...");
        $this->runLive(sprintf('git checkout %s', escapeshellarg($branch)), $moduleDir);
        $this->runLive('git pull --ff-only', $moduleDir);
        $after = $this->gitHead($moduleDir);
        $changed = $this->changedPaths($moduleDir, $before);
        $this->style->info(sprintf('%s → %s (%d files changed)', substr($before, 0, 10), substr($after, 0, 10), count($changed)));

        if (self::touchesComposer($changed)) {
            $this->style->section('Module composer deps changed — reinstalling dev dependencies...');
            $this->installProjectDevDeps($dir, $moduleDir, $project, $meta['drupal_version'] ?? $detected);
        }
        if ($before === '' || self::touchesFrontend($changed)) {
            $this->buildFrontend($moduleDir, $project, ($before === '' || self::touchesNpmDeps($changed)) ? 'ci' : 'none');
        }

        $this->installDepsHooks($moduleDir);

        $this->installSite($dir, $name, $project, "Template $name");

        $this->writeSiteMeta($dir, [
            'role'         => 'template',
            'template'     => $name,
            'module_head'  => $after,
            'refreshed_at' => date(DATE_ATOM),
            'installed'    => true,
        ]);
        $this->style->success("Template $name refreshed. Existing clones are unaffected.");
    }
}
