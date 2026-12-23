<?php

declare(strict_types=1);

namespace TimberlandAIPageBuilder;

defined('ABSPATH') || exit;

/**
 * Optional email about MCP requests. Off until an administrator turns it on AND chooses recipients. A mail never carries a credential, content or a
 * link that signs anyone in: only the plain address of the (login-protected) administration screen. WordPress accepting a mail is recorded as exactly
 * that: "accepted for sending", not delivery. A failure is recorded and never changes a request or a decision.
 */
final class McpNotifier
{
    public static function requested(int $userId): void
    {
        $settings = McpRuntime::settings();
        if (!$settings['notify_enabled']) {
            return;
        }
        // Asking, withdrawing and asking again must not mail the administrators each time: one new-request mail per person per hour.
        if (McpAccess::lastEventAt('notify_sent', $userId) > time() - HOUR_IN_SECONDS) {
            McpAccess::audit('notify_skipped', $userId, 0, 'an administrator was already told about this person within the hour');
            return;
        }
        self::notifyAdministrators($userId);
    }

    /** Sends (or resends) the "new request" mail for someone whose request is still waiting. Safe to repeat: it never touches the request. */
    public static function notifyAdministrators(int $userId): bool
    {
        $settings = McpRuntime::settings();
        $emails = [];
        foreach ($settings['recipients'] as $id) {
            $admin = get_userdata($id);
            if ($admin && user_can($admin, 'manage_options') && is_email($admin->user_email)) {
                $emails[] = $admin->user_email;
            }
        }
        $emails = array_values(array_unique($emails));
        if ($emails === []) {
            McpAccess::audit('notify_failed', $userId, 0, 'no valid administrator recipient is selected');
            return false;
        }
        $person = get_userdata($userId);
        $name = $person ? $person->display_name : '#' . $userId;
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $subject = sprintf('[%s] MCP access requested', $site);
        $body = sprintf("%s asked for MCP access to the AI Page Builder on %s.\n\nReview the request (you must be signed in as an administrator):\n%s\n\nNo access is granted until an administrator approves it.\n",
            wp_strip_all_tags($name), $site, admin_url('admin.php?page=' . McpAdmin::SLUG));
        return self::send($emails, $subject, $body, 'notify', $userId);
    }

    /** Only when the administrator enabled "tell the requester". Says what was decided and the reason an administrator wrote, nothing else. */
    public static function decided(int $userId, bool $approved, string $reason): void
    {
        if (!McpRuntime::settings()['notify_requester']) {
            return;
        }
        $person = get_userdata($userId);
        if (!$person || !is_email($person->user_email)) {
            return;
        }
        $site = wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES);
        $body = sprintf("Your request for MCP access to the AI Page Builder on %s was %s.\n%s\nSign in and open AI Page Builder > MCP Access to continue:\n%s\n",
            $site, $approved ? 'approved' : 'denied', $reason !== '' ? "\nReason: " . $reason . "\n" : '', admin_url('admin.php?page=' . McpAdmin::SLUG));
        self::send([$person->user_email], sprintf('[%s] MCP access %s', $site, $approved ? 'approved' : 'denied'), $body, 'notify_requester', $userId);
    }

    /** @param list<string> $to */
    private static function send(array $to, string $subject, string $body, string $event, int $subject_id): bool
    {
        $error = '';
        $catch = static function (\WP_Error $e) use (&$error): void {
            $error = $e->get_error_message();
        };
        // Plain text always: a name or reason must never be read as markup, whatever another plugin sets for other mail.
        $plain = static fn(): string => 'text/plain';
        add_action('wp_mail_failed', $catch);
        add_filter('wp_mail_content_type', $plain, PHP_INT_MAX);
        $accepted = wp_mail($to, $subject, $body);
        remove_filter('wp_mail_content_type', $plain, PHP_INT_MAX);
        remove_action('wp_mail_failed', $catch);
        if ($accepted) {
            McpAccess::audit($event . '_sent', $subject_id, get_current_user_id(), 'accepted by WordPress for ' . count($to) . ' recipient(s); delivery is not confirmed');
            return true;
        }
        McpAccess::audit($event . '_failed', $subject_id, get_current_user_id(), $error !== '' ? mb_substr($error, 0, 150) : 'WordPress could not hand the mail on');
        return false;
    }
}
