<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Every WordPress-, filesystem- and registry-facing input the handoff workflow depends on, in one replaceable place.
 * Production code uses the defaults; tests and harnesses subclass it, so handler-level tests exercise the REAL workflow
 * and gate code against a fake WordPress rather than a re-implementation.
 */
class HandoffRuntime
{
    private const PENDING_OPTION = 'taipb_handoff_pending';
    private const ABANDONED_OPTION = 'taipb_handoff_abandoned';

    public function user_id(): int
    {
        return (int) get_current_user_id();
    }

    public function blog_id(): int
    {
        return (int) get_current_blog_id();
    }

    public function now(): int
    {
        return time();
    }

    public function can_edit(int $postId): bool
    {
        return $postId > 0 ? (bool) current_user_can('edit_post', $postId) : (bool) current_user_can('edit_posts');
    }

    public function post_type(int $postId): string
    {
        return $postId > 0 ? (string) get_post_type($postId) : '';
    }

    /** Hash of the CURRENT stored page content; null when there is no stored page to bind. */
    public function post_content_sha256(int $postId): ?string
    {
        return $postId > 0 ? hash('sha256', (string) get_post_field('post_content', $postId)) : null;
    }

    /**
     * The sealed, verified effective catalogue and the snapshot it was verified against, captured NOW from the actual registries.
     * Null when no authoritative catalogue can be captured (not an identified disposable environment, a source changed mid-capture, ...).
     *
     * @return array{catalogue:array,snapshot:array,roots:array}|null
     */
    public function effective(int $postId): ?array
    {
        try {
            return HandoffCatalogue::effective($postId, static function (int $post): array {
                $runtime = new ProjectCatalogueRuntime();
                return ['snapshot' => $runtime->capture($post), 'roots' => $runtime->roots()];
            });
        } catch (\Throwable) {
            return null;
        }
    }

    public function manifest_store(): ManifestStore
    {
        return Plugin::get_manifest_store();
    }

    public function schema_oracle(): SchemaOracle
    {
        return Plugin::get_schema_oracle();
    }

    public function record_lookup(): callable
    {
        return DeveloperResultGate::option_lookup();
    }

    public function mac_key(): string
    {
        return DeveloperResultGate::option_key();
    }

    /** Durable per-blog, per-user workflow state (user option, never a transient and never a site-wide option). */
    public function pending_state(int $userId): array
    {
        $value = get_user_option(self::PENDING_OPTION, $userId);
        return is_array($value) ? $value : [];
    }

    public function save_pending_state(int $userId, array $state): void
    {
        update_user_option($userId, self::PENDING_OPTION, $state);
    }

    public function abandoned_log(int $userId): array
    {
        $value = get_user_option(self::ABANDONED_OPTION, $userId);
        return is_array($value) ? $value : [];
    }

    public function save_abandoned_log(int $userId, array $log): void
    {
        update_user_option($userId, self::ABANDONED_OPTION, $log);
    }

    public function nonce_create(string $action): string
    {
        return (string) wp_create_nonce($action);
    }

    public function nonce_valid(string $nonce, string $action): bool
    {
        return (bool) wp_verify_nonce($nonce, $action);
    }
}
