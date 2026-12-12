<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** One enrollment path for direct, structured, and future selected-edit output. */
final class GenerationReceipt
{
    private const PENDING = '_taipb_pending_generation';
    /** @var array<string,string> handoff id => the applied blocks' hash, for handoffs this request completed; their remaining receipts (and obsolete receipts of the very same blocks) are retired at the end of on_save */
    private static array $completed = [];
    public const STATE = '_taipb_generation_state';
    /**
     * Durable, server-owned record of every offer made for a post: id, user, the offered blocks' hash and length, the handoff binding. A receipt's transient (the offered
     * blocks themselves) expires after an hour; this record does not, so an old offer stays RECOGNISABLE for as long as a handoff is pending for the page. A recognised
     * expired offer never authorises anything: it only lets the save boundary refuse a save that would newly introduce it.
     */
    private const LEDGER = '_taipb_generation_ledger';
    private const LEDGER_MAX = 200;

    public static function offer(?int $post_id, string $markup, string $path, array $state = []): array
    {
        if (!in_array($path, ['direct', 'structured', 'targeted-edit'], true) || '' === trim($markup)) {
            throw new \RuntimeException('Cannot enroll an empty or unknown generation.');
        }
        if ($post_id && !current_user_can('edit_post', $post_id)) {
            throw new \RuntimeException('Cannot target this post.');
        }
        // Every plugin generation path enrolls through here: a pending development handoff for this target (server state) must have approved this markup.
        // The binding is what lets a later VERIFIED save complete the handoff. Enrolling never completes it, and a failure below leaves it pending.
        $handoff = HandoffWorkflow::current()->assert_offer($post_id, $markup);
        StructureContract::markup_blocks($markup);
        $blocks = self::canonical(parse_blocks($markup));
        if ([] === $blocks) {
            throw new \RuntimeException('Generated output contains no blocks.');
        }
        $id = bin2hex(random_bytes(24));
        $row = [
            'post_id' => $post_id, 'user_id' => get_current_user_id(), 'blocks' => $blocks,
            'path' => $path, 'state' => $state, 'handoff' => $handoff, 'blocks_sha256' => self::blocks_sha256($blocks),
        ];
        if ($post_id) {
            self::ledger_prune($post_id);
            if (count(self::ledger($post_id)) >= self::LEDGER_MAX) {
                throw new \RuntimeException('Too many generated offers are outstanding for this page; nothing was enrolled. Complete or cancel the pending development handoff first.');
            }
        }
        if (!set_transient('taipb_generation_' . $id, $row, 3600)) {
            throw new \RuntimeException('The generation receipt could not be stored; nothing was enrolled.');
        }
        if ($post_id && !self::ledger_add($post_id, $id, $row)) {
            delete_transient('taipb_generation_' . $id);
            throw new \RuntimeException('The generation receipt could not be recorded durably; nothing was enrolled.');
        }
        if ($post_id) {
            $pending = (array) get_post_meta($post_id, self::PENDING, true);
            $pending[] = $id;
            update_post_meta($post_id, self::PENDING, array_slice(array_filter($pending, 'is_string'), -10));
        }
        return ['id' => $id, 'state' => 'awaiting-save', 'expires_in' => 3600];
    }

    /** Real save hook. Generation alone never makes a post checked or verification-pending. */
    public static function on_save(int $id): void
    {
        foreach ((array) get_post_meta($id, self::PENDING, true) as $receipt) {
            if (is_string($receipt)) {
                self::apply($id, $receipt);
            }
        }
        self::retire_completed($id);
        self::ledger_prune($id);
    }

    /**
     * A completed handoff's other receipts carry no authority any more. Retired AFTER every receipt of the save was applied (siblings of one save share its
     * guarded-save evidence), so a later save can never treat them as an offer to apply.
     */
    private static function retire_completed(int $postId): void
    {
        if ([] === self::$completed) {
            return;
        }
        $retired = [];
        foreach (self::outstanding($postId) as $receipt => $row) {
            if (isset(self::$completed[(string) ($row['handoff']['handoff_id'] ?? '')]) || ('' !== (string) ($row['blocks_sha256'] ?? '') && in_array((string) $row['blocks_sha256'], self::$completed, true))) {
                delete_transient('taipb_generation_' . $receipt);
                $retired[] = $receipt;
            }
        }
        self::$completed = [];
        if ([] !== $retired) {
            $pending = array_values(array_diff(array_filter((array) get_post_meta($postId, self::PENDING, true), 'is_string'), $retired));
            update_post_meta($postId, self::PENDING, $pending);
            self::ledger_remove($postId, $retired);
        }
    }

