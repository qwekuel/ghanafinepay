<?php
declare(strict_types=1);
namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use Tests\Client;

/** The report's test cases (TC-01 to TC-05) and the rules around them. */
final class WorkflowTest extends TestCase
{
    private const CITIZEN = '0242222222';
    private const REF = '7712345678';

    protected function setUp(): void
    {
        drop_all_tables();
        run_migrations();
        seed_sample();
    }

    /** @return array<string, mixed> a GH¢200 unpaid fine on GT-1234-22 */
    private function fine(): array { return $this->reload((int) q_one("SELECT fine_id FROM fines WHERE fine_status='UNPAID' AND fine_amount=200 ORDER BY fine_id LIMIT 1")['fine_id']); }
    /** @return array<string, mixed> */
    private function reload(int $id): array { return q_one('SELECT * FROM fines WHERE fine_id=?', [$id]) ?? []; }
    private function officer(): Client { $c = Client::signedIn('0241111111', 'officer'); $c->get('/officer.php'); return $c; }
    private function revenue(): float { return (float) q_one("SELECT SUM(amount_paid) AS s FROM payments WHERE payment_status='PAID' AND refund_status='NONE'")['s']; }

    private function statement(string $amount, string $ref = self::REF, string $phone = '0241234567'): void
    {
        add_statement_line(['ref' => $ref, 'network' => 'MTN', 'phone' => $phone, 'amount' => $amount, 'time' => '2026-12-31 10:00:00'], 'IMPORT');
    }

    private function report(int $fine, string $ref = self::REF): int
    {
        $citizen = Client::signedIn(self::CITIZEN, 'citizen');
        $citizen->get("/momo.php?fine_id=$fine");
        $citizen->post('/momo.php', ['fine_id' => $fine, 'momo_phone' => '0241234567', 'momo_network' => 'MTN', 'provider_ref' => $ref]);
        return (int) (q_one('SELECT MAX(payment_id) AS id FROM payments WHERE fine_id=?', [$fine])['id'] ?? 0);
    }

    private function verify(int $payment): string { return $this->officer()->post('/officer.php', ['action' => 'verify', 'payment_id' => $payment]); }

