<?php

declare(strict_types=1);

namespace ContactModule\Http;

use ContactModule\Config\Config;
use ContactModule\Config\ConfigLoader;
use ContactModule\Contracts\CaptchaInterface;
use ContactModule\Database\Connection;
use ContactModule\DTO\MessageDateRange;
use ContactModule\Security\RateLimiter;
use ContactModule\Security\TrustedProxyResolver;
use ContactModule\Security\TurnstileAdapter;
use ContactModule\Services\AdminInbox;
use ContactModule\Support\HttpClient;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

final class AdminPanel
{
    private const SESSION_COOKIE = 'PCM_ADMIN';
    private const PAGE_SIZES = [25, 50, 100];
    private const CSP = 'default-src \'none\'; style-src \'unsafe-inline\'; '
        . 'form-action \'self\'; frame-ancestors \'none\'; base-uri \'none\'';

    private function __construct(
        private Config $config,
        private Request $request,
        private ?CaptchaInterface $captcha,
    ) {
    }

    public static function serve(string $package, string $root, ?HttpClient $http = null): void
    {
        header('Cache-Control: no-store');
        header('Content-Type: text/html; charset=UTF-8');
        header('Content-Security-Policy: ' . self::CSP);
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');

        try {
            $config = ConfigLoader::load($package, $root, checkPdoDrivers: false);
            $captcha = TurnstileAdapter::fromConfig($config, $http ?? new HttpClient());
            (new self($config, new Request($_SERVER, $_GET), $captcha))->handle();
        } catch (Throwable $error) {
            error_log('contact-module: admin request failed (' . $error::class . ')');
            http_response_code(503);
            echo 'El panel no está disponible.';
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        }
    }

