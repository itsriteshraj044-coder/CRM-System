<?php
declare(strict_types=1);

/**
 * In-process HTTP test client. Boots the real Kernel, keeps an in-memory session between
 * requests, auto-adds the CSRF token, and offers helpers to log in as users / super admins.
 */
final class TestClient
{
    public App\Core\Kernel $kernel;
    public ?App\Core\Response $last = null;

    public function __construct()
    {
        $this->kernel = new App\Core\Kernel();
    }

    public function request(string $method, string $uri, array $data = [], array $headers = [], ?string $body = null, array $files = []): App\Core\Response
    {
        App\Core\Auth::flush();
        App\Core\Tenant::set(null);
        App\Core\Modules::flush();
        App\Core\Settings::flush();
        App\Services\CustomFields::flush();
        App\Core\View::reset();
        if (strtoupper($method) !== 'GET' && !isset($data['_token']) && !isset($headers['HTTP_AUTHORIZATION'])) {
            $data['_token'] = App\Core\Csrf::token();
        }
        $server = $headers + ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'TestClient'];
        $req = App\Core\Request::create($method, $uri, $data, $server, $body, $files);
        $this->last = $this->kernel->handle($req);
        App\Core\Deferred::run();
        return $this->last;
    }

    public function get(string $uri, array $query = []): App\Core\Response
    {
        return $this->request('GET', $uri, $query);
    }

    public function post(string $uri, array $data = []): App\Core\Response
    {
        return $this->request('POST', $uri, $data);
    }

    public function json(string $method, string $uri, array $data = [], array $headers = []): App\Core\Response
    {
        $body = json_encode($data);
        return $this->request($method, $uri, [], $headers + ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    }

    public function ajax(string $method, string $uri, array $data = []): App\Core\Response
    {
        return $this->request($method, $uri, $data, ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    }

    public function loginAs(int $userId): void
    {
        $this->logout();
        $u = App\Core\DB::first('SELECT * FROM users WHERE id = ?', [$userId]);
        App\Core\Session::put('auth_user_id', (int) $u['id']);
        App\Core\Session::put('auth_user_ver', (int) $u['auth_version']);
    }

    public function loginAdmin(int $adminId = 1): void
    {
        $this->logout();
        $a = App\Core\DB::first('SELECT * FROM super_admins WHERE id = ?', [$adminId]);
        App\Core\Session::put('auth_admin_id', (int) $a['id']);
        App\Core\Session::put('auth_admin_ver', (int) $a['auth_version']);
    }

    public function logout(): void
    {
        App\Core\Session::reset();
        App\Core\Auth::flush();
    }

    public function followRedirect(): App\Core\Response
    {
        $loc = $this->last->headers['Location'] ?? null;
        if (!$loc) {
            throw new RuntimeException('Last response was not a redirect.');
        }
        return $this->get(str_replace(config('app.url'), '', $loc));
    }
}

final class Assert
{
    public static int $count = 0;

    public static function true(mixed $cond, string $msg = 'Expected true'): void
    {
        self::$count++;
        if (!$cond) {
            throw new RuntimeException($msg);
        }
    }

    public static function equals(mixed $expected, mixed $actual, string $msg = ''): void
    {
        self::$count++;
        if ($expected != $actual) {
            throw new RuntimeException(($msg ? "$msg: " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    public static function status(int $expected, App\Core\Response $r, string $msg = ''): void
    {
        self::$count++;
        if ($r->status !== $expected) {
            $loc = $r->headers['Location'] ?? '';
            // For server errors show the exception text from the (debug) error page, not just the page head.
            $text = preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<(script|style|head)\b.*?</\1>#si', '', $r->body)));
            $body = $r->status >= 500 && preg_match('/([A-Za-z\\]+(Exception|Error)[^@]*@ [^ ]+)/', $text, $m) ? $m[1] : mb_substr($text, 0, 600);
            throw new RuntimeException(($msg ? "$msg: " : '') . "expected HTTP $expected, got {$r->status} $loc " . preg_replace('/\s+/', ' ', $body));
        }
    }

    public static function redirectTo(string $path, App\Core\Response $r): void
    {
        self::$count++;
        $loc = (string) ($r->headers['Location'] ?? '');
        if (!$r->isRedirect() || !str_ends_with(parse_url($loc, PHP_URL_PATH) ?: '/', $path)) {
            throw new RuntimeException("Expected redirect to $path, got HTTP {$r->status} Location: $loc");
        }
    }

    public static function contains(string $needle, string $haystack, string $msg = ''): void
    {
        self::$count++;
        if (!str_contains($haystack, $needle)) {
            throw new RuntimeException(($msg ? "$msg: " : '') . "response does not contain '$needle'");
        }
    }

    /** The body is a valid .xlsx whose first worksheet contains $needle. */
    public static function xlsxContains(string $needle, string $body, string $msg = ''): void
    {
        self::$count++;
        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($tmp, $body);
        try {
            $parts = App\Services\Zip::read($tmp);
        } finally {
            @unlink($tmp);
        }
        $sheet = $parts['xl/worksheets/sheet1.xml'] ?? '';
        if (!isset($parts['[Content_Types].xml'], $parts['xl/workbook.xml']) || !str_contains($sheet, htmlspecialchars($needle, ENT_XML1))) {
            throw new RuntimeException(($msg ? "$msg: " : '') . "xlsx does not contain '$needle'");
        }
    }

    public static function notContains(string $needle, string $haystack, string $msg = ''): void
    {
        self::$count++;
        if (str_contains($haystack, $needle)) {
            throw new RuntimeException(($msg ? "$msg: " : '') . "response unexpectedly contains '$needle'");
        }
    }
}
