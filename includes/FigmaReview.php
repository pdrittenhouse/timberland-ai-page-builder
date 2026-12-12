<?php

namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

use Timberland\Framework\ChromeHints;
use Timberland\Framework\FigmaDecomposer;
use Timberland\Framework\FigmaStructure;
use Timberland\Framework\FigmaClient;
use Timberland\Framework\FigmaUrl;

/**
 * What an operator is shown before a Figma design becomes blocks.
 *
 * **This exists because the review step already existed.** `/structure` contracts to build "from a
 * confirmed layout plan", so the Figma path's job is to produce a plan worth confirming -- not to
 * grow a second flow with its own confirmation. A separate Figma pipeline would have been the one
 * path where nobody checks the plan, and it is the path where checking matters most: the operator
 * can see their own file and the model cannot.
 *
 * **Everything in one response, deliberately.** The obvious design is "list the candidates, then
 * fetch the one the operator picked", and it is wrong twice over. The file is one metered,
 * rate-limited, multi-megabyte fetch, and the operator *will* switch pages -- that is what reviewing
 * is -- so the second request is the common case, not the exception. Deriving every candidate's
 * decomposition from the single fetched tree costs local CPU and ~26 KB of JSON, and makes page
 * switching free.
 *
 * **And the derived result is cached, which the first version argued was unnecessary.** That
 * argument was "one fetch per inspection, nothing to invalidate", and it was reasoning about a
 * single session. Then the real 429 arrived carrying `retry-after: 395785` -- **4.6 days** -- with
 * `x-figma-rate-limit-type: high`. The limit is cost-based, roughly eight reads of one 3.9 MB file
 * exhausted the budget, and the lockout is measured in days rather than the minute I had assumed.
 * At that price the constraint is not "do not fetch twice in one session", it is "do not fetch the
 * same file twice at all" -- and without a cache, re-pasting the same link, reopening the editor or
 * a second person reviewing the same design each pays again and deepens the lockout. So the
 * PROJECTION is cached (~26 KB), keyed by file + node + depth and independent of the token.
 * Phase 4 adds a second consumer: normalized design intake. FigmaReading now shares a bounded
 * fetched resource (at most 8 MiB, one-hour TTL) across both consumers; their projections and
 * versions remain separate. The raw resource is never inserted wholesale into model context.
 *
 * **Depth is reported, never silently chosen.** `FigmaStructure::pages()` descends, and how far
 * down the page designs sit is a property of the file. The deeper levels surface frame/child pairs
 * carrying the same text -- harmless for a model choosing semantically, but an operator shown two
 * rows both reading "Our Roots. Our Reason. Our Future." will reasonably conclude the tool is
 * broken. So each candidate reports its own `depth` and `parent`, the caller renders the nesting
 * rather than being handed a flat list that hides it, and `truncated` is returned so a caller can
 * tell "that is the whole file" from "there are more I did not show you". See
 * {@see DEFAULT_DEPTH} for why the default is the top level only.
 */
class FigmaReview
{
    /**
     * Zero -- the top level only -- and deliberately NOT `pages()`'s own default of 2.
     *
     * This started as 2, reasoned from "the review route and the model-facing tool should not
     * drift apart". Measured against one real file, that reasoning was simply wrong:
     *
     * | depth | candidates | truncated | named |
     * |-------|-----------:|----------:|------:|
     * |   0   |         17 |         0 |    13 |
     * |   1   |         40 |        33 |    10 |
     * |   2   |         40 |       121 |    10 |
     *
     * Descending gives an operator **more rows and fewer names**, because the 40-candidate cap
     * then evicts the named top-level frames in favour of their own children. At depth 0 the list
     * opens with the seven real page frames; at depth 1, thirty-three candidates are not listed at
     * all, and nothing guarantees the operator's page is among the forty that survive. A review
     * list that can silently omit the thing being reviewed is worse than a short one.
     *
     * The model-facing {@see FigmaContextTool} keeps 2 on purpose. It chooses semantically from
     * evidence and benefits from seeing nested candidates; an operator is scanning for the frame
     * they already recognise. Different audiences, so the divergence is the point rather than
     * drift -- and a caller who wants the deeper view can still ask for it.
     *
     * **That second audience is not live.** `FigmaContextTool` is constructed nowhere outside its
     * own tests, and this class is the only production caller of `FigmaStructure::pages()` -- always
     * with an explicit depth. So `pages()`' own default of 2 currently serves no running code, and
     * the sentence above describes the divergence the two WOULD have rather than one in effect. Read
     * as live it invites the opposite conclusion: that a depth-0 reading here can be handed to a
     * depth-2 caller, which it cannot. Pinned by `FigmaReviewDepthDivergenceTest`.
     */
    public const DEFAULT_DEPTH = 0;

