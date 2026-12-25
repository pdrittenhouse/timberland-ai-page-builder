<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Publishing a DRAFT page that MCP wrote (Phase 8, S2). The client can only ask: a request is filed (always reviewed, whatever the general review
 * switch says) and a signed-in person who could publish that page themselves approves it on the MCP Access screen. Approving checks, again and as
 * that person, that the draft is exactly what was requested (a fingerprint, plus the address it will get) and only then publishes it.
 * Works with or without Timberland Extended: it does not use its revision drafts. It never schedules: a draft with a future date is refused.
 */
final class McpPublish
{
    private const MADE = 'taipb_mcp_made_';
    /** Only pages are ever marked (new drafts over MCP are pages), so the post entry is not reachable here; it is kept because McpLive and McpCacheClear use supportsType() for post revisions too. */
    private const TYPES = ['page', 'post'];
    private const STATES = ['draft', 'pending'];
    private const SHOWN = 400;

    /** Remember that MCP wrote to this draft for this person (the first person only; one small row per draft so two writes cannot lose each other). */
    public static function mark(int $postId, int $userId): void
    {
        if ($postId > 0 && $userId > 0 && self::madeBy($postId) === 0) {
            update_option(self::MADE . $postId, $userId, false);
        }
    }

    public static function madeBy(int $postId): int
    {
        return $postId > 0 ? (int) get_option(self::MADE . $postId, 0) : 0;
    }

