<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/** Server-side foundation only. No public endpoint or model may enable it. */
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

    public static function enabled(): bool
    {
        return defined('TAIPB_CONVERSATIONS') && true === constant('TAIPB_CONVERSATIONS')
            && did_action('init') && !self::missing();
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
