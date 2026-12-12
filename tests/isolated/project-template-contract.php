<?php
/** Independent source-tier expectation for the real image fixture; never inferred from reported render output. */
function taipb_project_image_template(array $project, string $web, string $framework): string {
    $tiers = [rtrim($web, '/') . '/wp-content/themes/' . $project['child'], rtrim($web, '/') . '/wp-content/themes/' . $project['parent']];
    $plugin = $project['image_block_plugin'] ?? null;
    if ($plugin !== null) {
        if (!is_string($plugin) || !preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D', $plugin) || !in_array($plugin, $project['plugins'] ?? [], true)) {
            throw new RuntimeException('Image component plugin is not declared');
        }
        $tiers[] = rtrim($web, '/') . '/wp-content/plugins/' . $plugin;
    }
    $tiers[] = rtrim($framework, '/');
    foreach ($tiers as $root) {
        $file = $root . '/src/templates/blocks/image/image.twig';
        if (is_file($file)) {
            $real = realpath($file);
            if ($real === false) throw new RuntimeException('Cannot resolve intended image template');
            return $real;
        }
    }
    throw new RuntimeException('No intended image template exists in declared tiers');
}
