<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * The site-wide conversations screen (Pages > AI Conversations). The menu item exists only while conversations are switched on and
 * the user may use them; the screen itself is a React app (build/dashboard.js) that talks to ConversationRestController.
 */
final class ConversationDashboard
{
    public const SLUG = 'taipb-conversations';

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
    }

    public static function menu(): void
    {
        if (!ConversationRuntime::enabled() || !current_user_can('edit_pages') || !MarkupGenerator::user_can_generate()) {
            return;
        }
        $hook = add_submenu_page('edit.php?post_type=page', 'AI Conversations', 'AI Conversations', 'edit_pages', self::SLUG, [self::class, 'render']);
        if (is_string($hook)) {
            add_action('admin_enqueue_scripts', static function (string $suffix) use ($hook): void {
                if ($suffix === $hook) {
                    self::enqueue();
                }
            });
        }
    }

    public static function render(): void
    {
        if (!ConversationRuntime::enabled() || !current_user_can('edit_pages') || !MarkupGenerator::user_can_generate()) {
            wp_die(esc_html__('Not allowed.', 'timberland-ai-page-builder'), '', ['response' => 403]);
        }
        echo '<div class="wrap"><h1>' . esc_html__('AI Conversations', 'timberland-ai-page-builder') . '</h1>';
        if (!ConversationStore::ready()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Conversation storage is not ready yet. Reload this page; if it persists, check Settings > AI Page Builder.', 'timberland-ai-page-builder') . '</p></div></div>';
            return;
        }
        echo '<p>' . esc_html__('Describe a page, review the proposal, and create a draft. Nothing is published, and nothing is saved to your site until you confirm.', 'timberland-ai-page-builder') . '</p>';
        echo '<div id="taipb-dashboard-root"></div></div>';
    }

    public static function enqueue(): void
    {
        $asset_file = TAIPB_PLUGIN_DIR . 'build/dashboard.asset.php';
        if (!file_exists($asset_file)) {
            return;
        }
        $asset = require $asset_file;
        wp_enqueue_script('taipb-dashboard', TAIPB_PLUGIN_URL . 'build/dashboard.js', $asset['dependencies'], $asset['version'], true);
        if (file_exists(TAIPB_PLUGIN_DIR . 'build/dashboard.css')) {
            wp_enqueue_style('taipb-dashboard', TAIPB_PLUGIN_URL . 'build/dashboard.css', [], $asset['version']);
        }
    }
}
