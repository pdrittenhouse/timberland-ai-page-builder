<?php
/** Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0). Saved-pattern writes (service level). */

use TimberlandAIPageBuilder\McpAccess;
use TimberlandAIPageBuilder\McpGate;
use TimberlandAIPageBuilder\McpPrepared;
use TimberlandAIPageBuilder\McpRuntime;
use TimberlandAIPageBuilder\PatternWriter as W;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function code($r): string { return is_wp_error($r) ? $r->get_error_code() : 'ok'; }
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$admin = get_current_user_id();
$mk = fn(string $l, string $role): int => wp_insert_user(['user_login' => $l, 'user_pass' => wp_generate_password(20), 'user_email' => $l . '@example.test', 'role' => $role]);
$para = fn(string $t): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';
$ed = $mk('mcpp_editor', 'editor');
add_role('mcpp_limited', 'Limited', ['read' => true, 'edit_pages' => true, 'edit_posts' => true, 'publish_posts' => true, 'upload_files' => true]);
$lim = $mk('mcpp_limited_user', 'mcpp_limited');
$origSettings = get_option('taipb_settings', false); $opts = (array) $origSettings;
$opts['allowed_roles'] = array_values(array_unique(array_merge((array) TimberlandAIPageBuilder\Plugin::get_settings()['allowed_roles'], ['mcpp_limited']))); update_option('taipb_settings', $opts);
wp_set_current_user($admin); McpRuntime::setEnabled(true, $admin);
$secrets = [];
foreach ([[$ed, 'mcpp_editor'], [$lim, 'mcpp_limited_user']] as [$uid, $login]) {
    wp_set_current_user($uid); McpAccess::request($uid); wp_set_current_user($admin); McpAccess::decide($uid, true, '', $admin);
    wp_set_current_user($uid); $secrets[$uid] = McpAccess::createConnection($uid)['secret'];
}
add_filter('application_password_is_api_request', '__return_true');
$as = function (int $uid, string $login) use ($secrets) { McpGate::forgetCredential(); wp_set_current_user(0); wp_authenticate_application_password(null, $login, $secrets[$uid]); wp_set_current_user($uid); };
$as($ed, 'mcpp_editor');
$term = wp_insert_term('Hero sections', 'wp_pattern_category', ['slug' => 'hero-sections']);

// 1. Off by default.
ok(McpRuntime::patternWritesEnabled() === false, 'pattern writes are off by default');
ok(code(W::prepareCreate(['title' => 'X', 'sync' => 'synced', 'markup' => $para('x')])) === 'taipb_mcp_pattern_writes_off', 'every pattern write is refused while the switch is off');
ok(McpRuntime::setPatternWrites(true, $ed) === true && McpRuntime::patternWritesEnabled() === true, 'the switch is a function of the option (callers check manage_options)');
ok(in_array('pattern_writes_on', array_column(McpAccess::history(5), 'event'), true), 'turning it on is audited');

