<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Builds the sealed EFFECTIVE catalogue from an actual runtime registry snapshot (ProjectCatalogueRuntime::capture) and
 * the provisioned source roots, in PHP, so the server can derive editor AND developer candidates without a Node step.
 *
 * It mirrors framework/src/tools/lib/project-catalogue.mjs for every field CatalogueIntegrity::verify re-derives
 * independently (name, variant, guidance, schema, assets, behaviour sources, composition graph, evidence), so a
 * catalogue built here is accepted by the same verifier that rejects forged or resealed ones.
 *
 * Known difference, stated in the catalogue's own limitations: Twig docblock `parameters` and
 * `unresolved_inheritance` are NOT derived here (that needs the framework's pattern-corpus parser); both are empty.
 * Nothing in matching or the developer-result gate reads them.
 */
final class ProjectCatalogueBuilder
{
    private const REF = '~@(atoms|molecules|organisms|templates|pages)/([a-z0-9\~_-]+)/(?:_([a-z0-9\~_-]+)\.tpl\.twig|[\'"]\s*\~)~';
    private const MAX_FILE = 8388608;

    /** @var array<string,array> */
    private array $evidence = [];

    private function __construct(private array $roots)
    {
    }

    /** @param array<string,string> $roots role => directory */
    public static function build(array $snapshot, array $roots): array
    {
        return (new self($roots))->run($snapshot);
    }

    /** Literal pattern references in a Twig source, comments stripped first, in source order. */
    public static function references(string $twig): array
    {
        $live = (string) preg_replace('~\{#[\s\S]*?#\}~', '', $twig);
        $out = [];
        if (preg_match_all(self::REF, $live, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $out[] = ['namespace' => $m[1], 'pattern' => $m[2], 'file' => ($m[3] ?? '') !== '' ? $m[3] : null];
            }
        }
        return $out;
    }

    private function file(mixed $ref): string
    {
        if (!is_array($ref) || !isset($this->roots[$ref['root'] ?? '']) || !is_string($ref['path'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', (string) ($ref['sha256'] ?? ''))
            || str_contains($ref['path'], '\\') || str_starts_with($ref['path'], '/') || array_filter(explode('/', $ref['path']), static fn($p) => $p === '' || $p === '.' || $p === '..')) {
            throw new \RuntimeException('Invalid or unmapped source reference.');
        }
        $root = realpath($this->roots[$ref['root']]);
        $actual = $root ? realpath($root . '/' . $ref['path']) : false;
        if (!$actual || !str_starts_with($actual, $root . DIRECTORY_SEPARATOR) || !is_file($actual) || filesize($actual) > self::MAX_FILE) {
            throw new \RuntimeException('Source escaped its root or exceeds bounds.');
        }
        if (hash_file('sha256', $actual) !== $ref['sha256']) {
            throw new \RuntimeException('Source changed; recapture and rebuild: ' . $ref['root'] . '/' . $ref['path']);
        }
        $this->evidence[$ref['root'] . ':' . $ref['path']] = $ref;
        return $actual;
    }

    private function companion(array $ref, string $name): ?array
    {
        $dir = dirname($ref['path']);
        $relative = ($dir === '.' ? '' : $dir . '/') . $name;
        $root = realpath($this->roots[$ref['root']]);
        $candidate = $root . '/' . $relative;
        if (!file_exists($candidate)) {
            return null;
        }
        $actual = realpath($candidate);
        if (!$actual || !str_starts_with($actual, $root . DIRECTORY_SEPARATOR) || !is_file($actual) || filesize($actual) > self::MAX_FILE) {
            throw new \RuntimeException('Companion escaped its root.');
        }
        $component = $ref['component_path'] ?? null;
        $result = $ref;
        $result['path'] = $relative;
        $result['component_path'] = $component ? ((dirname($component) === '.' ? '' : dirname($component) . '/') . $name) : null;
        $result['sha256'] = hash_file('sha256', $actual);
        $this->file($result);
        return $result;
    }

    /** @return list<string> */
    private function siblings(string $actual, callable $keep): array
    {
        $names = [];
        foreach (scandir(dirname($actual)) ?: [] as $name) {
            if (is_file(dirname($actual) . '/' . $name) && $keep($name)) {
                $names[] = $name;
            }
        }
        sort($names, SORT_STRING);
        return $names;
    }

    private function run(array $snapshot): array
    {
        if (($snapshot['version'] ?? null) !== '1.0.0' || empty($snapshot['project']['job_id']) || !is_array($snapshot['editor']['blocks'] ?? null) || !is_array($snapshot['developer']['patterns'] ?? null)) {
            throw new \RuntimeException('Invalid runtime snapshot.');
        }
        $patterns = $snapshot['developer']['patterns'];
        if (count($patterns) > 2000) {
            throw new \RuntimeException('Pattern catalogue exceeds bounds.');
        }
        $byVirtual = [];
        foreach ($patterns as $item) {
            if (!preg_match('~^@(protons|atoms|molecules|organisms|templates|pages)/[a-zA-Z0-9_./\~-]+\.tpl\.twig$~D', (string) ($item['virtual'] ?? '')) || ($item['id'] ?? '') !== 'twig:' . $item['virtual'] || isset($byVirtual[$item['virtual']])) {
                throw new \RuntimeException('Invalid or duplicate virtual template identity.');
            }
            $c0 = $item['candidates'][0] ?? null;
            if (!is_array($c0) || $c0['root'] !== $item['source']['root'] || $c0['path'] !== $item['source']['path'] || $c0['sha256'] !== $item['source']['sha256']) {
                throw new \RuntimeException('Winner must be the first resolver candidate.');
            }
            $byVirtual[$item['virtual']] = $this->file($item['source']);
            foreach ($item['candidates'] as $candidate) {
                $this->file($candidate);
            }
        }
        $guides = [];
        foreach ($snapshot['developer']['guidance_sources'] ?? [] as $ref) {
            $decoded = json_decode((string) file_get_contents($this->file($ref)), true);
            $guides[] = ['ref' => $ref, 'entries' => is_array($decoded['patterns'] ?? null) ? $decoded['patterns'] : []];
        }
        $entries = [];
        foreach ($patterns as $item) {
            $actual = $byVirtual[$item['virtual']];
            $base = (string) preg_replace('/\.tpl\.twig$/D', '', (string) preg_replace('/^_/', '', basename($actual)));
            $guidance = ['text' => null, 'source' => null, 'inherited' => false, 'review_required' => false];
            foreach ($item['candidates'] as $candidate) {
                $guide = null;
                foreach ($guides as $g) {
                    if (($g['ref']['owner']['tier'] ?? null) === ($candidate['owner']['tier'] ?? 0) && ($g['ref']['owner']['id'] ?? null) === ($candidate['owner']['id'] ?? 0)) {
                        $guide = $g;
                        break;
                    }
                }
                $row = null;
                foreach ($guide['entries'] ?? [] as $candidateRow) {
                    if (is_array($candidateRow) && ($candidateRow['template'] ?? null) === $candidate['component_path']) {
                        $row = $candidateRow;
                        break;
                    }
                }
                if ($row !== null && ($row['guidance'] ?? null) !== null) {
                    $inherited = $candidate['root'] !== $item['source']['root'] || $candidate['path'] !== $item['source']['path'];
                    $guidance = ['text' => $row['guidance'], 'source' => $guide['ref'], 'inherited' => $inherited, 'review_required' => $inherited];
                    break;
                }
            }
            $schema = $this->companion($item['source'], $base . '.schema.json');
            $assets = [];
            foreach ($this->siblings($actual, static fn($n) => (bool) preg_match('/\.(?:scss|js)$/D', $n) && !str_ends_with($n, '.min.js')) as $n) {
                $assets[] = $this->companion($item['source'], $n);
            }
            $upstream = null;
            foreach (array_slice($item['candidates'], 1) as $candidate) {
                if ($candidate['root'] !== $item['source']['root'] || $candidate['path'] !== $item['source']['path']) {
                    $upstream = $candidate;
                    break;
                }
            }
            if ($upstream !== null) {
                $upstreamAssets = [];
                foreach ($this->siblings($this->file($upstream), static fn($n) => str_ends_with($n, '.js') && !str_ends_with($n, '.min.js')) as $n) {
                    $upstreamAssets[] = $this->companion($upstream, $n);
                }
            } else {
                $upstreamAssets = array_values(array_filter($assets, static fn($a) => str_ends_with($a['path'], '.js')));
            }
            $refs = [];
            foreach (self::references((string) file_get_contents($actual)) as $ref) {
                $prefix = '@' . $ref['namespace'] . '/' . $ref['pattern'] . '/';
                $target = $ref['file'] !== null ? $prefix . '_' . $ref['file'] . '.tpl.twig' : null;
                $candidates = [];
                if ($target === null) {
                    foreach ($patterns as $p) {
                        if (str_starts_with($p['virtual'], $prefix)) {
                            $candidates[] = $p['id'];
                        }
                    }
                }
                $refs[] = $ref + ['kind' => $target ? 'literal' : 'dynamic', 'target' => $target && isset($byVirtual[$target]) ? 'twig:' . $target : null,
                    'candidates' => $candidates, 'resolved' => (bool) ($target && isset($byVirtual[$target]))];
            }
            $schemaCandidates = [];
            foreach ($item['candidates'] as $candidate) {
                $c = $this->companion($candidate, $base . '.schema.json');
                if ($c) {
                    $schemaCandidates[] = $c;
                }
            }
            $entries[$item['id']] = $item + ['name' => $base, 'variant_of' => str_contains($base, '~') ? explode('~', $base)[0] : null, 'editor_placeable' => false,
                'parameters' => [], 'unresolved_inheritance' => [], 'guidance' => $guidance, 'schema' => $schema,
                'schema_status' => $schema ? 'present-unvalidated' : 'missing-at-effective-template-owner', 'schema_candidates' => $schemaCandidates, 'assets' => $assets,
                'behaviour' => ['status' => 'inspect-guidance-and-source', 'source_assets' => $upstreamAssets],
                'references' => $refs, 'composes' => array_values(array_unique(array_filter(array_column($refs, 'target')))), 'composed_by' => [], 'used_by' => []];
        }
        foreach ($entries as $item) {
            foreach ($item['composes'] as $target) {
                $entries[$target]['composed_by'][] = $item['id'];
            }
        }
        $consumers = [];
        foreach ($snapshot['developer']['consumers'] ?? [] as $consumer) {
            $refs = self::references((string) file_get_contents($this->file($consumer['source'])));
            $targets = [];
            foreach ($refs as $ref) {
                $target = $ref['file'] !== null ? 'twig:@' . $ref['namespace'] . '/' . $ref['pattern'] . '/_' . $ref['file'] . '.tpl.twig' : null;
                if ($target !== null && isset($entries[$target])) {
                    $entries[$target]['used_by'][] = $consumer['id'];
                    $targets[] = $target;
                }
            }
            $consumers[] = $consumer + ['references' => $refs, 'uses' => array_values(array_unique($targets))];
        }
        foreach ($snapshot['editor']['blocks'] as $block) {
            foreach (['source', 'template'] as $key) {
                if (!empty($block[$key])) {
                    $this->file($block[$key]);
                }
            }
        }
        foreach ($snapshot['editor']['registered_patterns'] ?? [] as $pattern) {
            if (!empty($pattern['source_file'])) {
                $this->file($pattern['source_file']);
            }
        }
        foreach ($entries as &$entry) {
            foreach (['composed_by', 'used_by'] as $key) {
                $entry[$key] = array_values(array_unique($entry[$key]));
                sort($entry[$key], SORT_STRING);
            }
        }
        unset($entry);
        ksort($entries, SORT_STRING);
        // Reject a concurrent edit rather than combine metadata read from different file states.
        foreach (array_values($this->evidence) as $ref) {
            $this->file($ref);
        }
        $measured = $snapshot;
        unset($measured['project']['job_id']);
        ksort($this->evidence, SORT_STRING);
        return CatalogueIntegrity::seal(['version' => '1.0.0', 'project' => $snapshot['project'], 'runtime_snapshot_sha256' => CatalogueIntegrity::digest($measured),
            'developer' => ['patterns' => array_values($entries), 'consumers' => $consumers], 'editor' => $snapshot['editor'], 'source_evidence' => array_values($this->evidence),
            'limitations' => array_merge((array) ($snapshot['limitations'] ?? []), [
                'Composition edges are literal references, not proof of conditional execution. Dynamic references list candidates without guessing a variant.',
                'Twig docblock parameters and unresolved_inheritance are not derived by the server-side builder (empty); use the framework builder when they matter.',
                'This catalogue and matching plans grant no permission to write or promote.'])]);
    }
}
