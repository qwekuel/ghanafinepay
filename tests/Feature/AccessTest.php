<?php
declare(strict_types=1);
namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Tests\Client;

/** Who may open and do what. */
final class AccessTest extends TestCase
{
    protected function setUp(): void { drop_all_tables(); run_migrations(); seed_sample(); }

    public function testEachRoleIsKeptOutOfTheOthersPages(): void
    {
        $officer = 'Payments to verify'; $admin = 'Revenue collected';
        $citizen = Client::signedIn('0242222222', 'citizen');
        foreach (['/officer.php', '/admin.php', '/admin.php?tab=audit', '/admin.php?tab=money'] as $page) {
            $html = $citizen->get($page);
            self::assertStringContainsString('Hello, Prince', $html, $page); // sent back to the citizen page
            self::assertStringNotContainsStringIgnoringCase($officer, $html);
            self::assertStringNotContainsStringIgnoringCase($admin, $html);
        }
        $staff = Client::signedIn('0241111111', 'officer');
        self::assertStringContainsStringIgnoringCase($officer, $staff->get('/admin.php'));
        $visitor = new Client();
        foreach (['/citizen.php', '/officer.php', '/admin.php', '/account.php', '/receipt.php?id=1'] as $page)
            self::assertStringContainsString('id="loginForm"', $visitor->get($page), $page);
    }

    public function testACitizenCannotVerifyAPaymentByPostingToTheOfficerPage(): void
    {
        $id = (int) q_one("SELECT payment_id FROM payments WHERE payment_status='PENDING' AND momo_phone='0245550101'")['payment_id'];
        $citizen = Client::signedIn('0242222222', 'citizen');
        $citizen->get('/citizen.php');
        $citizen->post('/officer.php', ['action' => 'verify', 'payment_id' => $id]);
        self::assertSame('PENDING', q_one('SELECT payment_status AS s FROM payments WHERE payment_id=?', [$id])['s']);
    }

    public function testAFormWithoutItsTokenIsRefused(): void
    {
        $officer = Client::signedIn('0241111111', 'officer');
        $before = q_one('SELECT COUNT(*) AS n FROM fines')['n'];
        $html = $officer->post('/officer.php', ['_csrf' => 'wrong', 'action' => 'issue', 'plate_number' => 'GT-1234-22', 'offence_type' => 'SPEEDING', 'location' => 'Legon', 'fine_amount' => '200']);
        self::assertStringContainsString('Session expired', $html);
        self::assertSame($before, q_one('SELECT COUNT(*) AS n FROM fines')['n']);
    }

    public function testEveryPaymentAndCameraDecisionIsRecorded(): void
    {
        $officer = Client::signedIn('0241111111', 'officer');
        $uid = (int) q_one("SELECT user_id FROM users WHERE phone='0241111111'")['user_id'];
        $pay = fn(string $phone): int => (int) q_one("SELECT payment_id FROM payments WHERE payment_status='PENDING' AND momo_phone=?", [$phone])['payment_id'];
        [$good, $bad] = [$pay('0245550101'), $pay('0207770202')];
        $camera = array_map('intval', array_column(q_all("SELECT fine_id FROM fines WHERE fine_status='REVIEW' ORDER BY fine_id LIMIT 2"), 'fine_id'));
        $officer->get('/officer.php');
        $officer->post('/officer.php', ['action' => 'verify', 'payment_id' => $good]);
        $officer->post('/officer.php', ['action' => 'reject_payment', 'payment_id' => $bad]);
        $officer->post('/officer.php', ['action' => 'approve_review', 'fine_id' => $camera[0]]);
        $officer->post('/officer.php', ['action' => 'reject_review', 'fine_id' => $camera[1]]);
        foreach (['VERIFY_PAYMENT' => $good, 'REJECT_PAYMENT' => $bad, 'APPROVE_CAMERA_FINE' => $camera[0], 'REJECT_CAMERA_FINE' => $camera[1]] as $action => $record)
            self::assertNotNull(q_one('SELECT log_id FROM audit_logs WHERE action=? AND record_id=? AND user_id=?', [$action, $record, $uid]), $action);
    }
}
