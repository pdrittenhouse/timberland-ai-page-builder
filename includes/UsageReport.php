<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Usage totals for conversations, read from the `usage` rows stored with each conversation (one row per turn, one `calls` entry per
 * provider call). Token figures are what the provider reported; a figure it did not report is counted as unknown, never as zero.
 * Costs are ESTIMATES from a versioned rate schedule (see rates()); they are not an invoice.
 *
 * Coverage (shown to the user, not hidden): conversations only; a deleted or expired conversation takes its usage with it; each
 * conversation keeps its latest 100 turns. Plugin-side generation outside conversations and external MCP clients are not included.
 */
final class UsageReport
{
    public const MAX_DAYS = 365;
    private const MAX_CONVERSATIONS = 2000;
    private const BATCH = 200;

    /**
     * Rates in USD per million tokens. `effective` is the date the schedule was written down; it is not a promise about today's price.
     * Filter `taipb_usage_rates` replaces it (same shape); historical reports use whatever schedule is in force when they are read.
     *
     * @return array{currency:string,source:string,effective:string,models:array<string,array{input:float,output:float,cache_read:float,cache_write:float}>}
     */
    public static function rates(): array
    {
        $default = [
            'currency' => 'USD',
            'source' => 'Anthropic public API pricing page, standard (non-batch) rates, 5-minute cache writes',
            'effective' => '2026-12-22',
            'models' => [
                'claude-sonnet-5-5' => ['input' => 2.0, 'output' => 10.0, 'cache_read' => 0.10, 'cache_write' => 2.50],
                'claude-opus-5-5' => ['input' => 4.0, 'output' => 20.0, 'cache_read' => 0.20, 'cache_write' => 5.0],
            ],
        ];
        $rates = apply_filters('taipb_usage_rates', $default);
        return is_array($rates) && is_array($rates['models'] ?? null) && is_string($rates['currency'] ?? null) ? $rates : $default;
    }

    /**
     * @return array<string,mixed>
     */
    public static function report(int $days, bool $allUsers): array
    {
        global $wpdb;
        $days = max(1, min(self::MAX_DAYS, $days));
        $since = time() - $days * DAY_IN_SECONDS;
        $floor = max($since, ConversationStore::expiry()); // expired rows are hidden everywhere else, so they are not counted here either
        $rates = self::rates();
        $owner = get_current_user_id();
        $table = $wpdb->prefix . 'taipb_conversations';

        $totals = self::bucket();
        $byModel = $byDay = $byUser = $byConversation = [];
        $scanned = 0;
        $truncated = false;
        $offset = 0;
        while ($scanned <= self::MAX_CONVERSATIONS) {
            $where = $allUsers ? '' : $wpdb->prepare(' AND owner_id = %d', $owner);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- live rows by design; $where is prepared above.
            $rows = $wpdb->get_results($wpdb->prepare("SELECT owner_id, uuid, payload FROM %i WHERE updated_at > %d{$where} ORDER BY updated_at DESC, owner_id, uuid LIMIT %d OFFSET %d", $table, $floor, self::BATCH, $offset), ARRAY_A);
            if (!is_array($rows) || $rows === []) {
                break;
            }
            $offset += count($rows);
            foreach ($rows as $row) {
                if (++$scanned > self::MAX_CONVERSATIONS) {
                    $truncated = true; // a row beyond the cap exists
                    break 2;
                }
                $payload = json_decode((string) $row['payload'], true, 32);
                if (!is_array($payload) || !is_array($payload['usage'] ?? null)) {
                    continue;
                }
                $conv = (string) $row['uuid'];
                foreach ($payload['usage'] as $entry) {
                    if (!is_array($entry) || (int) ($entry['at'] ?? 0) < $since || !is_array($entry['calls'] ?? null)) {
                        continue;
                    }
                    $model = is_string($entry['model'] ?? null) && $entry['model'] !== '' ? $entry['model'] : 'unknown';
                    $user = (int) $row['owner_id'];
                    $line = self::line($entry['calls'], $rates['models'][$model] ?? null);
                    $day = gmdate('Y-m-d', (int) $entry['at']);
                    self::add($totals, $line);
                    $byModel[$model] ??= self::bucket();
                    $byDay[$day] ??= self::bucket();
                    self::add($byModel[$model], $line);
                    self::add($byDay[$day], $line);
                    if ($allUsers) {
                        $byUser[$user] ??= self::bucket();
                        self::add($byUser[$user], $line);
                    }
                    if (!isset($byConversation[$conv])) {
                        $byConversation[$conv] = ['title' => is_string($payload['title'] ?? null) ? $payload['title'] : '', 'user' => $user] + self::bucket();
                    }
                    self::add($byConversation[$conv], $line);
                }
            }
            if (count($rows) < self::BATCH) {
                break;
            }
        }

        ksort($byDay);
        uasort($byConversation, static fn (array $a, array $b): int => ($b['cost'] <=> $a['cost']) ?: ($b['output_tokens'] <=> $a['output_tokens']));
        $users = [];
        foreach ($byUser as $id => $bucket) {
            $account = get_userdata((int) $id);
            $users[] = ['user' => (int) $id, 'name' => $account ? $account->display_name : '#' . $id] + $bucket;
        }
        $conversations = [];
        foreach (array_slice($byConversation, 0, 10, true) as $uuid => $bucket) {
            $conversations[] = ['uuid' => $uuid] + $bucket;
        }
        $models = [];
        foreach ($byModel as $name => $bucket) {
            $models[] = ['model' => $name, 'rated' => isset($rates['models'][$name])] + $bucket;
        }
        $daily = [];
        foreach ($byDay as $day => $bucket) {
            $daily[] = ['day' => $day] + $bucket;
        }

        return [
            'days' => $days,
            'scope' => $allUsers ? 'site' : 'own',
            'currency' => $rates['currency'],
            'rates' => ['source' => $rates['source'] ?? '', 'effective' => $rates['effective'] ?? '', 'models' => $rates['models']],
            'totals' => $totals,
            'by_model' => $models,
            'by_day' => $daily,
            'by_user' => $users,
            'top_conversations' => $conversations,
            'conversations_scanned' => $scanned,
            'truncated' => $truncated,
            'notes' => [
                __('Costs are estimates from the rate schedule shown, not an invoice. Discounts, taxes and billing outside this plugin are not visible here.', 'timberland-ai-page-builder'),
                __('Only conversations are counted. A deleted or expired conversation takes its usage with it, and each conversation keeps its latest 100 turns.', 'timberland-ai-page-builder'),
                __('Usage by external MCP clients is not measured here.', 'timberland-ai-page-builder'),
            ],
        ];
    }

