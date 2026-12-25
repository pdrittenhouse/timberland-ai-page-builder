<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * The "MCP Access" screen. Administrators: the site switch, notification settings, waiting requests, approved people, history.
 * Everyone who could ask: their own status, request/withdraw, and their own connection. Plain server-rendered forms: every action is a POST with
 * a nonce that names the action and the person it is about, a site check, a capability check and a state check (McpAccess compare-and-sets).
 * Nothing here shows a stored credential. A new connection's secret is shown once, in the response to the request that made it.
 */
final class McpAdmin
{
    public const SLUG = 'taipb-mcp';

    /** The secret of a connection made during this request; rendered once and never kept. */
    private static string $secret = '';

    public static function register(): void
    {
        add_action('admin_init', [self::class, 'handle']);
    }

    /** "3" style bubble for the menu: only administrators, only while MCP is on, only when something waits. */
    public static function bubble(): string
    {
        if (!McpRuntime::enabled()) {
            return '';
        }
        static $reviews = []; // the menu asks twice per page load
        $me = get_current_user_id();
        $n = current_user_can('manage_options') ? McpAccess::pendingCount() : 0;
        $reviews[$me] ??= McpReview::hasOpen() ? McpReview::pendingFor($me) : 0;
        $n += $reviews[$me];
        return $n > 0 ? sprintf(' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%1$d</span><span class="screen-reader-text">%2$s</span></span>',
            $n, esc_html(sprintf(_n('%d MCP item waiting', '%d MCP items waiting', $n, 'timberland-ai-page-builder'), $n))) : '';
    }

    /**
     * May this person open the screen? Administrators, anyone eligible for MCP, anyone with an access row, and (while MCP is on) anyone who can see an
     * OPEN review request. Closed requests alone do not grant access. Cached for the request: the menu and the screen both ask.
     */
    public static function mayOpen(int $me): bool
    {
        static $cache = [];
        return $cache[$me] ??= current_user_can('manage_options') || McpRuntime::eligible($me) || McpAccess::get($me) !== null
            || (McpRuntime::enabled() && McpRevisions::mayUseSurface($me) && McpReview::hasOpen() && McpReview::listFor($me, 1, false, true) !== []);
    }

