<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Phase 6a slice 1: the review queue service. */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpReview;
use TimberlandAIPageBuilder\McpRuntime;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function call(string $m, string $route, array $params = []): WP_REST_Response {
    $r = new WP_REST_Request($m, '/taipb/v1' . $route);
    foreach ($params as $k => $v) { $r->set_param($k, $v); }
    return rest_do_request($r);
}
function code($r): string { return is_wp_error($r) ? $r->get_error_code() : ''; }
$GLOBALS['wp_rest_server'] = null; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$admin = get_current_user_id();
$mk = fn(string $l, string $role): int => wp_insert_user(['user_login' => $l, 'user_pass' => wp_generate_password(20), 'user_email' => $l . '@example.test', 'role' => $role]);
$para = fn(string $t): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';
$ed = $mk('rv_editor', 'editor'); $ed2 = $mk('rv_editor2', 'editor'); $sub = $mk('rv_sub', 'subscriber');
add_role('rv_limited', 'Limited', ['read' => true, 'edit_posts' => true, 'edit_pages' => true]);
$lim = $mk('rv_limited_user', 'rv_limited');
$origSettings = get_option('taipb_settings', false); $opts = (array) $origSettings;
$opts['allowed_roles'] = array_values(array_unique(array_merge((array) TimberlandAIPageBuilder\Plugin::get_settings()['allowed_roles'], ['rv_limited']))); update_option('taipb_settings', $opts);

wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
ok(McpRuntime::tablesExist(), 'the review table is installed with the other MCP tables');
wp_set_current_user($ed); McpAccess::request($ed); wp_set_current_user($admin); McpAccess::decide($ed, true, '', $admin);
wp_set_current_user($ed); $secret = McpAccess::createConnection($ed)['secret'];
add_filter('application_password_is_api_request', '__return_true');
$as = function () use ($ed, $secret) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'rv_editor', $secret); wp_set_current_user($ed); };
$as();

// Off by default.
$p0 = call('POST', '/mcp/drafts/prepare', ['title' => 'Off', 'markup' => $para('x')])->get_data();
ok(McpReview::configured() === false && McpReview::days() === 30 && code(McpReview::submit('draft', $p0['prepared_id'], $p0['token'])) === 'taipb_mcp_review_off', 'review is off by default and a submit is refused while off; the default expiry is 30 days');
wp_set_current_user($admin);
ok(McpReview::setDays(60, $admin) && McpReview::days() === 60 && !McpReview::setDays(0, $admin) && !McpReview::setDays(91, $admin) && McpReview::setDays(30, $admin), 'the expiry is configurable between 1 and 90 days');
ok(McpReview::setRequired(true, $admin) && McpReview::required(), 'an administrator can require review');
$as();

$pageCount = fn(): int => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'draft'");
$prepDraft = fn(string $title, string $text, int $page = 0, string $fp = ''): array => call('POST', '/mcp/drafts/prepare', ['title' => $title, 'markup' => $para($text), 'page_id' => $page, 'fingerprint' => $fp])->get_data();
$before = $pageCount();

// Submit a new page draft.
$d = $prepDraft('Reviewed page', 'Hello review');
$r = McpReview::submit('draft', $d['prepared_id'], 'wrong');
ok(code($r) === 'taipb_mcp_token', 'a wrong token cannot file a request');
$r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
ok(is_array($r) && $r['status'] === 'pending' && $r['operation'] === 'create-draft' && $r['summary'] === $d['summary'] && $r['diff'] === $d['diff'] && $r['can_decide'] === true, 'the request holds exactly the summary and diff the client was shown');
$rid = $r['request_id'];
$again = McpReview::submit('draft', $d['prepared_id'], $d['token']);
ok($again['request_id'] === $rid, 'filing the same prepared change again returns the same request');
ok($pageCount() === $before && code(TimberlandAIPageBuilder\McpDrafts::apply($d['prepared_id'], $d['token'])) === 'taipb_mcp_prepared_missing' && $pageCount() === $before, 'nothing was written, and a direct apply (the service, not the route) no longer has the prepared change');
ok(code(McpReview::submit('draft', wp_generate_uuid4(), 'x')) === 'taipb_mcp_prepared_missing', 'an unknown prepared id is refused');
ok(code(McpReview::submit('pattern', $d['prepared_id'], $d['token'])) === 'taipb_mcp_pattern_writes_off', 'pattern requests are refused while pattern writes are off');