    /** Test/harness seam. */
    public static function reset(): void
    {
        self::$completed = [];
    }

    /**
     * @return array<string,array<string,mixed>> receipt id => offer, for this user's offers targeting $postId. A usable receipt carries its blocks; an offer whose receipt
     *         expired (transient gone) is returned from the durable record with `expired => true`, the blocks' hash and length but no blocks. An expired offer authorises nothing.
     */
    public static function outstanding(int $postId): array
    {
        $out = [];
        $ledger = self::ledger($postId);
        $ids = array_merge(array_filter((array) get_post_meta($postId, self::PENDING, true), 'is_string'), array_keys($ledger));
        foreach (array_unique($ids) as $receipt) {
            if (!is_string($receipt) || !preg_match('/^[a-f0-9]{48}$/D', $receipt)) {
                continue;
            }
            $row = get_transient('taipb_generation_' . $receipt);
            if (is_array($row) && ($row['user_id'] ?? null) === get_current_user_id() && (int) ($row['post_id'] ?? 0) === $postId) {
                $out[$receipt] = $row;
                continue;
            }
            $kept = $ledger[$receipt] ?? null;
            if (is_array($kept) && ($kept['user_id'] ?? null) === get_current_user_id() && (int) ($kept['post_id'] ?? 0) === $postId
                && is_string($kept['blocks_sha256'] ?? null) && '' !== $kept['blocks_sha256'] && (int) ($kept['block_count'] ?? 0) > 0) {
                $out[$receipt] = ['post_id' => $postId, 'user_id' => $kept['user_id'], 'path' => (string) ($kept['path'] ?? ''), 'handoff' => $kept['handoff'] ?? null,
                    'blocks_sha256' => $kept['blocks_sha256'], 'block_count' => (int) $kept['block_count'], 'expired' => true];
            }
        }
        return $out;
    }

    /** Does the page content hold this offer (a usable receipt by its blocks, an expired one by the hash of a run of the same length)? */
    public static function offered_in(string $content, array $row): bool
    {
        if (is_array($row['blocks'] ?? null)) {
            return self::contains($content, $row['blocks']);
        }
        return self::locate_hash(self::canonical(parse_blocks($content)), (int) ($row['block_count'] ?? 0), (string) ($row['blocks_sha256'] ?? ''));
    }

    /** Is every block the $offer would introduce already part of what the $authority (a usable receipt, with blocks) was approved to introduce? */
    public static function covered_by(array $authority, array $offer): bool
    {
        if (!is_array($authority['blocks'] ?? null)) {
            return false;
        }
        if (is_array($offer['blocks'] ?? null)) {
            return null !== self::locate($authority['blocks'], $offer['blocks']);
        }
        return self::locate_hash($authority['blocks'], (int) ($offer['block_count'] ?? 0), (string) ($offer['blocks_sha256'] ?? ''));
    }

    /** @return array<string,array<string,mixed>> */
    private static function ledger(int $postId): array
    {
        $ledger = get_post_meta($postId, self::LEDGER, true);
        return is_array($ledger) ? array_filter($ledger, 'is_array') : [];
    }

    /**
     * Every change to the per-post ledger is a read-modify-write of ONE post-meta value shared by every editor of the page, so each change runs under a per-post
     * lock and re-reads the stored value inside it: an interleaved operation of another editor cannot discard the records this one did not touch. A lock that cannot be
     * taken means NO change (the caller refuses to enroll, or keeps every record).
     *
     * @param callable(array<string,array<string,mixed>>):?array<string,array<string,mixed>> $change returns the new ledger, or null for "no change"
     */
    private static function ledger_mutate(int $postId, callable $change): bool
    {
        $runtime = HandoffWorkflow::current()->runtime();
        $done = false;
        $locked = $runtime->with_ledger_lock($postId, static function () use ($runtime, $postId, $change, &$done): void {
            $runtime->forget_meta_cache($postId);
            $ledger = self::ledger($postId);
            $next = $change($ledger);
            $done = null === $next || $next === $ledger || false !== update_post_meta($postId, self::LEDGER, $next);
        });
        return $locked && $done;
    }