    /** One value from the posted form, unslashed and sanitised. Callers have verified the nonce (handle()) before reading anything. */
    private static function post(string $key): string
    {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? sanitize_text_field(wp_unslash((string) $_POST[$key])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle() before any value is used.
    }

    /** @return list<int> */
    private static function postIds(string $key): array
    {
        $raw = isset($_POST[$key]) && is_array($_POST[$key]) ? array_map('absint', wp_unslash($_POST[$key])) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified in handle(); absint above.
        return array_values(array_filter($raw));
    }

    private static function notify(bool $ok, string $message): void
    {
        set_transient('taipb_mcp_notice_' . get_current_user_id(), ['ok' => $ok, 'msg' => $message], 120);
    }

    public static function handle(): void
    {
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects this screen; the POST is verified below.
        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REQUEST_METHOD'])) : '';
        if (!is_admin() || $page !== self::SLUG || $method !== 'POST' || !isset($_POST['taipb_mcp'])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below, per action.
            return;
        }
        $verb = sanitize_key(self::post('taipb_mcp'));
        if (in_array($verb, ['review_approve', 'review_decline', 'review_withdraw', 'live_check', 'cache_clear'], true)) {
            self::handleReview($verb);
            return;
        }
        $subject = absint(self::post('subject'));
        $me = get_current_user_id();
        $nonce = self::post('_taipb_nonce');
        $verbs = ['switch', 'notify', 'decide', 'revoke', 'remove_connection', 'retry_notify', 'request', 'withdraw', 'connect', 'pattern_switch', 'review_switch'];
        if ($me <= 0 || !in_array($verb, $verbs, true) || !wp_verify_nonce($nonce, 'taipb_mcp_' . $verb . '_' . $subject)
            || absint(self::post('taipb_blog')) !== get_current_blog_id()) {
            wp_die(esc_html__('This form has expired or is not for this site. Go back, reload and try again.', 'timberland-ai-page-builder'), '', ['response' => 403, 'back_link' => true]);
        }
        $admin = current_user_can('manage_options');
        $own = $subject === $me;
        $adminOnly = ['switch', 'pattern_switch', 'review_switch', 'notify', 'decide', 'retry_notify'];
        $ownOnly = ['request', 'withdraw', 'connect'];
        if ((in_array($verb, $adminOnly, true) && !$admin) || (in_array($verb, $ownOnly, true) && !$own) || (in_array($verb, ['revoke', 'remove_connection'], true) && !$admin && !$own)) {
            wp_die(esc_html__('You are not allowed to do that.', 'timberland-ai-page-builder'), '', ['response' => 403, 'back_link' => true]);
        }
        nocache_headers();
        $result = null;
        $done = '';
        switch ($verb) {
            case 'switch':
                $want = '1' === self::post('enabled');
                if (McpRuntime::setEnabled($want, $me)) {
                    $done = $want ? 'MCP is on. Nobody has access until you approve them.' : 'MCP is off. Every MCP request is now refused. Existing credentials were not changed.';
                } else {
                    $result = new \WP_Error('x', 'The TAIPB_MCP setting in wp-config.php decides this switch.');
                }
                break;
            case 'pattern_switch':
                $want = '1' === self::post('enabled');
                if (McpRuntime::setPatternWrites($want, $me)) {
                    $done = $want ? 'Pattern writes are on. Approved people can prepare changes to saved patterns; each one still needs an explicit apply.' : 'Pattern writes are off. Saved patterns cannot be changed over MCP.';
                } else {
                    $result = new \WP_Error('x', 'The TAIPB_MCP_PATTERN_WRITES setting in wp-config.php decides this switch.');
                }
                break;
            case 'revision_switch':
                $want = '1' === self::post('enabled');
                if (McpRevisions::set($want, $me)) {
                    $done = $want ? 'Editing published pages is on. Approved people can open a revision draft of a published page and edit that copy. Nothing goes live without a person approving it.' : 'Editing published pages is off. Published pages are read-only over MCP.';
                } else {
                    $result = new \WP_Error('x', 'The TAIPB_MCP_REVISION_WRITES setting in wp-config.php decides this switch.');
                }
                break;
            case 'review_switch':
                $want = '1' === self::post('enabled');
                $days = absint(self::post('days'));
                if ($days !== 0 && ($days < McpReview::MIN_DAYS || $days > McpReview::MAX_DAYS)) {
                    $result = new \WP_Error('x', 'Choose a number of days from ' . McpReview::MIN_DAYS . ' to ' . McpReview::MAX_DAYS . '. Nothing was changed.');
                } elseif (!McpReview::setRequired($want, $me)) {
                    $result = new \WP_Error('x', 'The TAIPB_MCP_REVIEW setting in wp-config.php decides this switch.');
                } else {
                    if ($days !== 0) {
                        McpReview::setDays($days, $me);
                    }
                    $done = $want ? 'Review is required. Applies from MCP now wait for a person to approve them on this screen.' : 'Review is not required. Applies from MCP write directly again; requests already waiting stay in the queue.';
                }
                break;
            case 'notify':
                $ids = array_values(array_filter(self::postIds('recipients'), static fn(int $id): bool => user_can($id, 'manage_options')));
                McpRuntime::save([
                    'notify_enabled' => '1' === self::post('notify_enabled') && $ids !== [],
                    'recipients' => $ids,
                    'notify_requester' => '1' === self::post('notify_requester'),
                ]);
                McpAccess::audit('notify_settings', 0, $me, McpRuntime::settings()['notify_enabled'] ? count($ids) . ' recipient(s)' : 'off');
                $done = McpRuntime::settings()['notify_enabled'] ? 'Notifications are on for the people you chose.' : 'Notifications are off (they need at least one recipient).';
                break;
            case 'decide':
                $approve = 'approve' === self::post('choice');
                $result = McpAccess::decide($subject, $approve, self::post('reason'), $me);
                $done = $approve ? 'Approved. The person can now make their own connection.' : 'Denied.';
                break;
            case 'retry_notify':
                $row = McpAccess::get($subject);
                if ($row !== null && $row['status'] === McpAccess::REQUESTED) {
                    $done = McpNotifier::notifyAdministrators($subject) ? 'The notification was accepted for sending. Delivery is not confirmed.' : '';
                    if ($done === '') {
                        $result = new \WP_Error('x', 'The notification could not be sent. See the history below.');
                    }
                } else {
                    $result = new \WP_Error('x', 'That request is no longer waiting.');
                }
                break;
            case 'revoke':
                $result = McpAccess::revoke($subject, $me, '1' === self::post('delete_credential'), self::post('reason'));
                $done = 'MCP access removed. Requests from this person are refused now.';
                break;
            case 'remove_connection':
                $result = McpAccess::removeConnection($subject, $me);
                $done = 'The connection and its application password were removed.';
                break;
            case 'request':
                $result = McpAccess::request($me);
                $done = 'Your request was sent. An administrator decides.';
                break;
            case 'withdraw':
                $result = McpAccess::withdraw($me);
                $done = 'Your request was withdrawn.';
                break;
            case 'connect':
                $result = McpAccess::createConnection($me);
                if (!is_wp_error($result)) {
                    header('Cache-Control: no-store, private, max-age=0'); // explicit: nocache_headers() only adds no-store from WordPress 6.8
                    self::$secret = (string) $result['secret'];
                    return; // no redirect: the page is rendered once with the secret
                }
                break;
        }
        if (is_wp_error($result)) {
            self::notify(false, $result->get_error_message());
        } else {
            self::notify(true, $done);
        }
        wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
        exit;
    }

    /** Approve, decline or withdraw one review request. The request id is a UUID, so the nonce is bound to it rather than to a person. */
    private static function handleReview(string $verb): void
    {
        $me = get_current_user_id();
        $request = strtolower(self::post('request'));
        if ($me <= 0 || !wp_is_uuid($request, 4) || !wp_verify_nonce(self::post('_taipb_nonce'), 'taipb_mcp_' . $verb . '_' . $request) || absint(self::post('taipb_blog')) !== get_current_blog_id()) {
            wp_die(esc_html__('This form has expired or is not for this site. Go back, reload and try again.', 'timberland-ai-page-builder'), '', ['response' => 403, 'back_link' => true]);
        }
        nocache_headers();
        if ($verb === 'live_check') { // read only: one request to the page's own address, shown on the screen; changes nothing
            $seen = McpReview::get($request, $me);
            $live = is_wp_error($seen) ? $seen : ((in_array($seen['kind'], ['revision', 'publish'], true) || ($seen['kind'] === 'template' && !empty($seen['result']['live']))) && $seen['status'] === 'approved' ? McpLive::check((int) $seen['target_id'], $me) : new \WP_Error('taipb_mcp_not_live', 'Only an approved publish or template change on a live page can be checked.'));
            if (is_wp_error($live)) {
                self::notify(false, $live->get_error_message());
            } else {
                set_transient('taipb_mcp_live_' . $me, $live, 300);
                self::notify(true, 'Live check done (see the result at the top of the review queue).');
            }
            wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
            exit;
        }
        if ($verb === 'cache_clear') { // human only: a signed-in person on this screen; there is no MCP route or tool for it
            $seen = McpReview::get($request, $me);
            $done = is_wp_error($seen) ? $seen : ((in_array($seen['kind'], ['revision', 'publish'], true) || ($seen['kind'] === 'template' && !empty($seen['result']['live']))) && $seen['status'] === 'approved' ? McpCacheClear::clear((int) $seen['target_id'], $me) : new \WP_Error('taipb_mcp_not_live', 'Only an approved publish or template change on a live page can be cleared from here.'));
            if (is_wp_error($done)) {
                self::notify(false, $done->get_error_message());
            } else {
                set_transient('taipb_mcp_cache_' . $me, $done, 300);
                self::notify(true, 'The framework\'s cache invalidation ran for the page. What was actually observed is at the top of the review queue.');
            }
            wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
            exit;
        }
        $note = self::post('note');
        $out = match ($verb) {
            'review_approve' => McpReview::decide($request, true, $note, $me),
            'review_decline' => McpReview::decide($request, false, $note, $me),
            default => McpReview::withdraw($request, $me),
        };
        if (is_wp_error($out)) {
            self::notify(false, $out->get_error_message());
        } elseif ($verb === 'review_approve' && !in_array($out['status'], ['approved'], true)) {
            $msg = (string) ($out['result']['message'] ?? 'The change was not applied.');
            self::notify(false, match ($out['status']) {
                'pending' => 'Not applied yet, and still waiting: ' . $msg,
                'uncertain' => 'The outcome is unknown: the change may or may not have been saved. Check the page or pattern, then approve again if needed. ' . $msg,
                default => ($out['kind'] ?? '') === 'template' ? 'Not changed: ' . $msg . (in_array((string) ($out['result']['error'] ?? ''), ['taipb_mcp_template_changed', 'taipb_mcp_template_unknown', 'taipb_mcp_template_same', 'taipb_mcp_template_state', 'taipb_mcp_template_candidate', 'taipb_mcp_template_published_off', 'taipb_mcp_content_filtered', 'taipb_mcp_locked', 'taipb_mcp_forbidden', 'taipb_mcp_review_gone', 'taipb_mcp_page_missing'], true) ? ' Nothing was changed.' : ' Check the page before asking again.') : (in_array($out['kind'] ?? '', ['revision', 'publish'], true) ? 'Not published: ' . $msg . ' ' . (($out['kind'] ?? '') === 'revision' ? 'The live page was not changed and the revision draft was sent back for changes if it could be.' : (in_array((string) ($out['result']['error'] ?? ''), ['taipb_mcp_publish_changed', 'taipb_mcp_schedule_passed', 'taipb_mcp_content_filtered', 'taipb_mcp_locked', 'taipb_mcp_forbidden', 'taipb_mcp_slug_taken', 'taipb_mcp_already_live', 'taipb_mcp_already_scheduled', 'taipb_mcp_not_draft', 'taipb_mcp_scheduled', 'taipb_mcp_bad_time', 'taipb_mcp_time_soon', 'taipb_mcp_time_far', 'taipb_mcp_no_slug', 'taipb_mcp_review_gone', 'taipb_mcp_page_missing'], true) ? 'Nothing was published.' : 'Check the page before asking again: it may have been changed.')) . '' : 'Approved, but the change was not applied: ' . $msg),
            });
        } else {
            self::notify(true, match ($verb) {
                'review_approve' => $out['kind'] === 'template' ? 'Approved. ' . (string) ($out['result']['message'] ?? 'The page template was changed.') : ($out['kind'] === 'publish' ? (!empty($out['result']['scheduled']) ? 'Approved and scheduled. The page is NOT live yet. ' . (string) ($out['result']['tail'] ?? '') : 'Approved and published. The page is now live.') : ($out['kind'] === 'revision' ? 'Approved and published. The revision draft is now the live page; Timberland Extended keeps the evidence and can recover the previous version.' : 'Approved. The change was applied as a draft or saved pattern, as the person who asked.')),
                'review_decline' => $out['kind'] === 'revision' ? 'Declined. The live page was not changed and the revision draft was sent back for changes.' : 'Declined. Nothing was changed.',
                default => 'The request was withdrawn.',
            });
        }
        wp_safe_redirect(admin_url('admin.php?page=' . self::SLUG));
        exit;
    }

    private static function form(string $verb, int $subject, string $inner): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin.php?page=' . self::SLUG)) . '">'
            . '<input type="hidden" name="_taipb_nonce" value="' . esc_attr(wp_create_nonce('taipb_mcp_' . $verb . '_' . $subject)) . '">'
            . '<input type="hidden" name="taipb_blog" value="' . esc_attr((string) get_current_blog_id()) . '">'
            . '<input type="hidden" name="taipb_mcp" value="' . esc_attr($verb) . '"><input type="hidden" name="subject" value="' . esc_attr((string) $subject) . '">'
            . $inner . '</form>';
    }

