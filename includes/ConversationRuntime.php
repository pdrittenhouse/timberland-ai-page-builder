<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/** Server-side foundation only. No public endpoint or model may enable it; only an administrator (manage_options) can, from the settings page, or the host through wp-config.php. */
final class ConversationRuntime
{
    public const CRON = 'taipb_expire_conversations';
    public const MONTHS = 12;

    public static function months(mixed $value, int $fallback = self::MONTHS): int
    {
        if (!is_int($value) && !is_string($value)) {
            return $fallback;
        }
        $months = filter_var($value, FILTER_VALIDATE_INT);
        return $months >= 1 && $months <= 120 ? $months : $fallback;
    }

    /** Last expired update timestamp, UTC. Clamp an anniversary to the last day of a shorter month. */
    public static function cutoff(int $now, int $months): int
    {
        $date = new \DateTimeImmutable('@' . $now);
        $start = $date->modify('first day of this month')->modify("-{$months} months");
        $day = min((int) $date->format('j'), (int) $start->format('t'));
        // If the anniversary month lacks a day (e.g. Feb 29), retain through its final second.
        if ((int) $date->format('j') > $day || ($date->format('j') === $date->format('t')
            && $date->format('H:i:s') === '23:59:59')) {
            return $start->modify('last day of this month')->setTime(23, 59, 59)->getTimestamp();
        }
        return $start->modify('+' . ($day - 1) . ' days')->getTimestamp();
    }

    public static function missing(): array
    {
        global $wp_version;
        $missing = [];
        if (version_compare((string) $wp_version, '6.5', '<')) {
            $missing[] = 'WordPress 6.5 or newer';
        }
        if (!defined('ACF_VERSION') || version_compare((string) constant('ACF_VERSION'), '6.0', '<')) {
            $missing[] = 'ACF 6 or newer';
        }
        if (!class_exists(\Timberland\Framework\BlockPatternIndex::class)) {
            $missing[] = 'Timberland with BlockPatternIndex';
        }
        return $missing;
    }

    /** The wp-config constant, when defined, decides alone (true enables, anything else disables) so a host can lock the feature either way. */
    public static function controlled_by_constant(): bool
    {
        return defined('TAIPB_CONVERSATIONS');
    }

    /** Switched on by the operator, by the constant or, when there is no constant, by the setting on the plugin's settings page. */
    public static function configured(): bool
    {
        if (self::controlled_by_constant()) {
            return true === constant('TAIPB_CONVERSATIONS');
        }
        $settings = get_option('taipb_settings', []);
        return is_array($settings) && true === ($settings['conversations_enabled'] ?? false);
    }

    public static function enabled(): bool
    {
        return self::configured() && did_action('init') && !self::missing();
    }

    /**
     * Whether the trusted draft writer may run: the conversations feature, or the MCP draft workflow. MCP being on never turns conversations on
     * (their screens, routes and provider calls stay off); it only lets approved, connected people use the same reviewed draft writer.
     */
    public static function draftsAllowed(): bool
    {
        return self::enabled() || McpRuntime::enabled();
    }

    public static function boot(): void
    {
        if (self::enabled()) {
            ConversationStore::install();
        }
        if (get_option('taipb_conversation_schema') && !wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON);
        }
    }
}
