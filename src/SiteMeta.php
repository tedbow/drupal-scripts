<?php

namespace TedbowDrupalScripts;

/**
 * Reads and writes the `.site-meta.json` file that identifies a dev site.
 *
 * Written by site:setup, site:template and site:clone; read by site:gc,
 * site:template and external tooling (e.g. find-dev-folder) so a site's
 * project, branch, issue and template can be known without parsing names.
 */
final class SiteMeta
{
    public const FILE = '.site-meta.json';

    public static function path(string $siteDir): string
    {
        return rtrim($siteDir, '/') . '/' . self::FILE;
    }

    public static function read(string $siteDir): ?array
    {
        $file = self::path($siteDir);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    /**
     * Merges $meta over any existing file and stamps `updated_at`.
     */
    public static function write(string $siteDir, array $meta): array
    {
        $existing = self::read($siteDir) ?? [];
        $merged = array_merge($existing, $meta);
        $merged['updated_at'] = date(DATE_ATOM);
        if (!isset($merged['created_at'])) {
            $merged['created_at'] = $merged['updated_at'];
        }
        file_put_contents(self::path($siteDir), json_encode($merged, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        return $merged;
    }
}