// 2. Create: the client must say synced or unsynced; validation; categories; nothing written until apply.
$countBlocks = fn(): int => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'wp_block'");
$b0 = $countBlocks();
ok(code(W::prepareCreate(['title' => 'X', 'markup' => $para('x')])) === 'taipb_mcp_pattern_sync', 'a client that does not say synced or unsynced is asked, not guessed for');
ok(code(W::prepareCreate(['title' => 'X', 'sync' => 'maybe', 'markup' => $para('x')])) === 'taipb_mcp_pattern_sync', 'an unknown sync value is refused too');
$bad = W::prepareCreate(['title' => 'X', 'sync' => 'synced', 'markup' => '<!-- wp:nope/none /-->']);
ok(code($bad) === 'taipb_mcp_invalid' && !empty($bad->get_error_data()['errors']), 'invalid markup is refused with reasons');
ok(code(W::prepareCreate(['title' => 'X', 'sync' => 'synced', 'markup' => $para('x'), 'categories' => ['no-such-cat']])) === 'taipb_mcp_input', 'unknown categories are refused (none are created)');
ok(code(W::prepareCreate(['title' => '', 'sync' => 'synced', 'markup' => $para('x')])) === 'taipb_mcp_input', 'an empty title is refused');
$p = W::prepareCreate(['title' => 'Hero A', 'sync' => 'synced', 'markup' => $para('Hero text'), 'categories' => ['hero-sections'], 'usage_notes' => '<b>Use at the top</b>']);
ok(!is_wp_error($p) && $p['sync'] === 'synced' && str_contains($p['summary'], 'SYNCED') && str_contains($p['summary'], 'DRAFT') && $countBlocks() === $b0, 'prepare says what it will make and writes nothing');
ok(code(W::apply($p['prepared_id'], 'wrong')) === 'taipb_mcp_token' && $countBlocks() === $b0, 'a wrong token creates nothing');
$a = W::apply($p['prepared_id'], $p['token']);
$pat = get_post($a['pattern_id'] ?? 0);
ok(!is_wp_error($a) && $pat && $pat->post_type === 'wp_block' && $pat->post_status === 'draft' && $a['available'] === false && (int) $pat->post_author === $ed, 'apply makes a DRAFT saved pattern owned by the person');
ok(get_post_meta($pat->ID, 'wp_pattern_sync_status', true) === '' && get_post_meta($pat->ID, 'taipb_usage_notes', true) === 'Use at the top' && wp_get_object_terms($pat->ID, 'wp_pattern_category', ['fields' => 'slugs']) === ['hero-sections'], 'synced (no sync meta), notes stripped of tags, category set');
$again = W::apply($p['prepared_id'], $p['token']);
ok(!is_wp_error($again) && $again['replayed'] === true && $again['pattern_id'] === $a['pattern_id'] && $countBlocks() === $b0 + 1, 'applying twice returns the same pattern and makes no second one');
$u = W::prepareCreate(['title' => 'Card B', 'sync' => 'unsynced', 'markup' => $para('Card text')]);
$ua = W::apply($u['prepared_id'], $u['token']);
ok(get_post_meta($ua['pattern_id'], 'wp_pattern_sync_status', true) === 'unsynced' && $ua['sync'] === 'unsynced', 'an unsynced pattern is marked unsynced');
$log = implode(' ', array_map(fn($r) => $r['event'] . ' ' . $r['detail'], McpAccess::history(30, $ed)));
ok(str_contains($log, 'pattern_prepared') && str_contains($log, 'pattern_created') && !str_contains($log, 'Hero text'), 'prepare and create are audited without pattern content');

// 3. Drafts are not "available" until made so, as its own step.
$fp = W::fingerprint(get_post($a['pattern_id']));
ok(code(W::prepareAvailable(['pattern_id' => $a['pattern_id'], 'fingerprint' => 'beef'])) === 'taipb_mcp_stale', 'making available needs the current fingerprint');
$av = W::prepareAvailable(['pattern_id' => $a['pattern_id'], 'fingerprint' => $fp]);
ok(!is_wp_error($av) && str_contains($av['summary'], 'appear in the inserter'), 'making a pattern available says what that means');
ok($av['shared_change'] === true && !empty($av['impact_digest']) && code(W::apply($av['prepared_id'], $av['token'])) === 'taipb_mcp_impact_ack', 'making a SYNCED pattern available is a shared change too: it needs the impact digest');
$ava = W::apply($av['prepared_id'], $av['token'], $av['impact_digest']);
ok(!is_wp_error($ava) && get_post($a['pattern_id'])->post_status === 'publish' && $ava['available'] === true, 'apply makes it available (published)');
ok(code(W::prepareAvailable(['pattern_id' => $a['pattern_id'], 'fingerprint' => W::fingerprint(get_post($a['pattern_id']))])) === 'taipb_mcp_pattern_state', 'a published pattern cannot be "made available" again');
$ub = W::prepareAvailable(['pattern_id' => $ua['pattern_id'], 'fingerprint' => $ua['fingerprint']]); W::apply($ub['prepared_id'], $ub['token']);

