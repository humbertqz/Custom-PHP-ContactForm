<?php

declare(strict_types=1);

namespace ContactModuleTests;

use ContactModule\Database\Connection;
use ContactModule\DTO\DeliveryStatus;
use ContactModule\DTO\Submission;
use ContactModule\Storage\SQLiteAdapter;
use ContactModule\Storage\MySQLAdapter;
use ContactModule\Support\Uuid;
use Dotenv\Dotenv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdminPanelTest extends TestCase
{
    /** @var array<string,string> */
    private array $databaseEnv = [];
    private bool $stubTurnstile = false;

    /** @return iterable<string,array{string,bool}> */
    public static function drivers(): iterable
    {
        foreach (['sqlite', 'mysql', 'mariadb'] as $driver) {
            yield $driver => [$driver, false];
        }
        yield 'sqlite-turnstile' => ['sqlite', true];
    }

    #[DataProvider('drivers')]
    public function testLoginShowsEscapedMessagesAndLogoutRevokesAccess(string $driver, bool $turnstile): void
    {
        if (!class_exists(Dotenv::class) || !function_exists('proc_open')) {
            self::markTestSkipped('Composer dependencies and proc_open are required.');
        }
        if ($driver !== 'sqlite') {
            $name = getenv('CONTACT_TEST_MYSQL_DATABASE');
            if (!$name || !str_ends_with($name, '_test') || !in_array('mysql', \PDO::getAvailableDrivers(), true)) {
                self::markTestSkipped('Provide an isolated MySQL/MariaDB database ending in _test.');
            }
            $this->databaseEnv = [
                'DB_HOST' => getenv('CONTACT_TEST_MYSQL_HOST') ?: '127.0.0.1',
                'DB_PORT' => getenv('CONTACT_TEST_MYSQL_PORT') ?: '3306',
                'DB_DATABASE' => $name,
                'DB_USERNAME' => getenv('CONTACT_TEST_MYSQL_USER') ?: '',
                'DB_PASSWORD' => getenv('CONTACT_TEST_MYSQL_PASSWORD') ?: '',
            ];
        }
        $root = sys_get_temp_dir() . '/contact-admin-test-' . bin2hex(random_bytes(12));
        mkdir($root, 0700);
        mkdir("$root/sessions", 0700);
        $password = 'synthetic-login-password';
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]);
        $rateKey = bin2hex(random_bytes(32));
        $this->stubTurnstile = $turnstile;
        $siteKey = 'synthetic-site-key';
        $secret = 'synthetic-secret-key';
        $captcha = $turnstile
            ? "TURNSTILE_ENABLED=true\nTURNSTILE_SITE_KEY=$siteKey\nTURNSTILE_SECRET_KEY=$secret\n"
                . "TURNSTILE_ALLOWED_HOSTNAMES=localhost\n"
            : "TURNSTILE_ENABLED=false\n";
        $env = "APP_ENV=local\nAPP_URL=http://localhost\nRATE_LIMIT_KEY=$rateKey\n" . $captcha
            . "DB_DRIVER=$driver\nRATE_LIMIT_DRIVER=$driver\n";
        $admin = "ADMIN_ENABLED=true\nADMIN_USERNAME=operator\nADMIN_PASSWORD_HASH='$hash'\n";
        file_put_contents("$root/.env", $env);
        $id = Uuid::create();
        $ids = [$id];
        $storage = $pdo = null;
        try {
            $disabled = $this->request($root, []);
            self::assertSame(404, $disabled['status']);
            $php = dirname(__DIR__, 2) . '/bin/install.php';
            [$code, $output] = $this->command([PHP_BINARY, $php, '--non-interactive'], '', [
                'CONTACT_MODULE_ROOT' => $root,
            ] + $this->databaseEnv);
            self::assertSame(0, $code, $output);
            if ($driver === 'sqlite') {
                $storage = new SQLiteAdapter(Connection::sqlite("$root/storage/database/contacts.sqlite"));
            } else {
                $pdo = Connection::mysql(Support::config($this->databaseEnv));
                $storage = new MySQLAdapter($pdo);
                self::assertFileDoesNotExist("$root/storage/database/contacts.sqlite");
                self::assertFileDoesNotExist("$root/storage/cache/rate.sqlite");
            }
            $submission = new Submission(
                $id,
                'contact',
                '2026-11-25T00:00:00Z',
                ['name' => 'QA', 'message' => '<img src=x onerror=alert(1)>', 'utm' => 'utm_campaign=noviembre']
            );
            self::assertSame(DeliveryStatus::Completed, $storage->save($submission)->status);
            file_put_contents("$root/.env", $env . $admin);

            $login = $this->request($root, []);
            self::assertSame(200, $login['status']);
            self::assertStringContainsString('Iniciar sesión', $login['body']);
            self::assertStringNotContainsString('utm_campaign=noviembre', $login['body']);
            $post = ['method' => 'POST', 'session' => $login['session'], 'body' => [
                'action' => 'login', 'username' => 'operator', 'password' => $password, 'csrf' => 'invalid',
            ]];
            self::assertSame(403, $this->request($root, $post)['status']);
            $post['body']['csrf'] = $this->token($login['body']);
            $challengeAttempts = 0;
            if ($turnstile) {
                self::assertStringContainsString(
                    'https://challenges.cloudflare.com/turnstile/v0/api.js',
                    $login['body']
                );
                self::assertStringContainsString('data-sitekey="' . $siteKey . '"', $login['body']);
                self::assertStringContainsString('data-action="admin_login"', $login['body']);
                self::assertStringNotContainsString($secret, $login['body']);
                self::assertSame(403, $this->request($root, $post)['status']);
                $rejections = ['contact' => 403, 'other-host' => 403, 'expired' => 403, 'outage' => 503];
                foreach ($rejections as $token => $status) {
                    $post['body']['cf-turnstile-response'] = $token;
                    $rejected = $this->request($root, $post);
                    self::assertSame($status, $rejected['status']);
                    self::assertStringContainsString('data-action="admin_login"', $rejected['body']);
                }
                $challengeAttempts = count($rejections) + 1;
                $post['body']['cf-turnstile-response'] = 'valid';
            } else {
                self::assertStringNotContainsString('challenges.cloudflare.com', $login['body']);
            }
            $post['body']['password'] = 'wrong-password';
            self::assertSame(401, $this->request($root, $post)['status']);

            $post['body']['password'] = $password;
            $auth = $this->request($root, $post);
            self::assertSame(303, $auth['status']);
            self::assertNotSame($login['session'], $auth['session']);
            $messages = $this->request($root, ['session' => $auth['session']]);
            self::assertSame(200, $messages['status']);
            self::assertStringNotContainsString('challenges.cloudflare.com', $messages['body']);
            self::assertStringContainsString('utm_campaign=noviembre', $messages['body']);
            self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $messages['body']);
            self::assertStringNotContainsString('<img src=x', $messages['body']);

            $lastMessage = "Línea 1, con \"comillas\"\nLínea 2";
            $samples = [
                ['2026-11-24T23:59:59Z', 'Fuera del rango anterior', 'QA'],
                ['2026-11-26T00:00:00Z', 'Fuera del rango posterior', 'QA'],
                ['2026-11-25T23:59:59Z', $lastMessage, ' =1+1'],
                ...array_fill(0, 100, ['2026-11-25T12:00:00Z', 'Mensaje del rango', 'QA']),
            ];
            foreach ($samples as [$received, $message, $sender]) {
                $ids[] = $sampleId = Uuid::create();
                $sample = new Submission($sampleId, 'contact', $received, ['name' => $sender, 'message' => $message]);
                self::assertSame(DeliveryStatus::Completed, $storage->save($sample)->status);
            }
            $this->assertDateFilterAndDownload($root, $auth['session'], $lastMessage);

            $sheetsConfig = "GOOGLE_SHEETS_ENABLED=true\n"
                . "GOOGLE_SCRIPT_URL=https://script.google.com/macros/s/synthetic/exec\n"
                . 'GOOGLE_SCRIPT_TOKEN=' . str_repeat('s', 32) . "\nADMIN_GOOGLE_SPREADSHEET_ID=private-test-id\n";
            $sheetsUrl = 'https://docs.google.com/spreadsheets/d/private-test-id/edit';
            file_put_contents("$root/.env", $env . $admin . $sheetsConfig
                . "DATABASE_ENABLED=false\nSTORAGE_MODE=google_sheets_only\n");
            self::assertStringNotContainsString('private-test-id', $this->request($root, [])['body']);
            $sheets = $this->request($root, ['session' => $auth['session']]);
            self::assertSame(200, $sheets['status']);
            self::assertStringContainsString($sheetsUrl, $sheets['body']);
            self::assertStringNotContainsString('utm_campaign=noviembre', $sheets['body']);
            self::assertStringNotContainsString('Descargar CSV', $sheets['body']);
            self::assertSame(404, $this->request($root, [
                'session' => $auth['session'], 'query' => ['download' => 'csv'],
            ])['status']);

            if ($driver === 'sqlite') {
                file_put_contents("$root/.env", $env . $admin . $sheetsConfig
                    . "STORAGE_MODE=fallback\nDB_PATH=storage/database/missing.sqlite\n");
                $unavailable = $this->request($root, ['session' => $auth['session']]);
                self::assertSame(503, $unavailable['status']);
                self::assertStringContainsString('No se pudo consultar la bandeja', $unavailable['body']);
                self::assertStringContainsString($sheetsUrl, $unavailable['body']);
                self::assertStringContainsString('Cerrar sesión', $unavailable['body']);
                self::assertFileDoesNotExist("$root/storage/database/missing.sqlite");
            }

            file_put_contents("$root/.env", $env . $admin . "DATABASE_ENABLED=false\nSTORAGE_MODE=email_only\n"
                . "MAIL_ENABLED=true\nMAIL_TRANSPORT=mail\nMAIL_FROM_ADDRESS=sender@example.com\n"
                . "MAIL_TO_ADDRESS=inbox@example.com\n");
            $email = $this->request($root, ['session' => $auth['session']]);
            self::assertSame(200, $email['status']);
            self::assertStringContainsString('buzón que recibe las notificaciones', $email['body']);
            file_put_contents("$root/.env", $env . $admin);

            $logout = $this->request($root, ['method' => 'POST', 'session' => $auth['session'], 'body' => [
                'action' => 'logout', 'csrf' => $this->token($messages['body']),
            ]]);
            self::assertSame(303, $logout['status']);
            $afterLogout = $this->request($root, ['session' => $auth['session']]);
            self::assertStringContainsString('Iniciar sesión', $afterLogout['body']);
            self::assertStringNotContainsString('utm_campaign=noviembre', $afterLogout['body']);

            $post['session'] = $afterLogout['session'];
            $post['body']['csrf'] = $this->token($afterLogout['body']);
            $post['body']['password'] = 'wrong-password';
            for ($attempt = $challengeAttempts; $attempt < 8; $attempt++) {
                self::assertSame(401, $this->request($root, $post)['status']);
            }
            self::assertSame(429, $this->request($root, $post)['status']);
        } finally {
            if ($pdo !== null) {
                foreach ($ids as $savedId) {
                    $storage->delete($savedId);
                }
                $pdo->prepare('DELETE FROM rate_limits WHERE bucket IN (?, ?)')->execute([
                    hash_hmac('sha256', "admin_ip\0" . '127.0.0.1', $rateKey),
                    hash_hmac('sha256', "admin_global\0all", $rateKey),
                ]);
            }
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
    }

    private function assertDateFilterAndDownload(string $root, string $session, string $lastMessage): void
    {
        $auth = ['session' => $session];
        $range = ['from' => '2026-11-25', 'to' => '2026-11-25'];
        $filtered = $this->request($root, $auth + ['query' => $range]);
        self::assertSame(200, $filtered['status']);
        self::assertStringContainsString('25 mensajes en esta página', $filtered['body']);
        self::assertStringContainsString('<option value="25" selected>', $filtered['body']);
        self::assertStringContainsString('page=2&amp;from=2026-11-25&amp;to=2026-11-25', $filtered['body']);
        self::assertStringNotContainsString('Fuera del rango', $filtered['body']);
        $older = $this->request($root, $auth + ['query' => $range + ['page' => '2']]);
        self::assertStringContainsString('25 mensajes en esta página', $older['body']);
        self::assertStringContainsString('page=1&amp;from=2026-11-25&amp;to=2026-11-25', $older['body']);
        foreach ([50, 100] as $size) {
            $params = $range + ['per_page' => (string) $size];
            $first = $this->request($root, $auth + ['query' => $params]);
            self::assertStringContainsString($size . ' mensajes en esta página', $first['body']);
            self::assertStringContainsString('<option value="' . $size . '" selected>', $first['body']);
            self::assertStringContainsString(
                'page=2&amp;from=2026-11-25&amp;to=2026-11-25&amp;per_page=' . $size,
                $first['body']
            );
            self::assertStringContainsString('?per_page=' . $size . '">Limpiar filtro', $first['body']);
        }
        $last = $this->request($root, $auth + ['query' => $range + ['page' => '2', 'per_page' => '100']]);
        self::assertStringContainsString('2 mensajes en esta página', $last['body']);
        self::assertStringContainsString('utm_campaign=noviembre', $last['body']);
        self::assertStringNotContainsString('Fuera del rango', $last['body']);
        $invalidSize = $this->request($root, $auth + ['query' => $range + ['per_page' => '150']]);
        self::assertStringContainsString('25 mensajes en esta página', $invalidSize['body']);

        $fromOnly = $this->request($root, $auth + ['query' => ['from' => '2026-11-26']]);
        self::assertStringContainsString('Fuera del rango posterior', $fromOnly['body']);
        self::assertStringNotContainsString('Mensaje del rango', $fromOnly['body']);

        $export = ['query' => $range + ['download' => 'csv', 'page' => '2', 'per_page' => '50']];
        $denied = $this->request($root, $export);
        self::assertSame(403, $denied['status']);
        self::assertStringNotContainsString('Mensaje del rango', $denied['body']);
        $csv = $this->request($root, $auth + $export);
        self::assertSame(200, $csv['status']);
        self::assertStringStartsWith("\xEF\xBB\xBF", $csv['body']);
        $stream = fopen('php://memory', 'w+b');
        self::assertIsResource($stream);
        fwrite($stream, substr($csv['body'], 3));
        rewind($stream);
        $rows = [];
        while (($row = fgetcsv($stream, escape: '')) !== false) {
            $rows[] = $row;
        }
        fclose($stream);
        self::assertCount(103, $rows);
        self::assertSame('Recibido (UTC)', $rows[0][0]);
        self::assertSame('2026-11-25T23:59:59Z', $rows[101][0]);
        self::assertSame("' =1+1", $rows[101][1]);
        self::assertSame($lastMessage, $rows[101][5]);
        self::assertSame('2026-11-25T00:00:00Z', $rows[102][0]);

        $invalidRanges = [
            ['from' => '2026-02-30'],
            ['to' => ['2026-11-25']],
            ['from' => '2026-11-26', 'to' => '2026-11-25'],
        ];
        foreach ($invalidRanges as $invalid) {
            $response = $this->request($root, $auth + ['query' => $invalid + ['download' => 'csv']]);
            self::assertSame(400, $response['status']);
            self::assertStringNotContainsString('Mensaje del rango', $response['body']);
        }
        $empty = $this->request($root, $auth + ['query' => ['to' => '2026-11-23']]);
        self::assertStringContainsString('No hay mensajes en el rango seleccionado.', $empty['body']);
    }

    private function token(string $page): string
    {
        self::assertSame(1, preg_match('/name="csrf" value="([a-f0-9]{64})"/', $page, $match));
        return $match[1];
    }

    /** @param array<string,mixed> $scenario @return array{status:int,body:string,session:string} */
    private function request(string $root, array $scenario): array
    {
        $fixture = dirname(__DIR__) . '/Fixtures/admin-endpoint.php';
        [$code, $output] = $this->command(
            [PHP_BINARY, $fixture, $root],
            json_encode($scenario + ['stubTurnstile' => $this->stubTurnstile], JSON_THROW_ON_ERROR),
            $this->databaseEnv ?: null
        );
        self::assertSame(0, $code, $output);
        return json_decode($output, true, 8, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $command @param array<string,string> $env @return array{int,string} */
    private function command(array $command, string $input, ?array $env = null): array
    {
        $child = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($child);
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $code = proc_close($child);
        self::assertSame('', $errors);
        return [$code, $output];
    }
}
