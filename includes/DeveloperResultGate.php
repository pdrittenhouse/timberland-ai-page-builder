<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Consumes a developer's returned result and decides, in code, whether content may be applied.
 *
 * The manifest is untrusted DATA: bounded, whitelisted keys, never code. It cannot vouch for itself. Application is
 * permitted only when ALL of these hold, and any failure (including a missing input) refuses:
 *  - the manifest binds the exact handoff analysis it answers, and that analysis is intact;
 *  - the catalogue was recaptured (sealed, matching the actual registry snapshot) and differs from the one handed off
 *    when development was requested;
 *  - every claimed artifact is actually registered in that fresh catalogue;
 *  - a TRUSTED build record (looked up out-of-band, MAC-verified) exists for the same fresh catalogue and analysis;
 *  - each required render/check result in the manifest matches the trusted record's result for that check;
 *  - rematching the handoff's sections against the fresh catalogue still holds.
 * Nothing here writes content or installs anything.
 */
final class DeveloperResultGate
{
    public const VERSION = 'taipb-developer-result/1';
    public const MAX_BYTES = 65536;
    private const KEYS = ['version', 'analysis_sha256', 'previous_catalogue_fingerprint', 'fresh_catalogue_fingerprint', 'build_record_id', 'registered', 'checks', 'summary'];
    private const CHECK_KEYS = ['kind', 'status', 'evidence_sha256'];
    private const REQUIRED_CHECKS = ['render', 'accessibility', 'visual', 'performance'];

    /** Trusted-record helper for the trusted build tooling (never reachable from the uploaded manifest). */
    public static function sign_build_record(array $record, string $key): array
    {
        unset($record['mac']);
        $record['mac'] = hash_hmac('sha256', CatalogueIntegrity::digest($record), $key);
        return $record;
    }

    /** Default out-of-band store: written only by the trusted producer CLI (tools/handoff/produce-build-record.php); no REST route writes it. */
    public static function option_lookup(): callable
    {
        return static function (string $id): ?array {
            $all = function_exists('get_option') ? get_option(TrustedRecordStore::OPTION, []) : [];
            return is_array($all) && is_array($all[$id] ?? null) ? $all[$id] : null;
        };
    }

    /**
     * The MAC secret is provisioned SEPARATELY from the site: a file named by the TAIPB_TRUSTED_BUILD_KEY_FILE constant that the
     * harness/operator supplies (synthetic-only today; the real operator and account are undecided, see docs/handoff-trusted-build.md).
     * Not derived from wp_salt: nothing reachable from a REST request may be able to produce it. Absent or short fails closed.
     */
    public static function option_key(): string
    {
        $file = defined('TAIPB_TRUSTED_BUILD_KEY_FILE') ? constant('TAIPB_TRUSTED_BUILD_KEY_FILE') : '';
        return is_string($file) && $file !== '' ? self::read_key_file($file) : '';
    }

    public static function read_key_file(string $file): string
    {
        $real = realpath($file);
        $key = $real && is_file($real) && filesize($real) <= 4096 ? trim((string) file_get_contents($real)) : '';
        return strlen($key) >= 32 ? $key : '';
    }

