<?php

namespace TedbowDrupalScripts;

/**
 * Per-project behaviour overrides for site:setup / site:clone / site:template.
 *
 * Projects not listed use generic defaults: default branch from GitLab, a
 * single dev-deps composer install, npm build only when the module's
 * package.json defines a build script.
 */
final class ProjectConfig
{
    private const OVERRIDES = [
        'drupal' => [
            'default_branch' => 'main',
        ],
        'canvas' => [
            'default_branch'     => '1.x',
            // 4-way composer install order (core-dev, deps, coder, phpstan).
            'split_dev_deps'     => true,
            // drupal/coder:^8.3 pins phpcs 3.x — canvas's phpcs config
            // references sniffs that coder 9.x (phpcs 4.x) dropped.
            'extra_dev_requires' => ['drupal/coder' => '^8.3'],
            // The root build script runs Turborepo, which builds the
            // workspaces the ui workspace depends on first (json-render,
            // headless, ...). Do not list workspaces here: the list goes stale.
            'npm_build'          => 'npm run build',
        ],
    ];

    /**
     * Drupal core itself is the project: the site directory is the checkout.
     *
     * @see \TedbowDrupalScripts\Traits\CoreSiteTrait
     */
    public static function isCore(string $project): bool
    {
        return $project === 'drupal';
    }

    public static function overrides(string $project): array
    {
        return self::OVERRIDES[$project] ?? [];
    }
}
