<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Read-only browsing of the blocks this site can actually use, from the runtime manifest (the registered blocks, curated guidance,
 * nesting rules). It is a view over the same catalogue the generator reads, not a second registry. Nothing here changes a block.
 */
final class BlockLibrary
{
    public const DEFAULT_PER_PAGE = 20;
    public const MAX_PER_PAGE = 50;
    private const TEXT_CHARS = 4000;

    /**
     * @param array{search?:string,category?:string,parent?:string,ancestors?:list<string>,post_id?:int,page?:int,per_page?:int} $args
     * @return array{blocks:list<array<string,mixed>>,total:int,page:int,per_page:int,has_more:bool,categories:list<string>}
     */
    public static function search(array $args): array
    {
        $manifest = Plugin::get_manifest_store()->get();
        $blocks = (array) ($manifest['blocks'] ?? []);
        $curated = (new CuratedContext())->selection_index();
        $search = trim((string) ($args['search'] ?? ''));
        $category = (string) ($args['category'] ?? '');
        $perPage = max(1, min(self::MAX_PER_PAGE, (int) ($args['per_page'] ?? self::DEFAULT_PER_PAGE)));
        $page = max(1, (int) ($args['page'] ?? 1));
        $position = self::position($args);
        $allowed = self::allowedInPost((int) ($args['post_id'] ?? 0));

        $categories = [];
        $matches = [];
        foreach ($blocks as $name => $block) {
            $name = (string) $name;
            $categories[(string) ($block['category'] ?? '')] = true;
            if ($category !== '' && (string) ($block['category'] ?? '') !== $category) {
                continue;
            }
            $guide = self::guide($curated, $name);
            if ($search !== '' && stripos(implode(' ', [$name, $block['title'] ?? '', $block['description'] ?? '', implode(' ', (array) ($block['keywords'] ?? [])), $guide['best_for'] ?? '']), $search) === false) {
                continue;
            }
            $matches[] = $name;
        }
        sort($matches);
        $total = count($matches);
        $rows = [];
        foreach (array_slice($matches, ($page - 1) * $perPage, $perPage) as $name) {
            $rows[] = self::row($name, (array) $blocks[$name], self::guide($curated, $name), $blocks, $position, $allowed);
        }
        ksort($categories);
        return ['blocks' => $rows, 'total' => $total, 'page' => $page, 'per_page' => $perPage, 'has_more' => $page * $perPage < $total,
            'categories' => array_values(array_filter(array_map('strval', array_keys($categories)), static fn(string $c): bool => $c !== ''))];
    }

    /**
     * @param array{parent?:string,ancestors?:list<string>,post_id?:int} $args
     * @return array<string,mixed>|null
     */
    public static function get(string $name, array $args = []): ?array
    {
        $manifest = Plugin::get_manifest_store()->get();
        $blocks = (array) ($manifest['blocks'] ?? []);
        if (!isset($blocks[$name])) {
            return null;
        }
        $block = (array) $blocks[$name];
        $guide = self::guide((new CuratedContext())->selection_index(), $name);
        $position = self::position($args);
        $row = self::row($name, $block, $guide, $blocks, $position, self::allowedInPost((int) ($args['post_id'] ?? 0)));
        return $row + [
            'avoid_when' => mb_substr((string) ($guide['avoid_when'] ?? ''), 0, self::TEXT_CHARS),
            'usage_notes' => mb_substr((string) ($block['usage_notes'] ?? ''), 0, self::TEXT_CHARS),
            'configuration' => mb_substr((string) ($block['configuration'] ?? ''), 0, self::TEXT_CHARS),
            'placement' => [
                'parent' => self::rule($block['parent'] ?? null),
                'ancestor' => self::rule($block['ancestor'] ?? null),
                'allowed_blocks' => self::rule($block['allowed_blocks'] ?? null),
                'at_position' => $position === null ? null : BlockPlacement::violations($name, $position['parent'], $position['stack'], $blocks),
            ],
            'supports' => array_values(array_map('strval', (array) ($block['supports'] ?? []))),
            'fields_url' => rest_url('taipb/v1/blocks/fields'),
            'preview' => ['available' => false, 'reason' => 'A rendered example needs a safe, isolated renderer for live block output, which this site does not provide. Nothing is rendered or executed here.'],
        ];
    }

