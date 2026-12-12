<?php

declare(strict_types=1);
namespace TimberlandAIPageBuilder;

/** Reads nonce-bound measurements from the separately provisioned read-only collector. */
final class VerificationInputAdapter
{
    public static function inputs(int $post_id): array
    {
        VerificationRun::require_isolation();
        if (!defined('TAIPB_VERIFICATION_COLLECTOR_URL')) {
            // Kept only for the original standalone synthetic contract harness. No project or
            // destination should define this test seam; normal operation fails closed.
            if (defined('TAIPB_SYNTHETIC_INPUTS') && true === constant('TAIPB_SYNTHETIC_INPUTS')) {
                return apply_filters('taipb_verification_inputs', [], $post_id);
            }
            throw new \RuntimeException('The project fingerprint collector is not configured.');
        }
        foreach (['TAIPB_VERIFICATION_COLLECTOR_KEY', 'TAIPB_VERIFICATION_PROFILE_SHA256'] as $name) {
            if (!defined($name) || !is_string(constant($name)) || !preg_match('/^[a-f0-9]{64}$/D', constant($name))) { throw new \RuntimeException('Incomplete collector trust configuration.'); }
        }
        $nonce = bin2hex(random_bytes(32));
        $url = constant('TAIPB_VERIFICATION_COLLECTOR_URL');
        if (!is_string($url) || !preg_match('~^https?://[^/?#@]+/measure$~D', $url)) {
            throw new \RuntimeException('Invalid collector endpoint.');
        }
        $result = wp_remote_get($url . '?challenge=' . $nonce, ['redirection' => 0, 'timeout' => 45, 'limit_response_size' => 8192]);
        if (is_wp_error($result) || wp_remote_retrieve_response_code($result) !== 200) {
            throw new \RuntimeException('The project fingerprint collector is unavailable.');
        }
        try { $envelope = json_decode(wp_remote_retrieve_body($result), true, 16, JSON_THROW_ON_ERROR); } catch (\JsonException $error) { throw new \RuntimeException('Invalid collector response.'); }
        if (!is_array($envelope)) { throw new \RuntimeException('Invalid collector response.'); }
        return self::verify($envelope, $nonce, (string) constant('TAIPB_VERIFICATION_COLLECTOR_KEY'),
            (string) constant('TAIPB_DISPOSABLE_JOB'), (string) constant('TAIPB_VERIFICATION_PROFILE_SHA256'), time());
    }

    public static function verify(array $envelope, string $nonce, string $public_key, string $job, string $profile, int $now): array
    {
        $record = $envelope['record'] ?? null;
        $signature = $envelope['signature'] ?? null;
        if (!is_array($record) || !is_string($signature) || !preg_match('/^[a-f0-9]{128}$/D', $signature)
            || !preg_match('/^[a-f0-9]{64}$/D', $public_key) || ($record['challenge'] ?? '') !== $nonce
            || ($record['job_id'] ?? '') !== $job || ($record['profile_sha256'] ?? '') !== $profile
            || !is_int($record['issued_at'] ?? null) || $record['issued_at'] > $now + 2 || $record['issued_at'] < $now - 60
            || !sodium_crypto_sign_verify_detached(hex2bin($signature), Verification\ProjectMeasurement::encode($record), hex2bin($public_key))) {
            throw new \RuntimeException('Untrusted, expired or replayed project measurement.');
        }
        if (($record['measurement']['algorithm'] ?? null) !== 'project-measurement-1') { throw new \RuntimeException('Unsupported project measurement algorithm.'); }
        $inputs = $record['measurement']['inputs'] ?? [];
        foreach (VerificationRun::INPUTS as $name) {
            if (!is_string($inputs[$name] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $inputs[$name])) {
                throw new \RuntimeException('Incomplete project measurement.');
            }
        }
        return $inputs;
    }
}
