<?php

namespace TedbowDrupalScripts\Traits;

use TedbowDrupalScripts\Settings;

/**
 * Helpers for dev sites where Drupal core itself is the project under work.
 *
 * A core site differs from a contrib site (SiteSetupTrait) in four ways:
 * - The git checkout is the site directory: there is no module clone.
 * - It is a full clone of a core branch, so an MR branch can be checked out.
 * - There is no Drush: core's own CLI (core/scripts/drupal, vendor/bin/dr)
 *   installs the site and prints the login link.
 * - Core `main` needs a newer PHP than the default CLI. Every command runs
 *   through the binary from settings.yml `core_php`, and the directory name
 *   starts with `core_site_prefix` so the web server routes the site to the
 *   matching PHP-FPM pool.
 *
 * Expects the using class to also use SiteSetupTrait.
 */
trait CoreSiteTrait
{
    /**
     * Paths written into a core checkout that must not show up in git status.
     */
    protected const CORE_GIT_EXCLUDES = [
        '/vendor/',
        '/sites/default/files/',
        '/sites/default/settings.php',
        '/sites/simpletest/',
        '/core/phpunit.xml',
        '/.site-meta.json',
        '/.idea/',
    ];

    /**
     * The PHP binary for core sites (settings.yml `core_php`).
     *
     * @throws \RuntimeException
     */
    protected function corePhp(): string
    {
        $php = (string) Settings::getSetting('core_php', '/opt/homebrew/opt/php@8.5/bin/php');
        if (!is_executable($php)) {
            throw new \RuntimeException("PHP binary for core sites not found: $php (set `core_php` in settings.yml).");
        }
        return $php;
    }

    /**
     * Directory-name prefix that routes a site to the core PHP-FPM pool.
     */
    protected function coreSitePrefix(): string
    {
        return (string) Settings::getSetting('core_site_prefix', 'core-');
    }

    protected function coreSiteName(string $name): string
    {
        $prefix = $this->coreSitePrefix();
        return $prefix === '' || str_starts_with($name, $prefix) ? $name : $prefix . $name;
    }

    /**
     * Shell prefix that runs Composer under the core PHP binary.
     */
    protected function coreComposer(): string
    {
        $composer = $this->capture('command -v composer');
        if ($composer === '') {
            throw new \RuntimeException('composer not found on PATH.');
        }
        return escapeshellarg($this->corePhp()) . ' ' . escapeshellarg($composer);
    }

    /**
     * Runs one of core's own CLI scripts under the core PHP binary.
     */
    protected function coreCli(string $script, string $args): string
    {
        return sprintf('%s %s %s', escapeshellarg($this->corePhp()), $script, $args);
    }

    /**
     * Full clone of a core branch. Never shallow: MR branches need history.
     */
    protected function cloneCoreRepo(string $dir, string $branch): void
    {
        if (!is_dir(dirname($dir))) {
            mkdir(dirname($dir), 0755, true);
        }
        $this->runLive(sprintf(
            'git clone --branch %s %s %s',
            escapeshellarg($branch),
            escapeshellarg('git@git.drupal.org:project/drupal.git'),
            escapeshellarg($dir)
        ));
    }

    /**
     * Keeps build output out of `git status` without touching .gitignore.
     */
    protected function writeCoreGitExcludes(string $siteDir): void
    {
        $file = "$siteDir/.git/info/exclude";
        if (!is_dir(dirname($file))) {
            return;
        }
        $existing = is_file($file) ? (string) file_get_contents($file) : '';
        $missing = array_filter(self::CORE_GIT_EXCLUDES, static fn (string $line): bool => !str_contains($existing, $line));
        if ($missing) {
            file_put_contents($file, rtrim($existing) . "\n" . implode("\n", $missing) . "\n");
        }
    }

    protected function coreComposerInstall(string $siteDir): void
    {
        $this->runLive($this->coreComposer() . ' install --no-interaction', $siteDir);
    }