    /**
     * Which tier supplies the block's template now, and whether an upper tier overrides the one that registered it. Relative ids only.
     * A template that cannot be resolved is reported as the registering tier, never as an override.
     *
     * @return array{tier:string,id:string,overridden:bool,registered_in:string}
     */
    public static function provenance(string $name): array
    {
        $descriptor = function_exists('acf_get_block_type') ? acf_get_block_type($name) : false;
        $path = is_array($descriptor) && !empty($descriptor['path']) && is_string($descriptor['path']) ? $descriptor['path'] : '';
        $owners = TierOwners::all(self::frameworkRoot());
        $registered = self::owner($path, $owners);
        $winning = $registered;
        if ($path !== '' && is_array($descriptor) && class_exists('\Timberland\Framework\Blocks')) {
            $template = \Timberland\Framework\Blocks::template_path($descriptor);
            $found = $template !== '' && realpath($template) !== false ? self::owner($template, $owners) : null;
            if ($found !== null && $found['tier'] !== 'unattributed') {
                $winning = $found;
            }
        }
        return ['tier' => $winning['tier'], 'id' => $winning['id'], 'overridden' => $winning['tier'] !== $registered['tier'] || $winning['id'] !== $registered['id'], 'registered_in' => $registered['tier']];
    }

    private static function frameworkRoot(): string
    {
        return class_exists('\Timberland\Framework\Framework') ? (string) realpath(\Timberland\Framework\Framework::packagePath('')) : '';
    }

    /**
     * @param list<array{path:string,tier:string,id:string}> $owners
     * @return array{tier:string,id:string}
     */
    private static function owner(string $file, array $owners): array
    {
        $real = $file === '' ? false : realpath($file);
        return ($real === false ? null : TierOwners::match($real, $owners)) ?? ['tier' => 'unattributed', 'id' => ''];
    }

    /**
     * The position to judge, as /blocks/placeable takes it: `parent` is the immediate container and `ancestors` the open stack above
     * the position, outermost first. When only a stack is given the last entry is the parent, as the validator does.
     *
     * @return array{parent:string,stack:list<string>}|null
     */
    private static function position(array $args): ?array
    {
        $parent = (string) ($args['parent'] ?? '');
        $stack = array_values(array_filter((array) ($args['ancestors'] ?? []), 'is_string'));
        if ($parent === '' && $stack === []) {
            return null;
        }
        if ($parent === '') {
            $parent = (string) end($stack);
        }
        return ['parent' => $parent, 'stack' => $stack];
    }

    /** @return bool|list<string>|null null = not evaluated (no post, or one the user cannot edit); true/false = all/none; a list = only those */
    private static function allowedInPost(int $postId): bool|array|null
    {
        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || !current_user_can('edit_post', $postId)) {
            return null;
        }
        $allowed = get_allowed_block_types(new \WP_Block_Editor_Context(['post' => $post]));
        return is_array($allowed) ? array_values(array_map('strval', $allowed)) : (bool) $allowed;
    }

    /** @param array<string,mixed> $curated @return array<string,mixed> */
    private static function guide(array $curated, string $name): array
    {
        $bare = str_replace('acf/', '', $name);
        $g = $curated[$bare] ?? $curated[$name] ?? [];
        return is_array($g) ? $g : [];
    }

    /** @return list<string> */
    private static function rule(mixed $value): array
    {
        return is_string($value) && $value !== '' ? [$value] : (is_array($value) ? array_values(array_map('strval', $value)) : []);
    }

    /**
     * @param array<string,mixed> $block @param array<string,mixed> $guide @param array<string,mixed> $blocks
     * @param array{parent:string,stack:list<string>}|null $position @param bool|list<string>|null $allowed
     * @return array<string,mixed>
     */
    private static function row(string $name, array $block, array $guide, array $blocks, ?array $position, bool|array|null $allowed): array
    {
        return [
            'name' => $name,
            'title' => (string) ($block['title'] ?? $name),
            'description' => mb_substr((string) ($block['description'] ?? ''), 0, 300),
            'category' => (string) ($block['category'] ?? ''),
            'keywords' => array_values(array_map('strval', (array) ($block['keywords'] ?? []))),
            'is_container' => (bool) ($block['is_container'] ?? false),
            'field_count' => (int) ($block['field_count'] ?? 0),
            'best_for' => mb_substr((string) ($guide['best_for'] ?? ''), 0, 400),
            'provenance' => self::provenance($name),
            'placeable' => $position === null ? null : BlockPlacement::allows($name, $position['parent'], $position['stack'], $blocks),
            'allowed_in_post' => $allowed === null ? null : (is_bool($allowed) ? $allowed : in_array($name, $allowed, true)),
        ];
    }
}