    /** @return array<string,int|float|bool> */
    private static function bucket(): array
    {
        return ['turns' => 0, 'calls' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0,
            'unknown_figures' => 0, 'cost' => 0.0, 'cost_complete' => true];
    }

    /**
     * One turn's figures and its estimated cost.
     *
     * @param array<mixed> $calls
     * @param array<string,mixed>|null $rate
     * @return array<string,int|float|bool>
     */
    private static function line(array $calls, ?array $rate): array
    {
        $line = self::bucket();
        $line['turns'] = 1;
        foreach ($calls as $call) {
            if (!is_array($call)) {
                continue;
            }
            ++$line['calls'];
            foreach (['input_tokens' => 'input', 'output_tokens' => 'output', 'cache_read_tokens' => 'cache_read', 'cache_write_tokens' => 'cache_write'] as $key => $rateKey) {
                $value = $call[$key] ?? null;
                if (!is_int($value) && !(is_float($value) && $value >= 0)) {
                    ++$line['unknown_figures']; // not reported: never counted as zero
                    $line['cost_complete'] = false;
                    continue;
                }
                $value = max(0, (int) $value);
                $line[$key] += $value;
                if ($rate !== null && isset($rate[$rateKey]) && is_numeric($rate[$rateKey])) {
                    $line['cost'] += $value * (float) $rate[$rateKey] / 1000000;
                } elseif ($rate !== null) {
                    $line['cost_complete'] = false; // a rate schedule missing this category: not guessed as free
                }
            }
        }
        if ($rate === null) {
            $line['cost_complete'] = false; // no rate for this model: tokens are shown, the cost is not guessed
            $line['cost'] = 0.0;
        }
        return $line;
    }

    /**
     * @param array<string,int|float|bool> $into
     * @param array<string,int|float|bool> $line
     */
    private static function add(array &$into, array $line): void
    {
        foreach ($line as $key => $value) {
            if ($key === 'cost_complete') {
                $into[$key] = $into[$key] && $value;
            } elseif (is_int($value) || is_float($value)) {
                $into[$key] += $value;
            }
        }
    }
}