    /** A file can legitimately nest designs, but a deep scan is a lot of fruitless recursion. */
    public const MAX_DEPTH = 4;

    /**
     * How long a derived projection stays usable.
     *
     * An hour was a compromise between the two real costs. Too short and an operator reviewing a
     * handful of pages re-reads the file and pays the cost-based limit again; too long and a
     * designer's update is invisible with no obvious reason why. `$refresh` exists for the second
     * case, so the TTL only has to cover an ordinary review session.
     *
     * **Raised to a day once the staleness was no longer invisible.** The hour was sized against
     * the second cost, and that cost is now carried by the UI rather than by the clock: a cached
     * reading renders "Showing a saved reading of this frame" with a one-click *Read it again from
     * Figma*, so a designer's update is one control away from being picked up instead of something
     * an operator has to suspect. What the hour was protecting against was an operator who could not
     * tell, and that operator no longer exists.
     *
     * The cost it was trading against did not shrink, which is the other half of the decision: a
     * measured 429 on this account carried `retry-after: 395785` (4.6 days) and roughly eight reads
     * of one 3.9 MB file exhausted the budget. An hour covers a review session; it does not cover a
     * design-to-component session that spans a working day and reads the same frame at both ends.
     */
    public const CACHE_TTL = DAY_IN_SECONDS;

    private const CACHE_PREFIX = 'taipb_figma_';

    /**
     * Bumped whenever the PROJECTION's shape changes, because the cache key is otherwise blind to
     * it.
     *
     * Caught the hard way: adding `image_refs` to each band left an hour of cached readings in the
     * old shape, so an asset import found no refs to import and reported success having done
     * nothing. The file had not changed, so nothing about the key changed either -- and "the data
     * is fine, the reader is new" is exactly the case a content-addressed key cannot see. A deploy
     * would have done the same to a real operator.
     *
     * 3: FG5's `chrome` hint per section, plus the page origin `bands()` now returns so offsets
     * can be compared across frames. Same trap as `image_refs`, caught before shipping this time --
     * a cached v2 reading has no `chrome` key at all, and a panel reading it would show every band
     * as unlabelled while reporting a successful inspection.
     *
     * 4: `style` now survives `FigmaDecomposer::structure()` (fills, strokes, cornerRadius,
     * padding, effects), and a style-only group -- a button, divider, badge or swatch with no text
     * node -- is no longer filtered out of the structure at all. Note this is the THIRD class whose
     * shape this key has to cover: `FigmaStructure::SHAPE_VERSION` is deliberately NOT bumped here
     * because that class's own output did not change, and this plugin's envelope did not either.
     * The decomposition sitting between the two is what moved, and only this constant sees it.
     *
     * 5: each SECTION now carries the band's own `style` too, not just its groups'. Found the same
     * way as 4 and immediately after it -- `structure[].style` describes the repeated things inside
     * a band, so a band that IS the component (a standalone button frame, an isolated badge) had
     * its label text reported and every value that makes it look like a button dropped. A cached v4
     * reading has no section-level `style` key at all.
     */
    private const SHAPE_VERSION = 6;

