<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Changing the page template of an existing page over MCP (Phase 10, S2). The client can only ask: a request is filed (always reviewed, whatever the
 * general review switch says) and a signed-in person who could edit that page themselves approves it on the MCP Access screen, seeing the template
 * the page has now and the one it would get. Approving checks, again and as that person, that the page is still exactly what was requested and that
 * the active theme still offers the template, and only then writes the one setting. Only that setting is set; content, status and address stay as they are, and the modified time moves on.
 * Works with or without Timberland Extended: it does not use its revision drafts. A revision draft itself is refused (its template is part of the
 * revision), and an open revision draft for the page is named in a warning because changing the live page's template makes it stale.
 */
final class McpTemplate
{
    /** A scheduled page is left alone: WordPress would publish it on this write if its time had passed, and S1 does not change a schedule over MCP. */
    private const STATES = ['publish', 'draft', 'pending'];
    private const TYPE = 'page';
    private const DEFAULT = 'default';

    /**
     * The templates the active theme offers this page, as file => name, with the default first.
     *
     * @return array<string,string>
     */
    public static function available(\WP_Post $post): array
    {
        $offered = wp_get_theme()->get_page_templates($post, $post->post_type);
        $out = [self::DEFAULT => (string) apply_filters('default_page_template_title', 'Default template', 'meta-box')];
        foreach ($offered as $file => $name) {
            if (is_string($file) && $file !== '' && $file !== self::DEFAULT) {
                $out[$file] = wp_strip_all_tags((string) $name);
            }
        }
        return $out;
    }

    /** The template the page uses now, as WordPress stores it ("default" when none is set). */
    public static function current(int $postId): string
    {
        $slug = get_page_template_slug($postId);
        return is_string($slug) && $slug !== '' ? $slug : self::DEFAULT;
    }