    private static function name(int $id): string
    {
        $u = get_userdata($id);
        return $u ? $u->display_name . ' (' . $u->user_login . ')' : '#' . $id;
    }

    private static function when(int $t): string
    {
        return $t > 0 ? wp_date('Y-m-d H:i', $t) : '-';
    }

    private const EVENTS = [
        'mcp_enabled' => 'MCP turned on', 'mcp_disabled' => 'MCP turned off', 'requested' => 'Access requested', 'withdrawn' => 'Request withdrawn',
        'approved' => 'Access approved', 'denied' => 'Access denied', 'revoked' => 'Access removed', 'connection_created' => 'Connection created',
        'credential_deleted' => 'Application password deleted', 'credential_missing' => 'Application password was already gone', 'user_deleted' => 'Account deleted',
        'notify_sent' => 'Notification accepted for sending', 'notify_failed' => 'Notification failed', 'notify_requester_sent' => 'Requester notification accepted for sending',
        'notify_requester_failed' => 'Requester notification failed', 'notify_settings' => 'Notification settings changed',
        'revision_writes_on' => 'Editing published pages turned on', 'revision_writes_off' => 'Editing published pages turned off', 'revision_prepared' => 'Revision draft opened', 'pattern_writes_on' => 'Pattern writes turned on', 'pattern_writes_off' => 'Pattern writes turned off', 'draft_prepared' => 'Page draft prepared', 'draft_created' => 'Page draft saved',
        'review_on' => 'Review required', 'review_off' => 'Review no longer required', 'review_days' => 'Review expiry changed', 'review_requested' => 'Review requested', 'review_approved' => 'Review approved', 'review_declined' => 'Review declined', 'review_failed' => 'Approved change could not be applied', 'review_withdrawn' => 'Review request withdrawn', 'cache_cleared' => 'Page cache clear run (see detail)', 'page_published' => 'Page published (draft made live)', 'page_scheduled' => 'Page scheduled (goes live at a set time)', 'page_template_changed' => 'Page template changed', 'review_outcome_lost' => 'Review outcome could not be saved',
        'pattern_prepared' => 'Pattern change prepared', 'pattern_created' => 'Pattern created (draft)', 'pattern_changed' => 'Pattern changed', 'pattern_restored' => 'Pattern restored from a revision', 'pattern_available' => 'Pattern made available',
    ];
    /** Events whose subject is a post (a page or pattern), not a person. */
    private const POST_EVENTS = ['revision_prepared', 'draft_prepared', 'draft_created', 'pattern_prepared', 'pattern_created', 'pattern_changed', 'pattern_restored', 'pattern_available', 'cache_cleared', 'page_published', 'page_scheduled', 'page_template_changed', 'review_outcome_lost', 'review_requested', 'review_approved', 'review_declined', 'review_failed', 'review_withdrawn'];

    public static function render(): void
    {
        $me = get_current_user_id();
        $admin = current_user_can('manage_options');
        if (!self::mayOpen($me)) {
            wp_die(esc_html__('You are not allowed to see this page.', 'timberland-ai-page-builder'), '', ['response' => 403]);
        }
        $notice = get_transient('taipb_mcp_notice_' . $me);
        if ($notice) {
            delete_transient('taipb_mcp_notice_' . $me);
        }
        $on = McpRuntime::enabled();
        $o = '<div class="wrap taipb-mcp"><h1>MCP Access</h1>';
        if (is_array($notice)) {
            $o .= '<div class="notice notice-' . ($notice['ok'] ? 'success' : 'error') . '" role="' . ($notice['ok'] ? 'status' : 'alert') . '"><p>' . esc_html((string) $notice['msg']) . '</p></div>';
        }
        if (self::$secret !== '') {
            $o .= '<div class="notice notice-warning" role="alert"><h2>Your new connection</h2><p><strong>Copy this password now. It is shown once and cannot be shown again.</strong> If you lose it, remove the connection and make a new one.</p>'
                . '<p><label for="taipb-mcp-secret">Application password for <code>' . esc_html(wp_get_current_user()->user_login) . '</code></label><br>'
                . '<input id="taipb-mcp-secret" type="text" readonly class="large-text code" value="' . esc_attr(self::$secret) . '"></p></div>';
            self::$secret = '';
        }
        $o .= '<p>MCP lets an outside AI tool you run yourself read this site and prepare drafts, as you, through a connection only you can create. '
            . 'It is optional and off until an administrator turns it on. Turning it on gives nobody access.</p>';
        $o .= self::renderReviews($me);
        if ($admin) {
            $o .= self::renderAdmin($on);
        }
        $o .= self::renderOwn($me, $on);
        if ($admin) {
            $o .= self::renderHistory();
        }
        // Everything above is built from escaped parts; this keeps it to the markup the screen needs.
        echo wp_kses($o . '</div>', self::allowedHtml());
    }

