<?php
declare(strict_types=1);
// USSD menu for feature phones. Same request and reply format as Africa's Talking: the gateway sends every answer so far
// joined by "*", and each reply starts with CON (ask again) or END (finish). No session is stored here.
require_once __DIR__ . '/payments.php';

function ussd_reply(string $text, string $phone): string {
    $in = $text === '' ? [] : array_map('trim', explode('*', $text));
    if (!$in) return "CON GhanaFinePay (pilot)\n1. Check a fine\n2. Report a MoMo payment\n3. How to pay or contest";
    if ($in[0] === '3') return 'END Pay by MoMo, then choose 2 and enter your transaction ID. To contest, sign in online within ' . FINE_DAYS . ' days of the fine.';
    if (!in_array($in[0], ['1', '2'], true)) return 'END Invalid choice. Dial again.';
    if (!isset($in[1])) return 'CON Enter the 10-digit ticket number';
    if (!isset($in[2])) return 'CON Enter the plate, e.g. GT 1234 22';
    $f = find_ticket($in[1], $in[2]);
    if (!$f) return 'END No fine matches that ticket and plate.';
    $about = "{$f['plate_number']}: {$f['offence_type']}\nGHS " . number_format((float) $f['fine_amount'], 2) . ", {$f['fine_status']}";
    if ($in[0] === '1') return "END $about" . ($f['fine_status'] === 'UNPAID' ? "\nDue " . fmt_date($f['due_date']) : '');
    if ($f['fine_status'] !== 'UNPAID') return "END $about\nNo payment is needed now.";
    if (!isset($in[3])) return "CON $about\nNetwork you paid from\n1. MTN\n2. Telecel\n3. AirtelTigo";
    $network = MOMO_NETWORKS[(int) $in[3] - 1] ?? null;
    if (!$network) return 'END Invalid network. Dial again.';
    if (!isset($in[4])) return 'CON Enter the transaction ID from your MoMo message';
    $error = submit_momo((int) $f['fine_id'], $phone, $network, $in[4], null, 'USSD');
    return 'END ' . ($error ?? 'Received. Your fine is PENDING until an officer matches the payment. You will get an SMS.');
}