    /**
     * Root or core composer manifests changed: vendor/ must be reinstalled.
     */
    protected static function touchesCoreComposer(array $paths): bool
    {
        return (bool) array_intersect($paths, ['composer.json', 'composer.lock', 'core/composer.json']);
    }

    /**
     * Installs (or reinstalls) Drupal on sqlite with core's install command.
     *
     * The command refuses to run on an installed site, so the previous
     * settings.php and files directory are removed first.
     */
    protected function installCoreSite(string $siteDir, string $siteName, string $siteTitle): void
    {
        $default = "$siteDir/sites/default";
        if (is_dir($default)) {
            // The installer leaves sites/default and settings.php read-only.
            $this->runLiveWarn(sprintf('chmod -R u+w %s', escapeshellarg($default)));
            $this->runLiveWarn(sprintf('rm -rf %s %s', escapeshellarg("$default/files"), escapeshellarg("$default/settings.php")));
        }

        $this->style->section('Installing Drupal core...');
        // core/scripts/drupal is deprecated once `dr` exists (Drupal 11.4+).
        $this->runLive($this->coreCli($this->coreHasDr($siteDir) ? 'vendor/bin/dr' : 'core/scripts/drupal', sprintf(
            'install standard --site-name=%s --password=admin --no-interaction',
            escapeshellarg($siteTitle)
        )), $siteDir);

        // Required for hidden test modules to be discoverable.
        $this->appendSettingsLine($siteDir, "\$settings['extension_discovery_scan_tests'] = TRUE;");

        $this->style->section('Writing core/phpunit.xml for functional tests...');
        $this->writePhpUnitXml($siteDir, $siteName);
    }

    /**
     * Whether this core checkout ships the `dr` CLI (Drupal 12+).
     */
    protected function coreHasDr(string $siteDir): bool
    {
        return is_file("$siteDir/vendor/bin/dr");
    }

    protected function coreCacheRebuild(string $siteDir): void
    {
        if ($this->coreHasDr($siteDir)) {
            $this->runLiveWarn($this->coreCli('vendor/bin/dr', 'cache:rebuild'), $siteDir);
        } else {
            $this->style->info('No vendor/bin/dr in this core version: rebuild caches from the UI or core/rebuild.php.');
        }
    }

    /**
     * Prints (and optionally opens) a one-time login link, or the credentials
     * when this core version has no `dr user:login`.
     */
    protected function printCoreLogin(string $siteDir, string $siteName, bool $open): void
    {
        $siteUrl = "http://$siteName.test";
        $loginUrl = '';
        if ($this->coreHasDr($siteDir)) {
            $out = $this->capture($this->coreCli('vendor/bin/dr', sprintf('user:login --url=%s 2>/dev/null', escapeshellarg($siteUrl))), $siteDir);
            if (preg_match('~https?://\S+~', $out, $matches)) {
                $loginUrl = $matches[0];
            }
        }
        if ($loginUrl === '') {
            $this->style->info("Log in at $siteUrl/user/login as admin / admin");
            return;
        }
        // writeln, not info(): a wrapped URL cannot be clicked or copied.
        $this->style->writeln("One-time login: $loginUrl");
        if ($open) {
            $this->runLiveWarn(sprintf('open %s', escapeshellarg($loginUrl)));
        }
    }

    /**
     * The .site-meta.json keys that tell other tooling how to drive the site.
     */
    protected function coreSiteMeta(string $siteDir): array
    {
        return [
            'core_site' => true,
            // The git checkout is the site root, not modules/contrib/<project>.
            'repo_dir'  => '.',
            // Run every CLI command (composer, phpunit, dr) with this binary.
            'php'       => $this->corePhp(),
            'cli'       => $this->coreHasDr($siteDir) ? 'vendor/bin/dr' : 'core/scripts/drupal',
        ];
    }
}
