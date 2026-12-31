<?php
declare(strict_types=1);
// SMS sending. With Africa's Talking credentials in .env (AT_USERNAME, AT_API_KEY, optional AT_SENDER_ID) messages are really sent.
// Without them (or in DEMO_MODE) nothing leaves the server: the message is only saved in the sms_log table, which the admin
// "SMS outbox" panel shows. SMS problems never stop a fine or a payment from being saved.

/** 0241234567 or +233241234567 -> +233241234567 */
function sms_number(string $phone): string {
    $d = preg_replace('/\D+/', '', $phone);
    if (str_starts_with($d, '233')) return '+' . $d;
    if (str_starts_with($d, '0')) return '+233' . substr($d, 1);
    return '+' . $d;
}

function send_sms(string $phone, string $message, ?int $fineId = null, ?string $logAs = null): string {
    $to = sms_number($phone);
    $message = mb_substr('[PILOT TEST] ' . $message, 0, 460);
    $status = 'LOGGED'; $resp = 'No SMS provider configured: saved only';
    $user = env('AT_USERNAME'); $key = env('AT_API_KEY');
    // Academic pilot: only Africa's Talking's sandbox may be used, so no real phone is ever texted.
    if ($user === 'sandbox' && $key && env('DEMO_MODE', '0') !== '1') {
        try {
            $host = 'api.sandbox.africastalking.com';
            $post = ['username' => $user, 'to' => $to, 'message' => $message];
            if (env('AT_SENDER_ID')) $post['from'] = env('AT_SENDER_ID');
            $ch = curl_init("https://$host/version1/messaging");
            $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => http_build_query($post),
                CURLOPT_HTTPHEADER => ['apiKey: ' . $key, 'Accept: application/json']];
            if (!ini_get('curl.cainfo') && !ini_get('openssl.cafile')) { // XAMPP on Windows
                foreach ([env('CA_BUNDLE'), dirname(PHP_BINARY) . '/extras/ssl/cacert.pem', 'C:/xampp/php/extras/ssl/cacert.pem'] as $ca)
                    if ($ca && is_file($ca)) { $opts[CURLOPT_CAINFO] = $ca; break; }
            }
            curl_setopt_array($ch, $opts);
            $raw = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            $r = $raw === false ? null : json_decode($raw, true);
            $rec = $r['SMSMessageData']['Recipients'][0] ?? null;
            if ($rec && ($rec['status'] ?? '') === 'Success') { $status = 'SENT'; $resp = (string) ($rec['messageId'] ?? 'ok'); }
            else { $status = 'FAILED'; $resp = $raw === false ? $err : substr((string) ($rec['status'] ?? $raw), 0, 200); }
        } catch (Throwable $e) { $status = 'FAILED'; $resp = substr($e->getMessage(), 0, 200); }
    }
    try {
        q('INSERT INTO sms_log (fine_id, to_phone, message, status, provider_response) VALUES (?,?,?,?,?)', [$fineId, $to, $logAs ?? $message, $status, $resp]);
    } catch (Throwable $e) { error_log('sms_log insert failed: ' . $e->getMessage()); }
    return $status;
}