// Who can see and decide.
wp_set_current_user($ed2);
$v = McpReview::get($rid, $ed2);
ok(is_array($v) && $v['can_decide'] === true && $v['requester_id'] === $ed, 'another editor sees the request and can decide it');
wp_set_current_user($sub);
ok(code(McpReview::get($rid, $sub)) === 'taipb_mcp_review_missing' && code(McpReview::decide($rid, true, '', $sub)) === 'taipb_mcp_review_missing', 'a subscriber cannot see or decide it');
ok(McpReview::listFor($sub) === [] && count(McpReview::listFor($ed2)) === 1 && McpReview::pendingFor($ed2) === 1, 'lists show only what the person may see; the badge count matches');

// Decline.
wp_set_current_user($ed2);
$dec = McpReview::decide($rid, false, '<b>Not now</b>', $ed2);
ok($dec['status'] === 'declined' && $dec['reviewer_note'] === 'Not now' && $pageCount() === $before, 'a decline writes nothing and keeps the reviewer\'s note as plain text');
ok(code(McpReview::decide($rid, true, '', $ed2)) === 'taipb_mcp_review_closed', 'a closed request cannot be decided again');
ok((string) $wpdb->get_var($wpdb->prepare('SELECT record FROM %i WHERE id = %s', McpRuntime::reviewTable(), $rid)) === '', 'the stored change is dropped once it is decided');

