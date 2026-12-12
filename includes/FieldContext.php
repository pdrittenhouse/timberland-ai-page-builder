<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Bounded projection of authoritative field/schema data. Missing metadata stays unknown. */
final class FieldContext
{
    public static function select(array $block, array $selection = [], ?array $schema = null): array
    {
        foreach (['fields', 'categories'] as $key) {
            if (isset($selection[$key]) && (!is_array($selection[$key]) || !array_is_list($selection[$key])
                || count($selection[$key]) > ('fields' === $key ? 60 : 8)
                || count(array_filter($selection[$key], 'is_string')) !== count($selection[$key]))) {
                throw new \RuntimeException('Field selection must be a bounded list of strings.');
            }
        }
        foreach (['limit', 'offset'] as $key) {
            if (isset($selection[$key]) && (!is_numeric($selection[$key]) || (int) $selection[$key] < ('limit' === $key ? 1 : 0))) {
                throw new \RuntimeException('Invalid field selection pagination.');
            }
        }
        $wanted = array_slice((array) ($selection['fields'] ?? []), 0, 60);
        $categories = array_slice((array) ($selection['categories'] ?? []), 0, 8);
        $limit = max(1, min(60, (int) ($selection['limit'] ?? 24)));
        $offset = max(0, (int) ($selection['offset'] ?? 0));
        $fields = [];
        $missing = [];
        $candidates = [];
        foreach ((array) ($block['field_key_map'] ?? []) as $name => $key) {
            $type = $block['field_type_map'][$name] ?? 'unknown';
            if ('clone' === $type) {
                continue;
            }
            $category = self::category($name, $type);
            if ([] !== $wanted && !in_array($name, $wanted, true)) {
                continue;
            }
            if ([] !== $categories && !in_array($category, $categories, true)) {
                continue;
            }
            // With no selection, prefer content and functional selectors. Other categories
            // remain discoverable through an explicit category or exact field request.
            if ([] === $wanted && [] === $categories && !in_array($category, ['content', 'functional'], true)) {
                continue;
            }
            $candidates[$name] = [$key, $type, $category];
        }
        foreach ($wanted as $name) {
            if (!isset($candidates[$name])) {
                $missing[] = $name;
            }
        }
        foreach (array_slice($candidates, $offset, $limit, true) as $name => [$key, $type, $category]) {
            $definition = function_exists('acf_get_field') ? acf_get_field($key) : null;
            $definition = is_array($definition) ? $definition : [];
            $storage = isset($schema['properties'][$name]) ? self::storage($schema['properties'][$name]) : null;
            $unset_allowed = false;
            if (is_array($storage) && isset($storage['anyOf'])) {
                $branches = [];
                foreach ($storage['anyOf'] as $branch) {
                    if (isset($branch['enum']) && [] === array_diff($branch['enum'], [false, '', 'null', null])) {
                        $unset_allowed = true;
                    } else {
                        $branches[] = $branch;
                    }
                }
                $storage = 1 === count($branches) ? $branches[0] : ['anyOf' => $branches];
            }
            $conditions = $definition['conditional_logic'] ?? null;
            $reverse = array_flip((array) ($block['field_key_map'] ?? []));
            if (is_array($conditions)) {
                foreach ($conditions as &$group) {
                    if (!is_array($group)) { continue; }
                    foreach ($group as &$condition) {
                        if (is_array($condition) && isset($condition['field'])) {
                            $condition['field'] = $reverse[$condition['field']] ?? null;
                        }
                    }
                    unset($condition);
                }
                unset($group);
            }
            $field = [
                'name' => $name, 'type' => $type, 'category' => $category,
                'choices' => isset($definition['choices']) ? array_keys($definition['choices']) : ($storage['enum'] ?? null),
                'default' => $definition['default_value'] ?? ($storage['default'] ?? null),
                'conditions' => $conditions,
                'default_known' => array_key_exists('default_value', $definition) || (is_array($storage) && array_key_exists('default', $storage)),
                'storage' => $storage, 'unset_allowed' => $unset_allowed,
                'metadata_complete' => [] !== $definition && null !== $storage,
            ];
            // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure contract byte-size bound; no HTML output.
            if (strlen((string) json_encode($field)) > 6144) {
                $fields[] = ['name' => $name, 'type' => $type, 'unavailable' => 'Field contract exceeds 6144 bytes; narrower schema support is required.'];
            } else {
                $fields[] = $field;
            }
        }
        return [
            'fields' => $fields, 'missing' => $missing, 'total' => count($candidates),
            'next_offset' => $offset + $limit < count($candidates) ? $offset + $limit : null,
            'categories' => ['content', 'functional', 'layout', 'style', 'behaviour'],
        ];
    }

    private static function storage(array $schema): array
    {
        // x-tl-acf-key and other internal annotations are not generation data.
        $out = [];
        foreach ($schema as $key => $value) {
            if (str_starts_with($key, 'x-') || in_array($key, ['$id', '$schema', 'description', 'title'], true)) {
                continue;
            }
            if (is_array($value)) {
                $value = array_map(static fn($item) => is_array($item) ? self::storage($item) : $item, $value);
            }
            $out[$key] = $value;
        }
        return $out;
    }

    public static function category(string $name, string $type): string
    {
        if (preg_match('/(?:lazy|priorit|autoplay|modal|collapse|sticky|animation)/', $name)) {
            return 'behaviour';
        }
        if (preg_match('/(?:padding|margin|color|colour|font|border|shadow|opacity)/', $name)) {
            return 'style';
        }
        if (preg_match('/(?:width|height|align|breakpoint|display|position|gap|column)/', $name)) {
            return 'layout';
        }
        return in_array($type, ['select', 'radio', 'button_group', 'true_false', 'number', 'range'], true) ? 'functional' : 'content';
    }
}