// 4. Edit a SYNCED definition used by two pages: impact, acknowledgement, revision of the old state.
$sid = (int) $a['pattern_id'];
$ref = '<!-- wp:block {"ref":' . $sid . '} /-->';
$pg1 = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Uses A', 'post_content' => $ref, 'post_author' => $admin]);
$pg2 = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Also A', 'post_content' => $para('x') . $ref, 'post_author' => $admin]);
$fp = W::fingerprint(get_post($sid));
$e = W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => $para('Hero text v2')]);
ok(!is_wp_error($e) && $e['shared_change'] === true && $e['impact']['known_uses'] === 2 && str_contains($e['summary'], 'SHARED') && !empty($e['impact']['not_scanned']) && $e['impact_digest'] !== '', 'a shared edit shows its impact, a lower bound with what was not scanned');
ok(code(W::apply($e['prepared_id'], $e['token'])) === 'taipb_mcp_impact_ack', 'applying a shared edit without the impact digest is refused');
ok(code(W::apply($e['prepared_id'], $e['token'], 'nope')) === 'taipb_mcp_impact_ack' && get_post($sid)->post_content === $para('Hero text'), 'a wrong impact digest is refused and nothing changed');
$ea = W::apply($e['prepared_id'], $e['token'], $e['impact_digest']);
ok(!is_wp_error($ea) && get_post($sid)->post_content === $para('Hero text v2') && $ea['restore_revision_id'] > 0, 'with the impact digest the shared pattern is changed and a restore revision is named');
$old = get_post($ea['restore_revision_id']);
ok($old && $old->post_type === 'revision' && (int) $old->post_parent === $sid && $old->post_content === $para('Hero text'), 'that revision holds the state that was replaced (WordPress alone would not have kept it)');
ok(get_post($pg1)->post_content === $ref && get_post($pg2)->post_content === $para('x') . $ref, 'the pages still hold a reference, untouched');

// 5. Stale and moving impact.
ok(code(W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => $para('x')])) === 'taipb_mcp_stale', 'an old fingerprint is refused');
$fp = W::fingerprint(get_post($sid));
$e2 = W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => $para('Hero text v3')]);
wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'New user of A', 'post_content' => $ref, 'post_author' => $admin]);
ok(code(W::apply($e2['prepared_id'], $e2['token'], $e2['impact_digest'])) === 'taipb_mcp_impact_changed' && get_post($sid)->post_content === $para('Hero text v2'), 'if where it is used changes before apply, it is refused');
$fp = W::fingerprint(get_post($sid));
$e3 = W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => $para('Hero text v3')]);
wp_update_post(['ID' => $sid, 'post_content' => $para('edited elsewhere')]);
ok(code(W::apply($e3['prepared_id'], $e3['token'], $e3['impact_digest'])) === 'taipb_mcp_stale' && get_post($sid)->post_content === $para('edited elsewhere'), 'a pattern changed after prepare is refused and left as it was');
ok(code(W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => W::fingerprint(get_post($sid))])) === 'taipb_mcp_pattern_nochange', 'a change that changes nothing is refused');

// 6. Restore.
$cur = W::fingerprint(get_post($sid));
$r = W::prepareRestore(['pattern_id' => $sid, 'revision_id' => $ea['restore_revision_id'], 'fingerprint' => $cur]);
ok(!is_wp_error($r) && str_contains($r['summary'], 'back to an earlier revision') && $r['shared_change'] === true, 'a restore says it is a shared change too');
$ra = W::apply($r['prepared_id'], $r['token'], $r['impact_digest']);
ok(!is_wp_error($ra) && get_post($sid)->post_content === $para('Hero text'), 'restore puts the earlier state back');
ok(code(W::prepareRestore(['pattern_id' => $sid, 'revision_id' => $pg1, 'fingerprint' => W::fingerprint(get_post($sid))])) === 'taipb_mcp_revision_missing', 'a revision that is not this pattern\'s is refused');

// 7. Unsynced edit: no shared impact, no acknowledgement needed.
$uid2 = (int) $ua['pattern_id'];
$ue = W::prepareEdit(['pattern_id' => $uid2, 'fingerprint' => W::fingerprint(get_post($uid2)), 'title' => 'Card B2']);
ok(!is_wp_error($ue) && $ue['shared_change'] === false && !isset($ue['impact_digest']) && str_contains($ue['impact']['note'], 'keep their own copy'), 'an unsynced edit says pages keep their own copy');
$uea = W::apply($ue['prepared_id'], $ue['token']);
ok(!is_wp_error($uea) && get_post($uid2)->post_title === 'Card B2' && $uea['restore_revision_id'] > 0, 'it applies without an impact acknowledgement and keeps a revision');