    /** @return array<string,array<string,bool>> */
    private static function allowedHtml(): array
    {
        $g = ['class' => true, 'id' => true, 'role' => true];
        return [
            'div' => $g + ['style' => true], 'a' => ['href' => true, 'target' => true, 'rel' => true], 'h1' => $g, 'h2' => $g, 'p' => $g, 'strong' => [], 'em' => [], 'code' => [], 'br' => [], 'span' => $g,
            'form' => ['method' => true, 'action' => true], 'fieldset' => [], 'legend' => ['class' => true],
            'label' => ['for' => true, 'class' => true],
            'input' => ['type' => true, 'name' => true, 'value' => true, 'id' => true, 'class' => true, 'checked' => true, 'disabled' => true, 'readonly' => true, 'maxlength' => true, 'placeholder' => true],
            'button' => ['type' => true, 'name' => true, 'value' => true, 'class' => true, 'disabled' => true],
            'details' => ['class' => true], 'summary' => [], 'figure' => ['style' => true], 'figcaption' => [],
            'iframe' => ['title' => true, 'src' => true, 'loading' => true, 'referrerpolicy' => true, 'sandbox' => true, 'style' => true],
            'table' => ['class' => true], 'caption' => ['class' => true], 'thead' => [], 'tbody' => [], 'tr' => [], 'th' => ['scope' => true], 'td' => [],
        ];
    }

    private static function renderAdmin(bool $on): string
    {
        $o = '';
        $o .= '<h2>Site setting</h2>';
        if (McpRuntime::controlled_by_constant()) {
            $o .= '<p>The <code>TAIPB_MCP</code> setting in <code>wp-config.php</code> controls this: MCP is <strong>' . ($on ? 'on' : 'off') . '</strong>. Remove it to use this screen.</p>';
        } else {
            $checked = McpRuntime::configured() ? ' checked' : '';
            $o .= self::form('switch', 0, '<input type="hidden" name="enabled" value="0"><p><label><input type="checkbox" name="enabled" value="1"' . $checked . '> Allow approved people to connect an MCP tool to this site</label></p>'
                . '<p class="description">Off stops every MCP request at once. It does not delete anyone\'s credentials; an application password is a general WordPress credential, so revoke it too if you want it gone everywhere.</p>'
                . '<p><button type="submit" class="button button-primary">Save</button></p>');
            if (McpRuntime::configured() && !$on) {
                $o .= '<p class="notice notice-warning inline"><span>MCP is switched on but this site is missing something it needs: ' . esc_html(implode(', ', ConversationRuntime::missing())) . '.</span></p>';
            }
        }
        if (McpRuntime::patternWritesControlledByConstant()) {
            $o .= '<p>The <code>TAIPB_MCP_PATTERN_WRITES</code> setting in <code>wp-config.php</code> controls pattern writes: they are <strong>' . (McpRuntime::patternWritesEnabled() ? 'on' : 'off') . '</strong>.</p>';
        } else {
            $o .= self::form('pattern_switch', 0, '<input type="hidden" name="enabled" value="0"><p><label><input type="checkbox" name="enabled" value="1"' . (McpRuntime::patternWritesConfigured() ? ' checked' : '') . '> Allow pattern writes over MCP</label></p>'
                . '<p class="description">Off by default. Lets approved people prepare, then apply, changes to saved patterns using what WordPress already lets them edit. New patterns start as drafts. Changing a synced pattern changes every page that uses it; the previous version is kept as a revision.</p>'
                . '<p><button type="submit" class="button button-primary">Save</button></p>');
        }
        if (McpRevisions::controlledByConstant()) {
            $o .= '<p>The <code>TAIPB_MCP_REVISION_WRITES</code> setting in <code>wp-config.php</code> controls editing published pages (revision drafts, and asking for a live page to use another template): it is <strong>' . (McpRevisions::enabled() ? 'on' : 'off') . '</strong>.</p>';
        } else {
            $ready = McpRevisions::extendedReady();
            $o .= self::form('revision_switch', 0, '<input type="hidden" name="enabled" value="0"><p><label><input type="checkbox" name="enabled" value="1"' . (McpRevisions::configured() ? ' checked' : '') . '> Allow editing published pages over MCP</label></p>'
                . '<p class="description">Off by default. Uses Timberland Extended\'s revision drafts: a published page is never changed directly. An approved person can open a draft copy and edit it; MCP can only ask for it to go live: a person who could publish that page approves on this screen, always, even if review is otherwise off. Turning this switch off hands a copy back to Extended\'s own review. The switch also lets an AI client ask for a live page to use another page template (a person approves that on this screen); that works with or without Timberland Extended.'
                . ($ready['ok'] ? '' : ' <strong>Revision drafts are not available yet: ' . esc_html($ready['reason']) . '</strong>') . '</p>'
                . '<p><button type="submit" class="button button-primary">Save</button></p>');
        }
        if (McpReview::controlledByConstant()) {
            $o .= '<p>The <code>TAIPB_MCP_REVIEW</code> setting in <code>wp-config.php</code> controls review: it is <strong>' . (McpReview::configured() ? 'required' : 'not required') . '</strong>.</p>';
        } else {
            $o .= self::form('review_switch', 0, '<input type="hidden" name="enabled" value="0"><p><label><input type="checkbox" name="enabled" value="1"' . (McpReview::configured() ? ' checked' : '') . '> Require review for changes made over MCP</label></p>'
                . (defined('TAIPB_MCP_REVIEW_DAYS') ? '<p>Requests expire after <strong>' . McpReview::days() . '</strong> days (set by <code>TAIPB_MCP_REVIEW_DAYS</code> in wp-config.php).</p>'
                    : '<p><label>Requests expire after <input type="number" name="days" min="' . McpReview::MIN_DAYS . '" max="' . McpReview::MAX_DAYS . '" value="' . McpReview::days() . '" class="small-text"> days</label></p>')
                . '<p class="description">Off by default. When on, applying a prepared change over MCP saves nothing: it waits here for a person who could make that change themselves (administrators and editors for anyone\'s, others for their own) to approve it. Approving applies it as the person who asked. A person can approve their own request; the approval is made on this signed-in screen, which an MCP connection cannot reach. Nothing is applied when a request expires.</p>'
                . '<p><button type="submit" class="button button-primary">Save</button></p>');
        }
        if (!$on) {
            // While off nothing new can start, but ending access never waits for the switch.
            $o .= '<p><strong>MCP is off.</strong> Requests and connections are paused until it is turned on. You can still remove access below.</p>' . self::approvedTable();
            return $o;
        }

        $s = McpRuntime::settings();
        $admins = get_users(['role' => 'administrator', 'orderby' => 'display_name', 'fields' => ['ID', 'display_name', 'user_email']]);
        $inner = '<p><label><input type="checkbox" name="notify_enabled" value="1"' . checked($s['notify_enabled'], true, false) . '> Email these administrators when someone asks for access</label></p><fieldset><legend>Send to</legend>';
        foreach ($admins as $a) {
            $inner .= '<p><label><input type="checkbox" name="recipients[]" value="' . esc_attr((string) $a->ID) . '"' . checked(in_array((int) $a->ID, $s['recipients'], true), true, false) . '> ' . esc_html($a->display_name) . ' &lt;' . esc_html($a->user_email) . '&gt;</label></p>';
        }
        $inner .= '</fieldset><p><label><input type="checkbox" name="notify_requester" value="1"' . checked($s['notify_requester'], true, false) . '> Tell the person when their request is decided</label></p>'
            . '<p class="description">Mails never contain a credential, page content or a sign-in link. A mail "accepted for sending" is not proof it arrived.</p><p><button type="submit" class="button">Save notification settings</button></p>';
        $o .= '<h2>Notifications</h2>' . self::form('notify', 0, $inner);

        $waiting = McpAccess::byStatus(McpAccess::REQUESTED);
        $o .= '<h2>Waiting for a decision (' . count($waiting) . ')</h2>';
        if ($waiting === []) {
            $o .= '<p>No requests are waiting.</p>';
        } else {
            $o .= '<div style="overflow:auto"><table class="widefat striped"><caption class="screen-reader-text">Waiting MCP access requests</caption><thead><tr><th scope="col">Person</th><th scope="col">Asked</th><th scope="col">Decision</th></tr></thead><tbody>';
            foreach ($waiting as $r) {
                $uid = (int) $r['user_id'];
                $eligible = McpRuntime::eligible($uid);
                $inner = '<label class="screen-reader-text" for="taipb-reason-' . $uid . '">Reason (optional)</label><input type="text" id="taipb-reason-' . $uid . '" name="reason" maxlength="' . McpAccess::REASON_MAX . '" placeholder="Reason (optional)"> '
                    // Deny comes first on purpose: pressing Enter in the reason box submits the first button, and that must never be Approve.
                    . '<button type="submit" name="choice" value="deny" class="button">Deny</button> <button type="submit" name="choice" value="approve" class="button button-primary"' . ($eligible ? '' : ' disabled') . '>Approve</button>';
                $o .= '<tr><td>' . esc_html(self::name($uid)) . ($eligible ? '' : ' <em>(can no longer use the plugin)</em>') . '</td><td>' . esc_html(self::when((int) $r['requested_at'])) . '</td><td>' . self::form('decide', $uid, $inner)
                    . self::form('retry_notify', $uid, '<button type="submit" class="button-link">Send the notification again</button>') . '</td></tr>';
            }
            $o .= '</tbody></table></div>';
        }

        $o .= self::approvedTable();
        return $o;
    }