    private function handle(): void
    {
        $name = $this->config->text('ADMIN_USERNAME');
        $hash = $this->config->text('ADMIN_PASSWORD_HASH');
        if (
            !$this->config->flag('ADMIN_ENABLED') || !$this->config->flag('RATE_LIMIT_ENABLED')
            || preg_match('/\A[A-Za-z0-9_.@-]{3,64}\z/D', $name) !== 1
            || password_get_info($hash)['algoName'] !== 'bcrypt'
        ) {
            http_response_code(404);
            echo 'Página no disponible.';
            return;
        }

        $method = $this->request->value('REQUEST_METHOD');
        if (!in_array($method, ['GET', 'POST'], true)) {
            header('Allow: GET, POST');
            http_response_code(405);
            return;
        }
        $origin = $this->config->text('APP_URL');
        $secure = str_starts_with($origin, 'https://');
        $local = in_array(parse_url($origin, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)
            && in_array($this->request->value('REMOTE_ADDR'), ['127.0.0.1', '::1'], true);
        $https = in_array(strtolower($this->request->value('HTTPS')), ['on', '1'], true);
        if ($secure ? !$https : !$local) {
            http_response_code(403);
            echo 'Abre el panel mediante HTTPS.';
            return;
        }

        $path = $this->config->text('APP_BASE_PATH') . '/admin.php';
        $stamp = hash('sha256', $name . "\0" . $hash);
        $this->startSession($secure, $path);
        $now = time();
        $lastSeen = $_SESSION['last_seen'] ?? null;
        $signedIn = $_SESSION['signed_in'] ?? null;
        $loggedIn = is_string($_SESSION['auth'] ?? null)
            && hash_equals($stamp, $_SESSION['auth'])
            && is_int($lastSeen) && $lastSeen > $now - 1800
            && is_int($signedIn) && $signedIn > $now - 28800;
        if ($loggedIn) {
            $_SESSION['last_seen'] = $now;
        } else {
            unset($_SESSION['auth'], $_SESSION['last_seen'], $_SESSION['signed_in']);
        }
        $token = $_SESSION['csrf'] ?? null;
        if (!is_string($token)) {
            $token = $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        $error = '';

        if ($method === 'POST') {
            $error = $this->post($path, $secure, $loggedIn, $token, $name, $hash, $stamp, $now);
            if ($error === '') {
                return;
            }
        }

        session_write_close();
        $page = filter_var($this->request->query['page'] ?? 1, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 100000],
        ]) ?: 1;
        $pageSizes = self::PAGE_SIZES;
        $requestedSize = filter_var($this->request->query['per_page'] ?? null, FILTER_VALIDATE_INT);
        $pageSize = in_array($requestedSize, $pageSizes, true) ? $requestedSize : $pageSizes[0];
        $showInbox = $loggedIn && $this->config->flag('DATABASE_ENABLED');
        $export = $method === 'GET' && ($this->request->query['download'] ?? null) === 'csv';
        $range = MessageDateRange::fromQuery($showInbox ? $this->request->query : []);
        $messages = [];
        if ($export && !$showInbox) {
            http_response_code($loggedIn ? 404 : 403);
            echo 'La descarga no está disponible.';
            return;
        }
        if ($range->error !== '') {
            http_response_code(400);
            $error = $range->error;
        } elseif ($showInbox) {
            try {
                $pdo = $this->config->text('DB_DRIVER') === 'sqlite'
                    ? Connection::sqlite($this->config->path($this->config->text('DB_PATH')), readOnly: true)
                    : Connection::mysql($this->config);
                $inbox = new AdminInbox($pdo);
                $query = $inbox->query($range, $export ? null : $pageSize + 1, ($page - 1) * $pageSize);
                if ($export) {
                    $this->download($inbox, $query);
                    return;
                }
                $messages = $query->fetchAll();
            } catch (PDOException) {
                error_log('contact-module: admin inbox unavailable');
                http_response_code(503);
                $error = 'No se pudo consultar la bandeja. Inténtalo de nuevo en unos minutos.';
                $showInbox = false;
            }
        }
        $sheetsEnabled = $loggedIn && $this->config->flag('GOOGLE_SHEETS_ENABLED');
        $spreadsheetId = $this->config->text('ADMIN_GOOGLE_SPREADSHEET_ID');
        $sheetsUrl = $sheetsEnabled && preg_match('/\A[A-Za-z0-9_-]+\z/D', $spreadsheetId) === 1
            ? 'https://docs.google.com/spreadsheets/d/' . $spreadsheetId . '/edit' : '';
        $emailOnly = $loggedIn && $this->config->text('STORAGE_MODE') === 'email_only';
        $hasMore = count($messages) > $pageSize && $page < 100000;
        $messages = array_slice($messages, 0, $pageSize);
        $showTurnstile = !$loggedIn && $this->captcha !== null;
        $turnstileSiteKey = $showTurnstile ? $this->config->text('TURNSTILE_SITE_KEY') : '';
        $turnstileAction = TurnstileAdapter::ADMIN_ACTION;
        if ($showTurnstile) {
            header('Content-Security-Policy: ' . self::CSP
                . '; script-src https://challenges.cloudflare.com; frame-src https://challenges.cloudflare.com');
        }
        require $this->config->package . '/templates/admin.php';
    }

    private function startSession(bool $secure, string $path): void
    {
        if (session_status() !== PHP_SESSION_NONE) {
            throw new RuntimeException('Admin session requires an isolated endpoint.');
        }
        session_name(self::SESSION_COOKIE);
        if (
            !session_start([
                'use_strict_mode' => 1, 'use_only_cookies' => 1, 'cookie_httponly' => 1,
                'cookie_secure' => $secure, 'cookie_samesite' => 'Strict', 'cookie_path' => $path,
                'cache_limiter' => '',
            ])
        ) {
            throw new RuntimeException('Admin session unavailable.');
        }
    }

