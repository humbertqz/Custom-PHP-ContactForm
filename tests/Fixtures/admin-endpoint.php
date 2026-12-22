<?php

declare(strict_types=1);

use ContactModule\Http\AdminPanel;
use ContactModule\Support\HttpClient;

$root = $argv[1];
$package = dirname(__DIR__, 2);
$scenario = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
putenv('CONTACT_MODULE_ROOT=' . $root);
putenv('CONTACT_MODULE_PACKAGE=' . $package);
ini_set('session.save_path', $root . '/sessions');
ini_set('error_log', $root . '/php-errors.log');
$_SERVER = [
    'DOCUMENT_ROOT' => $package . '/public',
    'REQUEST_METHOD' => $scenario['method'] ?? 'GET',
    'CONTENT_LENGTH' => '256',
    'REMOTE_ADDR' => '127.0.0.1',
];
$_GET = $scenario['query'] ?? [];
$_POST = $scenario['body'] ?? [];
$_COOKIE = isset($scenario['session']) ? ['PCM_ADMIN' => $scenario['session']] : [];
ob_start();
if ($scenario['stubTurnstile'] ?? false) {
    require $package . '/vendor/autoload.php';
    $http = new class extends HttpClient {
        public function request(
            string $method,
            string $url,
            ?string $body,
            int $timeout,
            array $headers = ['Content-Type: application/json'],
        ): array {
            $input = json_decode($body ?? '', true, 8, JSON_THROW_ON_ERROR);
            $token = $input['response'];
            if ($token === 'outage') {
                throw new RuntimeException('Simulated outage.');
            }
            $data = match ($token) {
                'valid' => ['success' => true, 'hostname' => 'localhost', 'action' => 'admin_login'],
                'contact' => ['success' => true, 'hostname' => 'localhost', 'action' => 'contact'],
                'other-host' => ['success' => true, 'hostname' => 'other.example', 'action' => 'admin_login'],
                default => ['success' => false, 'error-codes' => ['timeout-or-duplicate']],
            };
            return ['status' => 200, 'body' => json_encode($data, JSON_THROW_ON_ERROR), 'location' => null];
        }
    };
    AdminPanel::serve($package, $root, $http);
} else {
    require $package . '/public/admin.php';
}
$body = ob_get_clean();
echo json_encode([
    'status' => http_response_code() ?: 200, 'body' => $body, 'session' => session_id(),
], JSON_THROW_ON_ERROR);
