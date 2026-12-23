<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * The site-wide conversations screen (AI Page Builder > Conversations). The menu item exists only while conversations are switched on and
 * the user may use them; the screen itself is a React app (build/dashboard.js) that talks to ConversationRestController.
 */
final class ConversationDashboard
{
    public const SLUG = 'taipb-conversations';

    public static function register(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'maybe_enqueue']);
    }

    /** The screen exists for users who may use conversations while they are switched on. */
    public static function available(): bool
    {
        return ConversationRuntime::enabled() && current_user_can('edit_pages') && MarkupGenerator::user_can_generate();
    }

    public static function maybe_enqueue(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reading which admin page is open; nothing is changed.
        if (isset($_GET['page']) && self::SLUG === sanitize_key(wp_unslash($_GET['page'])) && self::available()) {
            self::enqueue();
        }
    }

    public static function render(): void
    {
        if (!self::available()) {
            wp_die(esc_html__('Not allowed.', 'timberland-ai-page-builder'), '', ['response' => 403]);
        }
        echo '<div class="wrap"><h1>' . esc_html__('AI Conversations', 'timberland-ai-page-builder') . '</h1>';
        if (!ConversationStore::ready()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__('Conversation storage is not ready yet. Reload this page; if it persists, check AI Page Builder > Settings.', 'timberland-ai-page-builder') . '</p></div></div>';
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
        if (current_user_can('upload_files')) {
            wp_enqueue_media(); // the media library picker for image references; only people who may browse the library get it
        }
        wp_enqueue_script('taipb-dashboard', TAIPB_PLUGIN_URL . 'build/dashboard.js', $asset['dependencies'], $asset['version'], true);
        if (file_exists(TAIPB_PLUGIN_DIR . 'build/dashboard.css')) {
            wp_enqueue_style('taipb-dashboard', TAIPB_PLUGIN_URL . 'build/dashboard.css', [], $asset['version']);
        }
    }
}