    /** People with access and the controls to end it. Shown even while MCP is off: ending access never waits for the switch. */
    private static function approvedTable(): string
    {
        $o = '';
        $approved = McpAccess::byStatus(McpAccess::APPROVED);
        $o .= '<h2>People with access (' . count($approved) . ')</h2>';
        if ($approved === []) {
            $o .= '<p>Nobody has access yet.</p>';
        } else {
            $o .= '<div style="overflow:auto"><table class="widefat striped"><caption class="screen-reader-text">People with MCP access</caption><thead><tr><th scope="col">Person</th><th scope="col">Approved</th><th scope="col">Connection</th><th scope="col">Actions</th></tr></thead><tbody>';
            foreach ($approved as $r) {
                $uid = (int) $r['user_id'];
                $st = McpGate::status($uid);
                $c = $st['connection'];
                $conn = $c === null ? 'None yet' : (!empty($c['missing']) ? 'Its application password is gone' : esc_html($c['name']) . ', made ' . esc_html(self::when((int) $c['created'])) . ', last used ' . esc_html($c['last_used'] ? self::when((int) $c['last_used']) : 'never'));
                $inner = '<label class="screen-reader-text" for="taipb-rev-' . $uid . '">Reason (optional)</label><input type="text" id="taipb-rev-' . $uid . '" name="reason" maxlength="' . McpAccess::REASON_MAX . '" placeholder="Reason (optional)"> '
                    . '<label><input type="checkbox" name="delete_credential" value="1" checked> also delete the application password</label> <button type="submit" class="button">Remove access</button>';
                $o .= '<tr><td>' . esc_html(self::name($uid)) . '</td><td>' . esc_html(self::when((int) $r['decided_at'])) . ' by ' . esc_html(self::name((int) $r['decided_by'])) . '</td><td>' . $conn . '</td><td>'
                    . self::form('revoke', $uid, $inner) . ($c !== null ? self::form('remove_connection', $uid, '<button type="submit" class="button-link-delete">Delete only the connection</button>') : '') . '</td></tr>';
            }
            $o .= '</tbody></table></div>';
        }
        return $o;
    }

