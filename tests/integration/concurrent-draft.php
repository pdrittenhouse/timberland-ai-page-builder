<?php
/** Launch two CLI workers with the same fresh UUID against the isolated conversation fixture. */
use TimberlandAIPageBuilder\DraftProposal;
use TimberlandAIPageBuilder\DraftService;

if (PHP_SAPI !== 'cli' || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local'
    || !current_user_can('manage_options') || !wp_is_uuid($argv[1] ?? '', 4)) {
    throw new RuntimeException('A synthetic fixture and request UUID are required.');
}
$p = DraftProposal::inspect(DraftProposal::context(0), $argv[1], '<!-- wp:paragraph --><p>Race</p><!-- /wp:paragraph -->');
add_action('wp_insert_post', static function () { usleep(250000); });
echo json_encode(DraftService::apply($p, $p->reviewToken($argv[1]), $argv[1]), JSON_THROW_ON_ERROR);
