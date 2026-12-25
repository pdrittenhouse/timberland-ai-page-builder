<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Read-only evidence about what visitors are served for a published page or post (Phase 8, S3). It makes ONE bounded GET request, as an anonymous
 * visitor, to the page's own public address on THIS site (same host as the site's home address, never anywhere else, no redirects followed) and
 * reports exactly what came back. It never says "fresh" from missing evidence: the verdict is `likely_current` only when this site's own cache
 * header says the page was rendered for the request and every cache signal that could be read is clean (a cache that replays this site's headers unchanged cannot be seen); `possibly_stale` when a cache says its copy
 * is older than the last save; otherwise `unknown`. It cannot see a CDN's or host's copy of a page by itself, and says so.
 */
final class McpLive
{
    private const BODY_BYTES = 262144;
    private const HEADERS = ['x-timberland-cache', 'cache-control', 'age', 'expires', 'last-modified', 'etag', 'via', 'x-cache', 'cf-cache-status', 'x-varnish', 'x-litespeed-cache', 'x-cache-status', 'x-proxy-cache', 'x-served-by', 'server', 'location', 'content-type'];
    private const WAIT = 10;

    /**
     * @return array<string,mixed>|\WP_Error
     */
    public static function check(int $postId, int $viewer): array|\WP_Error
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || !McpPublish::supportsType($post->post_type) || !user_can($viewer, 'edit_post', $postId)) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such page or post that you can edit.', ['status' => 404]);
        }
        $saved = ['status' => (string) $post->post_status, 'modified_gmt' => (string) $post->post_modified_gmt, 'title' => (string) $post->post_title,
            'last_build_flush' => (int) get_option('timberland_last_build_flush', 0)];
        $out = ['note' => McpRestController::DATA_NOTE, 'page_id' => $postId, 'saved' => $saved, 'probe' => null, 'verdict' => 'not_live', 'reasons' => [],
            'limits' => 'This is one request as an anonymous visitor to this site\'s own address. It cannot see a copy held by a CDN, a host cache or a browser, and it cannot prove that a visitor sees the newest version.'];
        if ($post->post_status !== 'publish') {
            $out['reasons'][] = 'The page is "' . $post->post_status . '", not published, so visitors are not served it.';
            return $out;
        }
        if ((string) $post->post_password !== '') {
            $out['verdict'] = 'unknown';
            $out['reasons'][] = 'The page is password protected, so an anonymous request would not show it; nothing was requested.';
            return $out;
        }
        $url = (string) get_permalink($post);
        $own = wp_parse_url(home_url());
        $target = wp_parse_url($url);
        if (!is_array($own) || !is_array($target) || empty($target['host']) || strtolower((string) ($own['host'] ?? '')) !== strtolower((string) $target['host'])
            || !in_array(strtolower((string) ($target['scheme'] ?? '')), ['http', 'https'], true)) {
            $out['verdict'] = 'unknown';
            $out['reasons'][] = 'The page\'s address is not on this site\'s own host, so nothing was requested.';
            return $out;
        }
        $portOf = static fn(array $u): int => (int) ($u['port'] ?? (strtolower((string) ($u['scheme'] ?? '')) === 'https' ? 443 : 80));
        if (strtolower((string) ($own['scheme'] ?? '')) !== strtolower((string) $target['scheme']) || $portOf($own) !== $portOf($target) || isset($target['user']) || isset($target['pass'])) {
            $out['verdict'] = 'unknown';
            $out['reasons'][] = 'The page\'s address does not use this site\'s own scheme and port, so nothing was requested.';
            return $out;
        }
        $key = 'taipb_live_wait_' . $viewer; // a simple limit, not a lock: two checks landing together may both pass (at most a couple of requests to this site itself)
        if (get_transient($key) !== false) { // a transient: it expires by itself, so nothing piles up
            return new \WP_Error('taipb_mcp_rate_limited', 'A live check was made a moment ago. Wait ' . self::WAIT . ' seconds and try again.', ['status' => 429]);
        }
        set_transient($key, time(), self::WAIT);
        $out['url'] = $url;
        $probe = self::fetch($url);
        [$out['verdict'], $out['reasons']] = self::judge($probe, $saved, $post);
        $out['probe'] = $probe; // after judging: the body is dropped and the evidence added
        return $out;
    }

    /**
     * One request. Redirects are not followed, the body is capped, and the request carries no cookies or credentials.
     *
     * @return array<string,mixed>
     */
    private static function fetch(string $url): array
    {
        // Same host, scheme and port as the site (checked by the caller): WordPress's own safe-URL check lets the site's own address through and refuses everything else.
        $started = microtime(true);
        $response = wp_safe_remote_get($url, ['redirection' => 0, 'timeout' => 5, 'limit_response_size' => self::BODY_BYTES, 'user-agent' => 'Timberland-AI-Page-Builder-LiveCheck', 'headers' => ['Accept' => 'text/html']]);
        $ms = (int) round((microtime(true) - $started) * 1000);
        if (is_wp_error($response)) {
            return ['reached' => false, 'error' => mb_substr(wp_strip_all_tags($response->get_error_message()), 0, 200), 'ms' => $ms];
        }
        $headers = [];
        foreach (self::HEADERS as $name) {
            $value = wp_remote_retrieve_header($response, $name);
            if ($value !== '' && $value !== []) {
                $headers[$name] = mb_substr(wp_strip_all_tags(is_array($value) ? implode(', ', $value) : (string) $value), 0, 200);
            }
        }
        $dropped = 0;
        $all = wp_remote_retrieve_headers($response); // every header whose name mentions a cache is kept, whatever the host calls it (X-Kinsta-Cache, CDN-Cache, Cache-Status, ...)
        foreach ((is_object($all) && method_exists($all, 'getAll') ? $all->getAll() : (array) $all) as $name => $value) {
            $name = strtolower((string) $name);
            if (str_contains($name, 'cache') && !isset($headers[$name]) && $name !== 'cache-control') {
                if (count($headers) < 30) {
                    $headers[$name] = mb_substr(wp_strip_all_tags(is_array($value) ? implode(', ', $value) : (string) $value), 0, 200);
                } else {
                    ++$dropped; // never read as "no cache signal"
                }
            }
        }
        $body = (string) wp_remote_retrieve_body($response);
        return ['reached' => true, 'status' => (int) wp_remote_retrieve_response_code($response), 'ms' => $ms, 'headers' => $headers, 'headers_dropped' => $dropped, 'bytes' => strlen($body), 'body' => $body];
    }

    /**
     * @param array<string,mixed> $probe
     * @param array<string,mixed> $saved
     * @return array{0:string,1:list<string>}
     */
    private static function judge(array &$probe, array $saved, \WP_Post $post): array
    {
        $body = (string) ($probe['body'] ?? '');
        unset($probe['body']);
        if (empty($probe['reached'])) {
            return ['unreachable', ['This site could not be reached at its own address from the server (' . (string) ($probe['error'] ?? 'no answer') . '). Nothing is known about what visitors see.']];
        }
        $status = (int) $probe['status'];
        $h = (array) $probe['headers'];
        $reasons = [];
        if ($status >= 300 && $status < 400) {
            return ['redirected', ['The address answers with a redirect (' . $status . ($h['location'] ?? '' ? ' to ' . $h['location'] : '') . '). It was not followed, so what the target serves is not known.']];
        }
        if ($status !== 200) {
            return ['error_status', ['The address answered ' . $status . ', not 200.']];
        }
        $title = trim(wp_strip_all_tags((string) $post->post_title));
        $probe['title_in_response'] = $title !== '' && stripos(html_entity_decode($body, ENT_QUOTES, 'UTF-8'), html_entity_decode($title, ENT_QUOTES, 'UTF-8')) !== false;
        $modified = strtotime((string) $saved['modified_gmt'] . ' UTC') ?: 0;
        $sinceSave = $modified > 0 ? max(0, time() - $modified) : 0;
        [$age, $ageClear] = self::readAge($h['age'] ?? null);
        $own = strtoupper($h['x-timberland-cache'] ?? '');
        $cached = self::cacheSignal($h);
        if ($cached === '' && (int) ($probe['headers_dropped'] ?? 0) > 0) {
            $cached = 'more cache headers than could be read';
        }
        if ($age !== null && $modified > 0 && $age > $sinceSave + 5) {
            $reasons[] = 'A cache says its copy is ' . $age . ' seconds old, but the page was last saved ' . $sinceSave . ' seconds ago: visitors may be served a version from before the last save.';
            return ['possibly_stale', $reasons];
        }
        if ($own === 'MISS' && $cached === '' && $ageClear && ($age === null || $age <= 2)) {
            $reasons[] = 'This site reports that it rendered the page for this request (X-Timberland-Cache: MISS) after the last save, and no cache signal in the response says otherwise. A cache that stores and replays this site\'s own headers unchanged, or a CDN or host cache that answers other visitors from its own store, cannot be seen from here.';
            return ['likely_current', $reasons];
        }
        if ($own === 'HIT') {
            $reasons[] = 'This site served a stored copy (X-Timberland-Cache: HIT). Nothing in the response says when it was stored, so it is not known whether it is newer than the last save.';
        } elseif ($own === '') {
            $reasons[] = 'The response carries no X-Timberland-Cache header, so it is not known whether this site rendered it now or a cache served it.';
        }
        if ($cached !== '' || $age !== null || !$ageClear) {
            $reasons[] = 'A cache in front of the site may have answered' . ($cached !== '' ? ' (' . $cached . ')' : '') . ($age !== null ? ' (age ' . $age . ' seconds)' : '') . ($ageClear ? '' : ' (an Age header that could not be read)') . '.';
        }
        return ['unknown', $reasons];
    }

    /** @return array{0:int|null,1:bool} the largest Age seen, and whether every value could be read (a missing header is clear). */
    private static function readAge(?string $value): array
    {
        if ($value === null) {
            return [null, true];
        }
        $max = null;
        foreach (explode(',', $value) as $part) {
            $part = trim($part);
            if ($part === '' || !ctype_digit($part)) {
                return [null, false];
            }
            $max = max((int) $max, (int) $part);
        }
        return [$max, true];
    }

    /** Names a cache signal in the headers that says (or may say) a stored copy was served; empty when none could be read. @param array<string,string> $h */
    private static function cacheSignal(array $h): string
    {
        $cf = strtoupper($h['cf-cache-status'] ?? '');
        if ($cf !== '' && !in_array($cf, ['MISS', 'BYPASS', 'DYNAMIC', 'EXPIRED'], true)) {
            return 'Cloudflare says ' . $cf;
        }
        foreach ($h as $name => $value) { // any header that names a cache (not Cache-Control, and not this site's own marker) that says a stored copy was served
            if (str_contains((string) $name, 'cache') && !in_array($name, ['cache-control', 'x-timberland-cache', 'cf-cache-status'], true) && preg_match('/hit|stale|updating|revalidated/i', (string) $value)) {
                return $name . ': ' . $value;
            }
        }
        if (isset($h['x-varnish']) && preg_match('/^\d+[\s,]+\d+/', trim($h['x-varnish']))) {
            return 'Varnish served a stored copy';
        }
        return '';
    }
}
