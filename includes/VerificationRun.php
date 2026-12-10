<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Isolated verification protocol. No destination capability is enabled by this service. */
final class VerificationRun
{
    private static ?array $preview_marker_binding = null;

    /** Only the successfully authenticated preview request can issue an observation proof. */
    public static function marker_proof(string $id): ?string
    {
        $binding=self::$preview_marker_binding;if($binding===null)return null;
        return hash_hmac('sha256',$binding['post_id']."\0".$id."\0".$binding['run_id'],$binding['token']);
    }

    public const META = '_taipb_verification_run';
    public const INPUTS = ['source', 'build', 'configuration', 'media', 'reference'];

    public static function require_isolation(): void
    {
        if (!defined('TAIPB_ISOLATED_VERIFICATION') || true !== constant('TAIPB_ISOLATED_VERIFICATION')
            || !defined('TAIPB_DISPOSABLE_JOB') || !is_string(constant('TAIPB_DISPOSABLE_JOB'))
            || '' === constant('TAIPB_DISPOSABLE_JOB')
            || get_option('taipb_disposable_job') !== constant('TAIPB_DISPOSABLE_JOB')) {
            throw new \RuntimeException('Verification requires an explicitly identified disposable environment.');
        }
    }

    /** All non-post inputs must come from a trusted, measured installation adapter. */
    public static function fingerprint(int $id): string
    {
        self::require_isolation();
        $post = get_post($id, ARRAY_A);
        if (!is_array($post)) {
            throw new \RuntimeException('Verification post is missing.');
        }
        $inputs = VerificationInputAdapter::inputs($id);
        foreach (self::INPUTS as $name) {
            if (!is_string($inputs[$name] ?? null)
                || !preg_match('/^[a-f0-9]{64}$/D', $inputs[$name])) {
                throw new \RuntimeException('Missing measured verification input: ' . esc_html($name));
            }
        }
        return self::fingerprint_with_inputs($id, $inputs);
    }

    public static function fingerprint_with_inputs(int $id, array $inputs): string
    {
        ksort($inputs);
        return hash('sha256', serialize([self::post_fingerprint($id), $inputs]));
    }

    public static function post_fingerprint(int $id, bool $semantic_recovery = false): string
    {
        $post = get_post($id, ARRAY_A);
        if (!is_array($post)) { throw new \RuntimeException('Verification post is missing.'); }
        if ($semantic_recovery) { unset($post['post_modified'], $post['post_modified_gmt']); }
        // Generated/check metadata changes while reporting and is not rendered content.
        $meta = get_post_meta($id);
        foreach (array_keys($meta) as $key) {
            if (str_starts_with((string) $key, '_taipb_') || in_array($key, ['_edit_lock', '_edit_last'], true)) {
                unset($meta[$key]);
            }
        }
        ksort($meta);
        return hash('sha256', serialize([$post, $meta, get_post_meta($id, GenerationReceipt::STATE, true), PHP_VERSION, get_bloginfo('version')]));
    }

    public static function begin(int $id): array
    {
        if (!current_user_can('edit_post', $id)) {
            throw new \RuntimeException('Cannot verify this post.');
        }
        $fingerprint = self::fingerprint($id);
        $token = bin2hex(random_bytes(32));
        $run = [
            'id' => bin2hex(random_bytes(16)), 'post_id' => $id, 'user_id' => get_current_user_id(),
            'fingerprint' => $fingerprint, 'post_fingerprint' => self::post_fingerprint($id), 'token_hash' => hash('sha256', $token),
            'expires' => time() + 600, 'used' => false,
        ];
        update_post_meta($id, self::META, $run);
        $home = wp_parse_url(home_url('/'));
        return [
            'media' => MediaIdentity::expectations($id),
            'run_id' => $run['id'], 'fingerprint' => $fingerprint, 'expires' => $run['expires'],
            'path' => ($home['path'] ?? '/') . '?p=' . $id . '&taipb_run=' . $run['id'],
            'cookie' => [
                'name' => 'taipb_preview', 'value' => $token, 'domain' => $home['host'], 'path' => '/',
                'httpOnly' => true, 'secure' => 'https' === ($home['scheme'] ?? ''),
                'sameSite' => 'Strict', 'expires' => $run['expires'],
            ],
        ];
    }

