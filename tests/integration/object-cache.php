<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database, with tests/fixtures/persistent-object-cache.php installed as
 * wp-content/object-cache.php (a stand-in for Redis/Memcached; see docs/object-cache-compatibility.md). Set TAIPB_TEST_CACHE=global-ignored in the
 * environment (and boot) to run the fail-closed case only.
 */

use TimberlandAIPageBuilder\DraftProposal;
use TimberlandAIPageBuilder\DraftService;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local'
    || !current_user_can('manage_options') || !wp_using_ext_object_cache() || !function_exists('taipb_test_cache')) {
    throw new RuntimeException('A synthetic phase1 fixture with the persistent cache stand-in is required.');
}

function okCache(bool $ok, string $label): void
{
    if (!$ok) {
        throw new LogicException($label);
    }
    echo "OK $label\n";
}
function block(string $text): string
{
    return '<!-- wp:paragraph --><p>' . $text . '</p><!-- /wp:paragraph -->';
}
function applyCache(int $target, string $markup, string $title, string $key): array
{
    $p = DraftProposal::inspect(DraftProposal::context($target), $title, $markup);
    return DraftService::apply($p, $p->reviewToken($key), $key);
}
function cacheDump(): array
{
    return taipb_test_cache()->dump();
}
function cacheHas(string $needle): bool
{
    return str_contains(serialize(cacheDump()), $needle);
}
function dbContent(int $id): ?string
{
    global $wpdb;
    $v = $wpdb->get_var($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $id));
    return null === $v ? null : (string) $v;
}

if (getenv('TAIPB_TEST_CACHE') === 'global-ignored') {
    $marker = 'IGNORED-' . bin2hex(random_bytes(4));
    $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page'");
    try {
        applyCache(0, block($marker), $marker, wp_generate_uuid4());
        okCache(false, 'cache that bypasses the global must refuse writes');
    } catch (RuntimeException $e) {
        okCache(str_contains($e->getMessage(), 'Requires a dedicated transaction'), 'cache that bypasses the global refuses writes');
    }
    okCache($before === (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page'"), 'refused write created no page');
    okCache(!cacheHas($marker), 'refused write left nothing in the cache');
    return;
}

// 1. A committed update is visible to a fresh reader; the warm cached copy is not served stale.
$id = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Cache original', 'post_content' => block('original text')], true);
okCache(is_int($id) && $id > 0, 'seed page');
get_post($id);
get_post_meta($id, 'warm_probe', true);
okCache(cacheHas('original text'), 'persistent cache is warm with the committed original');
$new = 'UPDATED-' . bin2hex(random_bytes(4));
$result = applyCache($id, block($new), 'Cache original', wp_generate_uuid4());
okCache($result['post_id'] === $id && !$result['replayed'], 'update applied under a persistent cache');
okCache(get_post($id)->post_content === block($new), 'same process reads the committed content');
okCache(!cacheHas('original text'), 'stale original is gone from the persistent cache');
$boot = dirname(rtrim(ABSPATH, '/')) . '/boot.php';
if (is_file($boot)) {
    $out = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($boot) . ' 1 ' . escapeshellarg(__DIR__ . '/object-cache-read.php') . ' ' . $id . ' 2>&1');
    okCache(trim((string) $out) === block($new), 'a fresh process reads the committed content');
}

// 2. A failure after the write leaves nothing in the cache, and the same request retries cleanly.
$marker = 'ROLLBACK-' . bin2hex(random_bytes(4));
$key = wp_generate_uuid4();
$boom = static function (): void { throw new RuntimeException('injected failure after write'); };
add_action('wp_after_insert_post', $boom);
try {
    applyCache($id, block($marker), 'Cache original', $key);
    okCache(false, 'injected failure must surface');
} catch (RuntimeException $e) {
    okCache(str_contains($e->getMessage(), 'injected failure'), 'injected failure surfaces');
}
remove_action('wp_after_insert_post', $boom);
okCache(dbContent($id) === block($new), 'database rolled back to the committed content');
okCache(!cacheHas($marker), 'rolled-back content never reached the persistent cache');
okCache(get_post($id)->post_content === block($new), 'reader sees the committed content after rollback');
$retry = applyCache($id, block($marker), 'Cache original', $key);
okCache($retry['post_id'] === $id && !$retry['replayed'], 'same request retries after rollback');
okCache(dbContent($id) === block($marker) && get_post($id)->post_content === block($marker), 'retry committed and is readable');

// 3. New page: a rolled-back creation leaves no page and no cache entries.
$before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page'");
$ghost = 'GHOST-' . bin2hex(random_bytes(4));
add_action('wp_after_insert_post', $boom);
try {
    applyCache(0, block($ghost), $ghost, wp_generate_uuid4());
} catch (RuntimeException $e) {
}
remove_action('wp_after_insert_post', $boom);
okCache($before === (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='page'"), 'rolled-back creation left no page');
okCache(!cacheHas($ghost), 'rolled-back creation left nothing in the cache');
$made = applyCache(0, block('created ' . $ghost), 'Created', wp_generate_uuid4());
okCache(get_post($made['post_id'])->post_status === 'draft', 'creation commits as a draft');

// 4. Receipts are rows in the database, never cache entries.
$leakedReceipt = false;
foreach (array_keys(cacheDump()) as $cacheKey) {
    $leakedReceipt = $leakedReceipt || str_contains($cacheKey, 'transient|taipb_generation_');
}
okCache(!$leakedReceipt, 'no generation receipt transient was written to the persistent cache');
okCache(get_post_meta($made['post_id'], '_taipb_generation_state', true)['receipt'] === $made['receipt'], 'receipt enrolled on the page');

// 5. The quarantine always restores the real cache.
okCache(get_class($GLOBALS['wp_object_cache']) === 'WP_Object_Cache', 'real cache object restored after every write');

// 6. While another process holds an open draft transaction, nothing uncommitted is visible in the shared cache or to readers.
$boot = dirname(rtrim(ABSPATH, '/')) . '/boot.php';
if (is_file($boot)) {
    $held = 'HELD-' . bin2hex(random_bytes(4));
    $dir = sys_get_temp_dir() . '/taipb-oc-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($boot) . ' 1 ' . escapeshellarg(__DIR__ . '/object-cache-writer.php') . ' '
        . $id . ' ' . $held . ' ' . escapeshellarg($dir);
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $waited = 0;
    while (!is_file($dir . '/open') && $waited++ < 200) {
        usleep(100000);
    }
    okCache(is_file($dir . '/open'), 'writer process holds an open transaction');
    okCache(!cacheHas($held), 'uncommitted content is not in the shared cache while the transaction is open');
    okCache(dbContent($id) === block($marker), 'other connections still read the committed content');
    okCache(get_post($id)->post_content === block($marker), 'a concurrent reader is served committed content');
    touch($dir . '/release');
    $output = stream_get_contents($pipes[1]);
    proc_close($proc);
    okCache(str_contains((string) $output, '"replayed":false'), 'writer committed after release');
    okCache(dbContent($id) === block($held), 'committed content is stored');
    clean_post_cache($id);
    okCache(!cacheHas(block($marker)) || get_post($id)->post_content === block($held), 'readers see the new commit');
}