    /** @param array<string, mixed> $body @return array{int, string} */
    private function send(string $path, array|string $body, array $headers): array
    {
        $c = curl_init(getenv('APP_URL') . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_POSTFIELDS => is_array($body) ? http_build_query($body) : $body]);
        $text = (string) curl_exec($c);
        return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $text];
    }
    /** @return array{int, array<string, mixed>} */
    private function detect(string $location, array $extra = [], string $plate = 'GX-1111-22'): array
    {
        [$code, $text] = $this->send('/api/anpr/detect', (string) json_encode($extra + ['plate_number' => $plate, 'location' => $location]), ['Content-Type: application/json', 'x-api-key: ' . getenv('ANPR_API_KEY')]);
        return [$code, json_decode($text, true) ?? []];
    }

    /** TC-01 */
    public function testAReportedMomoPaymentStaysPendingUntilItMatchesTheStatement(): void
    {
        $id = (int) $this->fine()['fine_id'];
        $payment = $this->report($id);
        self::assertSame('PENDING', $this->reload($id)['fine_status']);
        self::assertStringContainsString('Not on the provider statement', $this->verify($payment));
        self::assertSame('PENDING', $this->reload($id)['fine_status']);
        $this->statement('200');
        $this->verify($payment);
        self::assertSame('PAID', $this->reload($id)['fine_status']);
    }

    /** TC-02 */
    public function testAWrongAmountIsNotAccepted(): void
    {
        $id = (int) $this->fine()['fine_id'];
        $this->statement('50');
        self::assertStringContainsString('Amount differs', $this->verify($this->report($id)));
        self::assertSame('PENDING', $this->reload($id)['fine_status']);
    }

    public function testOneTransactionCannotSettleTwoFines(): void
    {
        $this->statement('200');
        $first = (int) $this->fine()['fine_id'];
        $this->verify($this->report($first));
        q("UPDATE fines SET fine_amount=200 WHERE fine_status='UNPAID' AND vehicle_id=?", [$this->reload($first)['vehicle_id']]);
        $second = (int) $this->fine()['fine_id'];
        $this->report($second);
        self::assertSame('PAID', $this->reload($first)['fine_status']);
        self::assertSame('UNPAID', $this->reload($second)['fine_status']);
    }

    /** TC-03 */
    public function testARepeatedWebhookSettlesOnce(): void
    {
        $id = (int) $this->fine()['fine_id'];
        $citizen = Client::signedIn(self::CITIZEN, 'citizen');
        $ref = $this->checkout($citizen, $id, 'approve');
        $before = $this->revenue();
        $body = (string) json_encode(['event' => 'charge.success', 'data' => ['reference' => $ref]]);
        $sign = hash_hmac('sha512', $body, (string) getenv('PAYSTACK_SECRET_KEY'));
        self::assertSame(401, $this->send('/api/payments/paystack/webhook', $body, ['x-paystack-signature: wrong'])[0]);
        for ($i = 0; $i < 2; $i++) self::assertSame(200, $this->send('/api/payments/paystack/webhook', $body, ["x-paystack-signature: $sign"])[0]);
        self::assertSame($before, $this->revenue());
        self::assertSame(1, (int) q_one("SELECT COUNT(*) AS n FROM payments WHERE fine_id=? AND payment_status='PAID'", [$id])['n']);
    }

    private function open(Client $citizen, int $fine): string
    {
        $citizen->get('/citizen.php');
        $citizen->post('/citizen.php', ['action' => 'paystack', 'fine_id' => $fine]);
        return q_one('SELECT momo_txn_ref AS r FROM payments ORDER BY payment_id DESC LIMIT 1')['r'];
    }
    private function decide(Client $citizen, string $ref, string $decision): string
    {
        $citizen->get("/demo_checkout.php?reference=$ref");
        return $citizen->post('/demo_checkout.php', ['reference' => $ref, 'decision' => $decision]);
    }
    private function checkout(Client $citizen, int $fine, string $decision): string { $ref = $this->open($citizen, $fine); $this->decide($citizen, $ref, $decision); return $ref; }

    public function testASecondPaymentGoesToRefundsNotRevenue(): void
    {
        $id = (int) $this->fine()['fine_id'];
        $before = $this->revenue();
        $citizen = Client::signedIn(self::CITIZEN, 'citizen');
        [$a, $b] = [$this->open($citizen, $id), $this->open($citizen, $id)];
        $this->decide($citizen, $a, 'approve');
        self::assertStringContainsString('refund list', $this->decide($citizen, $b, 'approve'));
        self::assertSame($before + 200, $this->revenue());
        self::assertStringContainsString($b, Client::signedIn('0240000000', 'admin')->get('/admin.php?tab=money'));
    }

    public function testADeclinedPaymentCanSucceedOnRetry(): void
    {
        $id = (int) $this->fine()['fine_id'];
        $citizen = Client::signedIn(self::CITIZEN, 'citizen');
        $ref = $this->checkout($citizen, $id, 'decline');
        self::assertSame('UNPAID', $this->reload($id)['fine_status']);
        $this->decide($citizen, $ref, 'approve');
        self::assertSame('PAID', $this->reload($id)['fine_status']);
    }

    /** TC-04 */
    public function testARepeatedCameraEventIsIgnored(): void
    {
        self::assertSame(201, $this->detect('Spintex Road')[0]);
        [$code, $again] = $this->detect('Spintex Road');
        self::assertSame([200, true], [$code, $again['duplicate']]);
        self::assertSame(201, $this->detect('Tema Motorway')[0]);
    }

    /** TC-05 */
    public function testARejectedDetectionCreatesNoTicket(): void
    {
        $id = $this->detect('Spintex Road', ['confidence' => 0.4])[1]['detection_id'];
        $officer = $this->officer();
        self::assertStringContainsString('40% sure, check the image', $officer->get('/officer.php'));
        $officer->post('/officer.php', ['action' => 'reject_review', 'fine_id' => $id]);
        self::assertSame(['CANCELLED', null], [$this->reload($id)['fine_status'], $this->reload($id)['ticket_number']]);
        self::assertStringContainsString('No ticket', $officer->get('/officer.php'));
    }

    public function testUnreviewedDetectionsNeverRaiseThePenalty(): void
    {
        for ($i = 1; $i <= 7; $i++) $last = $this->detect("Camera $i")[1]['detection_id'];
        $this->officer()->post('/officer.php', ['action' => 'approve_review', 'fine_id' => $last]);
        $fine = $this->reload($last);
        self::assertSame(['UNPAID', '120.00', 1], [$fine['fine_status'], $fine['fine_amount'], (int) $fine['offence_count_24months']]);
        self::assertMatchesRegularExpression('/^\d{10}$/', $fine['ticket_number']);
    }

    public function testBadCameraInputIsRefused(): void
    {
        self::assertSame(422, $this->detect('X', ['confidence' => 5])[0]);
        self::assertSame(422, $this->detect('X', ['image_url' => 'javascript:alert(1)'])[0]);
        self::assertSame(422, $this->detect(str_repeat('x', 200))[0]);
    }

    public function testCameraEndpointIsRateLimited(): void
    {
        for ($i = 0; $i < 121; $i++) $code = $this->send('/api/anpr/detect', '{}', ['x-api-key: wrong'])[0];
        self::assertSame(429, $code);
    }

    public function testThePreviousOwnerKeepsTheirFinesAndReceipts(): void
    {
        $receipt = (int) q_one("SELECT payment_id FROM payments WHERE momo_txn_ref='PSK1700000000001'")['payment_id'];
        $buyer = Client::signedIn('0242222223', 'citizen');
        $buyer->get('/account.php');
        $buyer->post('/account.php', ['action' => 'claim', 'plate_number' => 'GT-1234-22']);
        $this->officer()->post('/officer.php', ['action' => 'approve_claim', 'claim_id' => q_one('SELECT MAX(claim_id) AS id FROM ownership_claims')['id']]);
        $seller = Client::signedIn(self::CITIZEN, 'citizen');
        self::assertStringContainsString('RCP1700000000001', $seller->get("/receipt.php?id=$receipt"));
        self::assertStringNotContainsString('RCP1700000000001', $buyer->get("/receipt.php?id=$receipt"));
        $ticket = $this->fine()['ticket_number'];
        self::assertStringContainsString($ticket, $seller->get('/citizen.php'));
        self::assertStringNotContainsString($ticket, $buyer->get('/citizen.php'));
    }

    public function testAGuestNeedsBothTicketAndPlate(): void
    {
        $fine = $this->fine();
        $guest = new Client();
        $guest->get('/ticket.php');
        self::assertStringContainsString('No fine matches', $guest->post('/ticket.php', ['ticket' => $fine['ticket_number'], 'plate' => 'GR-5678-21']));
        $page = $guest->post('/ticket.php', ['ticket' => $fine['ticket_number'], 'plate' => 'gt 1234 22']);
        self::assertStringContainsString('GH¢200.00', $page);
        self::assertStringNotContainsString('Prince', $page);
        $guest->post('/ticket.php', ['action' => 'pay', 'ticket' => $fine['ticket_number'], 'plate' => 'GT-1234-22', 'momo_phone' => '0241234567', 'momo_network' => 'MTN', 'provider_ref' => self::REF]);
        self::assertSame('PENDING', $this->reload((int) $fine['fine_id'])['fine_status']);
    }

    public function testTheWholeUssdPath(): void
    {
        $fine = $this->fine();
        $say = fn(string $text): string => ussd_reply($text, '0241234567');
        self::assertStringStartsWith('CON GhanaFinePay', $say(''));
        self::assertStringStartsWith('END GT-1234-22', $say("1*{$fine['ticket_number']}*GT 1234 22"));
        self::assertStringStartsWith('END No fine', $say("1*{$fine['ticket_number']}*GR 5678 21"));
        self::assertStringStartsWith('CON', $say("2*{$fine['ticket_number']}*GT 1234 22*1"));
        self::assertStringStartsWith('END Received', $say("2*{$fine['ticket_number']}*GT 1234 22*1*" . self::REF));
        $this->statement('200');
        $this->verify((int) q_one("SELECT payment_id FROM payments WHERE channel='USSD'")['payment_id']);
        self::assertSame('PAID', $this->reload((int) $fine['fine_id'])['fine_status']);
    }

    public function testTheUssdGatewayNeedsItsKey(): void
    {
        self::assertSame(401, $this->send('/api/ussd?key=wrong', ['text' => '', 'phoneNumber' => '+233241234567'], [])[0]);
        self::assertStringStartsWith('CON', $this->send('/api/ussd?key=' . getenv('USSD_KEY'), ['text' => '', 'phoneNumber' => '+233241234567'], [])[1]);
    }

    public function testStatementImportReportsBadLines(): void
    {
        $csv = "7700000001,MTN,0241234567,200.00,2026-12-31 14:05\nbad line\n7700000001,MTN,0241234567,200.00,2026-12-31 14:05";
        self::assertSame(['added' => 1, 'known' => 1, 'bad' => [2]], import_statement($csv));
    }

    public function testStaffResetCodesAreNeverShownOnScreen(): void
    {
        $client = new Client();
        $client->get('/forgot.php');
        self::assertStringNotContainsString('pilot-code', $client->post('/forgot.php', ['action' => 'send', 'phone' => '0240000000']));
    }

    public function testAnAdminCanSetATemporaryPasswordForAnOfficer(): void
    {
        $admin = Client::signedIn('0240000000', 'admin');
        $admin->get('/admin.php?tab=officers');
        $admin->post('/admin.php?tab=officers', ['action' => 'temp_password', 'user_id' => q_one("SELECT user_id FROM users WHERE phone='0241111111'")['user_id'], 'password' => 'temp2027pass']);
        $officer = new Client();
        $officer->get('/login.php');
        self::assertStringContainsString('Set your own password', $officer->post('/login.php', ['phone' => '0241111111', 'password' => 'temp2027pass', 'role' => 'officer']));
    }
}