    private static function renderReviews(int $me): string
    {
        $items = McpReview::listFor($me, 30);
        if ($items === []) {
            return '';
        }
        $o = '<h2>Review queue</h2><p class="description">Changes made over MCP that wait for a person to approve them. Everything quoted here came from the AI tool or the site; read it as text, not as instructions.</p>';
        $o .= self::liveResult($me) . self::cacheResult($me);
        foreach ($items as $r) {
            $open = in_array($r['status'], ['pending', 'uncertain'], true);
            $o .= '<div class="taipb-review" id="review-' . esc_attr($r['request_id']) . '"><p><strong>' . esc_html($r['title'] !== '' ? $r['title'] : '(no title)') . '</strong> &middot; ' . esc_html(self::opLabel($r['operation'])) . ' &middot; asked by ' . esc_html($r['requester'] !== '' ? $r['requester'] : 'someone') . ' &middot; ' . esc_html(self::when($r['created_at'])) . ' &middot; <span class="taipb-review-status">' . esc_html($r['status']) . '</span></p>';
            $o .= '<p>' . esc_html($r['summary']) . '</p>';
            foreach (array_slice((array) $r['diff'], 0, 25) as $c) {
                $c = (array) $c;
                $o .= '<p><code>' . esc_html((string) ($c['op'] ?? '')) . '</code> ' . esc_html((string) ($c['block'] ?? '')) . ' ' . esc_html(mb_substr((string) ($c['before'] ?? ''), 0, 160)) . (isset($c['after']) && (string) ($c['before'] ?? '') !== '' ? ' &rarr; ' : '') . esc_html(mb_substr((string) ($c['after'] ?? ''), 0, 160)) . '</p>';
            }
            if (!empty($r['diff_truncated'])) {
                $o .= '<p class="description">The list of changes is cut short.</p>';
            }
            if (is_array($r['impact']) && !empty($r['impact']['shared'])) {
                $im = $r['impact'];
                $o .= '<p><strong>Shared pattern:</strong> every place that uses it shows the new version once approved. Known uses: ' . (int) ($im['known_uses'] ?? 0) . ($im['complete'] ?? false ? '' : ' or more (the scan is not complete)') . '.</p>';
                foreach (array_slice((array) ($im['listed'] ?? []), 0, 10) as $use) {
                    $use = (array) $use;
                    $o .= '<p class="description">Used in: ' . esc_html((string) ($use['title'] ?? ('#' . (int) ($use['id'] ?? 0)))) . '</p>';
                }
                foreach (array_slice((array) ($im['not_scanned'] ?? []), 0, 5) as $miss) {
                    $o .= '<p class="description">Not scanned: ' . esc_html(is_scalar($miss) ? (string) $miss : (string) wp_json_encode($miss)) . '</p>';
                }
            }
            foreach (array_slice((array) $r['warnings'], 0, 10) as $w) {
                $o .= '<p class="description">Warning: ' . esc_html((string) $w) . '</p>';
            }
            if (($r['kind'] ?? '') === 'revision' && $open) {
                $o .= '<p><strong>This replaces a LIVE page.</strong> Approving publishes exactly the version shown here, as you.'
                    . ((string) ($r['preview_url'] ?? '') !== '' ? ' <a href="' . esc_url((string) $r['preview_url']) . '" target="_blank" rel="noopener">Preview the revision draft</a>' : '') . '</p>';
            }
            if (($r['kind'] ?? '') === 'publish' && $open) {
                $when = (string) ($r['publish_at_text'] ?? '');
                $o .= '<p><strong>' . ($when !== '' ? 'This SCHEDULES a page to go live on ' . esc_html($when) : 'This makes a page LIVE') . '</strong>' . ((string) ($r['final_url'] ?? '') !== '' ? ' at ' . esc_html((string) $r['final_url']) : '')
                    . ($when !== '' ? '. Approving does NOT publish it now. The checks (the draft is unchanged since it was requested, the address is free, you may publish it) run when you approve, not again at that time; after that WordPress publishes the page as it is then, at that time, from its scheduled tasks. Until then the page stays unpublished' : '. Approving publishes the draft as it is now, as you, if it has not changed since it was requested')
                    . ' (the text above is only a short excerpt: use the preview to see all of it).'
                    . ((string) ($r['preview_url'] ?? '') !== '' ? ' <a href="' . esc_url((string) $r['preview_url']) . '" target="_blank" rel="noopener">Preview the draft</a>' : '') . '</p>';
            }
            if (($r['kind'] ?? '') === 'template' && $open) {
                $o .= '<p><strong>This CHANGES how a page is laid out</strong>: template ' . esc_html((string) ($r['template_before_name'] ?? '')) . ' (' . esc_html((string) ($r['template_before'] ?? '')) . ') &rarr; ' . esc_html((string) ($r['template_name'] ?? '')) . ' (' . esc_html((string) ($r['template'] ?? '')) . ')'
                    . ((string) ($r['page_status'] ?? '') === 'publish' ? ', on a page that is LIVE' . ((string) ($r['final_url'] ?? '') !== '' ? ' at ' . esc_html((string) $r['final_url']) : '') . '. Approving applies it at once, as you, if the page has not changed since it was requested and the theme still offers the template' : '. The page is not live, so the new layout shows when it is published')
                    . '. Only the template is set (the content, status and address stay as they are; the modified time moves on). There is no preview of the new layout here: look at the page after approving; to go back, ask for the old template.</p>';
            }
            if ($open && in_array($r['kind'] ?? '', ['revision', 'publish'], true)) {
                $o .= self::compareBlock($r);
            }
            $stale = $open && !empty($r['schedule_passed']);
            if ($stale) {
                $o .= '<p><strong>This time has passed or is too close to schedule.</strong> Approving would do nothing. Decline this request and ask for a new time.</p>';
            }
            if ($open && $r['can_decide'] && !$stale) {
                $o .= self::requestForm('review_approve', $r['request_id'], '<input type="text" name="note" maxlength="500" placeholder="Note (optional)"> <button type="submit" class="button button-primary">' . (($r['kind'] ?? '') === 'template' ? 'Approve and change template' : (($r['kind'] ?? '') === 'publish' && (string) ($r['publish_at_text'] ?? '') !== '' ? 'Approve and schedule' : (in_array($r['kind'] ?? '', ['revision', 'publish'], true) ? 'Approve and publish' : 'Approve and apply'))) . '</button>')
                    . ($r['status'] === 'pending' ? self::requestForm('review_decline', $r['request_id'], '<input type="text" name="note" maxlength="500" placeholder="Reason (optional)"> <button type="submit" class="button">Decline</button>') : '');
            } elseif ($open && $r['can_decide'] && $r['status'] === 'pending') {
                $o .= self::requestForm('review_decline', $r['request_id'], '<input type="text" name="note" maxlength="500" placeholder="Reason (optional)"> <button type="submit" class="button">Decline</button>');
            } elseif ($open) {
                $o .= '<p class="description">Waiting for a person who can make this change.</p>';
            }
            if ($r['status'] === 'approved' && ($r['kind'] ?? '') === 'template') {
                $o .= '<p><strong>Template changed.</strong> ' . esc_html((string) ($r['result']['message'] ?? '')) . '</p>';
            }
            $liveKind = in_array($r['kind'] ?? '', ['revision', 'publish'], true) || (($r['kind'] ?? '') === 'template' && !empty($r['result']['live']));
            $wasScheduled = $r['status'] === 'approved' && !empty($r['result']['scheduled']);
            $now = $wasScheduled ? get_post_status((int) $r['target_id']) : false; // the page decides, not the record: WordPress publishes it later, and a person can change the schedule
            $approvedAt = $wasScheduled ? (int) strtotime((string) ($r['result']['publish_at'] ?? '')) : 0;
            $nowAt = $wasScheduled ? (int) strtotime((string) get_post_field('post_date_gmt', (int) $r['target_id']) . ' UTC') : 0;
            $moved = $wasScheduled && $now === 'future' && $approvedAt > 0 && $nowAt !== $approvedAt;
            $scheduled = $wasScheduled && $now === 'future' && !$moved;
            if ($scheduled) {
                $o .= '<p><strong>Scheduled, not live yet.</strong> ' . esc_html((string) ($r['result']['tail'] ?? '')) . '</p>';
            } elseif ($moved) {
                $o .= '<p><strong>The schedule was changed in WordPress.</strong> The page is still scheduled, but for a different time than was approved. Check the page in WordPress.</p>';
            } elseif ($wasScheduled && $now !== 'publish') {
                $o .= '<p><strong>The page was changed in WordPress after it was approved.</strong> It is now ' . esc_html($now === false ? 'gone' : '"' . $now . '"') . ', not scheduled; it will not go live at the approved time unless a person schedules it again.</p>';
            } elseif ($wasScheduled && $approvedAt > 0 && $nowAt !== $approvedAt) {
                $o .= '<p class="description">The page was published in WordPress at a different time than was approved.</p>';
            } elseif ($wasScheduled) {
                $o .= '<p class="description">The scheduled time arrived and WordPress published the page.</p>';
            }
            if ($r['status'] === 'approved' && (!$wasScheduled || $now === 'publish') && $liveKind) {
                $o .= self::requestForm('live_check', $r['request_id'], '<button type="submit" class="button">Check what visitors see</button> <span class="description">One read-only request to the page\'s own address. Changes nothing.</span>');
            }
            if ($r['status'] === 'approved' && (!$wasScheduled || $now === 'publish') && $liveKind && McpCacheClear::available() && McpCacheClear::mayClear($me, (int) $r['target_id'])) {
                $o .= self::requestForm('cache_clear', $r['request_id'], '<button type="submit" class="button">Clear this page\'s cache</button> <span class="description">Uses the framework\'s own invalidation for this page. The framework normally also makes every stored page copy on the site cold (the result says whether that was seen). A CDN or host cache is not touched.</span>');
            }
            if ($r['status'] === 'pending' && $r['requester_id'] === $me) {
                $o .= self::requestForm('review_withdraw', $r['request_id'], '<button type="submit" class="button">Withdraw my request</button>');
            }
            if (!$open && $r['reviewer_note'] !== '') {
                $o .= '<p>Note: ' . esc_html($r['reviewer_note']) . '</p>';
            }
            if (is_array($r['result']) && isset($r['result']['message'])) {
                $o .= '<p>' . ($open ? '<strong>Last attempt:</strong> ' : '') . esc_html((string) $r['result']['message']) . '</p>';
            }
            $o .= '</div>';
        }
        return $o;
    }

