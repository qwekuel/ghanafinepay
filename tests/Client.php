<?php
declare(strict_types=1);
namespace Tests;

/** A tiny browser: keeps cookies and the CSRF token. */
final class Client
{
    private \CurlHandle $curl;
    private string $token = '';

    public function __construct()
    {
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEFILE => '']);
    }

    public static function signedIn(string $phone, string $role): self
    {
        $client = new self();
        $client->get('/login.php');
        $client->post('/login.php', ['phone' => $phone, 'password' => '123456', 'role' => $role]);
        return $client;
    }

    public function get(string $path): string
    {
        curl_setopt_array($this->curl, [CURLOPT_URL => getenv('APP_URL') . $path, CURLOPT_HTTPGET => true]);
        return $this->send();
    }

    /** @param array<string, mixed> $fields */
    public function post(string $path, array $fields): string
    {
        curl_setopt_array($this->curl, [CURLOPT_URL => getenv('APP_URL') . $path, CURLOPT_POSTFIELDS => http_build_query($fields + ['_csrf' => $this->token])]);
        return $this->send();
    }

    private function send(): string
    {
        $html = (string) curl_exec($this->curl);
        if (preg_match('/name="_csrf" value="(\w+)"/', $html, $m)) $this->token = $m[1];
        return $html;
    }
}
