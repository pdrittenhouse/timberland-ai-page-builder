<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database (boot.php 0), with Timberland Extended available.
 * Extended decides from the RECORDED governance policy (the durable declaration this plugin keeps in step with its switch), not from whether
 * this plugin is active; and an administrator's recorded, time-limited break-glass override lifts an unverifiable policy.
 */

use TimberlandAIPageBuilder\McpRevisionGovernance;
use TimberlandAIPageBuilder\McpRevisions;
use TimberlandAIPageBuilder\McpRuntime;
use TimberlandExtended\Revisions\Governance;
use TimberlandExtended\Revisions\Ledger;
use TimberlandExtended\Revisions\Service as Ext;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local' || !current_user_can('manage_options')) {
    throw new RuntimeException('A synthetic phase1 fixture is required.');
}
if (!class_exists('\\TimberlandExtended\\Revisions\\Service')) {
    echo "SKIPPED: Timberland Extended is not available in this run\n";
    return;
}
function ok(bool $c, string $label): void { if (!$c) { throw new LogicException($label); } echo "OK $label\n"; }
function err($v): string { return is_wp_error($v) ? (string) $v->get_error_code() : ''; }
$admin = get_current_user_id();
$para = fn(string $t): string => '<!-- wp:paragraph --><p>' . $t . '</p><!-- /wp:paragraph -->';
update_option('timberland_extended_revisions', array_merge((array) get_option('timberland_extended_revisions', []), ['enabled' => true]));
wp_set_current_user($admin);

// A hand-made revision draft, ready to apply under Extended's own review.
$hand = function (string $label) use ($admin, $para): array {
    wp_set_current_user($admin);
    $live = wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => $label, 'post_content' => $para($label . ' live')]);
    $cid = (int) Ext::create_or_resume($live)['candidate'];
    wp_update_post(['ID' => $cid, 'post_content' => $para($label . ' new')]);
    Ext::submit($cid); Ext::approve($cid, 'ok', (string) Ext::get($cid)['fingerprint']);
    return [$live, $cid];
};
$serviceFilter = fn($existing = null) => $existing ?? new McpRevisionGovernance();
$gone = function () { remove_all_filters('timberland_extended/governance/service'); };   // as if this plugin were deactivated
$back = function () use ($serviceFilter) { remove_all_filters('timberland_extended/governance/service'); add_filter('timberland_extended/governance/service', $serviceFilter); };

// ---- The declaration follows the switch.
delete_option(McpRevisions::DECLARATION);
McpRuntime::setEnabled(true, $admin);
ok(get_option(McpRevisions::DECLARATION, null) === null, 'with the switch off nothing is declared (no record is created)');
McpRevisions::set(true, $admin);
$d = Governance::declaration();
ok($d['enabled'] === true && $d['by'] === 'timberland-ai-page-builder' && $d['policy'] === McpRevisionGovernance::POLICY && Governance::declared() === true, 'turning the switch on records that a policy is on, and Extended reads it');
McpRevisions::set(false, $admin);
ok(Governance::declaration()['enabled'] === false && Governance::declared() === false, 'turning it off records that none is');
McpRevisions::set(true, $admin); McpRuntime::setEnabled(false, $admin);
ok(Governance::declaration()['enabled'] === false, 'turning MCP itself off also records that none is');
McpRuntime::setEnabled(true, $admin);
ok(Governance::declaration()['enabled'] === true, 'and on again');
$writes = 0; add_filter('pre_update_option_' . McpRevisions::DECLARATION, function ($v) use (&$writes) { $writes++; return $v; });
McpRevisions::syncDeclaration(); McpRevisions::syncDeclaration();
ok($writes === 0, 'nothing is rewritten while it is already right');
remove_all_filters('pre_update_option_' . McpRevisions::DECLARATION);
update_option(McpRevisions::DECLARATION, ['contract' => 1, 'enabled' => true, 'by' => 'some-other-plugin', 'policy' => 'x', 'at' => 1], false);
McpRevisions::set(false, $admin); McpRevisions::set(true, $admin);
ok(get_option(McpRevisions::DECLARATION)['by'] === 'some-other-plugin', 'another plugin\'s declaration is never overwritten');
delete_option(McpRevisions::DECLARATION); McpRevisions::syncDeclaration();
ok(Governance::declared() === true, 'ours is written again once the other is gone');