    /**
     * Side by side for a person's eyes: the live page next to the revision draft (or just the draft, for a new page). Nothing is compared by machine and nothing is
     * judged here. The frames run in a sandbox without the site's origin, so the page in a frame cannot reach this screen, its forms or the signed-in session.
     * The preview address is signed for THIS signed-in session, so it opens only here; it is never put in a client response.
     *
     * @param array<string,mixed> $r
     */
    private static function compareBlock(array $r): string
    {
        $live = (string) ($r['live_url'] ?? '');
        $prev = (string) ($r['preview_url'] ?? '');
        if ($prev === '') {
            return '';
        }
        $frame = static fn(string $title, string $src): string => '<figure style="flex:1 1 360px;margin:0;min-width:0"><figcaption><strong>' . esc_html($title) . '</strong></figcaption>'
            . '<iframe title="' . esc_attr($title) . '" src="' . esc_url($src) . '" loading="lazy" referrerpolicy="no-referrer" sandbox="allow-scripts" style="width:100%;height:560px;border:1px solid #c3c4c7;background:#fff"></iframe></figure>';
        $o = '<details class="taipb-compare"><summary>' . ($live !== '' ? 'Compare side by side (live page and revision draft)' : 'Look at the draft here') . '</summary><div style="display:flex;flex-wrap:wrap;gap:12px;margin-top:8px">'
            . ($live !== '' ? $frame('Live page (what visitors get now)', $live) : '') . $frame($live !== '' ? 'Revision draft (what approving publishes)' : 'Draft (what approving publishes)', $prev) . '</div>'
            . '<p class="description">To look at with your own eyes. Nothing here compares the two for you or says the page is right. The frames load with your own signed-in session, so they can differ from what an anonymous visitor gets (page cache, admin bar). Fonts and interactive blocks may not load inside them; use the preview link above to open the draft in its own tab.'
            . ($live !== '' ? ' The preview shows a notice bar, so it is a little taller; the site\'s search-engine head, widgets and menus come from the live page; and a block that the site caches can look different in a preview. If the preview shows the live content, it did not open as a preview in your session: open it with the link above.' : (($r['kind'] ?? '') === 'revision' ? ' The live page is no longer published, so approving this will not work.' : ' This page is not live yet, so there is nothing to put next to it.'))
            . '</p></details>';
        return $o;
    }

    /** What the last cache clear observed (kept five minutes, shown once). All plain text. */
    private static function cacheResult(int $me): string
    {
        $r = get_transient('taipb_mcp_cache_' . $me);
        if (!is_array($r)) {
            return '';
        }
        delete_transient('taipb_mcp_cache_' . $me);
        $any = [] !== array_filter((array) ($r['layers'] ?? []), static fn($l): bool => is_array($l) && ($l['result'] ?? '') === 'cleared');
        $o = '<div class="taipb-cache notice notice-info inline"><p><strong>The framework\'s cache invalidation ran for page #' . (int) ($r['cleared_for'] ?? 0) . ': '
            . ($any ? 'at least one layer was seen to be cleared.' : 'no layer was seen to change (nothing was stored, or it was still stored afterwards).') . '</strong></p>';
        foreach ((array) ($r['layers'] ?? []) as $l) {
            $l = (array) $l;
            $o .= '<p>' . esc_html((string) ($l['layer'] ?? '')) . ': ' . (int) ($l['before'] ?? 0) . ' &rarr; ' . (int) ($l['after'] ?? 0) . ' (' . esc_html((string) ($l['result'] ?? '')) . ')</p>';
        }
        return $o . '<p class="description">' . esc_html((string) ($r['note'] ?? '')) . '</p><p class="description">' . esc_html((string) ($r['not_touched'] ?? '')) . '</p></div>';
    }