    private function post(
        string $path,
        bool $secure,
        bool $loggedIn,
        string $token,
        string $name,
        string $hash,
        string $stamp,
        int $now,
    ): string {
        $length = $this->request->value('CONTENT_LENGTH');
        $submitted = $_POST['csrf'] ?? null;
        $maxLength = !$loggedIn && $this->captcha !== null ? 8192 : 4096;
        if (
            !ctype_digit($length) || (int) $length > $maxLength
            || !isset($_COOKIE[self::SESSION_COOKIE]) || !is_string($submitted) || !hash_equals($token, $submitted)
        ) {
            http_response_code(403);
            return 'La sesión del formulario venció. Vuelve a abrir el panel.';
        }

        $action = $_POST['action'] ?? null;
        if ($loggedIn && $action === 'logout') {
            $_SESSION = [];
            session_destroy();
            setcookie(self::SESSION_COOKIE, '', [
                'expires' => 1, 'path' => $path, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict',
            ]);
        } elseif (!$loggedIn && $action === 'login') {
            $proxy = new TrustedProxyResolver($this->config->list('TRUSTED_PROXIES'));
            $ip = $proxy->resolve(
                $this->request->value('REMOTE_ADDR'),
                $this->request->value('HTTP_X_FORWARDED_FOR')
            );
            if (!$this->allowLogin($ip ?? 'unknown')) {
                header('Retry-After: 900');
                http_response_code(429);
                return 'Demasiados intentos. Inténtalo de nuevo en unos minutos.';
            }
            if ($this->captcha !== null) {
                $response = $_POST['cf-turnstile-response'] ?? null;
                try {
                    $verified = is_string($response)
                        && $this->captcha->verify($response, TurnstileAdapter::ADMIN_ACTION, $ip);
                } catch (RuntimeException) {
                    error_log('contact-module: admin turnstile unavailable');
                    http_response_code(503);
                    return 'La verificación de seguridad no está disponible. Inténtalo de nuevo en unos minutos.';
                }
                if (!$verified) {
                    http_response_code(403);
                    return 'Completa la verificación de seguridad y vuelve a intentarlo.';
                }
            }
            $username = $_POST['username'] ?? null;
            $password = $_POST['password'] ?? null;
            $valid = is_string($password) && strlen($password) <= 72
                && !str_contains($password, "\0") && password_verify($password, $hash);
            if (!$valid || !is_string($username) || !hash_equals($name, $username)) {
                http_response_code(401);
                return 'El usuario o la contraseña no son válidos.';
            }
            if (!session_regenerate_id(true)) {
                throw new RuntimeException('Cannot renew admin session.');
            }
            $_SESSION = [
                'auth' => $stamp, 'signed_in' => $now, 'last_seen' => $now, 'csrf' => bin2hex(random_bytes(32)),
            ];
            session_write_close();
        } else {
            http_response_code(403);
            return 'La operación no está disponible.';
        }

        header('Location: ' . $path, true, 303);
        return '';
    }

    private function allowLogin(string $address): bool
    {
        if ($this->config->text('RATE_LIMIT_DRIVER') === 'sqlite') {
            $path = $this->config->path('storage/cache/rate.sqlite');
            if (!is_file($path)) {
                throw new RuntimeException('Rate limit database unavailable.');
            }
            $pdo = Connection::sqlite($path);
        } else {
            $pdo = Connection::mysql($this->config);
        }
        $limiter = new RateLimiter($pdo, $this->config->text('RATE_LIMIT_KEY'));
        return $limiter->allow('admin_ip', $address, 10, 900)
            && $limiter->allow('admin_global', 'all', 80, 900);
    }

    private function download(AdminInbox $inbox, PDOStatement $query): void
    {
        $stream = fopen('php://output', 'wb');
        if ($stream === false) {
            throw new RuntimeException('Cannot open CSV output.');
        }
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="mensajes-contacto.csv"');
        try {
            $inbox->writeCsv($query, $stream);
        } catch (PDOException) {
            error_log('contact-module: admin export interrupted');
        } finally {
            fclose($stream);
        }
    }
}
