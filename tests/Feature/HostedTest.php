<?php
declare(strict_types=1);
namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/** The online copy (APP_ENV=hosted), on its own web server. */
final class HostedTest extends TestCase
{
    private const URL = 'http://127.0.0.1:8898';
    private const SETTINGS = ['APP_ENV' => 'hosted', 'SITE_PASSWORD' => 'site-pass-2027', 'SEED_PASSWORD' => 'seed-pass-2027', 'ANPR_API_KEY' => 'a-long-camera-key-for-tests', 'COOKIE_SECURE' => '1', 'APP_URL' => self::URL];
    /** @var resource|null */
    private $server = null;
    /** @var array<string, string> */
    private array $cookies = [];

    protected function setUp(): void { drop_all_tables(); run_migrations(); seed_sample(); }
    protected function tearDown(): void { if ($this->server) { proc_terminate($this->server); proc_close($this->server); } }

    /** @param array<string, string> $change */
    private function start(array $change = []): void
    {
        $root = dirname(__DIR__, 2);
        $log = ['file', sys_get_temp_dir() . '/gfp-hosted.log', 'a'];
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:8898', '-t', "$root/public", "$root/public/router.php"], [1 => $log, 2 => $log], $pipes, $root, $change + self::SETTINGS + getenv());
        self::assertIsResource($server);
        $this->server = $server;
        for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', 8898); $i++) usleep(100000);
    }

    /** @param array<string, string>|null $form @param list<string> $headers @return array{int, string, string} */
    private function call(string $path, ?array $form = null, array $headers = []): array
    {
        $c = curl_init(self::URL . $path);
        $where = '';
        // Secure cookies are not sent over plain http, so this small client passes them on itself
        $jar = implode('; ', array_map(static fn(string $k, string $v): string => "$k=$v", array_keys($this->cookies), $this->cookies));
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => [...$headers, "Cookie: $jar"],
            CURLOPT_HEADERFUNCTION => function ($c, string $line) use (&$where): int {
                if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $m)) $this->cookies[$m[1]] = $m[2];
                if (preg_match('/^Location: (\S+)/i', $line, $m)) $where = $m[1];
                return strlen($line);
            }]);
        if ($form !== null) curl_setopt($c, CURLOPT_POSTFIELDS, http_build_query($form));
        $body = (string) curl_exec($c);
        return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $where, $body];
    }

    private function enter(string $password): string
    {
        preg_match('/name="_csrf" value="([^"]+)"/', $this->call('/gate.php')[2], $m);
        return $this->call('/gate.php', ['_csrf' => $m[1] ?? '', 'site_password' => $password])[1];
    }

    public function testEveryPageNeedsTheSitePassword(): void
    {
        $this->start();
        foreach (glob(dirname(__DIR__, 2) . '/public/*.php') ?: [] as $file) {
            $page = '/' . basename($file);
            if (in_array($page, ['/gate.php', '/router.php'], true)) continue;
            self::assertSame('/gate.php', $this->call($page)[1], $page);
        }
        self::assertSame('', $this->enter('wrong'));
        self::assertSame('/gate.php', $this->call('/login.php')[1]);
        self::assertSame('/login.php', $this->enter('site-pass-2027'));
        [$code, , $html] = $this->call('/login.php');
        self::assertSame(200, $code);
        self::assertStringContainsString('demoPassword = ""', $html);
        self::assertSame(404, $this->call('/setup.php')[0]);
    }

    public function testAForgedPassDoesNotOpenTheSite(): void
    {
        $this->start();
        $expires = (string) (time() + 9999);
        $this->cookies['gfp_site'] = $expires . '.' . hash_hmac('sha256', "site|$expires", 'guess');
        self::assertSame('/gate.php', $this->call('/login.php')[1]);
    }

    public function testResetCodesAreNotShownOnline(): void
    {
        $this->start();
        $this->enter('site-pass-2027');
        preg_match('/name="_csrf" value="([^"]+)"/', $this->call('/forgot.php')[2], $m);
        $this->call('/forgot.php', ['_csrf' => $m[1] ?? '', 'action' => 'send', 'phone' => '0242222222']);
        self::assertStringNotContainsString('pilot-code', $this->call('/forgot.php')[2]);
    }

    public function testTheCameraAddressWorksWithItsOwnKey(): void
    {
        $this->start();
        $form = ['plate_number' => 'GX-1111-22', 'location' => 'Test road'];
        self::assertSame(401, $this->call('/api/anpr/detect', $form, ['x-api-key: wrong'])[0]);
        self::assertSame(201, $this->call('/api/anpr/detect', $form, ['x-api-key: ' . self::SETTINGS['ANPR_API_KEY']])[0]);
    }

    public function testAnUnfinishedSetupStaysClosed(): void
    {
        $this->start(['SITE_PASSWORD' => 'change_me', 'ANPR_API_KEY' => 'change_me_camera_key']);
        [$code, , $text] = $this->call('/login.php');
        self::assertSame(503, $code);
        self::assertStringContainsString('SITE_PASSWORD, ANPR_API_KEY', $text);
        self::assertSame(401, $this->call('/api/anpr/detect', [], ['x-api-key: change_me_camera_key'])[0]);
    }

    public function testDatabaseProblemShowsNoDetails(): void
    {
        $this->start(['DB_PORT' => '1']);
        preg_match('/name="_csrf" value="([^"]+)"/', $this->call('/gate.php')[2], $m);
        [$status, , $body] = $this->call('/gate.php', ['_csrf' => $m[1] ?? '', 'site_password' => 'anything']);
        self::assertSame(503, $status);
        self::assertStringContainsString('database is not ready', $body);
        foreach (['PDO', 'SQLSTATE', 'Stack trace', '.php'] as $detail) self::assertStringNotContainsString($detail, $body);
    }
}