    public static function supportsType(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    /** True when the draft carries a date in the future (WordPress would schedule it instead of publishing it). */
    public static function isScheduled(\WP_Post $post): bool
    {
        $gmt = (string) $post->post_date_gmt;
        return $gmt !== '' && $gmt !== '0000-00-00 00:00:00' && strtotime($gmt . ' UTC') > time();
    }

    /**
     * What publishing would do right now, or why it cannot. The same function runs when the request is filed and again when it is approved.
     *
     * @return array{post:\WP_Post,slug:string,fingerprint:string,url:string,warnings:list<string>}|\WP_Error
     */
    public static function preflight(int $postId): array|\WP_Error
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || !self::supportsType($post->post_type) || McpRevisions::isCandidate($postId)) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such draft page. (A revision draft of a published page is put live with request_publish_revision.)', ['status' => 404]);
        }
        if ($post->post_status === 'publish') {
            return new \WP_Error('taipb_mcp_already_live', 'That page is already published.', ['status' => 409]);
        }
        if (!in_array($post->post_status, self::STATES, true)) {
            return new \WP_Error('taipb_mcp_not_draft', 'Only a draft (or one waiting for review in WordPress) can be put up for publishing; this one is "' . $post->post_status . '".', ['status' => 409]);
        }
        if (self::isScheduled($post)) {
            return new \WP_Error('taipb_mcp_scheduled', 'This draft has a future date, so WordPress would schedule it instead of publishing it. Scheduling is not available over MCP; a person can set the date or schedule it in WordPress.', ['status' => 422]);
        }
        $wanted = (string) $post->post_name !== '' ? (string) $post->post_name : sanitize_title((string) $post->post_title);
        if ($wanted === '') {
            return new \WP_Error('taipb_mcp_no_slug', 'The draft has no title to make an address from. Give it a title first.', ['status' => 422]);
        }
        $final = wp_unique_post_slug($wanted, (int) $post->ID, 'publish', $post->post_type, (int) $post->post_parent);
        if ($final !== $wanted) {
            return new \WP_Error('taipb_mcp_slug_taken', 'The address "' . $wanted . '" is already used by another page or is reserved, so publishing would give it "' . $final . '" instead. Nothing was published. A person must choose the address in WordPress, or change the title.', ['status' => 409]);
        }
        $warnings = [];
        if ((int) $post->post_parent > 0) {
            $parent = get_post((int) $post->post_parent);
            if (!$parent || $parent->post_status !== 'publish') {
                $warnings[] = 'The parent page is not published, so this page will not appear at the address shown in menus until it is.';
            }
        }
        $gmt = (string) $post->post_date_gmt;
        if ($gmt !== '' && $gmt !== '0000-00-00 00:00:00') {
            $warnings[] = 'The draft carries the date ' . $gmt . ' (UTC), and will be published with that date.';
        }
        if ((string) $post->post_password !== '') {
            $warnings[] = 'The page is password protected.';
        }
        return ['post' => $post, 'slug' => $final, 'fingerprint' => hash('sha256', McpRestController::fingerprint($post) . '|' . $final . '|' . $post->post_type), 'url' => self::publicUrl($post, $final), 'warnings' => $warnings];
    }

    /** The address the page will have once published (the draft's own permalink is a ?p= address). */
    private static function publicUrl(\WP_Post $post, string $slug): string
    {
        $copy = clone $post;
        $copy->post_status = 'publish';
        $copy->post_name = $slug;
        return (string) get_permalink($copy);
    }

    /**
     * File a request to publish a draft. Nothing is published here.
     *
     * @return array<string,mixed>|\WP_Error the request as the requester sees it
     */
    public static function request(int $postId): array|\WP_Error
    {
        $gate = McpGate::authorize();
        if (is_wp_error($gate)) {
            return $gate;
        }
        $uid = get_current_user_id();
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || !current_user_can('edit_post', $postId) || !self::supportsType($post->post_type)) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such draft page that you can edit.', ['status' => 404]);
        }
        if (self::madeBy($postId) < 1 && !McpRevisions::isCandidate($postId)) {
            return new \WP_Error('taipb_mcp_not_touched', 'Only a draft that was written over MCP (prepare_draft and apply_draft) can be put up for publishing from here.', ['status' => 422]);
        }
        $plan = self::preflight($postId);
        if (is_wp_error($plan)) {
            return $plan;
        }
        $open = McpReview::openPublishRequest($postId);
        if ($open !== null) {
            if (hash_equals((string) $open['fingerprint'], $plan['fingerprint'])) { // asking twice gives the same request back
                return McpReview::get((string) $open['id'], $uid);
            }
            if ((int) $open['requester_id'] !== $uid || $open['status'] !== 'pending') {
                return new \WP_Error('taipb_mcp_request_open', 'Another request for this page is already waiting or being decided. Wait for its outcome.', ['status' => 409]);
            }
            $gone = McpReview::withdraw((string) $open['id'], $uid); // the draft changed since: the earlier request would only fail, so take it back and file the new one
            if (is_wp_error($gone)) {
                return $gone;
            }
        }
        $room = McpReview::mayFileRevision($uid);
        if ($room !== null) {
            return $room;
        }
        $title = trim((string) $post->post_title) !== '' ? (string) $post->post_title : 'Untitled page';
        $excerpt = trim(wp_strip_all_tags((string) $post->post_content));
        $diff = [
            ['op' => 'publish', 'block' => 'Address', 'before' => '(not live)', 'after' => $plan['url']],
            ['op' => 'publish', 'block' => 'Content', 'before' => '', 'after' => mb_strlen($excerpt) > self::SHOWN ? mb_substr($excerpt, 0, self::SHOWN) . ' [cut]' : $excerpt],
            ['op' => 'publish', 'block' => 'Type', 'before' => '', 'after' => $post->post_type],
        ];
        $detail = ['title' => $title, 'summary' => 'Publish the draft "' . $title . '" at ' . $plan['url'] . '. Until it is approved, nothing is live.', 'diff' => $diff, 'diff_truncated' => false,
            'warnings' => $plan['warnings'], 'blocks' => [], 'impact' => null, 'slug' => $plan['slug'], 'url' => $plan['url']];
        return McpReview::filePublish($uid, $postId, $plan['fingerprint'], $detail);
    }

    /**
     * The reviewer's Approve. Runs as the signed-in reviewer: nothing is published unless the draft is still exactly what was requested.
     *
     * @param array<string,mixed> $row the review row, already claimed (status approving, decided_by = reviewer)
     * @return array<string,mixed>|\WP_Error
     */
    public static function publish(array $row, int $reviewer)
    {
        $record = @unserialize((string) $row['record'], ['allowed_classes' => false]);
        $postId = is_array($record) ? (int) ($record['post'] ?? 0) : 0;
        $fingerprint = is_array($record) ? (string) ($record['fingerprint'] ?? '') : '';
        if ($postId < 1 || $fingerprint === '' || get_current_user_id() !== $reviewer || !McpReview::claimedBy((string) $row['id'], $reviewer)) {
            return new \WP_Error('taipb_mcp_review_gone', 'The request is no longer available.', ['status' => 410]);
        }
        $post = get_post($postId);
        $type = $post ? get_post_type_object($post->post_type) : null;
        if (!$post || !$type || !self::supportsType($post->post_type)) {
            return new \WP_Error('taipb_mcp_page_missing', 'The draft no longer exists.', ['status' => 410]);
        }
        // wp_update_post checks no capability when it publishes, so the reviewer's rights are checked here, every time.
        if (!user_can($reviewer, 'edit_post', $postId) || !user_can($reviewer, (string) $type->cap->publish_posts)) {
            return new \WP_Error('taipb_mcp_forbidden', 'You cannot publish this page.', ['status' => 403]);
        }
        $plan = self::preflight($postId);
        if (is_wp_error($plan)) {
            return $plan;
        }
        if (!hash_equals($fingerprint, $plan['fingerprint'])) {
            return new \WP_Error('taipb_mcp_publish_changed', 'The draft changed after it was requested, so nothing was published. Ask for the request to be filed again so the new version is reviewed.', ['status' => 409]);
        }
        if (!function_exists('wp_check_post_lock') && defined('ABSPATH')) {
            require_once ABSPATH . 'wp-admin/includes/post.php';
        }
        $locker = function_exists('wp_check_post_lock') ? (int) wp_check_post_lock($postId) : 0;
        if ($locker > 0 && $locker !== $reviewer) {
            return new \WP_Error('taipb_mcp_locked', 'Someone else is editing this page in WordPress right now, so nothing was published. Try again when they are done.', ['status' => 409]);
        }
        $done = wp_update_post(['ID' => $postId, 'post_status' => 'publish', 'post_name' => $plan['slug']], true);
        if (is_wp_error($done) || (int) $done !== $postId) {
            return new \WP_Error('taipb_mcp_publish_failed', 'WordPress could not publish the page. Check its state before asking again.', ['status' => 502]);
        }
        clean_post_cache($postId);
        $after = get_post($postId);
        if (!$after || $after->post_status !== 'publish') {
            return new \WP_Error('taipb_mcp_publish_failed', 'WordPress did not publish the page (it is "' . ($after ? $after->post_status : 'gone') . '"). Check its state before asking again.', ['status' => 502]);
        }
        $differs = $after->post_name !== $plan['slug'];
        McpAccess::audit('page_published', $postId, $reviewer, 'request ' . substr((string) $row['id'], 0, 8));
        return ['published' => true, 'page_id' => $postId, 'live_url' => (string) get_permalink($postId), 'slug' => (string) $after->post_name,
            'message' => $differs ? 'Published, but at a different address than was shown ("' . $after->post_name . '" instead of "' . $plan['slug'] . '"). Check it.' : 'The page is now published at ' . get_permalink($postId) . '.'];
    }
}