    /**
     * Candidate page designs in the linked node, each with the plan it would produce.
     *
     * @return array{
     *     file: string,
     *     node: string,
     *     source: string,
     *     depth: int,
     *     skipped: int,
     *     truncated: int,
     *     candidates: array<int, array<string, mixed>>,
     *     cached: bool
     * }|\WP_Error
     */
    public static function inspect(
        FigmaUrl $ref,
        int $depth = self::DEFAULT_DEPTH,
        ?FigmaClient $client = null,
        bool $refresh = false
    ) {
        $depth = max(0, min(self::MAX_DEPTH, $depth));
        $client = $client ?? new FigmaClient(FigmaCredentials::get());
        $cache_key = self::cache_key($ref, $depth);

        if (!$refresh) {
            $cached = get_transient($cache_key);

            if (is_array($cached)) {
                // Flagged, not disguised. An operator looking at a design that does not match what
                // they see in Figma needs to be able to tell "this is an hour old" from "the
                // extractor misread it", and those two look identical without this.
                $cached['cached'] = true;

                return $cached;
            }
        }

        $reading = FigmaReading::read($ref, $client, $refresh);
        $payload = is_wp_error($reading) ? $reading : $reading['payload'];

        if (is_wp_error($payload)) {
            // Failures are NOT cached. A 429 in particular must not be: the operator may fix it
            // with a different token, and a cached refusal would outlive the cause.
            return $payload;
        }

        $found = FigmaStructure::pages($payload, $depth);
        $candidates = [];

        $read = [];

        foreach ($found['pages'] as $page) {
            $bands = FigmaStructure::bands($payload, $page['id']);

            if (is_wp_error($bands)) {
                // `pages()` just told us this id exists, so this is unreachable in practice. Skip
                // rather than fail the whole inspection: one unreadable candidate must not cost the
                // operator the other thirty-seven.
                continue;
            }

            $read[] = ['page' => $page, 'bands' => $bands];
        }

        /*
         * FG5: chrome hints need EVERY frame, because repetition across frames is the signal and a
         * single frame cannot show repetition. Computed once here, from the frames already read in
         * the loop above -- this costs no additional Figma call, which is what made repetition the
         * affordable signal rather than a second fetch.
         */
        $chrome = ChromeHints::label(array_column($read, 'bands'));

        foreach ($read as $entry) {
            $candidates[] = $entry['page'] + [
                'decomposition' => FigmaDecomposer::from_page(
                    $entry['bands'],
                    $ref->file_key(),
                    $chrome
                ),
            ];
        }

        $result = [
            'file' => $ref->file_key(),
            'node' => $ref->node_id(),
            'source' => $found['source'],
            // Echoed back because it was clamped, and because a caller that asked for 9 and got 4
            // should be able to see that rather than wonder why the list looks shallow.
            'depth' => $depth,
            'skipped' => $found['skipped'],
            'truncated' => $found['truncated'],
            'candidates' => $candidates,
            'cached' => false,
            'reading' => ['payload_sha256'=>$reading['sha256'],'fetched_at'=>$reading['fetched_at'],'revision'=>$payload['version']??null,'last_modified'=>$payload['lastModified']??null,'projection'=>'review-v'.self::SHAPE_VERSION.'-framework-v'.FigmaStructure::SHAPE_VERSION],
        ];

        set_transient($cache_key, $result, self::CACHE_TTL);

        return $result;
    }

    /**
     * The transient prefix, for the one caller that must match keys it cannot compute.
     *
     * Exposed only because the keys are hashed: `FigmaCacheCommand`'s `--all` has to prefix-match in
     * SQL, since an md5 of file|node|depth|shape cannot be reversed into "which frames are cached?".
     * Everything else addresses the cache through {@see forget()} or {@see inspect()} so the key
     * shape stays private.
     */
    public static function cache_prefix(): string
    {
        return self::CACHE_PREFIX;
    }

    /**
     * Forget every cached reading of one frame, across all depths.
     *
     * `$refresh` already covers "the design changed" for somebody sitting in the editor. This covers
     * the cases where nobody is: a designer says the file moved on and an operator is not mid-review,
     * a deploy changes what the projection should contain, or a reading is suspected bad and the
     * cheap first move is to drop it rather than reason about it.
     *
     * Walks every depth rather than taking one, because depth is part of the key and a caller
     * flushing "this frame" means the frame, not one reading of it. That is MAX_DEPTH + 1 deletes,
     * all local -- no Figma call, which is the point: flushing must never itself cost rate limit.
     *
     * @return int how many cached readings were actually dropped
     */
    public static function forget(FigmaUrl $ref): int
    {
        FigmaReading::forget($ref);
        $dropped = 0;

        for ($depth = 0; $depth <= self::MAX_DEPTH; $depth++) {
            $key = self::cache_key($ref, $depth);

            // Checked before deleting so the count means "readings dropped" rather than "deletes
            // attempted" -- an operator told "flushed 5" when the cache was empty learns nothing.
            if (get_transient($key) !== false && delete_transient($key)) {
                $dropped++;
            }
        }

        return $dropped;
    }

    /**
     * Cache identity: the file, the frame and how deep we looked.
     *
     * Deliberately NOT keyed by token. The projection describes the file's contents, which do not
     * depend on whose token read them -- keying by token would make a second reviewer, or the same
     * person after a token rotation, pay the cost-based limit again for a byte-identical answer.
     * Hashed because a file key plus a node id plus a prefix can exceed the 172-character limit on
     * an option name, and a silently truncated key collides.
     */
    private static function cache_key(FigmaUrl $ref, int $depth): string
    {
        return self::CACHE_PREFIX . md5(implode('|', [
            $ref->file_key(),
            $ref->node_id(),
            (string) $depth,
            // The shape of what we store, not just the identity of what we read -- and TWO tiers
            // shape it, so both versions compose. `self::SHAPE_VERSION` covers this plugin's own
            // envelope; `FigmaStructure::SHAPE_VERSION` covers the framework's projection sitting
            // inside it. Keying on only one of them is how a reading cached before the framework
            // grew its styling keys would still be served to a consumer that expects them, which
            // is the same trap version 3 below records for `chrome`, one tier further out.
            'v' . self::SHAPE_VERSION,
            'f' . FigmaStructure::SHAPE_VERSION,
        ]));
    }
}