    private static function ledger_add(int $postId, string $receipt, array $row): bool
    {
        $entry = ['user_id' => $row['user_id'], 'post_id' => $postId, 'path' => $row['path'], 'handoff' => $row['handoff'], 'blocks_sha256' => $row['blocks_sha256'],
            'block_count' => count($row['blocks']), 'created' => HandoffWorkflow::current()->runtime()->now()];
        $full = false;
        $added = self::ledger_mutate($postId, static function (array $ledger) use ($receipt, $entry, &$full): ?array {
            if (count($ledger) >= self::LEDGER_MAX && !isset($ledger[$receipt])) {
                $full = true; // the bound is enforced INSIDE the lock too: two concurrent offers cannot both take the last slot
                return null;
            }
            $ledger[$receipt] = $entry;
            return $ledger;
        });
        return $added && !$full;
    }

    /** Removes exactly the named records; every other record (of any owner) is carried over from the freshly re-read ledger. */
    private static function ledger_remove(int $postId, array $receipts): void
    {
        self::ledger_mutate($postId, static function (array $ledger) use ($receipts): ?array {
            $left = array_diff_key($ledger, array_flip($receipts));
            return count($left) !== count($ledger) ? $left : null;
        });
    }

    /**
     * A record is dropped only when ITS OWNER has nothing left to be checked against: its receipt has expired AND the owner (read explicitly, never inferred from the
     * current editor) has no pending handoff for this page on this site. A record whose owner cannot be determined, or whose owner's workflow state cannot be read,
     * is kept. Records of other editors with a pending handoff survive any other editor's save.
     */
    private static function ledger_prune(int $postId): void
    {
        if ([] === self::ledger($postId)) {
            return;
        }
        self::ledger_mutate($postId, static function (array $ledger) use ($postId): ?array {
            $workflow = HandoffWorkflow::current();
            $drop = [];
            foreach ($ledger as $receipt => $entry) {
                if (!is_string($receipt) || !preg_match('/^[a-f0-9]{48}$/D', $receipt)) {
                    $drop[] = (string) $receipt; // a key that can never name a receipt recognises nothing
                    continue;
                }
                if (false !== get_transient('taipb_generation_' . $receipt)) {
                    continue; // the receipt itself is still live
                }
                $owner = $entry['user_id'] ?? null;
                if (!is_int($owner) || $owner <= 0 || (int) ($entry['post_id'] ?? 0) !== $postId) {
                    continue; // ambiguous owner or target: keep
                }
                $state = $workflow->owner_state($owner, $postId);
                if ('absent' === $state) {
                    $drop[] = $receipt;
                }
            }
            return [] === $drop ? null : array_diff_key($ledger, array_flip($drop));
        });
    }

    /** Do the blocks stored in $content (canonical form) contain the offered $blocks? */
    public static function contains(string $content, array $blocks): bool
    {
        return null !== self::locate(self::canonical(parse_blocks($content)), $blocks);
    }

