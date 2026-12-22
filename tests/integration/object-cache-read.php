<?php
/** Helper for object-cache.php: prints the post content a fresh process reads. */
if (PHP_SAPI !== 'cli' || !defined('TAIPB_SYNTHETIC_TEST') || DB_NAME !== 'phase1') {
    throw new RuntimeException('Synthetic fixture only.');
}
echo get_post((int) ($argv[1] ?? 0))->post_content;