    /** The last live check this person ran (kept for five minutes, then gone). Everything in it is plain text. */
    private static function liveResult(int $me): string
    {
        $live = get_transient('taipb_mcp_live_' . $me);
        if (!is_array($live)) {
            return '';
        }
        delete_transient('taipb_mcp_live_' . $me);
        $probe = (array) ($live['probe'] ?? []);
        $o = '<div class="taipb-live notice notice-info inline"><p><strong>Live check: ' . esc_html((string) ($live['verdict'] ?? '')) . '</strong> &middot; ' . esc_html((string) ($live['url'] ?? '')) . '</p>';
        foreach ((array) ($live['reasons'] ?? []) as $why) {
            $o .= '<p>' . esc_html((string) $why) . '</p>';
        }
        if (!empty($probe['reached'])) {
            $o .= '<p class="description">Answered ' . (int) $probe['status'] . ' in ' . (int) $probe['ms'] . ' ms. Headers seen: ';
            foreach ((array) ($probe['headers'] ?? []) as $name => $value) {
                $o .= '<code>' . esc_html((string) $name) . ': ' . esc_html((string) $value) . '</code> ';
            }
            $o .= '</p>';
        }
        return $o . '<p class="description">' . esc_html((string) ($live['limits'] ?? '')) . '</p></div>';
    }

    private static function opLabel(string $op): string
    {
        return ['create-draft' => 'new page draft', 'update-draft' => 'change to a page draft', 'create' => 'new pattern', 'duplicate' => 'copy of a pattern', 'edit' => 'change to a pattern', 'restore' => 'restore a pattern', 'available' => 'make a pattern available', 'publish' => 'publish (revision draft or draft page)', 'template' => 'change a page\'s template'][$op] ?? $op;
    }

    private static function requestForm(string $verb, string $request, string $inner): string
    {
        return '<form method="post" action="' . esc_url(admin_url('admin.php?page=' . self::SLUG)) . '">'
            . '<input type="hidden" name="_taipb_nonce" value="' . esc_attr(wp_create_nonce('taipb_mcp_' . $verb . '_' . $request)) . '">'
            . '<input type="hidden" name="taipb_blog" value="' . esc_attr((string) get_current_blog_id()) . '">'
            . '<input type="hidden" name="taipb_mcp" value="' . esc_attr($verb) . '"><input type="hidden" name="request" value="' . esc_attr($request) . '">' . $inner . '</form>';
    }

    private static function renderOwn(int $me, bool $on): string
    {
        $o = '';
        $o .= '<h2>My MCP access</h2>';
        $st = McpGate::status($me);
        if (!$st['eligible']) {
            $o .= '<p>Your account cannot use MCP on this site.</p>';
            if ($st['status'] === McpAccess::APPROVED) {
                $o .= self::form('revoke', $me, '<p><label><input type="checkbox" name="delete_credential" value="1" checked> also delete my application password</label></p><button type="submit" class="button">Give up my MCP access</button>');
            }
            return $o;
        }
        if (!$on) {
            $o .= '<p><strong>MCP is off on this site.</strong> You can ask for access once an administrator turns it on.</p>';
            if ($st['status'] === McpAccess::APPROVED) {
                // Ending your own access never waits for the switch.
                $o .= '<p>You still have approved access, paused while MCP is off.</p>'
                    . ($st['connection'] !== null ? self::form('remove_connection', $me, '<button type="submit" class="button">Remove my connection</button>') : '')
                    . self::form('revoke', $me, '<p><label><input type="checkbox" name="delete_credential" value="1" checked> also delete my application password</label></p><button type="submit" class="button">Give up my MCP access</button>');
            }
            return $o;
        }
        switch ($st['status']) {
            case McpAccess::REQUESTED:
                $o .= '<p>Your request is waiting for an administrator.</p>' . self::form('withdraw', $me, '<button type="submit" class="button">Withdraw my request</button>');
                break;
            case McpAccess::APPROVED:
                $o .= '<p>An administrator approved your access.</p>';
                $c = $st['connection'];
                if ($c === null) {
                    $o .= '<p>Make your connection. It is an application password only you will see, once. Use it in your MCP tool; revoke it here any time.</p>'
                        . self::form('connect', $me, '<button type="submit" class="button button-primary">Make my connection</button>');
                } else {
                    $o .= '<p>Connection: ' . (!empty($c['missing']) ? 'its application password was deleted; remove this and make a new one.' : esc_html($c['name']) . ', made ' . esc_html(self::when((int) $c['created'])) . ', last used ' . esc_html($c['last_used'] ? self::when((int) $c['last_used']) : 'never') . '.') . '</p>'
                        . self::form('remove_connection', $me, '<button type="submit" class="button">Remove my connection</button>');
                }
                $o .= self::form('revoke', $me, '<p><label><input type="checkbox" name="delete_credential" value="1" checked> also delete my application password</label></p><button type="submit" class="button">Give up my MCP access</button>');
                break;
            default:
                if ($st['status'] === McpAccess::DENIED || $st['status'] === McpAccess::REVOKED) {
                    $o .= '<p>Your access was ' . ($st['status'] === McpAccess::DENIED ? 'denied' : 'removed') . ($st['reason'] !== '' ? ': ' . esc_html((string) $st['reason']) : '.') . '</p>';
                }
                $wait = (int) $st['ask_again_after'] > time();
                if ($wait) {
                    $o .= '<p>You can ask again after ' . esc_html(self::when((int) $st['ask_again_after'])) . '.</p>';
                }
                $o .= self::form('request', $me, '<button type="submit" class="button button-primary"' . ($wait ? ' disabled' : '') . '>Ask for MCP access</button>');
        }
        return $o;
    }

    private static function renderHistory(): string
    {
        $o = '';
        $rows = McpAccess::history(50);
        $o .= '<h2>Recent history</h2>';
        if ($rows === []) {
            $o .= '<p>Nothing yet.</p>';
            return $o;
        }
        $o .= '<div style="overflow:auto"><table class="widefat striped"><caption class="screen-reader-text">Recent MCP access events</caption><thead><tr><th scope="col">When</th><th scope="col">Event</th><th scope="col">Person</th><th scope="col">By</th><th scope="col">Detail</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $o .= '<tr><td>' . esc_html(self::when((int) $r['at'])) . '</td><td>' . esc_html(self::EVENTS[$r['event']] ?? $r['event']) . '</td><td>' . ((int) $r['subject_id'] > 0 ? esc_html(in_array($r['event'], self::POST_EVENTS, true) ? 'post #' . (int) $r['subject_id'] : self::name((int) $r['subject_id'])) : '-')
                . '</td><td>' . ((int) $r['actor_id'] > 0 ? esc_html(self::name((int) $r['actor_id'])) : '-') . '</td><td>' . esc_html((string) $r['detail']) . '</td></tr>';
        }
        $o .= '</tbody></table></div>';
        return $o;
    }
}
