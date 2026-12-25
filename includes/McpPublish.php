<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Publishing a DRAFT page that MCP wrote (Phase 8, S2). The client can only ask: a request is filed (always reviewed, whatever the general review
 * switch says) and a signed-in person who could publish that page themselves approves it on the MCP Access screen. Approving checks, again and as
 * that person, that the draft is exactly what was requested (a fingerprint, plus the address it will get) and only then publishes it.
 * Works with or without Timberland Extended: it does not use its revision drafts. It can also SCHEDULE: with a publish time the request asks WordPress to publish at that time; the person approving sees the time (site time and UTC) and the page stays unpublished until then.
 * A draft that already carries a future date is refused unless a time is given in the request.
 */
final class McpPublish
{
    private const MADE = 'taipb_mcp_made_';
    /** Only pages are ever marked (new drafts over MCP are pages), so the post entry is not reachable here; it is kept because McpLive and McpCacheClear use supportsType() for post revisions too. */
    private const TYPES = ['page', 'post'];
    private const STATES = ['draft', 'pending'];
    private const SHOWN = 400;
    /** A scheduled time must be at least this far ahead when the request is filed, and (a shorter margin) when it is approved. */
    private const MIN_LEAD = 300;
    private const MIN_LEAD_AT_APPROVAL = 120; // WordPress itself publishes at once when the date is under a minute away, so the margin is well above that
    private const MAX_LEAD = 2 * YEAR_IN_SECONDS;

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

    /**
     * True when saving this post through wp_update_post as this person would change its text. A person without
     * unfiltered_html has content, title, excerpt and filtered content run through kses (each with its own allowed tags) on every save,
     * even a save that only sets a status or template. The save filters themselves are run, as the current user, who is the reviewer.
     */
    public static function saveWouldFilter(\WP_Post $post, int $reviewer): bool
    {
        if (user_can($reviewer, 'unfiltered_html')) {
            return false;
        }
        if (get_current_user_id() !== $reviewer) {
            return true; // the save would run as someone else: not predictable, so refuse
        }
        foreach (['post_content', 'post_title', 'post_excerpt', 'post_content_filtered'] as $field) {
            $value = (string) $post->$field;
            $saved = (string) wp_unslash(sanitize_post_field($field, wp_slash($value), (int) $post->ID, 'db'));
            if (trim($saved) !== trim($value)) {
                return true;
            }
        }
        return false;
    }

    /** True when the saved text of a post is not what it was before the write. */
    public static function textChanged(\WP_Post $before, ?\WP_Post $after): bool
    {
        return !$after || $after->post_content !== $before->post_content || $after->post_title !== $before->post_title || $after->post_excerpt !== $before->post_excerpt;
    }

    /** True when the draft carries a date in the future (WordPress would schedule it instead of publishing it). */
    public static function isScheduled(\WP_Post $post): bool
    {
        $gmt = (string) $post->post_date_gmt;
        if (($gmt === '' || $gmt === '0000-00-00 00:00:00') && (string) $post->post_date !== '' && (string) $post->post_date !== '0000-00-00 00:00:00') {
            $gmt = (string) get_gmt_from_date((string) $post->post_date);
        }
        return $gmt !== '' && $gmt !== '0000-00-00 00:00:00' && strtotime($gmt . ' UTC') > time();
    }