// 8. Overrides, self reference, cycles.
$fp = W::fingerprint(get_post($sid));
ok(code(W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => '<!-- wp:block {"ref":' . $sid . '} /-->'])) === 'taipb_mcp_invalid', 'a pattern cannot contain itself');
$other = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Wraps A', 'post_content' => $ref, 'post_author' => $admin]);
ok(code(W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => '<!-- wp:block {"ref":' . $other . '} /-->'])) === 'taipb_mcp_invalid', 'nor through another shared pattern (a loop)');
$ov = W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => '<!-- wp:block {"ref":' . $other . ',"content":{"x":{"values":{"content":"y"}}}} /-->']);
ok(code($ov) === 'taipb_mcp_invalid' && str_contains(implode(' ', $ov->get_error_data()['errors']), 'overrides'), 'overrides are reported as unsupported and refused');
$bind = W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => '<!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"core/post-meta","args":{"key":"x"}}}}} --><p>x</p><!-- /wp:paragraph -->']);
ok(code($bind) === 'taipb_mcp_invalid', 'bindings are refused (left unchanged)');

// 9. Revisions off: fail closed.
add_filter('wp_revisions_to_keep', '__return_zero');
ok(code(W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => $para('x2')])) === 'taipb_mcp_pattern_no_revisions', 'with revisions off a definition edit is refused (it could not be undone)');
remove_filter('wp_revisions_to_keep', '__return_zero');

// 9b. Limits, kept revision, notes, autosaves, publish right at apply, referenced patterns changing under a prepared change.
add_filter('wp_revisions_to_keep', fn() => 1);
ok(code(W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => $fp, 'markup' => $para('x3')])) === 'taipb_mcp_pattern_no_revisions', 'a revision limit of 1 is refused: WordPress would prune the kept state in the same write');
remove_all_filters('wp_revisions_to_keep');
$bs = W::prepareEdit(['pattern_id' => $uid2, 'fingerprint' => W::fingerprint(get_post($uid2)), 'usage_notes' => 'Use C:\\path and "quotes"']);
$bsa = W::apply($bs['prepared_id'], $bs['token']);
ok(!is_wp_error($bsa) && get_post_meta($uid2, 'taipb_usage_notes', true) === 'Use C:\\path and "quotes"', 'usage notes keep their backslashes');
ok(str_contains($bs['summary'], 'categories and usage notes are not kept'), 'the summary is honest that revisions do not hold categories or notes');
$auto = wp_insert_post(['post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $uid2, 'post_name' => $uid2 . '-autosave-v1', 'post_title' => 'x', 'post_content' => $para('someone\'s unsaved work')]);
ok(code(W::prepareRestore(['pattern_id' => $uid2, 'revision_id' => $auto, 'fingerprint' => W::fingerprint(get_post($uid2))])) === 'taipb_mcp_revision_missing', 'an autosave is never restored');
$x = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Loop X', 'post_content' => $para('x'), 'post_author' => $admin]);
$y = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Loop Y', 'post_content' => $para('y'), 'post_author' => $admin]);
$px = W::prepareEdit(['pattern_id' => $x, 'fingerprint' => W::fingerprint(get_post($x)), 'markup' => '<!-- wp:block {"ref":' . $y . '} /-->']);
$py = W::prepareEdit(['pattern_id' => $y, 'fingerprint' => W::fingerprint(get_post($y)), 'markup' => '<!-- wp:block {"ref":' . $x . '} /-->']);
$okx = W::apply($px['prepared_id'], $px['token'], (string) ($px['impact_digest'] ?? ''));
$oky = W::apply($py['prepared_id'], $py['token'], (string) ($py['impact_digest'] ?? ''));
ok(!is_wp_error($okx) && in_array(code($oky), ['taipb_mcp_stale', 'taipb_mcp_impact_changed'], true) && !str_contains(get_post($y)->post_content, 'wp:block'), 'two patterns prepared to contain each other cannot both be applied');
// The markup check itself runs again under the transaction: a referenced pattern unpublished after prepare is caught.
$z = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Ref target', 'post_content' => $para('z'), 'post_author' => $admin]);
$w = wp_insert_post(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => 'Uses target', 'post_content' => $para('w'), 'post_author' => $admin, 'meta_input' => ['wp_pattern_sync_status' => 'unsynced']]);
$pw = W::prepareEdit(['pattern_id' => $w, 'fingerprint' => W::fingerprint(get_post($w)), 'markup' => '<!-- wp:block {"ref":' . $z . '} /-->']);
wp_update_post(['ID' => $z, 'post_status' => 'draft']);
ok(code(W::apply($pw['prepared_id'], $pw['token'])) === 'taipb_mcp_stale' && get_post($w)->post_content === $para('w'), 'a pattern it refers to unpublished after prepare is caught at apply, and nothing is written');
$dr = W::prepareCreate(['title' => 'To publish', 'sync' => 'unsynced', 'markup' => $para('pub')]); $dra = W::apply($dr['prepared_id'], $dr['token']); $a2 = (int) $dra['pattern_id'];
$pa = W::prepareAvailable(['pattern_id' => $a2, 'fingerprint' => W::fingerprint(get_post($a2))]);
add_filter('user_has_cap', function ($caps) { $caps['publish_posts'] = false; return $caps; });
ok(code(W::apply($pa['prepared_id'], $pa['token'], (string) ($pa['impact_digest'] ?? ''))) === 'taipb_mcp_pattern_forbidden' && get_post($a2)->post_status === 'draft', 'a publish right removed after prepare is honoured at apply');
remove_all_filters('user_has_cap');