// ---- Plugin installed, no policy on: Extended's own review applies even with no service answering.
McpRevisions::set(false, $admin); $gone();
[$live1, $c1] = $hand('NoPolicy');
$r = Ext::apply($c1);
ok(!is_wp_error($r) && get_post($live1)->post_content === $para('NoPolicy new'), 'no policy declared and no service: Extended\'s own review applies (the blocked state is repaired)');
$back();

// ---- A policy is on and our service is there: covers() decides, and a hand-made draft keeps Extended's own review.
McpRevisions::set(true, $admin);
[$live2, $c2] = $hand('Covered');
$r = Ext::apply($c2);
ok(!is_wp_error($r) && get_post($live2)->post_content === $para('Covered new'), 'policy on, service present, draft not touched by MCP: applies under Extended\'s own review');

// ---- A policy is on and nothing can check it (this plugin deactivated or broken): refused, then lifted only by a recorded override.
$gone();
[$live3, $c3] = $hand('Unverifiable'); // approved while nothing could answer: an approval made under a different policy would be withdrawn
$r = Ext::apply($c3);
ok(err($r) === 'tlx_revision_governance_unavailable' && get_post($live3)->post_content === $para('Unverifiable live'), 'policy on and no service: every apply is refused and the live page is untouched');
wp_set_current_user(0);
ok(err(Governance::set_override(24, 'x')) === 'tlx_governance_forbidden', 'a signed-out request cannot start an override');
$ed = wp_insert_user(['user_login' => 'gov_editor', 'user_pass' => wp_generate_password(20), 'user_email' => 'gov_editor@example.test', 'role' => 'editor']);
wp_set_current_user($ed);
ok(err(Governance::set_override(24, 'x')) === 'tlx_governance_forbidden' && err(Governance::clear_override()) === 'tlx_governance_forbidden', 'an editor cannot start or end one');
wp_set_current_user($admin);
ok(err(Governance::set_override(24, '')) === 'tlx_governance_reason' && err(Governance::set_override(24, str_repeat('a', 201))) === 'tlx_governance_reason', 'a reason is required, and bounded');
$ov = Governance::set_override(500, 'Plugin deactivated by mistake');
ok(!is_wp_error($ov) && $ov['until'] <= time() + 72 * HOUR_IN_SECONDS + 5 && $ov['user'] === $admin && Governance::override()['active'] === true, 'an administrator starts one: capped at 72 hours, with the person and reason kept');
ok(in_array('governance_override_set', array_column($wpdb->get_results('SELECT event FROM ' . Ledger::table(), ARRAY_A), 'event'), true), 'starting it is written to the evidence record');
$r = Ext::apply($c3);
ok(!is_wp_error($r) && get_post($live3)->post_content === $para('Unverifiable new'), 'while it is in force Extended\'s own review applies');
$row = $wpdb->get_var($wpdb->prepare('SELECT data FROM ' . Ledger::table() . " WHERE candidate_id = %d AND event = 'apply_started'", $c3));
ok(str_contains((string) $row, 'governance_break_glass') && str_contains((string) $row, 'governance_unavailable'), 'the apply evidence records that the override was used, and what it overrode');
[$live4, $c4] = $hand('Expired');
update_option(Governance::OVERRIDE_OPTION, ['user' => $admin, 'until' => time() - 5, 'reason' => 'old', 'at' => time() - 100], false);
ok(Governance::override()['active'] === false && err(Ext::apply($c4)) === 'tlx_revision_governance_unavailable', 'an override that ran out no longer lifts anything');
Governance::set_override(1, 'again'); Governance::clear_override();
ok(Governance::override()['active'] === false && err(Ext::apply($c4)) === 'tlx_revision_governance_unavailable', 'ending it puts the refusal back at once');
ok(in_array('governance_override_cleared', array_column($wpdb->get_results('SELECT event FROM ' . Ledger::table(), ARRAY_A), 'event'), true), 'ending it is recorded too');

// ---- An override never lifts a covered change that has no approval.
$back(); McpRevisions::set(true, $admin);
[$live5, $c5] = $hand('MCPTouched');
McpRevisions::touch($c5, $admin);
Governance::set_override(1, 'test');
$r = Ext::apply($c5);
ok(err($r) === 'tlx_revision_governance_approval_missing' && get_post($live5)->post_content === $para('MCPTouched live'), 'with the service back, a covered change still needs its approval, override or not');
Governance::clear_override();

// ---- Housekeeping.
McpRevisions::set(false, $admin);
delete_option(Governance::OVERRIDE_OPTION);
wp_set_current_user($admin);
echo "ALL OK\n";
