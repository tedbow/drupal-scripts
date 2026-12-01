<?php

namespace TedbowDrupalScripts;

/**
 * Compares a module's dev requirements with a dev site's root composer.json.
 *
 * site:setup and site:clone copy each `require-dev` constraint of the module
 * into the site root with `composer require --dev`. Nothing repeats that when
 * the module's composer.json changes later (a pull, a merge, a branch
 * switch), so the site keeps the old packages. This class finds that drift
 * without running composer: a constraint that was installed is in the root
 * composer.json verbatim.
 *
 * Kept free of console dependencies: the git hook in hooks/site-deps-check
 * calls it on every merge and checkout.
 *
 * @see \TedbowDrupalScripts\Command\SiteSync
 * @see \TedbowDrupalScripts\Traits\SiteSetupTrait::installDevDeps()
 */
final class DevDepsDrift
{
    /**
     * Finds the dev site a path belongs to.
     *
     * @return string|null
     *   The closest directory at or above $path that has a .site-meta.json.
     */
    public static function findSiteDir(string $path): ?string
    {
        $dir = realpath($path) ?: $path;
        while ($dir !== '' && $dir !== '/' && $dir !== '.') {
            if (is_file(SiteMeta::path($dir))) {
                return $dir;
            }
            $parent = dirname($dir);
            if ($parent === $dir) {
                break;
            }
            $dir = $parent;
        }
        return null;
    }

    /**
     * The constraints the site root must carry for a project.
     *
     * @return array<string, string>|null
     *   Package => constraint, or NULL when the module's composer.json cannot
     *   be read.
     */
    public static function expected(string $siteDir, string $project): ?array
    {
        $module = self::readJson("$siteDir/modules/contrib/$project/composer.json");
        if ($module === null) {
            return null;
        }
        $overrides = ProjectConfig::overrides($project)['extra_dev_requires'] ?? [];
        $expected = [];
        foreach ($module['require-dev'] ?? [] as $package => $constraint) {
            // Platform requirements (php, ext-*) are never required at the root.
            if (!str_contains($package, '/')) {
                continue;
            }
            $expected[$package] = $overrides[$package] ?? $constraint;
        }
        return $expected + $overrides;
    }

    /**
     * Lists the packages whose root constraint differs from the module's.
     *
     * @return array<string, array{expected: string, actual: ?string}>|null
     *   Package => the constraint the module asks for and the one the site
     *   root has (NULL when the root does not require the package). An empty
     *   array means in sync. NULL means the comparison is not possible.
     */
    public static function drift(string $siteDir, string $project): ?array
    {
        $expected = self::expected($siteDir, $project);
        $root = self::readJson("$siteDir/composer.json");
        if ($expected === null || $root === null) {
            return null;
        }
        // A manual `composer require` without --dev lands in `require`.
        $actual = ($root['require-dev'] ?? []) + ($root['require'] ?? []);
        $drift = [];
        foreach ($expected as $package => $constraint) {
            if (($actual[$package] ?? null) !== $constraint) {
                $drift[$package] = ['expected' => $constraint, 'actual' => $actual[$package] ?? null];
            }
        }
        return $drift;
    }

    /**
     * One line per drifted package, e.g. "drupal/foo: ^2 (site has ^1)".
     *
     * @param array<string, array{expected: string, actual: ?string}> $drift
     *
     * @return list<string>
     */
    public static function describe(array $drift): array
    {
        $lines = [];
        foreach ($drift as $package => $pair) {
            $lines[] = sprintf(
                '%s: %s (site has %s)',
                $package,
                $pair['expected'],
                $pair['actual'] ?? 'nothing'
            );
        }
        return $lines;
    }

    private static function readJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }
}