    public static function apply(int $id, string $receipt): bool
    {
        if (!preg_match('/^[a-f0-9]{48}$/D', $receipt) || !current_user_can('edit_post', $id)) {
            return false;
        }
        $enrolled = get_post_meta($id, self::STATE, true);
        if (is_array($enrolled) && ($enrolled['receipt'] ?? '') === $receipt && ($enrolled['user_id'] ?? null) === get_current_user_id()) {
            return true;
        }
        $row = get_transient('taipb_generation_' . $receipt);
        if (!is_array($row) || $row['user_id'] !== get_current_user_id()
            || ($row['post_id'] && $row['post_id'] !== $id)) {
            return false;
        }
        $post = get_post($id);
        try { StructureContract::markup_blocks($post ? $post->post_content : ''); } catch (\RuntimeException $e) { return false; }
        $saved = $post ? self::locate(self::canonical(parse_blocks($post->post_content)), $row['blocks']) : null;
        if (null === $saved) {
            return false;
        }
        // A receipt that closes a LIVE development handoff is only honoured for content that was persisted through the guarded save (GuardedSave): the
        // stored page holding the offered fragment proves nothing about what it replaced. Without that evidence nothing is enrolled or consumed, so the
        // receipt stays usable for a later guarded save.
        $handoff = is_array($row['handoff'] ?? null) ? $row['handoff'] : null;
        $evidence = null;
        if (null !== $handoff) {
            // Taken whether or not the handoff is still live: a sibling receipt of the same save that is applied after the handoff completed still records the guarded-save
            // evidence. A receipt with NO evidence of this request's guarded save (an obsolete offer of a replaced/cancelled handoff, a refused or uncommitted save, an
            // acknowledgement alone) enrolls nothing, consumes nothing and completes nothing.
            $evidence = GuardedSave::take_evidence($receipt, $id);
            if (null === $evidence) {
                return false;
            }
        }
        // Consume first. A repeated acknowledgement cannot enroll or overwrite state again.
        if (!delete_transient('taipb_generation_' . $receipt)) {
            return false;
        }
        self::ledger_remove($id, [$receipt]);
        CheckQueue::mark_generated($id);
        $state = ['path' => $row['path'], 'state' => $row['state'], 'receipt' => $receipt, 'user_id' => $row['user_id']];
        if (null !== $evidence) {
            $state['guarded_save'] = ['source_sha256' => $evidence['source_sha256'], 'content_sha256' => $evidence['content_sha256']];
        }
        update_post_meta($id, self::STATE, $state);
        // Verified persistence through the guarded save. Only now can the pending handoff complete; if it cannot (replaced, dependency revoked)
        // it simply stays pending. Manual editing is unaffected either way.
        if (null !== $evidence) {
            if (HandoffWorkflow::current()->complete($id, $handoff, (string) ($row['blocks_sha256'] ?? ''), self::blocks_sha256($saved), $evidence)) {
                self::$completed[(string) $handoff['handoff_id']] = (string) ($row['blocks_sha256'] ?? '');
            }
        }
        return true;
    }

    /** The slice of the stored page's canonical blocks that equals $needle, or null. */
    private static function locate(array $haystack, array $needle): ?array
    {
        if ([] === $needle) {
            return null;
        }
        for ($i = 0; $i <= count($haystack) - count($needle); ++$i) {
            $slice = array_slice($haystack, $i, count($needle));
            if ($slice === $needle) {
                return $slice;
            }
        }
        foreach ($haystack as $block) {
            $found = self::locate($block['innerBlocks'] ?? [], $needle);
            if (null !== $found) {
                return $found;
            }
        }
        return null;
    }

    /** Is there, anywhere in $haystack (nested too), a run of $length consecutive blocks whose canonical hash is $hash? */
    private static function locate_hash(array $haystack, int $length, string $hash): bool
    {
        if ($length < 1 || '' === $hash) {
            return false;
        }
        for ($i = 0; $i <= count($haystack) - $length; ++$i) {
            if (hash_equals($hash, self::blocks_sha256(array_slice($haystack, $i, $length)))) {
                return true;
            }
        }
        foreach ($haystack as $block) {
            if (self::locate_hash($block['innerBlocks'] ?? [], $length, $hash)) {
                return true;
            }
        }
        return false;
    }

    public static function blocks_sha256(array $blocks): string
    {
        return CatalogueIntegrity::digest(['blocks' => $blocks]);
    }

    private static function canonical(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (empty($block['blockName'])) {
                continue;
            }
            $attrs = self::sort((array) ($block['attrs'] ?? []));
            $out[] = [
                'blockName' => $block['blockName'], 'attrs' => $attrs,
                'innerHTML' => trim($block['innerHTML'] ?? ''),
                'innerBlocks' => self::canonical($block['innerBlocks'] ?? []),
            ];
        }
        return $out;
    }

    private static function sort(array $value): array
    {
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as &$item) {
            if (is_array($item)) {
                $item = self::sort($item);
            }
        }
        return $value;
    }
}