    public static function finish(int $id, string $run_id, array $report): void
    {
        $run = self::read($id, $run_id);
        if (!current_user_can('edit_post', $id) || get_current_user_id() !== $run['user_id']) {
            throw new \RuntimeException('Verification run belongs to a different principal.');
        }
        if (!hash_equals($run['fingerprint'], self::fingerprint($id))) {
            throw new \RuntimeException('Verification state changed during the run. Start a new run.');
        }
        $specs = $report['specs'] ?? [];
        $required = ['canary.spec.js', 'css-complement.spec.js', 'accessibility.spec.js', 'load-order.spec.js', 'css-budget.spec.js', 'generated-media.spec.js'];
        if (!is_array($specs) || !array_is_list($specs) || count($specs) !== count($required)) {
            throw new \RuntimeException('Required verification coverage is missing or malformed.');
        }
        $seen = [];
        $ok = true;
        foreach ($specs as $row) {
            if (!is_array($row) || !in_array($row['spec'] ?? '', $required, true)
                || isset($seen[$row['spec']]) || !is_int($row['ran'] ?? null) || $row['ran'] < 1
                || !is_int($row['failed'] ?? null) || $row['failed'] < 0 || $row['failed'] > $row['ran']) {
                throw new \RuntimeException('Invalid or empty verification coverage.');
            }
            $seen[$row['spec']] = true;
            $ok = $ok && 0 === $row['failed'];
        }
        if (count($seen) !== count($required) || [] !== ($report['covered_nothing'] ?? [])
            || !isset($report['exit_code']) || !is_int($report['exit_code'])) {
            throw new \RuntimeException('Required verification coverage or runner exit status is missing.');
        }
        $report['ok'] = $ok && 0 === $report['exit_code'];
        // Consume before publishing the result: a failure leaves a recheck owed, never a replayable ticket.
        $before = $run;
        $run['used'] = true;
        if (!update_post_meta($id, self::META, $run, $before)) {
            throw new \RuntimeException('Verification run was concurrently consumed or replaced.');
        }
        CheckQueue::store_bound_report($id, $report, $run['fingerprint']);
    }

    public static function read(int $id, string $run_id): array
    {
        self::require_isolation();
        $run = get_post_meta($id, self::META, true);
        if (!is_array($run) || !is_string($run['id'] ?? null) || !hash_equals($run['id'], $run_id)
            || ($run['post_id'] ?? null) !== $id || ($run['used'] ?? true) || ($run['expires'] ?? 0) < time()) {
            throw new \RuntimeException('Unknown, expired or consumed verification run.');
        }
        return $run;
    }

    /** Called only for the exact synthetic preview route; never authenticates a WP account. */
    public static function preview(\WP $wp): void
    {
        $query = filter_input_array(INPUT_GET, FILTER_UNSAFE_RAW) ?: [];
        if (!array_key_exists('taipb_run', $query)) {
            return;
        }
        try {
            $allowed_keys = ['p', 'taipb_run'];
            $keys = array_keys($query);
            sort($keys);
            if ($keys !== $allowed_keys || 'GET' !== sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'] ?? ''))
                || (wp_parse_url(esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'] ?? '')), PHP_URL_PATH) ?: '/') !== (wp_parse_url(home_url('/'), PHP_URL_PATH) ?: '/')) {
                throw new \RuntimeException('Invalid preview route.');
            }
            $id = filter_input(INPUT_GET, 'p', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $run_id = filter_input(INPUT_GET, 'taipb_run', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^[a-f0-9]{32}$/D']]);
            if (!is_int($id) || !is_string($run_id)) {
                throw new \RuntimeException('Invalid preview identifiers.');
            }
            $run = self::read($id, $run_id);
            $token = filter_input(INPUT_COOKIE, 'taipb_preview', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^[a-f0-9]{64}$/D']]);
            if (!is_string($token) || !hash_equals($run['token_hash'], hash('sha256', $token))
                || !user_can($run['user_id'], 'edit_post', $id)
                || !is_string($run['post_fingerprint'] ?? null)
                || !hash_equals($run['post_fingerprint'], self::post_fingerprint($id))) {
                throw new \RuntimeException('Preview ticket does not match the current post state.');
            }
            $post = get_post($id);
            if (!in_array($post->post_status, ['draft', 'private', 'pending', 'publish', 'future'], true)) {
                throw new \RuntimeException('Post is not previewable.');
            }
            self::$preview_marker_binding=['post_id'=>$id,'run_id'=>$run_id,'token'=>$token];
            add_filter('render_block', [ProjectEditing::class, 'mark_target'], PHP_INT_MAX, 2);
            // An explicitly requested status passes through WP_Query's status permission branch.
            // All identifiers and the status come from the server-held ticket, never arbitrary query vars.
            $identifier = $post->post_type === 'page' ? 'page_id' : 'p';
            $wp->query_vars = [$identifier => $id, 'post_type' => $post->post_type, 'post_status' => $post->post_status];
            if (!defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            // A one-time observation marker must never be replayed from a full-page cache.
            add_filter('timberland/cache/full_page_enabled', '__return_false');
            nocache_headers();
            header('X-Robots-Tag: noindex, nofollow');
            header('Referrer-Policy: no-referrer');
            header('Cache-Control: private, no-store, max-age=0');
            add_filter('redirect_canonical', '__return_false');
        } catch (\RuntimeException $e) {
            wp_die('Invalid or expired isolated preview.', '', ['response' => 403]);
        }
    }
}
