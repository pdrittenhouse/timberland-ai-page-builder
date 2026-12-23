<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Which tier (framework, parent, child, plugin, mu-plugin) owns a file: one list and one longest-prefix rule, shared by the project
 * catalogue and the block library so the same file never gets two different owners.
 */
final class TierOwners
{
    /** @return list<array{path:string,tier:string,id:string}> longest path first */
    public static function all(string $frameworkRoot): array
    {
        $owners = [['path' => $frameworkRoot, 'tier' => 'framework', 'id' => 'framework']];
        $owners[] = ['path' => (string) realpath(get_template_directory()), 'tier' => 'parent', 'id' => get_template()];
        if (get_stylesheet() !== get_template()) {
            $owners[] = ['path' => (string) realpath(get_stylesheet_directory()), 'tier' => 'child', 'id' => get_stylesheet()];
        }
        $plugins = array_unique(array_merge((array) get_option('active_plugins', []), array_keys((array) get_site_option('active_sitewide_plugins', []))));
        foreach ($plugins as $file) {
            $path = realpath(WP_PLUGIN_DIR . '/' . $file);
            if ($path) {
                $owners[] = ['path' => dirname($file) === '.' ? $path : dirname($path), 'tier' => 'plugin', 'id' => (string) $file];
            }
        }
        foreach (wp_get_mu_plugins() as $file) {
            $owners[] = ['path' => (string) realpath($file), 'tier' => 'mu-plugin', 'id' => basename($file)];
        }
        usort($owners, static fn(array $a, array $b): int => strlen($b['path']) <=> strlen($a['path']));
        return $owners;
    }

    /**
     * @param list<array{path:string,tier:string,id:string}> $owners
     * @return array{tier:string,id:string}|null
     */
    public static function match(string $realFile, array $owners): ?array
    {
        foreach ($owners as $owner) {
            if ($owner['path'] !== '' && ($realFile === $owner['path'] || str_starts_with($realFile, $owner['path'] . '/'))) {
                return ['tier' => $owner['tier'], 'id' => $owner['id']];
            }
        }
        return null;
    }
}
