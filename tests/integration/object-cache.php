<?php
/**
 * Run only from a trusted CLI harness on the disposable synthetic phase1 database, with tests/fixtures/persistent-object-cache.php installed as
 * wp-content/object-cache.php (a stand-in for Redis/Memcached; see docs/object-cache-compatibility.md). Set TAIPB_TEST_CACHE=global-ignored in the
 * environment (and boot) to run the fail-closed case only.
 */

use TimberlandAIPageBuilder\DraftProposal;
use TimberlandAIPageBuilder\DraftService;

require_once dirname(__DIR__) . '/fixtures/cache-inspector.php';

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !defined('TAIPB_SYNTHETIC_TEST') || TAIPB_SYNTHETIC_TEST !== true
    || DB_NAME !== 'phase1' || $wpdb->prefix !== 'proof_' || wp_get_environment_type() !== 'local'
    || !current_user_can('manage_options') || !wp_using_ext_object_cache()) {
    throw new RuntimeException('A synthetic phase1 fixture with the persistent cache stand-in is required.');
}

$installedCache = $GLOBALS['wp_object_cache']; // the object every write must leave in place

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
    return taipb_cache_dump();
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
    // Positive control: the inspector really sees what is written to the shared cache.
    $control = 'control-' . bin2hex(random_bytes(4));
    wp_cache_set($control, 'present', 'taipb_inspector_control', 60);
    okCache(cacheHas($control), 'the cache inspector sees a known entry');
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
okCache(is_file($boot), 'harness boot.php is available for multi-process checks');
{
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
function receiptTransientInCache(): bool
{
    foreach (array_keys(cacheDump()) as $cacheKey) {
        if (str_contains($cacheKey, 'transient') && str_contains($cacheKey, 'taipb_generation_')) {
            return true;
        }
    }
    return false;
}
// Positive control: the key-name predicate matches how this backend names a receipt transient.
$controlName = 'taipb_generation_control' . bin2hex(random_bytes(4));
set_transient($controlName, 1, 60);
okCache(receiptTransientInCache(), 'the receipt-leak predicate recognises a receipt transient on this backend');
delete_transient($controlName);
okCache(!receiptTransientInCache(), 'no generation receipt transient was written to the persistent cache');
okCache(get_post_meta($made['post_id'], '_taipb_generation_state', true)['receipt'] === $made['receipt'], 'receipt enrolled on the page');

// 5. The quarantine always restores the real cache.
okCache($GLOBALS['wp_object_cache'] === $installedCache, 'the original cache object is restored after every write');

// 6. While another process holds an open draft transaction, nothing uncommitted is visible in the shared cache or to readers.
{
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
    // The reader's own cache fill during the open transaction is the stale copy that commit must displace.
    get_post_meta($id, '_taipb_generation_state', true);
    okCache(cacheHas(block($marker)), 'the reader warmed the shared cache with the pre-commit content');
    touch($dir . '/release');
    $output = stream_get_contents($pipes[1]);
    proc_close($proc);
    okCache(str_contains((string) $output, '"replayed":false'), 'writer committed after release');
    okCache(dbContent($id) === block($held), 'committed content is stored');
    // An in-request copy lives until the request ends (as with Redis or Memcached drop-ins), so a NEW request is what must see the commit.
    $fresh = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($boot) . ' 1 ' . escapeshellarg(__DIR__ . '/object-cache-read.php') . ' ' . $id . ' 2>&1');
    okCache(trim((string) $fresh) === block($held), 'a new request, after the reader warmed the cache, sees the commit with no manual invalidation');
    if (wp_cache_supports('flush_runtime') || !(defined('TAIPB_TEST_BACKEND') && TAIPB_TEST_BACKEND === 'wpe')) {
        wp_cache_flush_runtime();
        okCache(get_post($id)->post_content === block($held), 'the reader sees the commit once its in-request copy is gone');
    } else {
        // Only WP Engine's drop-in is known to lack flush_runtime; any other backend that loses it must fail, not skip. The fresh-request check above covers the same behaviour.
        echo "SKIP the in-request copy cannot be flushed on this drop-in (no flush_runtime support)\n";
    }
    okCache(!cacheHas(block($marker)), 'the stale pre-commit copy is gone from the shared cache');
}

// 7. Side effects of hooks inside the transaction: user meta, a transient, and a receipt created before the table existed.
$legacy = bin2hex(random_bytes(24));
set_transient('taipb_generation_' . $legacy, ['legacy' => true], 600);
set_transient('oc_counter', 5, 600);
update_user_meta(1, 'oc_user_meta', 'before');
get_user_meta(1, 'oc_user_meta', true);
$hook = static function (): void {
    update_user_meta(1, 'oc_user_meta', 'after');
    set_transient('oc_hook_transient', 'kept', 600);
    \TimberlandAIPageBuilder\ReceiptStore::delete($GLOBALS['oc_legacy']);
    set_transient('oc_counter', (int) get_transient('oc_counter') + 1, 600); // read-modify-write of a transient that already existed
};
$GLOBALS['oc_legacy'] = $legacy;
okCache(\TimberlandAIPageBuilder\ReceiptStore::get($legacy) === ['legacy' => true], 'a pre-table receipt is readable outside a draft');
add_action('wp_after_insert_post', $hook);
$side = applyCache(0, block('side effects ' . bin2hex(random_bytes(3))), 'Side effects', wp_generate_uuid4());
remove_action('wp_after_insert_post', $hook);
okCache(get_user_meta(1, 'oc_user_meta', true) === 'after', 'user meta changed in the transaction is not served stale');
okCache(get_transient('oc_hook_transient') === 'kept', 'a transient stored by a hook in a committed draft survives');
okCache(get_transient('oc_counter') === 6, 'a hook sees a transient that existed before the draft and its update survives');
okCache(false === get_transient('taipb_generation_' . $legacy), 'a pre-table receipt consumed in the transaction is consumed in the shared cache');

// 8. A fatal error after COMMIT (simulated: the shutdown fallback) restores the real cache and invalidates.
$warm = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Shutdown', 'post_content' => block('before fatal')], true);
get_post($warm);
\TimberlandAIPageBuilder\ObjectCacheQuarantine::enter();
wp_update_post(['ID' => $warm, 'post_content' => block('after commit')]);
\TimberlandAIPageBuilder\ObjectCacheQuarantine::outcome('committed');
do_action('shutdown'); // WordPress's shutdown handlers run first on a fatal; the restore is hooked ahead of them
wp_cache_close();
okCache($GLOBALS['wp_object_cache'] === $installedCache && get_post($warm)->post_content === block('after commit'), 'shutdown fallback restores the cache and serves the committed post');

// 9. A request that dies after the write and before COMMIT/ROLLBACK: the open transaction is rolled back before the cache is restored.
$open = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Open', 'post_content' => block('committed content')], true);
$leakMarker = 'UNCOMMITTED-' . bin2hex(random_bytes(4));
\TimberlandAIPageBuilder\ObjectCacheQuarantine::enter();
$wpdb->query('START TRANSACTION');
wp_update_post(['ID' => $open, 'post_content' => block($leakMarker)]);
do_action('shutdown'); // fatal, timeout or exit: no outcome was recorded
okCache($GLOBALS['wp_object_cache'] === $installedCache, 'cache restored after an unfinished transaction');
okCache(get_post($open)->post_content === block('committed content'), 'a later shutdown handler reads the rolled-back row, not the uncommitted one');
okCache(!cacheHas($leakMarker), 'uncommitted rows never reached the shared cache');