// Approve a new page draft, by another editor: created as the requester.
$as(); $d = $prepDraft('Approved page', 'Approved text'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
wp_set_current_user($ed2);
$done = McpReview::decide($r['request_id'], true, 'Looks good', $ed2);
ok($done['status'] === 'approved' && ($done['result']['post_id'] ?? 0) > 0 && get_post_status($done['result']['post_id']) === 'draft' && (int) get_post($done['result']['post_id'])->post_author === $ed, 'approval writes the draft, as a draft, owned by the person who asked');
ok(get_current_user_id() === $ed2, 'the reviewer is signed in as themselves again afterwards');
McpGate::forgetCredential(); wp_set_current_user($ed);
ok(code(McpGate::authorize()) === 'taipb_mcp_credential', 'the approval path leaves no way to use the requester without their connection');
ok(code(McpReview::decide($r['request_id'], true, '', $ed)) === 'taipb_mcp_review_closed', 'a second approval of the same request is refused');

// Self-approval is allowed for someone who could make the change.
$as(); $d = $prepDraft('Self approved', 'Mine'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
wp_set_current_user($ed);
$self = McpReview::decide($r['request_id'], true, '', $ed);
ok($self['status'] === 'approved', 'a person who could make the change may approve their own request');

// Stale target: the page changed between request and approval.
$as(); $pid = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Existing', 'post_content' => $para('Old'), 'post_author' => $ed]);
$fp = TimberlandAIPageBuilder\McpRestController::fingerprint(get_post($pid));
$d = $prepDraft('Existing', 'New text', $pid, $fp); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
wp_update_post(['ID' => $pid, 'post_content' => $para('Edited meanwhile')]);
wp_set_current_user($ed2); $stale = McpReview::decide($r['request_id'], true, '', $ed2);
ok($stale['status'] === 'failed' && in_array($stale['result']['error'] ?? '', ['taipb_mcp_stale', 'taipb_mcp_refused'], true) && str_contains((string) get_post($pid)->post_content, 'Edited meanwhile'), 'if the page changed meanwhile the approval fails as stale and nothing is overwritten');

// Requester loses access before approval (a third editor, so the main requester keeps theirs).
$ed3 = $mk('rv_editor3', 'editor');
wp_set_current_user($ed3); McpAccess::request($ed3); wp_set_current_user($admin); McpAccess::decide($ed3, true, '', $admin); wp_set_current_user($ed3); $secret3 = McpAccess::createConnection($ed3)['secret'];
McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'rv_editor3', $secret3); wp_set_current_user($ed3);
$d = $prepDraft('Lost access', 'x'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
ok(is_array($r) && $r['status'] === 'pending', 'a third editor files a request');
wp_set_current_user($admin); McpAccess::revoke($ed3, $admin, 'test');
$n = $pageCount();
wp_set_current_user($ed2); $lost = McpReview::decide($r['request_id'], true, '', $ed2);
ok($lost['status'] === 'failed' && ($lost['result']['error'] ?? '') === 'taipb_mcp_not_approved' && $pageCount() === $n, 'a requester whose access was removed cannot have an approved change applied');
$as();

// Expiry and withdraw.
$d = $prepDraft('Will expire', 'x'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
$wpdb->update(McpRuntime::reviewTable(), ['expires_at' => time() - 5], ['id' => $r['request_id']]);
ok(McpReview::get($r['request_id'], $ed)['status'] === 'expired' && (string) $wpdb->get_var($wpdb->prepare('SELECT record FROM %i WHERE id = %s', McpRuntime::reviewTable(), $r['request_id'])) === '', 'an unreviewed request expires and its stored change is dropped');
wp_set_current_user($ed2);
ok(code(McpReview::decide($r['request_id'], true, '', $ed2)) === 'taipb_mcp_review_closed', 'an expired request cannot be approved');
$as(); $d = $prepDraft('Withdrawn', 'x'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
ok(McpReview::withdraw($r['request_id'], $ed2)->get_error_code() === 'taipb_mcp_review_missing', 'only the requester can withdraw');
ok(McpReview::withdraw($r['request_id'], $ed)['status'] === 'withdrawn', 'the requester can withdraw');

// MCP switched off: approval does nothing.
$as(); $d = $prepDraft('MCP off', 'x'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
$nBefore = $pageCount(); wp_set_current_user($admin); McpRuntime::setEnabled(false, $admin);
wp_set_current_user($ed2); $off = McpReview::decide($r['request_id'], true, '', $ed2);
ok($off['status'] === 'failed' && ($off['result']['error'] ?? '') === 'taipb_mcp_disabled' && $pageCount() === $nBefore, 'with MCP off an approval applies nothing');
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin); $as();

// The open-request cap.
for ($i = 0; $i < McpReview::MAX_OPEN; $i++) { $d = $prepDraft('Cap ' . $i, 'c' . $i); $x = McpReview::submit('draft', $d['prepared_id'], $d['token']); if (is_wp_error($x)) { break; } }
$d = $prepDraft('Cap over', 'over');
ok(code(McpReview::submit('draft', $d['prepared_id'], $d['token'])) === 'taipb_mcp_too_many', 'a person can have only so many requests waiting');
foreach (McpReview::listFor($ed, 100) as $row) { if ($row['status'] === 'pending') { McpReview::withdraw($row['request_id'], $ed); } }

// Patterns (need their own switch).
wp_set_current_user($admin); McpRuntime::setPatternWrites(true, $admin); $as();
$prepPat = fn(array $a): array => call('POST', '/mcp/patterns/prepare', $a)->get_data();
$c = $prepPat(['kind' => 'create', 'title' => 'Reviewed snippet', 'sync' => 'unsynced', 'markup' => $para('Snippet')]);
$r = McpReview::submit('pattern', $c['prepared_id'], $c['token']);
ok($r['status'] === 'pending' && $r['operation'] === 'create' && $r['summary'] === $c['summary'], 'a pattern change is filed the same way');
$dd = $prepDraft('Kind mix', 'k');
ok(code(McpReview::submit('draft', $c['prepared_id'], $c['token'])) === 'taipb_mcp_prepared_missing' && code(McpReview::submit('pattern', $dd['prepared_id'], $dd['token'])) === 'taipb_mcp_prepared_missing', 'a pattern id filed as a page draft, or the reverse, is refused');
wp_set_current_user($ed2); $made = McpReview::decide($r['request_id'], true, '', $ed2);
$newId = (int) ($made['result']['pattern_id'] ?? 0);
ok($made['status'] === 'approved' && $newId > 0 && get_post_status($newId) === 'draft', 'approval creates the pattern as a draft');

// A shared pattern needs the impact digest to be filed.
$as(); $sid = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Shared', 'post_content' => $para('Shared v1'), 'post_author' => $admin]);
$fpS = (string) call('GET', '/mcp/patterns/item', ['source' => 'synced', 'id' => (string) $sid])->get_data()['fingerprint'];
$e = $prepPat(['kind' => 'edit', 'pattern_id' => $sid, 'fingerprint' => $fpS, 'markup' => $para('Shared v2')]);
ok(code(McpReview::submit('pattern', $e['prepared_id'], $e['token'], '')) === 'taipb_mcp_impact_ack', 'a shared pattern change cannot be filed without the impact digest');
$r = McpReview::submit('pattern', $e['prepared_id'], $e['token'], (string) $e['impact_digest']);
ok($r['status'] === 'pending' && is_array($r['impact']), 'filed with the digest, the reviewer is shown the impact');
wp_set_current_user($ed2); $ap = McpReview::decide($r['request_id'], true, '', $ed2);
ok($ap['status'] === 'approved' && str_contains((string) get_post($sid)->post_content, 'Shared v2') && ($ap['result']['restore_revision_id'] ?? 0) > 0, 'approval changes the shared pattern and names the revision that undoes it');

// A reviewer who could not make the change themselves cannot decide it.
$as(); $fpS = (string) call('GET', '/mcp/patterns/item', ['source' => 'synced', 'id' => (string) $sid])->get_data()['fingerprint'];
$e = $prepPat(['kind' => 'edit', 'pattern_id' => $sid, 'fingerprint' => $fpS, 'markup' => $para('Shared v3')]);
$r = McpReview::submit('pattern', $e['prepared_id'], $e['token'], (string) $e['impact_digest']);
wp_set_current_user($lim);
ok(code(McpReview::decide($r['request_id'], true, '', $lim)) === 'taipb_mcp_review_missing' && code(McpReview::get($r['request_id'], $lim)) === 'taipb_mcp_review_missing', 'a limited account that cannot edit another person\'s pattern cannot see or decide that request');
wp_set_current_user($ed2); McpReview::decide($r['request_id'], false, '', $ed2);


// ---- Review 54 follow-ups ----
$as();
// Retry: a rate limit writes nothing, so the request goes back to waiting and can still be withdrawn or declined; a later approval succeeds.
$d = $prepDraft('Retry me', 'retry'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']); $n = $pageCount();
$limit = fn() => 0; add_filter('taipb_mcp_draft_hourly_limit', $limit);
wp_set_current_user($ed2); $try = McpReview::decide($r['request_id'], true, '', $ed2);
ok($try['status'] === 'pending' && $try['can_decide'] === true && $pageCount() === $n, 'a rate-limited approval writes nothing and leaves the request waiting');
remove_filter('taipb_mcp_draft_hourly_limit', $limit);
$ok2 = McpReview::decide($r['request_id'], true, '', $ed2);
ok($ok2['status'] === 'approved' && $pageCount() === $n + 1, 'a later approval succeeds');
// An uncertain request (the write may have happened) cannot be withdrawn, declined or expire, and can be approved again.
$as(); $d = $prepDraft('Unsure', 'u'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
$wpdb->update(McpRuntime::reviewTable(), ['status' => 'uncertain'], ['id' => $r['request_id']]);
ok(code(McpReview::withdraw($r['request_id'], $ed)) === 'taipb_mcp_review_closed', 'an uncertain request cannot be withdrawn');
wp_set_current_user($ed2);
ok(code(McpReview::decide($r['request_id'], false, '', $ed2)) === 'taipb_mcp_review_closed', 'nor declined');
$wpdb->update(McpRuntime::reviewTable(), ['expires_at' => time() - 5], ['id' => $r['request_id']]); McpReview::expireDue();
ok(McpReview::get($r['request_id'], $ed2)['status'] === 'uncertain' && McpReview::get($r['request_id'], $ed2)['can_decide'] === true, 'nor does it expire while the outcome is unknown');
$un = McpReview::decide($r['request_id'], true, '', $ed2);
ok($un['status'] === 'approved', 'it can still be approved');
// A claim swept as interrupted must not come back to life as uncertain with no stored change.
$as(); $d = $prepDraft('Swept', 'sw'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
$sweep = function () use ($wpdb, $r) { $wpdb->update(McpRuntime::reviewTable(), ['status' => 'failed', 'record' => ''], ['id' => $r['request_id']]); return 0; };
add_filter('taipb_mcp_draft_hourly_limit', $sweep); // runs inside the apply, after the claim: simulates the sweep closing the row mid-way
wp_set_current_user($ed2); $sw = McpReview::decide($r['request_id'], true, '', $ed2);
remove_filter('taipb_mcp_draft_hourly_limit', $sweep);
ok(McpReview::get($r['request_id'], $ed)['status'] === 'failed', 'a request closed meanwhile is not reopened by a late retryable result');

// A record prepared without review fields is refused.
$as(); $d = $prepDraft('Old style', 'os'); $rec = TimberlandAIPageBuilder\McpPrepared::get($ed, $d['prepared_id']); unset($rec['summary'], $rec['operation']); TimberlandAIPageBuilder\McpPrepared::put($ed, $d['prepared_id'], $rec);
ok(code(McpReview::submit('draft', $d['prepared_id'], $d['token'])) === 'taipb_mcp_prepared_missing', 'a change prepared before review existed cannot be filed');

// An exception while applying is contained: the request fails, the reviewer is restored and the review flag is cleared.
$as(); $d = $prepDraft('Boom', 'boom'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
$boom = function () { throw new RuntimeException('boom'); }; add_filter('taipb_mcp_draft_hourly_limit', $boom);
wp_set_current_user($ed2); $b = McpReview::decide($r['request_id'], true, '', $ed2);
remove_filter('taipb_mcp_draft_hourly_limit', $boom);
ok($b['status'] === 'failed' && get_current_user_id() === $ed2, 'an exception fails the request and restores the reviewer');
McpGate::forgetCredential(); wp_set_current_user($ed);
ok(code(McpGate::authorize()) === 'taipb_mcp_credential', 'and the review bypass is cleared afterwards');

// An approval that never finished is closed as unknown.
$as(); $d = $prepDraft('Stuck', 's'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
$wpdb->update(McpRuntime::reviewTable(), ['status' => 'approving', 'decided_at' => time() - 1200], ['id' => $r['request_id']]);
ok(McpReview::get($r['request_id'], $ed)['status'] === 'failed' && (McpReview::get($r['request_id'], $ed)['result']['error'] ?? '') === 'taipb_review_interrupted', 'a claimed approval that never finished is closed as interrupted');

// Withdrawn requests cannot be approved; an unreadable stored change fails cleanly; the size cap; a wrong impact digest.
$as(); $d = $prepDraft('Gone', 'g'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
$wpdb->update(McpRuntime::reviewTable(), ['record' => 'not serialized'], ['id' => $r['request_id']]);
wp_set_current_user($ed2); $g = McpReview::decide($r['request_id'], true, '', $ed2);
ok($g['status'] === 'failed' && ($g['result']['error'] ?? '') === 'taipb_mcp_review_gone', 'an unreadable stored change fails cleanly');
$as(); $d = $prepDraft('Withdraw then approve', 'w'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']); McpReview::withdraw($r['request_id'], $ed);
wp_set_current_user($ed2);
ok(code(McpReview::decide($r['request_id'], true, '', $ed2)) === 'taipb_mcp_review_closed', 'a withdrawn request cannot be approved');
$as(); $d = $prepDraft('Big', 'b'); $rec = TimberlandAIPageBuilder\McpPrepared::get($ed, $d['prepared_id']); $rec['pad'] = str_repeat('x', McpReview::MAX_RECORD); TimberlandAIPageBuilder\McpPrepared::put($ed, $d['prepared_id'], $rec);
ok(code(McpReview::submit('draft', $d['prepared_id'], $d['token'])) === 'taipb_mcp_too_large', 'an oversized change cannot be put in the queue');
$fpS = (string) call('GET', '/mcp/patterns/item', ['source' => 'synced', 'id' => (string) $sid])->get_data()['fingerprint'];
$e = $prepPat(['kind' => 'edit', 'pattern_id' => $sid, 'fingerprint' => $fpS, 'markup' => $para('Shared v4')]);
ok(code(McpReview::submit('pattern', $e['prepared_id'], $e['token'], 'wrong-digest')) === 'taipb_mcp_impact_ack', 'a wrong impact digest cannot file a shared pattern change');

// A reviewer who cannot edit another person's page cannot see or decide an update to it.
$as(); $pg = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Owned by editor', 'post_content' => $para('Old'), 'post_author' => $ed]);
$d = $prepDraft('Owned by editor', 'Changed', $pg, TimberlandAIPageBuilder\McpRestController::fingerprint(get_post($pg))); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']);
wp_set_current_user($lim);
ok(code(McpReview::decide($r['request_id'], true, '', $lim)) === 'taipb_mcp_review_missing', 'a limited account cannot decide an update to a page it cannot edit');
$wpdb->update(McpRuntime::reviewTable(), ['op' => 'create-draft'], ['id' => $r['request_id']]);
ok(code(McpReview::decide($r['request_id'], true, '', $lim)) === 'taipb_mcp_review_missing', 'even a row whose stored operation says create is judged by its target');
wp_set_current_user($ed2); McpReview::decide($r['request_id'], false, '', $ed2);

// A deleted application password ends the connection even though the access row still names it.
$as3 = function () use ($ed3, $secret3) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'rv_editor3', $secret3); wp_set_current_user($ed3); };
$ed4 = $mk('rv_editor4', 'editor');
wp_set_current_user($ed4); McpAccess::request($ed4); wp_set_current_user($admin); McpAccess::decide($ed4, true, '', $admin); wp_set_current_user($ed4); $secret4 = McpAccess::createConnection($ed4)['secret'];
McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, 'rv_editor4', $secret4); wp_set_current_user($ed4);
$d = $prepDraft('Deleted password', 'd'); $r = McpReview::submit('draft', $d['prepared_id'], $d['token']); $n = $pageCount();
foreach (WP_Application_Passwords::get_user_application_passwords($ed4) as $item) { WP_Application_Passwords::delete_application_password($ed4, $item['uuid']); }
wp_set_current_user($ed2); $dp = McpReview::decide($r['request_id'], true, '', $ed2);
ok($dp['status'] === 'failed' && ($dp['result']['error'] ?? '') === 'taipb_mcp_credential' && $pageCount() === $n, 'a deleted application password stops an approved change from being applied');

// Retention and the list are not crowded out by newer closed requests.
$as(); $d = $prepDraft('Old pending', 'o'); $oldPending = McpReview::submit('draft', $d['prepared_id'], $d['token']);
$wpdb->update(McpRuntime::reviewTable(), ['created_at' => time() - 100000], ['id' => $oldPending['request_id']]);
for ($i = 0; $i < 320; $i++) { $wpdb->insert(McpRuntime::reviewTable(), ['id' => wp_generate_uuid4(), 'requester_id' => $ed, 'kind' => 'draft', 'op' => 'create-draft', 'target_id' => 0, 'prepared_id' => wp_generate_uuid4(), 'status' => 'declined', 'detail' => '{}', 'record' => '', 'result' => '', 'created_at' => time() - $i, 'expires_at' => time() + 100]); }
ok(in_array($oldPending['request_id'], array_column(McpReview::listFor($ed2, 500), 'request_id'), true) && McpReview::pendingFor($ed2) >= 1, 'an old open request is still listed when hundreds of newer closed ones exist');
$wpdb->update(McpRuntime::reviewTable(), ['created_at' => time() - 200 * DAY_IN_SECONDS], ['status' => 'declined']); McpReview::expireDue();
ok((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status = 'declined' AND created_at < %d", McpRuntime::reviewTable(), time() - 180 * DAY_IN_SECONDS)) === 0, 'closed requests are removed after the retention period');

// WordPress's own split: a role that can edit pages but not other people's sees and decides only its own requests.
$as(); $d = $prepDraft('Others only', 'x'); $other = McpReview::submit('draft', $d['prepared_id'], $d['token']);
ok(!in_array($other['request_id'], array_column(McpReview::listFor($lim, 500), 'request_id'), true) && code(McpReview::get($other['request_id'], $lim)) === 'taipb_mcp_review_missing', 'a role without the edit-others right cannot see someone else\'s request');
ok(code(McpReview::decide($other['request_id'], true, '', $lim)) === 'taipb_mcp_review_missing', 'and cannot decide it');
ok(in_array($other['request_id'], array_column(McpReview::listFor($ed2, 500), 'request_id'), true), 'an editor still sees it');
McpReview::decide($other['request_id'], false, '', $ed2);

// ...but handles its own: it sees, can decide and counts its own open request.
$ownId = wp_generate_uuid4();
$wpdb->insert(McpRuntime::reviewTable(), ['id' => $ownId, 'requester_id' => $lim, 'kind' => 'draft', 'op' => 'create-draft', 'target_id' => 0, 'prepared_id' => wp_generate_uuid4(), 'status' => 'pending', 'detail' => '{}', 'record' => '', 'result' => '', 'created_at' => time(), 'expires_at' => time() + 1000]);
$mineRow = array_values(array_filter(McpReview::listFor($lim, 500), fn($x) => $x['request_id'] === $ownId));
ok(count($mineRow) === 1 && $mineRow[0]['can_decide'] === true && is_array(McpReview::get($ownId, $lim)), 'a role without the edit-others right sees and may decide its own request');
$as(); $d = $prepDraft('Not theirs', 'y'); $notTheirs = McpReview::submit('draft', $d['prepared_id'], $d['token']);
ok(McpReview::pendingFor($lim) === 1, 'and the count holds only its own open request, not someone else\'s');
McpReview::decide($notTheirs['request_id'], false, '', $ed2); $wpdb->delete(McpRuntime::reviewTable(), ['id' => $ownId]);

// Audit.
$ev = $wpdb->get_col("SELECT event FROM " . McpRuntime::auditTable() . " WHERE event LIKE 'review_%'");
ok(count(array_diff(['review_on', 'review_requested', 'review_approved', 'review_declined', 'review_failed', 'review_withdrawn'], $ev)) === 0, 'review events are audited');
ok(!str_contains(implode(' ', $wpdb->get_col("SELECT detail FROM " . McpRuntime::auditTable() . " WHERE event LIKE 'review_%'")), 'Shared v'), 'the audit holds ids only, never content');

wp_set_current_user($admin); remove_role('rv_limited'); $origSettings === false ? delete_option('taipb_settings') : update_option('taipb_settings', $origSettings);
echo "ALL OK\n";
