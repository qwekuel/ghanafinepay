<?php
declare(strict_types=1);
namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Tests\Client;

final class FinesTest extends TestCase
{
    private const CITIZEN = '0242222222';
    private const OFFICER = '0241111111';

    protected function setUp(): void
    {
        drop_all_tables();
        run_migrations();
        seed_sample();
    }

    private function newFine(string $amount = '150', string $offence = 'SPEEDING'): int
    {
        $before = $this->lastFine();
        $officer = Client::signedIn(self::OFFICER, 'officer');
        $officer->post('/officer.php', ['action' => 'issue', 'plate_number' => 'GT-1234-22', 'offence_type' => $offence, 'location' => 'Test road', 'fine_amount' => $amount]);
        $id = $this->lastFine();
        return $id > $before ? $id : 0;
    }

    private function lastFine(): int { return (int) q_one('SELECT MAX(fine_id) AS id FROM fines')['id']; }
    private function fineStatus(int $fine): string { return q_one('SELECT fine_status AS s FROM fines WHERE fine_id=?', [$fine])['s']; }

    private function payByMomo(Client $citizen, int $fine, string $phone = '0241234567', string $network = 'MTN', string $ref = '7711112222'): int
    {
        $citizen->get("/momo.php?fine_id=$fine");
        $citizen->post('/momo.php', ['fine_id' => $fine, 'momo_phone' => $phone, 'momo_network' => $network, 'provider_ref' => $ref]);
        return (int) (q_one("SELECT MAX(payment_id) AS id FROM payments WHERE fine_id=?", [$fine])['id'] ?? 0);
    }

    private function startPaystack(Client $citizen, int $fine): string
    {
        $citizen->get('/citizen.php');
        $citizen->post('/citizen.php', ['action' => 'paystack', 'fine_id' => $fine]);
        return q_one("SELECT momo_txn_ref AS r FROM payments WHERE fine_id=? AND momo_txn_ref LIKE 'PSK%' ORDER BY payment_id DESC LIMIT 1", [$fine])['r'];
    }

    private function approvePaystack(Client $citizen, string $ref): void
    {
        $citizen->get("/demo_checkout.php?reference=$ref");
        $citizen->post('/demo_checkout.php', ['reference' => $ref, 'decision' => 'approve']);
    }

    public function testOneFineCannotBePaidTwice(): void
    {
        $fine = $this->newFine();
        $citizen = Client::signedIn(self::CITIZEN, 'citizen');
        $ref = $this->startPaystack($citizen, $fine);
        $momo = $this->payByMomo($citizen, $fine);
        $this->approvePaystack($citizen, $ref);
        $officer = Client::signedIn(self::OFFICER, 'officer');
        $officer->get('/officer.php');
        $officer->post('/officer.php', ['action' => 'verify', 'payment_id' => $momo]);

        self::assertSame('PAID', $this->fineStatus($fine));
        self::assertSame(1, (int) q_one("SELECT COUNT(*) AS n FROM payments WHERE fine_id=? AND payment_status='PAID'", [$fine])['n']);
    }

    public function testOfficerCanRejectAMomoClaim(): void
    {
        $fine = $this->newFine();
        $momo = $this->payByMomo(Client::signedIn(self::CITIZEN, 'citizen'), $fine, '0201234567', 'TELECEL');
        self::assertSame('PENDING', $this->fineStatus($fine));
        $officer = Client::signedIn(self::OFFICER, 'officer');
        $officer->get('/officer.php');
        $officer->post('/officer.php', ['action' => 'reject_payment', 'payment_id' => $momo]);
        self::assertSame('UNPAID', $this->fineStatus($fine));
    }

    public function testImpossibleMomoNumberAndZeroFineAreRefused(): void
    {
        self::assertSame(0, $this->newFine('0', 'USING A PHONE WHILE DRIVING'));
        $fine = $this->newFine();
        $this->payByMomo(Client::signedIn(self::CITIZEN, 'citizen'), $fine, '0000000000');
        self::assertSame('UNPAID', $this->fineStatus($fine));
    }

    public function testAFineCanBeContestedOnlyOnce(): void
    {
        $fine = $this->newFine();
        $citizen = Client::signedIn(self::CITIZEN, 'citizen');
        $officer = Client::signedIn(self::OFFICER, 'officer');
        for ($i = 0; $i < 2; $i++) {
            $citizen->get("/contest.php?fine_id=$fine");
            $citizen->post('/contest.php', ['fine_id' => $fine, 'reason' => 'I was not driving that day.']);
            $id = (int) q_one('SELECT MAX(contest_id) AS id FROM contests')['id'];
            $officer->get('/officer.php');
            $officer->post('/officer.php', ['action' => 'uphold_contest', 'contest_id' => $id]);
        }
        self::assertSame(1, (int) q_one('SELECT COUNT(*) AS n FROM contests WHERE fine_id=?', [$fine])['n']);
    }

    public function testCitizensCannotSeeEachOthersReceipts(): void
    {
        $payment = (int) q_one("SELECT payment_id FROM payments WHERE momo_txn_ref='PSK1700000000001'")['payment_id'];
        $owner = Client::signedIn(self::CITIZEN, 'citizen')->get("/receipt.php?id=$payment");
        $other = Client::signedIn('0242222223', 'citizen')->get("/receipt.php?id=$payment");
        self::assertStringContainsString('RCP1700000000001', $owner);
        self::assertStringNotContainsString('RCP1700000000001', $other);
    }

    public function testEveryPageIsLabelledAsAPilot(): void
    {
        self::assertStringContainsString('Academic pilot', (new Client())->get('/login.php'));
    }

    public function testMigrationsRunOnlyOnce(): void
    {
        self::assertSame([], run_migrations());
    }
}