// 10. Duplicate (saved and code-registered).
register_block_pattern('mcpp/registered', ['title' => 'Registered one', 'content' => $para('From code'), 'categories' => ['featured']]);
$d = W::prepareDuplicate(['source' => 'registered', 'id' => 'mcpp/registered', 'sync' => 'unsynced']);
ok(!is_wp_error($d) && str_contains($d['summary'], 'code-registered pattern mcpp/registered') && $d['title'] === 'Registered one (copy)' && str_contains(implode(' ', $d['warnings']), 'featured') && $d['categories'] === [], 'a code-registered pattern can be duplicated into a saved one; registered categories that are not saved-pattern categories are left out, and the answer says so');
$da = W::apply($d['prepared_id'], $d['token']);
ok(get_post($da['pattern_id'])->post_content === $para('From code') && get_post($da['pattern_id'])->post_status === 'draft' && get_post_meta($da['pattern_id'], 'wp_pattern_sync_status', true) === 'unsynced', 'the copy is an independent saved draft');
ok(code(W::prepareEdit(['pattern_id' => 0, 'fingerprint' => 'x', 'markup' => $para('z')])) === 'taipb_mcp_pattern_missing', 'a code-registered pattern has no saved definition to edit');
ok(code(W::prepareDuplicate(['source' => 'registered', 'id' => 'mcpp/none', 'sync' => 'synced'])) === 'taipb_mcp_pattern_missing' && code(W::prepareDuplicate(['source' => 'registered', 'id' => 'mcpp/registered'])) === 'taipb_mcp_pattern_sync', 'duplicating a missing pattern, or without saying synced/unsynced, is refused');

// 11. From a page section.
$sec = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Sections', 'post_content' => $para('one') . $para('two') . $para('three'), 'post_author' => $ed]);
$pfp = TimberlandAIPageBuilder\McpRestController::fingerprint(get_post($sec));
ok(code(W::prepareCreate(['title' => 'S', 'sync' => 'unsynced', 'source_page_id' => $sec, 'block_indexes' => [0], 'fingerprint' => 'old'])) === 'taipb_mcp_stale', 'a section is taken only from the page as it is now');
ok(code(W::prepareCreate(['title' => 'S', 'sync' => 'unsynced', 'source_page_id' => $sec, 'block_indexes' => [7], 'fingerprint' => $pfp])) === 'taipb_mcp_input', 'a block position that does not exist is refused');
$sp = W::prepareCreate(['title' => 'Two and three', 'sync' => 'unsynced', 'source_page_id' => $sec, 'block_indexes' => [1, 2], 'fingerprint' => $pfp]);
$spa = W::apply($sp['prepared_id'], $sp['token']);
ok(!is_wp_error($spa) && str_contains(get_post($spa['pattern_id'])->post_content, 'two') && str_contains(get_post($spa['pattern_id'])->post_content, 'three') && !str_contains(get_post($spa['pattern_id'])->post_content, 'one'), 'a section of a page becomes a pattern');
ok(get_post($sec)->post_content === $para('one') . $para('two') . $para('three'), 'and the page is not changed');