    /**
     * What the change would do right now, or why it cannot. The same function runs when the request is filed and again when it is approved.
     *
     * @return array{post:\WP_Post,current:string,wanted:string,current_name:string,wanted_name:string,fingerprint:string,url:string,warnings:list<string>}|\WP_Error
     */
    public static function preflight(int $postId, string $wanted): array|\WP_Error
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || $post->post_type !== self::TYPE) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such page that you can edit.', ['status' => 404]);
        }
        if (McpRevisions::isCandidate($postId)) {
            return new \WP_Error('taipb_mcp_template_candidate', 'That is a revision draft; its template is part of the revision. Ask for the template change on the live page.', ['status' => 422]);
        }
        if (!in_array($post->post_status, self::STATES, true)) {
            return new \WP_Error('taipb_mcp_template_state', 'The template of a page that is "' . $post->post_status . '" cannot be changed from here (a scheduled, private or trashed page is left alone).', ['status' => 409]);
        }
        if ($post->post_status === 'publish' && !McpRevisions::enabled()) { // the operator's switch: a published page is read-only over MCP unless it is on (checked when asked and again at approval)
            return new \WP_Error('taipb_mcp_template_published_off', 'Editing published pages over MCP is switched off on this site, so the template of a live page cannot be changed from here. A draft or pending page can be.', ['status' => 403]);
        }
        $gmtDate = (string) $post->post_date_gmt;
        if ($gmtDate === '' || $gmtDate === '0000-00-00 00:00:00') {
            $gmtDate = (string) get_gmt_from_date((string) $post->post_date); // a published page with no GMT date gets one worked out from its local date on save
        }
        if ($post->post_status === 'publish' && $gmtDate !== '' && strtotime($gmtDate . ' UTC') > time()) {
            return new \WP_Error('taipb_mcp_template_state', 'This page is published but carries a future date; saving it would take it offline, so it is left alone. Fix its date in WordPress first.', ['status' => 409]);
        }
        $wanted = trim($wanted);
        $offered = self::available($post);
        if ($wanted === '' || !array_key_exists($wanted, $offered)) {
            return new \WP_Error('taipb_mcp_template_unknown', 'The active theme does not offer that template for this page. Offered: ' . implode(', ', array_map(static fn($f, $n) => $f . ' (' . $n . ')', array_keys($offered), $offered)) . '.', ['status' => 422]);
        }
        $current = self::current($postId);
        if ($current === $wanted) {
            return new \WP_Error('taipb_mcp_template_same', 'The page already uses that template.', ['status' => 409]);
        }
        $warnings = [];
        if (!array_key_exists($current, $offered)) {
            $warnings[] = 'The page\'s current template (' . $current . ') is not offered by the active theme any more.';
        }
        if ($post->post_status !== 'publish') {
            $warnings[] = 'The page is not live (it is "' . $post->post_status . '"); the new template shows when it is published.';
        }
        if (McpReview::openRequest('publish', $postId) !== null) {
            $warnings[] = 'There is an open request to publish or schedule this page. Changing the template moves the page\'s modified time, so that request will fail when approved and must be asked for again.';
        }
        $open = self::openRevisions($postId);
        if ($open > 0) {
            $warnings[] = 'This page has ' . $open . ' open revision draft' . ($open === 1 ? '' : 's') . ' (Timberland Extended). Changing the live page\'s template makes ' . ($open === 1 ? 'it' : 'them') . ' stale: publishing ' . ($open === 1 ? 'it' : 'one') . ' will need the live page to be reviewed again.';
        }
        return ['post' => $post, 'current' => $current, 'wanted' => $wanted, 'current_name' => $offered[$current] ?? $current, 'wanted_name' => $offered[$wanted],
            'fingerprint' => hash('sha256', McpRestController::fingerprint($post) . '|template|' . get_stylesheet() . '|' . $current . '|' . $wanted . '|' . $offered[$wanted]), 'url' => (string) get_permalink($post), 'warnings' => $warnings];
    }

    /** How many revision drafts Timberland Extended holds open for this page (0 when it is not there). */
    private static function openRevisions(int $postId): int
    {
        $class = '\\TimberlandExtended\\Revisions\\Candidates';
        if (!class_exists($class) || !is_callable([$class, 'for_original'])) {
            return 0;
        }
        try {
            $ids = call_user_func([$class, 'for_original'], $postId);
        } catch (\Throwable) {
            return 0;
        }
        return is_array($ids) ? count($ids) : 0;
    }

    /**
     * File a request to change a page's template. Nothing is changed here.
     *
     * @return array<string,mixed>|\WP_Error the request as the requester sees it
     */
    public static function request(int $postId, string $template): array|\WP_Error
    {
        $gate = McpGate::authorize();
        if (is_wp_error($gate)) {
            return $gate;
        }
        $uid = get_current_user_id();
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || !current_user_can('edit_post', $postId) || $post->post_type !== self::TYPE) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such page that you can edit.', ['status' => 404]);
        }
        $plan = self::preflight($postId, $template);
        if (is_wp_error($plan)) {
            return $plan;
        }
        $open = McpReview::openRequest('template', $postId);
        if ($open !== null) {
            if (hash_equals((string) $open['fingerprint'], $plan['fingerprint'])) { // asking twice gives the same request back
                return McpReview::get((string) $open['id'], $uid);
            }
            if ((int) $open['requester_id'] !== $uid || $open['status'] !== 'pending') {
                return new \WP_Error('taipb_mcp_request_open', 'Another template request for this page is already waiting or being decided. Wait for its outcome.', ['status' => 409]);
            }
            $gone = McpReview::withdraw((string) $open['id'], $uid); // the page or the choice changed: the earlier request would only fail, so take it back and file the new one
            if (is_wp_error($gone)) {
                return $gone;
            }
        }
        $room = McpReview::mayFileRevision($uid);
        if ($room !== null) {
            return $room;
        }
        $title = trim((string) $post->post_title) !== '' ? (string) $post->post_title : 'Untitled page';
        $diff = [
            ['op' => 'template', 'block' => 'Page template', 'before' => $plan['current_name'] . ' (' . $plan['current'] . ')', 'after' => $plan['wanted_name'] . ' (' . $plan['wanted'] . ')'],
            ['op' => 'template', 'block' => 'Page', 'before' => '', 'after' => $post->post_type . ', ' . $post->post_status . ', ' . $plan['url']],
        ];
        $detail = ['title' => $title, 'summary' => 'Change the page template of "' . $title . '" from "' . $plan['current_name'] . '" to "' . $plan['wanted_name'] . '". Only the template is set; the page\'s modified time moves on and other open requests for this page will need asking again. Until it is approved, nothing is changed.',
            'diff' => $diff, 'diff_truncated' => false, 'warnings' => $plan['warnings'], 'blocks' => [], 'impact' => null, 'url' => $plan['url'],
            'template' => $plan['wanted'], 'template_before' => $plan['current'], 'template_name' => $plan['wanted_name'], 'template_before_name' => $plan['current_name'], 'page_status' => (string) $post->post_status];
        return McpReview::fileTemplate($uid, $postId, $plan['fingerprint'], $detail, $plan['wanted']);
    }

    /**
     * The reviewer's Approve. Runs as the signed-in reviewer: nothing is written unless the page is still exactly what was requested.
     *
     * @param array<string,mixed> $row the review row, already claimed (status approving, decided_by = reviewer)
     * @return array<string,mixed>|\WP_Error
     */
    public static function apply(array $row, int $reviewer)
    {
        $record = @unserialize((string) $row['record'], ['allowed_classes' => false]);
        $postId = is_array($record) ? (int) ($record['post'] ?? 0) : 0;
        $fingerprint = is_array($record) ? (string) ($record['fingerprint'] ?? '') : '';
        $wanted = is_array($record) ? (string) ($record['template'] ?? '') : '';
        if ($postId < 1 || $fingerprint === '' || $wanted === '' || get_current_user_id() !== $reviewer || !McpReview::claimedBy((string) $row['id'], $reviewer)) {
            return new \WP_Error('taipb_mcp_review_gone', 'The request is no longer available.', ['status' => 410]);
        }
        $post = get_post($postId);
        if (!$post || $post->post_type !== self::TYPE) {
            return new \WP_Error('taipb_mcp_page_missing', 'The page no longer exists.', ['status' => 410]);
        }
        // wp_update_post checks no capability, so the reviewer's rights are checked here, every time.
        if (!user_can($reviewer, 'edit_post', $postId)) {
            return new \WP_Error('taipb_mcp_forbidden', 'You cannot edit this page.', ['status' => 403]);
        }
        $plan = self::preflight($postId, $wanted);
        if (is_wp_error($plan)) {
            return $plan;
        }
        if (!hash_equals($fingerprint, $plan['fingerprint'])) {
            return new \WP_Error('taipb_mcp_template_changed', 'The page changed after the change was requested, so nothing was changed. Ask for the request to be filed again so the current page is reviewed.', ['status' => 409]);
        }
        if (!function_exists('wp_check_post_lock') && defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/post.php';
        }
        $locker = function_exists('wp_check_post_lock') ? (int) wp_check_post_lock($postId) : 0;
        if ($locker > 0 && $locker !== $reviewer) {
            return new \WP_Error('taipb_mcp_locked', 'Someone else is editing this page in WordPress right now, so nothing was changed. Try again when they are done.', ['status' => 409]);
        }
        if (McpPublish::saveWouldFilter($plan['post'], $reviewer)) {
            return new \WP_Error('taipb_mcp_content_filtered', 'Saving this page as you would change its text or HTML (you do not have the unfiltered_html right), so nothing was changed. The request stays waiting for a person who has that right.', ['status' => 403]);
        }
        $done = wp_update_post(['ID' => $postId, 'page_template' => $wanted], true);
        if (is_wp_error($done) || (int) $done !== $postId) {
            return new \WP_Error('taipb_mcp_template_failed', 'WordPress could not change the template. Check the page before asking again.', ['status' => 502]);
        }
        clean_post_cache($postId);
        $after = get_post($postId);
        if (!$after || $after->post_status !== $plan['post']->post_status || $after->post_name !== $plan['post']->post_name) {
            return new \WP_Error('taipb_mcp_template_failed', 'WordPress changed more than the template (the page is now "' . ($after ? $after->post_status : 'gone') . '"). Check the page before asking again.', ['status' => 502]);
        }
        if (self::current($postId) !== $wanted) {
            return new \WP_Error('taipb_mcp_template_failed', 'WordPress did not apply the template (the page uses "' . self::current($postId) . '"). Check the page before asking again.', ['status' => 502]);
        }
        McpAccess::audit('page_template_changed', $postId, $reviewer, 'request ' . substr((string) $row['id'], 0, 8) . ' ' . $plan['current'] . ' to ' . $wanted);
        $live = $plan['post']->post_status === 'publish';
        return ['changed' => true, 'page_id' => $postId, 'template' => $wanted, 'template_name' => $plan['wanted_name'], 'previous' => $plan['current'], 'previous_name' => $plan['current_name'], 'live' => $live,
            'live_url' => $live ? (string) get_permalink($postId) : '',
            'message' => 'The page now uses "' . $plan['wanted_name'] . '" (was "' . $plan['current_name'] . '").' . ($live ? ' It is live now. To go back, ask for "' . $plan['current'] . '".' : ' The page is not live yet; the template shows when it is published.') . McpPublish::textNote($plan['post'], $after)];
    }
}
