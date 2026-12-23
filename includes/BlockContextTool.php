<?php

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The tool a generation uses to fetch block field detail on demand.
 *
 * **The problem it replaces.** The prompt used to guess which blocks a request needed by keyword
 * and inline every field of each. Measured on "Add a hero with a headline": 9 blocks, 4,194
 * tokens, 69% of the prompt -- and 2,471 of those tokens were blocks the request could not use
 * (`promo`, `jumbotron`, `table-head`, `table-cell`). The model now asks for what it needs, so
 * nothing is spent on a guess.
 *
 * **Plural on purpose.** `slugs` is an array so one call covers a whole page. The round-trip count
 * was the main cost of letting the model fetch, and batching removes it: a seven-block page is one
 * fetch turn, not seven.
 *
 * **Withholding is reported, never silent.** When the budget cannot afford a block's fields, the
 * result says so BY NAME and the block is removed from what the model may use. Leaving it in play
 * with no field list is the exact failure that produced `jumbotron_container` and
 * `jumbotron_fluid` -- field names invented for a block the model had never been shown. A model
 * told "this block is unavailable" can report a gap; a model shown nothing invents.
 */
class BlockContextTool
{
    public const NAME = 'get_block_fields';

    /** @var array<string, mixed> */
    private array $manifest;

    private PromptBudget $budget;

    private PromptBuilder $prompt_builder;

    /** Upper bound for each one-line note this tool writes about a slug (names are cut to 64 characters). */
    private const NOTE_BYTES = 400;

    /** Largest result one call may return, or null for no limit. Blocks that would not fit are neither served nor charged to the budget. */
    private ?int $max_bytes;

    /** @var array<int, string> Blocks the model asked for and was given. */
    private array $served = [];
    private array $requests = [];

    /** @var array<int, string> Blocks the model asked for that do not exist. */
    private array $unknown = [];

    /**
     * @param array<string, mixed> $manifest
     */
    public function __construct(array $manifest, PromptBudget $budget, PromptBuilder $prompt_builder, ?int $max_bytes = null)
    {
        $this->max_bytes = $max_bytes;
        $this->manifest = $manifest;
        $this->budget = $budget;
        $this->prompt_builder = $prompt_builder;
    }