    private static function shape(array $manifest, array &$reasons): void
    {
        if (strlen((string) json_encode($manifest)) > self::MAX_BYTES) {
            $reasons[] = 'The developer result is larger than a bounded manifest; code and archives cannot be returned this way.';
            return;
        }
        if (array_diff(array_keys($manifest), self::KEYS)) {
            $reasons[] = 'The developer result has fields outside the manifest format (no code, files or commands are accepted).';
        }
        if (($manifest['version'] ?? '') !== self::VERSION) {
            $reasons[] = 'Unsupported developer result version.';
        }
        foreach (['analysis_sha256', 'previous_catalogue_fingerprint', 'fresh_catalogue_fingerprint'] as $key) {
            if (!preg_match('/^[a-f0-9]{64}$/D', (string) ($manifest[$key] ?? ''))) {
                $reasons[] = "Manifest field $key is missing or malformed.";
            }
        }
        if (!is_string($manifest['build_record_id'] ?? null) || !preg_match('/^[A-Za-z0-9._:-]{1,100}$/D', $manifest['build_record_id'])) {
            $reasons[] = 'A trusted build record id is required.';
        }
        $registered = $manifest['registered'] ?? null;
        if (!is_array($registered) || !array_is_list($registered) || count($registered) > 100 || array_filter($registered, static fn($id) => !is_string($id) || strlen($id) > 200)) {
            $reasons[] = 'Registered artifact ids must be a bounded list of strings.';
        }
        $checks = $manifest['checks'] ?? null;
        if (!is_array($checks) || !array_is_list($checks) || count($checks) > 50) {
            $reasons[] = 'Check results must be a bounded list.';
            return;
        }
        foreach ($checks as $check) {
            if (!is_array($check) || array_diff(array_keys($check), self::CHECK_KEYS) || !is_string($check['kind'] ?? null) || !is_string($check['status'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', (string) ($check['evidence_sha256'] ?? ''))) {
                $reasons[] = 'A check result is malformed; each needs kind, status and evidence digest only.';
                return;
            }
        }
    }

    /**
     * @param array         $manifest        Untrusted developer result.
     * @param array         $analysis        The handoff analysis it answers (HandoffExport::prepare output).
     * @param array|null    $freshCatalogue  Sealed catalogue captured NOW (CatalogueIntegrity::seal).
     * @param array|null    $snapshot        The actual registry snapshot used to verify it.
     * @param callable|null $recordLookup    fn(string $id): ?array against a TRUSTED store. Null fails closed.
     * @param string        $macKey          Secret for the trusted record MAC. Empty fails closed.
     * @param array|null    $operation       The ACTUAL operation being approved: ['post_id'=>int,'tree_sha256'=>string,'page_content_sha256'=>?string]. When given,
     *                                       the analysis must be bound to this exact target and current content, and the trusted record must
     *                                       be bound to this exact tree and scope; a result is not reusable for another page, region or tree.
     * @param array|null    $roots           Provisioned source roots, so the fresh catalogue is verified against the files as well as the snapshot.
     */
    public static function evaluate(array $manifest, array $analysis, ?array $freshCatalogue, ?array $snapshot, ?callable $recordLookup, string $macKey, ?array $operation = null, ?array $roots = null): array
    {
        $reasons = [];
        self::shape($manifest, $reasons);
        if ($reasons) {
            return self::refuse($reasons);
        }
        // 1. The analysis must be the one answered, and intact.
        if (HandoffExport::hash($analysis) !== ($analysis['analysis_sha256'] ?? '') || ($analysis['analysis_sha256'] ?? '') !== $manifest['analysis_sha256']) {
            $reasons[] = 'The result does not bind the handoff analysis it answers (mismatched or altered).';
        }
        if (($analysis['catalogue_fingerprint'] ?? '') !== $manifest['previous_catalogue_fingerprint']) {
            $reasons[] = 'The result was prepared against a different catalogue than the handoff recorded.';
        }
        // 2. Fresh catalogue identity.
        $entries = [];
        if ($freshCatalogue === null || $snapshot === null) {
            $reasons[] = 'No fresh catalogue and registry snapshot were captured; application is refused until the catalogue is recaptured.';
        } else {
            try {
                CatalogueIntegrity::verify($freshCatalogue, $roots, $snapshot);
                $entries = MatchingPlan::entries($freshCatalogue);
            } catch (\Throwable $error) {
                $reasons[] = 'Fresh catalogue failed verification: ' . $error->getMessage();
            }
            if (($freshCatalogue['fingerprint'] ?? '') !== $manifest['fresh_catalogue_fingerprint']) {
                $reasons[] = 'The result names a catalogue that is not the current one (stale or mismatched).';
            }
        }
        if ($operation !== null) {
            self::bind_operation($analysis, $operation, $freshCatalogue, $reasons);
        }
        $developmentRequested = (bool) array_filter((array) ($analysis['work'] ?? []), static fn($item) => ($item['kind'] ?? '') === 'development');
        if ($developmentRequested && $manifest['fresh_catalogue_fingerprint'] === $manifest['previous_catalogue_fingerprint']) {
            $reasons[] = 'Development was requested but the catalogue is unchanged: nothing was registered.';
        }
        // 3. Actual registration, read from the fresh catalogue, never from the manifest's claim.
        if ($developmentRequested && !$manifest['registered']) {
            $reasons[] = 'Development was requested but the result registers no artifact.';
        }
        foreach ($manifest['registered'] as $id) {
            if ($entries && !isset($entries[$id])) {
                $reasons[] = "Artifact $id is claimed but not registered in the fresh catalogue.";
            }
        }
        // 4. Trusted build evidence. Absent store, key or record fails closed.
        $record = null;
        if ($recordLookup === null || $macKey === '') {
            $reasons[] = 'No trusted build record store is configured; build evidence cannot be verified.';
        } else {
            $record = $recordLookup($manifest['build_record_id']);
            if ($record === null) {
                $reasons[] = 'No trusted build record exists for this result.';
            } elseif (!is_string($record['mac'] ?? null) || !hash_equals(hash_hmac('sha256', CatalogueIntegrity::digest(array_diff_key($record, ['mac' => 1])), $macKey), $record['mac'])) {
                $reasons[] = 'The build record is not authentic (MAC mismatch).';
                $record = null;
            }
        }
        if ($record !== null) {
            if (($record['status'] ?? '') !== 'passed') {
                $reasons[] = 'The trusted build did not pass.';
            }
            if (($record['catalogue_fingerprint'] ?? '') !== $manifest['fresh_catalogue_fingerprint'] || ($record['analysis_sha256'] ?? '') !== $manifest['analysis_sha256']) {
                $reasons[] = 'The trusted build record belongs to a different catalogue or handoff.';
            }
            $built = (array) ($record['registered'] ?? []);
            foreach ($manifest['registered'] as $id) {
                if (!in_array($id, $built, true)) {
                    $reasons[] = "Artifact $id is not in the trusted build output.";
                }
            }
            if ($operation !== null) {
                self::bind_record($record, $analysis, $operation, $reasons);
            }
            // 5. Render / check results must be the trusted record's, not the uploader's.
            $required = self::REQUIRED_CHECKS;
            if (array_filter((array) ($analysis['acceptance_criteria'] ?? []), static fn($c) => ($c['kind'] ?? '') === 'functional')) {
                $required[] = 'functional';
            }
            $claimed = array_column($manifest['checks'], null, 'kind');
            $trusted = [];
            foreach ((array) ($record['checks'] ?? []) as $check) {
                if (is_array($check) && isset($check['kind'])) {
                    $trusted[$check['kind']] = $check;
                }
            }
            foreach ($required as $kind) {
                $mine = $claimed[$kind] ?? null;
                $theirs = $trusted[$kind] ?? null;
                if (!$mine || !$theirs) {
                    $reasons[] = "Required $kind check result is missing.";
                } elseif ($mine['status'] !== 'passed' || ($theirs['status'] ?? '') !== 'passed') {
                    $reasons[] = "The $kind check did not pass.";
                } elseif (!hash_equals((string) ($theirs['evidence_sha256'] ?? ''), $mine['evidence_sha256'])) {
                    $reasons[] = "The $kind check evidence does not match the trusted record.";
                }
            }
        }
        // 6. Rematch against the refreshed catalogue.
        $rematch = [];
        if ($entries) {
            foreach ((array) ($analysis['regions'] ?? []) as $region) {
                $index = $region['index'] ?? null;
                $row = ['section_index' => $index, 'ok' => true, 'why' => ''];
                foreach ((array) ($region['selected'] ?? []) as $id) {
                    $entry = $entries[$id] ?? null;
                    if (!$entry || ($entry['allowed_in_context'] ?? true) === false || ($entry['inserter'] ?? true) === false) {
                        $row = ['section_index' => $index, 'ok' => false, 'why' => "Selected $id is no longer available in the refreshed catalogue."];
                        break;
                    }
                }
                if ($row['ok'] && ($region['status'] ?? '') === 'needs-review') {
                    $hits = [];
                    foreach (['editor', 'developer'] as $surface) {
                        foreach (MatchingPlan::candidates($freshCatalogue, (string) ($region['intent'] ?? ''), $surface)['matches'] as $match) {
                            $hits[] = $match['id'];
                        }
                    }
                    if (!array_intersect($hits, $manifest['registered'])) {
                        $row = ['section_index' => $index, 'ok' => false, 'why' => 'The section was a gap and rematching finds none of the registered artifacts for it.'];
                    }
                }
                $rematch[] = $row;
                if (!$row['ok']) {
                    $reasons[] = 'Rematch failed for section ' . ((int) $index + 1) . ': ' . $row['why'];
                }
            }
        }
        return $reasons ? self::refuse($reasons, $rematch) : ['permitted' => true, 'reasons' => [], 'rematch' => $rematch, 'catalogue_fingerprint' => $manifest['fresh_catalogue_fingerprint'],
            'authorization' => 'none', 'note' => 'Permits content application only; it is not a save, publish or release.'];
    }

    /** The analysis must answer THIS project, target and current content (stale content and other pages are refused). */
    private static function bind_operation(array $analysis, array $operation, ?array $freshCatalogue, array &$reasons): void
    {
        $bound = $analysis['bindings'] ?? null;
        if (!is_array($bound) || !is_array($bound['target'] ?? null) || !is_array($bound['project'] ?? null)) {
            $reasons[] = 'The handoff analysis is not bound to a project and target (no authoritative catalogue was captured).';
            return;
        }
        if ((int) ($bound['target']['post_id'] ?? -1) !== (int) $operation['post_id']) {
            $reasons[] = 'The handoff analysis answers a different target than this operation.';
        }
        if (($bound['target']['page_content_sha256'] ?? null) !== ($operation['page_content_sha256'] ?? null)) {
            $reasons[] = 'The page content changed since the handoff was prepared (stale analysis); prepare the handoff again.';
        }
        if ($freshCatalogue !== null) {
            $project = (array) ($freshCatalogue['project'] ?? []);
            unset($project['job_id']);
            $was = $bound['project'];
            unset($was['job_id'], $was['post_id']);
            unset($project['post_id']);
            if (CatalogueIntegrity::digest($project) !== CatalogueIntegrity::digest($was)) {
                $reasons[] = 'The handoff was prepared for a different project, theme or plugin set.';
            }
        }
    }

    /** The TRUSTED record, not the uploader, must bind this exact target, scope and block tree. */
    private static function bind_record(array $record, array $analysis, array $operation, array &$reasons): void
    {
        if ((int) ($record['target_post_id'] ?? -1) !== (int) $operation['post_id']) {
            $reasons[] = 'The trusted build record was produced for a different target.';
        }
        if (($record['scope_sha256'] ?? '') !== ($analysis['content_fingerprint'] ?? null)) {
            $reasons[] = 'The trusted build record was produced for a different scope or region.';
        }
        if (!is_string($record['tree_sha256'] ?? null) || !hash_equals($record['tree_sha256'], (string) $operation['tree_sha256'])) {
            $reasons[] = 'The trusted checks ran against a different block tree than the one being applied.';
        }
    }

    private static function refuse(array $reasons, array $rematch = []): array
    {
        return ['permitted' => false, 'reasons' => array_values(array_unique($reasons)), 'rematch' => $rematch, 'authorization' => 'none'];
    }

    /** In-process callers that apply content must go through this; it throws instead of returning a flag to ignore. */
    public static function require_permitted(array $manifest, array $analysis, ?array $freshCatalogue, ?array $snapshot, ?callable $recordLookup, string $macKey, ?array $operation = null, ?array $roots = null): array
    {
        $decision = self::evaluate($manifest, $analysis, $freshCatalogue, $snapshot, $recordLookup, $macKey, $operation, $roots);
        if (!$decision['permitted']) {
            throw new \RuntimeException('Content application refused: ' . implode(' ', $decision['reasons']));
        }
        return $decision;
    }
}
