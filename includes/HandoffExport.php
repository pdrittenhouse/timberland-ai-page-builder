<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read-only, deterministic preparation for the manual UI handoff.
 *
 * Takes the ALREADY-NARROWED sections the browser chose to export and derives, from the site's own
 * catalogue and the existing lexical matcher (BlockRelevance), what was selected, what was rejected and why,
 * which sections have no candidate, and the structured work / acceptance criteria that follow. Nothing here
 * writes, saves, publishes or calls a model; model-reported gaps never enter this analysis.
 *
 * Best-effort text sanitisation only: it removes common credential shapes and does not promise to find every secret.
 */
final class HandoffExport
{
    public const VERSION = 'taipb-handoff-analysis/1';
    public const SCOPES = ['site', 'page', 'section', 'component', 'targeted-edit'];
    private const MAX_SECTIONS = 50;
    private const MAX_CANDIDATES = 8;
    private const INTERACTION = '/\b(carousel|slider|tabs?|accordion|modal|dialog|menu|toggle|form|filter|search|dropdown|lightbox|video)\b/i';
    private const ASSET_KEY = '/(image|img|photo|picture|logo|icon|video|src|thumbnail|avatar|background)/i';

    /**
     * Mirrors the browser's sanitizeText (src/utils/developmentHandoff.mjs) for the credential shapes it covers.
     * tests/fixtures/handoff-redaction-corpus.json pins both implementations to the same synthetic cases.
     */
    public static function sanitize(string $text): string
    {
        $key = '(?:[a-z0-9]+[_-])*(?:api[_-]?key|apikey|password|passwd|secret|client[_-]?secret|private[_-]?key|access[_-]?token|refresh[_-]?token|id[_-]?token|auth[_-]?token|figma[_-]?token|nonce|authorization|signature)';
        $value = '("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|\[redacted(?: private key)?\]|[^ \t\n\x0B\f\r,;&}\]]+)';
        $phraseKeys = '(?:[a-z0-9]+[_-])*(?:password|passwd|passphrase|secret|client[_-]?secret|private[_-]?key|secret[_-]?access[_-]?key)';
        $phraseValue = '("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'|\[redacted(?: private key)?\]|[^ \t\n\x0B\f\r,;&}\]]+(?:[ \t]+[^ \t\n\x0B\f\r,;&}\]]+)*)';
        $secretLike = '[A-Za-z0-9/+=_-]';
        $text = (string) preg_replace('/-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)/', '[redacted private key]', $text);
        $text = (string) preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i', 'Bearer [redacted]', $text);
        $text = (string) preg_replace('/\bauthorization\s*[:=]\s*(?:basic|token)\s+\S+/i', 'authorization=[redacted]', $text);
        $text = (string) preg_replace('/\b(?:sk-(?:proj-|ant-)?[A-Za-z0-9_-]{16,}|figd_[A-Za-z0-9_-]{16,}|(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}|(?:AKIA|ASIA)[0-9A-Z]{16}|xox[abprs]-[A-Za-z0-9-]{10,}|AIza[0-9A-Za-z_-]{30,}|eyJ[A-Za-z0-9_-]{8,}\.eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{4,})\b/', '[redacted]', $text);
        // Whole application passwords first (same order as the browser sanitizer): a keyed rule would otherwise leave five of six groups.
        // Value classes use the explicit ASCII whitespace set [ \t\n\x0B\f\r], matching the browser's explicit class; \x0B because PCRE's \v is wider than JS's.
        $text = (string) preg_replace_callback('~\b[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){5}\b~', static function (array $m): string {
            $groups = explode(' ', $m[0]);
            $random = false;
            foreach ($groups as $g) {
                if (preg_match('/[0-9]/', $g) === 1 || preg_match('/[a-z][A-Z]/', $g) === 1) {
                    $random = true;
                }
            }
            $caps = false;
            $lower = false;
            foreach ($groups as $g) {
                $caps = $caps || preg_match('/^[A-Z]{4}$/', $g) === 1;
                $lower = $lower || preg_match('/^[a-z]{4}$/', $g) === 1;
            }
            return $random || ($caps && $lower) ? '[redacted]' : $m[0];
        }, $text);
        $text = (string) preg_replace_callback('~(["\']?)\b(' . $phraseKeys . ')\1(\s*[:=][ \t]*)' . $phraseValue . '~i', static fn(array $m): string => $m[1] . $m[2] . $m[1] . $m[3] . ($m[1] !== '' ? '"[redacted]"' : '[redacted]'), $text);
        $text = (string) preg_replace_callback('~(["\']?)\b(' . $key . ')\1(\s*[:=]\s*)' . $value . '~i', static fn(array $m): string => str_starts_with($m[4], '[redacted') ? $m[0] : $m[1] . $m[2] . $m[1] . $m[3] . ($m[1] !== '' ? '"[redacted]"' : '[redacted]'), $text);
        $text = (string) preg_replace('~(\b(?:password|passwd|passphrase|passcode|secret|api[ _-]?key)[ \t]+(?:is|was)[ \t]+)' . $phraseValue . '~i', '$1[redacted]', $text);
        $text = (string) preg_replace('~(\b(?:(?:[Ss]ecret|SECRET)(?:[ _-](?:(?:[Aa]ccess|ACCESS)[ _-])?(?:[Kk]ey|KEY))?|[Pp]assword|PASSWORD|[Pp]asswd|PASSWD)[ \t]+)(?=' . $secretLike . '*[A-Z])(?=' . $secretLike . '*[a-z])(?=' . $secretLike . '*[0-9/+=])' . $secretLike . '{20,}(?!' . $secretLike . ')~', '$1[redacted]', $text);
        return (string) preg_replace_callback('/"token"\s*:\s*' . $value . '|\btoken=' . $value . '/i', static fn(array $m): string => str_starts_with($m[0], '"') ? '"token": "[redacted]"' : 'token=[redacted]', $text);
    }

    private static function clean(mixed $value, int $depth = 0): mixed
    {
        if ($depth > 12) {
            throw new \RuntimeException('Handoff payload is nested too deeply.');
        }
        if (is_string($value)) {
            return self::sanitize($value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = self::clean($item, $depth + 1);
            }
            return $out;
        }
        return is_scalar($value) || $value === null ? $value : null;
    }

    /** Build lexical entries from the generation manifest (the editor-placeable ACF blocks this stack can compose). */
    public static function entries_from_manifest(array $manifest): array
    {
        $entries = [];
        foreach ((array) ($manifest['blocks'] ?? []) as $name => $block) {
            if (!is_array($block)) {
                continue;
            }
            $entries['block:' . $name] = ['id' => 'block:' . $name, 'name' => (string) $name, 'title' => (string) ($block['title'] ?? ''),
                'description' => (string) ($block['description'] ?? ''), 'keywords' => (array) ($block['keywords'] ?? []), 'parent' => (array) ($block['parent'] ?? []),
                'surface' => 'editor'];
        }
        return $entries;
    }

    /** Identity of whichever catalogue produced the entries. A manifest digest is not a sealed registry snapshot, and says so. */
    public static function manifest_identity(array $entries): array
    {
        $shape = [];
        foreach ($entries as $id => $entry) {
            $shape[$id] = [$entry['title'], $entry['description'], $entry['keywords'], $entry['parent']];
        }
        ksort($shape);
        return ['catalogue_source' => 'generation-manifest', 'fingerprint' => CatalogueIntegrity::digest(['blocks' => $shape])];
    }

    public static function sealed_entries(array $catalogue): array
    {
        $out = [];
        foreach (MatchingPlan::entries($catalogue) as $id => $entry) {
            $out[$id] = $entry + ['parent' => []];
            $out[$id]['parent'] = (array) ($entry['parent'] ?? []);
        }
        return $out;
    }

    private static function strings(mixed $value, array &$out, int $budget = 2000): void
    {
        if (is_string($value)) {
            $out[] = $value;
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                if (strlen(implode(' ', $out)) > $budget) {
                    return;
                }
                self::strings($item, $out, $budget);
            }
        }
    }

    private static function assets(mixed $content, int $index, string $path = ''): array
    {
        $found = [];
        if (!is_array($content)) {
            return $found;
        }
        foreach ($content as $key => $value) {
            $here = $path === '' ? (string) $key : $path . '.' . $key;
            if (is_array($value)) {
                array_push($found, ...self::assets($value, $index, $here));
            } elseif (preg_match(self::ASSET_KEY, (string) $key) && !(is_int($value) && $value > 0)) {
                $found[] = ['kind' => 'asset', 'section_index' => $index, 'path' => $here, 'status' => 'unresolved',
                    'summary' => 'No media-library attachment id is known for this asset; supply it, do not guess one.'];
            }
        }
        return $found;
    }

    /**
     * @param array $input   Validated browser payload: scope, target_text, post_id, selected_patterns, sections[{index,intent,content?}]
     * @param array $entries id => entry (see entries_from_manifest / sealed_entries)
     * @param array $identity ['catalogue_source','fingerprint', optional 'page_content_sha256']
     * @param array $bind     optional authoritative bindings folded into the hashed analysis: 'bindings' (project/target/runtime identities),
     *                        'excluded' (id => reason for catalogue entries that exist but are unavailable here), 'guidance' (id => text)
     */
    public static function prepare(array $input, array $entries, array $identity, array $bind = []): array
    {
        $input = self::clean($input);
        if (!in_array($input['scope'] ?? '', self::SCOPES, true)) {
            throw new \InvalidArgumentException('Unknown handoff scope.');
        }
        $sections = $input['sections'] ?? [];
        if (!is_array($sections) || !array_is_list($sections) || count($sections) > self::MAX_SECTIONS) {
            throw new \InvalidArgumentException('Handoff sections must be a bounded list.');
        }
        $selectedIds = array_values(array_filter((array) ($input['selected_patterns'] ?? []), 'is_string'));
        $selected = $rejected = $gaps = $work = $acceptance = $unresolved = $regions = $candidates = $guidance = [];
        $excluded = is_array($bind['excluded'] ?? null) ? $bind['excluded'] : [];
        $known = [];
        foreach ($selectedIds as $raw) {
            $id = isset($entries[$raw]) ? $raw : (isset($entries['block:' . $raw]) ? 'block:' . $raw : null);
            if ($id === null) {
                $unavailable = isset($excluded[$raw]) || isset($excluded['block:' . $raw]);
                $gaps[] = ['derived_by' => 'matching', 'kind' => $unavailable ? 'selected-unavailable' : 'selected-not-registered', 'section_index' => null, 'candidate' => $raw,
                    'summary' => $unavailable ? 'A selected pattern exists but is unavailable in this editor context: ' . (string) ($excluded[$raw] ?? $excluded['block:' . $raw]) : 'A selected pattern id is not present in the current catalogue.', 'absence_established' => false];
            } else {
                $known[$id] = true;
            }
        }
        foreach ($sections as $position => $section) {
            if (!is_array($section)) {
                throw new \InvalidArgumentException('Each handoff section must be an object.');
            }
            $index = is_int($section['index'] ?? null) ? $section['index'] : $position;
            $intent = is_string($section['intent'] ?? null) ? $section['intent'] : '';
            $texts = [$intent];
            self::strings($section['content'] ?? [], $texts);
            $query = substr(trim(implode(' ', $texts)), 0, 4000);
            $ranked = $query === '' ? [] : BlockRelevance::rank_candidates(array_values($entries), $query);
            $sectionSelected = [];
            foreach ($ranked as $rank) {
                if (isset($known[$rank['id']])) {
                    $sectionSelected[$rank['id']] = $rank['score'];
                }
            }
            $top = $ranked[0]['score'] ?? 0;
            foreach (array_slice($ranked, 0, self::MAX_CANDIDATES) as $rank) {
                $surface = (string) ($entries[$rank['id']]['surface'] ?? 'editor');
                $candidates[$index][$surface][] = ['id' => $rank['id'], 'score' => $rank['score'], 'title' => (string) ($entries[$rank['id']]['title'] ?? ''), 'selected' => isset($sectionSelected[$rank['id']])];
                $text = (string) ($bind['guidance'][$rank['id']] ?? '');
                if ($text !== '') {
                    $guidance[$rank['id']] = self::sanitize($text);
                }
                if (isset($sectionSelected[$rank['id']])) {
                    continue;
                }
                $rejected[] = ['id' => $rank['id'], 'section_index' => $index, 'score' => $rank['score'],
                    'reason' => $sectionSelected
                        ? sprintf('Ranked as a lexical candidate (score %d) but not among the selected patterns for this section.', $rank['score'])
                        : sprintf('Lexical candidate (score %d, best %d) that no pattern selection chose; no selection reason was recorded, review before discarding.', $rank['score'], $top)];
            }
            foreach ($sectionSelected as $id => $score) {
                $selected[] = ['id' => $id, 'section_index' => $index, 'score' => $score, 'title' => (string) ($entries[$id]['title'] ?? '')];
                $missingParents = array_diff((array) ($entries[$id]['parent'] ?? []), array_map(static fn($s) => (string) ($entries[$s]['name'] ?? ''), array_keys($sectionSelected)));
                if ($missingParents) {
                    $unresolved[] = ['kind' => 'dependency', 'section_index' => $index, 'summary' => sprintf('%s may only be placed inside: %s. Add or confirm the container.', $id, implode(', ', $missingParents))];
                }
                $work[] = ['kind' => 'configuration', 'section_index' => $index, 'summary' => sprintf('Configure %s for section %d from the design content.', $id, $index + 1), 'candidate' => $id];
            }
            if (!$sectionSelected && !$ranked) {
                $gaps[] = ['derived_by' => 'matching', 'kind' => 'no-lexical-candidate', 'section_index' => $index, 'summary' => sprintf('No catalogue entry matched section %d ("%s"). Browse the catalogue before declaring a component absent.', $index + 1, mb_substr($intent, 0, 120)),
                    'absence_established' => false];
                $work[] = ['kind' => 'development', 'section_index' => $index, 'summary' => sprintf('Section %d has no matching component: review, then extend or create one in the child theme.', $index + 1)];
            } elseif (!$sectionSelected) {
                $gaps[] = ['derived_by' => 'matching', 'kind' => 'candidates-not-selected', 'section_index' => $index, 'summary' => sprintf('Section %d has %d lexical candidate(s) but none was selected; choose one or justify a new component.', $index + 1, count($ranked)), 'absence_established' => false];
                $work[] = ['kind' => 'development', 'section_index' => $index, 'summary' => sprintf('Section %d: choose among the listed rejected candidates or develop a new component.', $index + 1)];
            }
            $fields = is_array($section['content'] ?? null) ? array_slice(array_map('strval', array_keys($section['content'])), 0, 30) : [];
            $work[] = ['kind' => 'content', 'section_index' => $index, 'summary' => sprintf('Confirm content for section %d%s.', $index + 1, $fields ? ' (fields: ' . implode(', ', $fields) . ')' : '')];
            $kinds = ['render', 'visual', 'accessibility', 'performance'];
            if (preg_match(self::INTERACTION, $query)) {
                $kinds[] = 'functional';
            }
            if (!$sectionSelected) {
                $kinds[] = 'contract';
            }
            foreach ($kinds as $kind) {
                $acceptance[] = ['kind' => $kind, 'section_index' => $index, 'basis' => 'deterministic template', 'description' => sprintf('Section %d passes the %s check against the original design reference.', $index + 1, $kind)];
            }
            array_push($unresolved, ...self::assets($section['content'] ?? [], $index));
            $regions[] = ['index' => $index, 'intent' => mb_substr($intent, 0, 300), 'status' => $sectionSelected ? 'matched' : 'needs-review', 'selected' => array_keys($sectionSelected), 'candidate_count' => count($ranked)];
        }
        if (!$sections) {
            $work[] = ['kind' => 'content', 'section_index' => null, 'summary' => 'No plan sections were exported; the developer must derive regions from the design reference.'];
            $unresolved[] = ['kind' => 'plan', 'summary' => 'No plan content is included for this scope.'];
        }
        $analysis = ['version' => self::VERSION, 'status' => 'ok', 'scope' => $input['scope'], 'catalogue_source' => $identity['catalogue_source'], 'catalogue_fingerprint' => $identity['fingerprint'],
            'content_fingerprint' => CatalogueIntegrity::digest(['sections' => $sections, 'scope' => $input['scope']]),
            'page_content_sha256' => $identity['page_content_sha256'] ?? null,
            'bindings' => $bind['bindings'] ?? null,
            'candidates' => $candidates, 'guidance' => $guidance, 'exclusions' => array_slice(self::exclusion_rows($excluded), 0, 200),
            'requires_development' => (bool) array_filter($work, static fn($w) => ($w['kind'] ?? '') === 'development'),
            'selected' => $selected, 'rejected' => array_slice($rejected, 0, 100), 'gaps' => $gaps, 'regions' => $regions, 'work' => $work,
            'acceptance_criteria' => $acceptance, 'unresolved' => $unresolved,
            'limitations' => ['Lexical retrieval hints: a missing match never establishes that a component is absent.', 'Nothing was saved, published or sent to a model.']];
        $analysis['analysis_sha256'] = self::hash($analysis);
        return $analysis;
    }

    private static function exclusion_rows(array $excluded): array
    {
        $rows = [];
        foreach ($excluded as $id => $reason) {
            $rows[] = ['id' => (string) $id, 'reason' => (string) $reason];
        }
        return $rows;
    }

    /**
     * Matching derived from the SEALED EFFECTIVE catalogue: editor AND developer candidates, eligibility exclusions and guidance
     * come from the verified catalogue, and the analysis is bound to the actual project, target, content and catalogue identities.
     * Model-reported gaps never enter; every gap here is derived_by 'matching'.
     *
     * @param array $catalogue sealed + verified (see HandoffCatalogue::effective)
     * @param array $target    ['post_id'=>int,'post_type'=>string,'page_content_sha256'=>?string]
     */
    public static function prepare_from_catalogue(array $input, array $catalogue, array $target): array
    {
        $all = self::sealed_entries($catalogue);
        $entries = $excluded = $guidance = [];
        foreach ($all as $id => $entry) {
            if (MatchingPlan::eligible($entry, $catalogue)) {
                $entries[$id] = $entry;
                $text = $entry['surface'] === 'developer' ? ($entry['guidance']['text'] ?? '') : ($entry['guidance'] ?? '');
                if (is_string($text) && $text !== '') {
                    $guidance[$id] = $text;
                }
            } else {
                $excluded[$id] = ($entry['allowed_in_context'] ?? true) === false ? 'Not allowed in this editor context.' : (($entry['inserter'] ?? true) === false ? 'Not offered by the inserter.' : 'Depends on a block that is unavailable in this editor context.');
            }
        }
        $project = (array) ($catalogue['project'] ?? []);
        unset($project['job_id']);
        $bindings = ['project' => $project, 'target' => ['post_id' => (int) ($target['post_id'] ?? 0), 'post_type' => (string) ($target['post_type'] ?? ''), 'page_content_sha256' => $target['page_content_sha256'] ?? null],
            'runtime_snapshot_sha256' => (string) ($catalogue['runtime_snapshot_sha256'] ?? '')];
        return self::prepare($input, $entries, ['catalogue_source' => 'sealed-effective-catalogue', 'fingerprint' => (string) $catalogue['fingerprint'],
            'page_content_sha256' => $target['page_content_sha256'] ?? null], ['bindings' => $bindings, 'excluded' => $excluded, 'guidance' => $guidance]);
    }

    public static function hash(array $analysis): string
    {
        // `workflow` is the server's per-user state returned beside the analysis (it carries a nonce); it is not part of the analysis.
        unset($analysis['analysis_sha256'], $analysis['workflow']);
        return CatalogueIntegrity::digest($analysis);
    }
}