    /**
     * The provider-neutral tool definition.
     *
     * @return array{name: string, description: string, input_schema: array<string, mixed>}
     */
    public function definition(): array
    {
        return [
            'name' => self::NAME,
            'description' =>
                'Get the exact field names and accepted values for one or more blocks. '
                . 'Fetch each intended block before writing markup; request additional fields/categories/pages as needed. '
                . 'You may only write fields this tool has returned for a block -- a field name '
                . 'that looks plausible but was not returned will be rejected.',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'fields' => ['type' => 'array', 'maxItems' => 60, 'items' => ['type' => 'string']],
                    'categories' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['content', 'functional', 'layout', 'style', 'behaviour']]],
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'slugs' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'Block slugs from the catalog, with or without the `acf/` prefix.',
                    ],
                ],
                'required' => ['slugs'],
            ],
        ];
    }

    /**
     * Answer a tool call.
     *
     * Never throws. An unknown tool name or a bad argument comes back as text the model can act
     * on, because a model that can see its mistake corrects it on the next turn, while an
     * exception ends the generation.
     *
     * @param array<string, mixed> $input
     */
    public function dispatch(string $name, array $input): string
    {
        if ($name !== self::NAME) {
            return "Unknown tool `{$name}`. The only available tool is `" . self::NAME . '`.';
        }

        $slugs = $input['slugs'] ?? null;

        if (!is_array($slugs) || $slugs === []) {
            return 'The `slugs` argument is required and must be a non-empty array of block slugs.';
        }

        $sections = [];

        if (count($slugs) > 12 || count((array) ($input['fields'] ?? [])) > 60) {
            return 'UNAVAILABLE: request at most 12 blocks and 60 fields per call. Split the request; nothing was served.';
        }
        if (count(array_filter($slugs, 'is_string')) !== count($slugs)) {
            return 'UNAVAILABLE: block slugs must be strings.';
        }
        $slugs = array_values($slugs);
        foreach ($slugs as $index => $slug) {
            $block_name = $this->normalise_slug((string) $slug);

            if ($block_name === null) {
                $this->unknown[] = (string) $slug;
                $shown = mb_substr((string) $slug, 0, 64);
                $sections[] = "### `{$shown}` — NOT A BLOCK ON THIS SITE. Do not use it.";
                continue;
            }

            $request_key = $block_name . ':' . hash('sha256', (string) serialize($input));
            if (isset($this->requests[$request_key])) {
                continue;
            }

            try {
                $section = $this->prompt_builder->describe_block($block_name, $input);
            } catch (\RuntimeException $e) {
                return 'UNAVAILABLE: invalid field selection. Request bounded fields/categories and valid pagination.';
            }

            if ($section === '') {
                $this->unknown[] = $block_name;
                $sections[] = "### `{$block_name}` — no field detail available. Do not use it.";
                continue;
            }

            // A result over the caller's size limit would be discarded after the budget had paid for it, and the retry would then be skipped as a
            // duplicate. Decide before charging, and leave the block requestable.
            // Room is kept for the one-line notes the slugs still to come may need, so the whole reply stays under the limit.
            $used = strlen(implode("\n\n", $sections));
            $reserve = (count($slugs) - $index - 1) * self::NOTE_BYTES;
            if ($this->max_bytes !== null && $used + strlen($section) + 2 + $reserve > $this->max_bytes) {
                $alone = strlen($section) > $this->max_bytes; // by its own size only: earlier notes or later slugs do not make a block too large to return alone
                $sections[] = $alone
                    ? "### `{$block_name}` — TOO LARGE to return whole. Nothing was charged. Request it in pieces: pass `fields` (the field names you need), or `categories`, or `limit` and `offset`."
                    : "### `{$block_name}` — NOT SERVED in this call: the reply size limit would be exceeded. Nothing was charged. "
                    . 'Ask for this block again in its own call (and keep the other blocks you still need for later calls).';
                continue;
            }

            if (!$this->budget->admit($block_name, $section)) {
                $sections[] =
                    "### `{$block_name}` — UNAVAILABLE: the token budget for this generation is "
                    . "exhausted, so this block's fields cannot be sent. Do NOT write this block. "
                    . 'If the request needs it, say so in your response instead of guessing its fields.';
                continue;
            }

            $this->requests[$request_key] = true;
            if (!in_array($block_name, $this->served, true)) {
                $this->served[] = $block_name;
            }
            $sections[] = $section;
        }

        return implode("\n\n", $sections);
    }

    /** @return array<int, string> */
    public function served(): array
    {
        return $this->served;
    }

    /** @return array<int, string> */
    public function unknown(): array
    {
        return $this->unknown;
    }

    /**
     * Blocks the budget refused, by name -- the input to a gap report.
     *
     * @return array<int, string>
     */
    public function withheld(): array
    {
        $names = [];

        foreach ($this->budget->report()['withheld'] as $item) {
            $names[] = (string) $item['what'];
        }

        return $names;
    }

    /**
     * Accept `hero-unit`, `acf/hero-unit` and `Hero Unit`-ish input alike.
     *
     * The catalog the model is shown lists bare slugs, but a model that has seen block markup
     * tends to echo the `acf/` form back. Rejecting one spelling of a real block would send it
     * looking for a different block.
     */
    private function normalise_slug(string $slug): ?string
    {
        $slug = trim($slug);

        if ($slug === '') {
            return null;
        }

        $candidates = str_starts_with($slug, 'acf/')
            ? [$slug]
            : ['acf/' . $slug, $slug];

        foreach ($candidates as $candidate) {
            if (isset($this->manifest['blocks'][$candidate])) {
                return $candidate;
            }
        }

        return null;
    }
}