// 12. Detach, built by the server.
$page = $ref . $para('after') . '<!-- wp:group --><div class="wp-block-group">' . $ref . '</div><!-- /wp:group -->';
$dt = W::detach($page, $sid);
ok(!is_wp_error($dt) && $dt['replaced'] === 2 && !str_contains($dt['markup'], 'wp:block') && substr_count($dt['markup'], 'Hero text') === 2, 'detach replaces every use (nested too) with the pattern\'s own blocks');
ok(code(W::detach('<!-- wp:block {"ref":' . $sid . ',"content":{"a":1}} /-->', $sid)) === 'taipb_mcp_pattern_overrides', 'a use with overrides is not detached (values would be lost)');
ok(code(W::detach($para('x'), $sid)) === 'taipb_mcp_pattern_not_used' && code(W::detach($ref, $uid2)) === 'taipb_mcp_pattern_unsynced', 'a page that does not use it, or an unsynced pattern, is refused');

// 13. WordPress's own rule: a limited role edits only its own patterns.
$as($lim, 'mcpp_limited_user');
ok(code(W::prepareEdit(['pattern_id' => $sid, 'fingerprint' => W::fingerprint(get_post($sid)), 'markup' => $para('hack')])) === 'taipb_mcp_pattern_missing', 'someone who may not edit another person\'s pattern is told it is missing');
$lp = W::prepareCreate(['title' => 'Mine', 'sync' => 'unsynced', 'markup' => $para('mine')]); $lpa = W::apply($lp['prepared_id'], $lp['token']);
$le = W::prepareEdit(['pattern_id' => $lpa['pattern_id'], 'fingerprint' => $lpa['fingerprint'], 'title' => 'Mine 2']);
ok(!is_wp_error($lpa) && !is_wp_error($le) && !is_wp_error(W::apply($le['prepared_id'], $le['token'])), 'but they can create and change their own');
$as($ed, 'mcpp_editor');
ok(code(W::apply($le['prepared_id'], $le['token'])) === 'taipb_mcp_prepared_missing', 'one person cannot apply another\'s prepared change');

// 14. Waiting list, approval re-check, switch off mid-way.
foreach (range(1, McpPrepared::MAX_PENDING) as $i) { W::prepareCreate(['title' => 'P' . $i, 'sync' => 'unsynced', 'markup' => $para('p' . $i)]); }
ok(code(W::prepareCreate(['title' => 'Too many', 'sync' => 'unsynced', 'markup' => $para('z')])) === 'taipb_mcp_too_many', 'the waiting list is capped');
delete_transient('taipb_mcp_prepx_' . $ed);
$late = W::prepareCreate(['title' => 'Late', 'sync' => 'unsynced', 'markup' => $para('late')]);
McpRuntime::setPatternWrites(false, $admin);
ok(code(W::apply($late['prepared_id'], $late['token'])) === 'taipb_mcp_pattern_writes_off', 'switching pattern writes off stops a change that was already prepared');
McpRuntime::setPatternWrites(true, $admin);
wp_set_current_user($admin); McpAccess::revoke($ed, $admin, true, '');
wp_set_current_user($ed); McpGate::forgetCredential();
ok(in_array(code(W::apply($late['prepared_id'], $late['token'])), ['taipb_mcp_not_approved', 'taipb_mcp_credential', 'taipb_mcp_auth'], true), 'a person whose access was removed cannot apply a prepared change');

// Cleanup.
wp_set_current_user($admin);
foreach (get_posts(['post_type' => ['wp_block', 'page'], 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids']) as $pid) { if (in_array($pid, [2, 3], true)) { continue; } wp_delete_post($pid, true); }
unregister_block_pattern('mcpp/registered'); remove_role('mcpp_limited'); $origSettings === false ? delete_option('taipb_settings') : update_option('taipb_settings', $origSettings);
echo "ALL OK\n";
