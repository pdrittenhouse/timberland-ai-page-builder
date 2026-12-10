<?php
// This entrypoint is copied to the collector's immutable control mount. It never loads WP.
declare(strict_types=1);
require __DIR__ . '/ProjectMeasurement.php';
use TimberlandAIPageBuilder\Verification\ProjectMeasurement;
try {
    $challenge = filter_input(INPUT_GET, 'challenge', FILTER_VALIDATE_REGEXP, ['options' => ['regexp' => '/^[a-f0-9]{64}$/D']]);
    if ($_SERVER['REQUEST_METHOD'] !== 'GET' || parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) !== '/measure'
        || !is_string($challenge) || count($_GET) !== 1) { throw new RuntimeException('Invalid measurement request.'); }
    $profile_bytes = file_get_contents('/control/profile.json');
    $profile = json_decode($profile_bytes, true, 32, JSON_THROW_ON_ERROR);
    $secret = json_decode(file_get_contents('/control/secret.json'), true, 8, JSON_THROW_ON_ERROR);
    $database = $profile['database'];
    if ($database['host'] !== 'db') { throw new RuntimeException('Collector can only use its internal job DB.'); }
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $db = new mysqli('db', $secret['database_user'], $secret['database_password'], $database['name']);
    $db->set_charset('utf8mb4');
    $record = ['job_id' => $profile['job_id'], 'profile_sha256' => hash('sha256', $profile_bytes),
        'challenge' => $challenge, 'issued_at' => time(), 'measurement' => (new ProjectMeasurement($profile))->capture($db, $secret['database_hmac'])];
    $key = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(hex2bin($secret['signing_seed'])));
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    echo ProjectMeasurement::encode(['record' => $record, 'signature' => bin2hex(sodium_crypto_sign_detached(ProjectMeasurement::encode($record), $key))]);
} catch (Throwable $error) {
    http_response_code(503); header('Content-Type: application/json');
    error_log('Project fingerprint collector refused: ' . $error->getMessage());
    echo '{"error":"Project measurement refused"}';
}