    /**
     * Read a publish time: ISO 8601 with an explicit offset (or Z), to the minute. Anything else is refused rather than guessed, because the date is
     * part of what a person approves.
     *
     * @return int|\WP_Error unix time
     */
    public static function parseWhen(string $text): int|\WP_Error
    {
        $text = trim($text);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-]\d{2}:\d{2})$/', $text, $m)) {
            return new \WP_Error('taipb_mcp_bad_time', 'publish_at must be a date and time with its time zone, for example 2027-03-04T09:00:00+01:00 or 2027-03-04T08:00:00Z.', ['status' => 422]);
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            return new \WP_Error('taipb_mcp_bad_time', 'publish_at is not a real date and time.', ['status' => 422]);
        }
        try {
            $ts = (new \DateTimeImmutable($text))->getTimestamp();
        } catch (\Throwable) {
            return new \WP_Error('taipb_mcp_bad_time', 'publish_at is not a real date and time.', ['status' => 422]);
        }
        return $ts - ($ts % 60); // to the minute
    }

    /** True when a requested time can no longer be approved (past, or too close for WordPress to schedule it reliably). */
    public static function tooCloseToApprove(int $ts): bool
    {
        return $ts < time() + self::MIN_LEAD_AT_APPROVAL;
    }

    /** The lead-time rules for a time that is about to be requested. */
    public static function checkLead(int $ts): ?\WP_Error
    {
        if ($ts < time() + self::MIN_LEAD) {
            return new \WP_Error('taipb_mcp_time_soon', 'The publish time must be at least ' . (self::MIN_LEAD / 60) . ' minutes from now, so a person has time to approve it.', ['status' => 422]);
        }
        if ($ts > time() + self::MAX_LEAD) {
            return new \WP_Error('taipb_mcp_time_far', 'The publish time is more than two years away. Choose a nearer date.', ['status' => 422]);
        }
        return null;
    }

    /** A time as a person reads it: in the site's own time zone, and in UTC. */
    public static function describeWhen(int $ts): string
    {
        $zone = wp_timezone_string();
        if (in_array(strtoupper($zone), ['UTC', '+00:00'], true)) {
            return wp_date('l j F Y, H:i', $ts) . ' UTC';
        }
        return wp_date('l j F Y, H:i', $ts) . ' (site time, ' . $zone . '; ' . gmdate('H:i', $ts) . ' UTC)';
    }

    /**
     * What publishing would do right now, or why it cannot. The same function runs when the request is filed and again when it is approved.
     *
     * @return array{post:\WP_Post,slug:string,fingerprint:string,url:string,warnings:list<string>}|\WP_Error
     */
    public static function preflight(int $postId, ?int $publishAt = null): array|\WP_Error
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || !self::supportsType($post->post_type) || McpRevisions::isCandidate($postId)) {
            return new \WP_Error('taipb_mcp_page_missing', 'No such draft page. (A revision draft of a published page is put live with request_publish_revision.)', ['status' => 404]);
        }
        if ($post->post_status === 'publish') {
            return new \WP_Error('taipb_mcp_already_live', 'That page is already published.', ['status' => 409]);
        }
        if ($post->post_status === 'future') {
            return new \WP_Error('taipb_mcp_already_scheduled', 'That page is already scheduled to go live at ' . self::describeWhen((int) strtotime((string) $post->post_date_gmt . ' UTC')) . '. To change or cancel the schedule, use WordPress.', ['status' => 409]);
        }
        if (!in_array($post->post_status, self::STATES, true)) {
            return new \WP_Error('taipb_mcp_not_draft', 'Only a draft (or one waiting for review in WordPress) can be put up for publishing; this one is "' . $post->post_status . '".', ['status' => 409]);
        }
        if ($publishAt === null && self::isScheduled($post)) {
            return new \WP_Error('taipb_mcp_scheduled', 'This draft has a future date (' . $post->post_date_gmt . ' UTC), so WordPress would schedule it instead of publishing it. To schedule it, ask again with publish_at (the person approving sees and approves that time); to publish it now, a person must change its date in WordPress.', ['status' => 422]);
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
        $has = $gmt !== '' && $gmt !== '0000-00-00 00:00:00';
        if ($publishAt !== null) {
            if ($has && strtotime($gmt . ' UTC') !== $publishAt) {
                $warnings[] = 'The draft carries the date ' . $gmt . ' (UTC); the scheduled time replaces it.';
            }
        } elseif ($has) {
            $warnings[] = 'The draft carries the date ' . $gmt . ' (UTC), and will be published with that date.';
        }
        if ((string) $post->post_password !== '') {
            $warnings[] = 'The page is password protected.';
        }
        return ['post' => $post, 'slug' => $final, 'fingerprint' => hash('sha256', McpRestController::fingerprint($post) . '|' . $final . '|' . $post->post_type . ($publishAt !== null ? '|at=' . $publishAt : '')), 'url' => self::publicUrl($post, $final), 'warnings' => $warnings];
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
    public static function request(int $postId, ?string $publishAt = null): array|\WP_Error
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
        $at = null;
        if ($publishAt !== null) { // present but blank is a mistake, not "publish now"
            $at = self::parseWhen($publishAt);
            $bad = is_wp_error($at) ? $at : self::checkLead($at);
            if ($bad !== null) {
                return $bad;
            }
        }
        $plan = self::preflight($postId, $at);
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
        $when = $at !== null ? self::describeWhen($at) : '';
        $diff = [
            ['op' => 'publish', 'block' => 'Address', 'before' => '(not live)', 'after' => $plan['url']],
            ['op' => 'publish', 'block' => 'Content', 'before' => '', 'after' => mb_strlen($excerpt) > self::SHOWN ? mb_substr($excerpt, 0, self::SHOWN) . ' [cut]' : $excerpt],
            ['op' => 'publish', 'block' => 'Type', 'before' => '', 'after' => $post->post_type],
        ];
        if ($at !== null) {
            array_unshift($diff, ['op' => 'schedule', 'block' => 'Goes live at', 'before' => '(not live)', 'after' => $when]);
        }
        $detail = ['title' => $title, 'summary' => $at !== null
                ? 'Schedule the draft "' . $title . '" to go live at ' . $plan['url'] . ' on ' . $when . '. Approving does not publish it now: until that time, and until it is approved, nothing is live.'
                : 'Publish the draft "' . $title . '" at ' . $plan['url'] . '. Until it is approved, nothing is live.', 'diff' => $diff, 'diff_truncated' => false,
            'warnings' => $plan['warnings'], 'blocks' => [], 'impact' => null, 'slug' => $plan['slug'], 'url' => $plan['url']]
            + ($at !== null ? ['publish_at' => $at, 'publish_at_text' => $when] : []);
        return McpReview::filePublish($uid, $postId, $plan['fingerprint'], $detail, $at);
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
        $at = is_array($record) && isset($record['publish_at']) ? (int) $record['publish_at'] : null;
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
        if ($at !== null && self::tooCloseToApprove($at)) {
            return new \WP_Error('taipb_mcp_schedule_passed', 'The scheduled time (' . self::describeWhen($at) . ') has passed or is too close to schedule safely, so nothing was done. Ask for the request to be filed again with a new time.', ['status' => 409]);
        }
        $plan = self::preflight($postId, $at);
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
        if (self::saveWouldFilter($plan['post'], $reviewer)) {
            return new \WP_Error('taipb_mcp_content_filtered', 'Saving this page as you would change its text or HTML (you do not have the unfiltered_html right), so nothing was published. The request stays waiting for a person who has that right.', ['status' => 403]);
        }
        if ($at !== null) {
            return self::schedule($postId, $reviewer, $plan, $at, (string) $row['id']);
        }
        $done = wp_update_post(['ID' => $postId, 'post_status' => 'publish', 'post_name' => $plan['slug']], true);
        if (is_wp_error($done) || (int) $done !== $postId) {
            return new \WP_Error('taipb_mcp_publish_failed', 'WordPress could not publish the page. Check its state before asking again.', ['status' => 502]);
        }
        clean_post_cache($postId);
        $after = get_post($postId);
        if (self::textChanged($plan['post'], $after)) {
            return new \WP_Error('taipb_mcp_publish_failed', 'WordPress changed the text of the page while publishing it. Check the page before asking again.', ['status' => 502]);
        }
        if (!$after || $after->post_status !== 'publish') {
            return new \WP_Error('taipb_mcp_publish_failed', 'WordPress did not publish the page (it is "' . ($after ? $after->post_status : 'gone') . '"). Check its state before asking again.', ['status' => 502]);
        }
        $differs = $after->post_name !== $plan['slug'];
        McpAccess::audit('page_published', $postId, $reviewer, 'request ' . substr((string) $row['id'], 0, 8));
        return ['published' => true, 'page_id' => $postId, 'live_url' => (string) get_permalink($postId), 'slug' => (string) $after->post_name,
            'message' => $differs ? 'Published, but at a different address than was shown ("' . $after->post_name . '" instead of "' . $plan['slug'] . '"). Check it.' : 'The page is now published at ' . get_permalink($postId) . '.'];
    }

    /**
     * The scheduled branch of Approve: WordPress is given the status and date and publishes by itself at that time.
     *
     * @param array{post:\WP_Post,slug:string,fingerprint:string,url:string,warnings:list<string>} $plan
     * @return array<string,mixed>|\WP_Error
     */
    private static function schedule(int $postId, int $reviewer, array $plan, int $at, string $requestId): array|\WP_Error
    {
        $gmt = gmdate('Y-m-d H:i:s', $at);
        $done = wp_update_post(['ID' => $postId, 'post_status' => 'future', 'post_date' => get_date_from_gmt($gmt), 'post_date_gmt' => $gmt, 'edit_date' => true, 'post_name' => $plan['slug']], true);
        if (is_wp_error($done) || (int) $done !== $postId) {
            return new \WP_Error('taipb_mcp_publish_failed', 'WordPress could not schedule the page. Check its state before asking again.', ['status' => 502]);
        }
        clean_post_cache($postId);
        $after = get_post($postId);
        if (self::textChanged($plan['post'], $after)) {
            return new \WP_Error('taipb_mcp_publish_failed', 'WordPress changed the text of the page while saving the schedule. Check the page before asking again.', ['status' => 502]);
        }
        if ($after && $after->post_status === 'publish') { // WordPress turns a date that is under a minute away into an immediate publish: say so, never "nothing was published"
            McpAccess::audit('page_published', $postId, $reviewer, 'request ' . substr($requestId, 0, 8) . ' (time too close: published at once)');
            $earlyDiffers = $after->post_name !== $plan['slug'];
            return ['published' => true, 'scheduled' => false, 'early' => true, 'page_id' => $postId, 'live_url' => (string) get_permalink($postId), 'slug' => (string) $after->post_name,
                'message' => 'The scheduled time was too close, so WordPress published the page immediately instead of scheduling it. It is live at ' . get_permalink($postId) . '.' . ($earlyDiffers ? ' The address is "' . $after->post_name . '", a different address than was shown ("' . $plan['slug'] . '"). Check it.' : '')];
        }
        if (!$after || $after->post_status !== 'future' || strtotime((string) $after->post_date_gmt . ' UTC') !== $at) {
            return new \WP_Error('taipb_mcp_publish_failed', 'WordPress did not schedule the page as asked (it is "' . ($after ? $after->post_status : 'gone') . '"). Check its state before asking again.', ['status' => 502]);
        }
        $event = wp_next_scheduled('publish_future_post', [$postId]);
        $notes = [];
        if ($event === false || (int) $event !== $at) {
            $notes[] = 'WordPress has no matching scheduled event for this page, so it may not publish by itself. Check the page in WordPress.';
        }
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            $notes[] = 'WP-Cron is switched off on this site, so the page goes live only if a real cron job runs WordPress\'s scheduled tasks.';
        }
        McpAccess::audit('page_scheduled', $postId, $reviewer, 'request ' . substr($requestId, 0, 8) . ' for ' . gmdate('c', $at));
        $differs = $after->post_name !== $plan['slug'];
        $tail = 'WordPress will publish it on ' . self::describeWhen($at) . ' at ' . $plan['url'] . '.' . ($differs ? ' The address will be "' . $after->post_name . '", not "' . $plan['slug'] . '". Check it.' : '') . ($notes === [] ? '' : ' ' . implode(' ', $notes));
        return ['published' => false, 'scheduled' => true, 'page_id' => $postId, 'publish_at' => gmdate('Y-m-d\TH:i:s\Z', $at), 'publish_at_text' => self::describeWhen($at), 'live_url' => '', 'planned_url' => $plan['url'], 'slug' => (string) $after->post_name,
            'message' => 'Scheduled. The page is not live yet. ' . $tail, 'tail' => $tail];
    }
}
