<?php
declare(strict_types=1);
namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Tests\Client;

final class SecurityTest extends TestCase
{
    private const PASSWORD = 'river2026boat';

    protected function setUp(): void
    {
        drop_all_tables();
        run_migrations();
        seed_sample();
    }

    private function signUp(Client $client, string $phone, string $plate): string
    {
        $client->get('/signup.php');
        return $client->post('/signup.php', ['full_name' => 'Test Person', 'phone' => $phone, 'ghana_card' => 'GHA-999999999', 'plate_number' => $plate,
            'residency' => 'ghana', 'vehicle_type' => 'private', 'email' => '', 'nationality' => '', 'password' => self::PASSWORD,
            'confirm' => self::PASSWORD, 'test_data' => '1']);
    }

    private function codeOn(string $page): string
    {
        self::assertSame(1, preg_match('/id="pilot-code">(\d{6})</', $page, $m), 'no code on the page');
        return $m[1];
    }

    private function login(Client $client, string $phone, string $password, string $role = 'citizen'): string
    {
        $client->get('/login.php');
        return $client->post('/login.php', ['phone' => $phone, 'password' => $password, 'role' => $role]);
    }

    private function owner(string $plate): ?int
    {
        $id = q_one('SELECT owner_id FROM vehicles WHERE plate_number=?', [$plate])['owner_id'];
        return $id === null ? null : (int) $id;
    }

    public function testAStrangerGetsNoPlateUntilAnOfficerApproves(): void
    {
        $stranger = new Client();
        $page = $this->signUp($stranger, '0244444444', 'AS-9012-23');
        $stranger->post('/verify.php', ['code' => $this->codeOn($page)]);
        $dashboard = $this->login($stranger, '0244444444', self::PASSWORD);
        self::assertStringContainsString('Waiting for an officer', $dashboard);
        self::assertStringNotContainsString('Tetteh Quarshie', $dashboard);
        self::assertNull($this->owner('AS-9012-23'));

        $claim = (int) q_one('SELECT MAX(claim_id) AS id FROM ownership_claims')['id'];
        $officer = Client::signedIn('0241111111', 'officer');
        $officer->get('/officer.php');
        $officer->post('/officer.php', ['action' => 'approve_claim', 'claim_id' => $claim]);
        self::assertNotNull($this->owner('AS-9012-23'));
        self::assertStringContainsString('Tetteh Quarshie', $stranger->get('/citizen.php'));
    }

    public function testAnUnconfirmedPhoneCannotSignIn(): void
    {
        $client = new Client();
        $this->signUp($client, '0244444444', 'GT-9999-24');
        self::assertStringContainsString('Confirm your phone', $this->login(new Client(), '0244444444', self::PASSWORD));
    }

    public function testACodeStopsWorkingAfterFiveWrongTries(): void
    {
        $client = new Client();
        $code = $this->codeOn($this->signUp($client, '0244444444', 'GT-9999-24'));
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 5; $i++) $client->post('/verify.php', ['code' => $wrong]);
        $client->post('/verify.php', ['code' => $code]);
        self::assertNull(q_one("SELECT phone_verified_at AS v FROM users WHERE phone='0244444444'")['v']);
    }

    public function testTheSameNumberCannotOpenASecondAccount(): void
    {
        self::assertStringContainsString('already exists', $this->signUp(new Client(), '+233242222222', 'GT-9999-24'));
    }

    public function testFiveWrongPasswordsLockTheAccount(): void
    {
        for ($i = 0; $i < 5; $i++) $this->login(new Client(), '0242222222', 'wrong');
        self::assertStringContainsString('Wrong phone number or password', $this->login(new Client(), '0242222222', '123456'));
    }

    public function testPasswordResetSignsOutOtherSessions(): void
    {
        $old = Client::signedIn('0242222222', 'citizen');
        $client = new Client();
        $client->get('/forgot.php');
        $page = $client->post('/forgot.php', ['action' => 'send', 'phone' => '0242222222']);
        $client->post('/forgot.php', ['action' => 'reset', 'code' => $this->codeOn($page), 'password' => self::PASSWORD]);
        self::assertStringContainsString('Welcome back', $old->get('/citizen.php'));
        self::assertStringContainsString('Hello, Prince', $this->login(new Client(), '0242222222', self::PASSWORD));
    }

    public function testStaffWithTwoStepNeedTheirApp(): void
    {
        $officer = Client::signedIn('0241111111', 'officer');
        preg_match('/id="totp-secret">([A-Z2-7]+)</', $officer->get('/account.php'), $m);
        $officer->post('/account.php', ['action' => 'enable_2fa', 'code' => totp_code($m[1], intdiv(time(), 30))]);

        $client = new Client();
        self::assertStringContainsString('Two-step sign-in', $this->login($client, '0241111111', '123456', 'officer'));
        self::assertStringNotContainsString('Officer desk', $client->get('/officer.php'));
        self::assertStringContainsString('Officer desk', $client->post('/two_factor.php', ['code' => totp_code($m[1], intdiv(time(), 30))]));
    }

    public function testANewOfficerMustChangeTheTemporaryPassword(): void
    {
        $admin = Client::signedIn('0240000000', 'admin');
        $admin->get('/admin.php?tab=officers');
        $admin->post('/admin.php?tab=officers', ['action' => 'add_officer', 'full_name' => 'New Officer', 'phone' => '0245555555',
            'ghana_card' => 'GHA-555555555', 'officer_badge' => 'PILOT009', 'password' => self::PASSWORD]);
        $client = new Client();
        self::assertStringContainsString('Set your own password', $this->login($client, '0245555555', self::PASSWORD, 'officer'));
        self::assertStringContainsString('Set your own password', $client->get('/officer.php'));
    }
}
