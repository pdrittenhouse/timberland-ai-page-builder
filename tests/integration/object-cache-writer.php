<?php
/** Helper for object-cache.php: applies a draft update but holds the transaction open until told to continue. */
use TimberlandAIPageBuilder\DraftProposal;
use TimberlandAIPageBuilder\DraftService;

if (PHP_SAPI !== 'cli' || !defined('TAIPB_SYNTHETIC_TEST') || DB_NAME !== 'phase1') {
    throw new RuntimeException('Synthetic fixture only.');
}
[$id, $text, $dir] = [(int) $argv[1], $argv[2], $argv[3]];
$markup = '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
$key = wp_generate_uuid4();
add_action('wp_after_insert_post', static function () use ($dir): void {
    touch($dir . '/open');
    for ($i = 0; $i < 300 && !is_file($dir . '/release'); ++$i) {
        usleep(100000);
    }
});
$p = DraftProposal::inspect(DraftProposal::context($id), 'Cache original', $markup);
echo json_encode(DraftService::apply($p, $p->reviewToken($key), $key));
