<?php
// JSON API for machine clients. Routes:
//   GET  /api/health
//   GET  /api/fines/offences/list
//   POST /api/anpr/detect                    (header x-api-key)
//   POST /api/payments/paystack/webhook      (Paystack signature)
// Everything else in the app is server-rendered PHP pages.
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/paystack.php';

set_exception_handler(function (Throwable $e) {
    error_log($e->getMessage());
    json_out(['error' => 'Internal server error'], 500);
});

$path = '/' . trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '', '/');
$base = base_path();
if ($base !== '' && str_starts_with($path, $base)) $path = substr($path, strlen($base));
$path = preg_replace('#^/api(/index\.php)?#', '', $path) ?: '/';
$method = $_SERVER['REQUEST_METHOD'];

function json_body(): array {
    $d = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($d) ? $d : $_POST;
}

if ($method === 'GET' && $path === '/health') {
    try {
        $r = is_sqlite() ? ['db' => 'sqlite (demo)'] : q_one('SELECT DATABASE() AS db');
        q('SELECT 1');
        json_out(['status' => 'GhanaFinePay API running', 'db' => $r['db'], 'time' => date('c')]);
    } catch (Throwable $e) { json_out(['status' => 'DB error', 'error' => $e->getMessage()], 500); }
}

if ($method === 'GET' && $path === '/fines/offences/list') json_out(offences());

// Camera system sends header:  x-api-key: <ANPR_API_KEY>
if ($method === 'POST' && $path === '/anpr/detect') {
    $key = env('ANPR_API_KEY');
    if (!$key || !hash_equals($key, (string) ($_SERVER['HTTP_X_API_KEY'] ?? ''))) json_out(['error' => 'Invalid API key'], 401);

    $b = json_body();
    $plate = normalize_plate((string) ($b['plate_number'] ?? ''));
    $location = trim((string) ($b['location'] ?? ''));
    if ($plate === '' || $location === '') json_out(['error' => 'plate_number and location required'], 400);
    $foreign = !empty($b['foreign']); // camera marks non-Ghana plates with "foreign": true
    if (!plate_kind($plate, $foreign)) json_out(['error' => PLATE_HELP], 422);
    $image = isset($b['image_url']) ? (string) $b['image_url'] : null;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $vid = vehicle_id_for_plate($plate, $foreign);
        $count = offence_count_24m($vid);
        $cam = camera_fine($count);

        if (is_array($cam)) {
            q("INSERT INTO fines (vehicle_id, offence_code, offence_type, location, fine_amount, source, fine_status, offence_count_24months, evidence_image)
               VALUES (?,?,?,?,0,'ANPR','REVIEW',?,?)",
                [$vid, 'REPEAT', "6TH+ OFFENCE WITHIN 24 MONTHS - {$cam['msg']}", $location, $count, $image]);
            $id = (int) $pdo->lastInsertId();
            $pdo->commit();
            json_out(['message' => 'Court referral queued for officer review', 'fine_id' => $id, 'offenceCount' => $count, 'action' => $cam['msg']]);
        }
        q("INSERT INTO fines (vehicle_id, offence_code, offence_type, location, fine_amount, source, fine_status, offence_count_24months, evidence_image)
           VALUES (?,'SPEEDING','SPEEDING (Camera)',?,?,'ANPR','REVIEW',?,?)", [$vid, $location, $cam, $count, $image]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        error_log(sprintf('[ANPR] camera %s %s conf %s -> GH¢%d (offence #%d)', $b['camera_id'] ?? '?', $plate, $b['confidence'] ?? '?', $cam, $count));
        json_out(['message' => 'Detection queued for officer review (owner is notified once approved)', 'fine_id' => $id, 'plate_number' => $plate, 'offenceCount' => $count, 'fine_amount' => $cam], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($e->getMessage());
        json_out(['error' => 'ANPR processing failed'], 500);
    }
}

// Called by Paystack's servers; signature is checked against the raw body.
if ($method === 'POST' && $path === '/payments/paystack/webhook') {
    try {
        $raw = file_get_contents('php://input') ?: '';
        if (!paystack_valid_signature($raw, $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? null)) { http_response_code(401); exit; }
        $event = json_decode($raw, true) ?: [];
        $ref = (string) ($event['data']['reference'] ?? '');
        if (($event['event'] ?? '') === 'charge.success' && str_starts_with($ref, 'PSK')) paystack_settle($ref);
        http_response_code(200);
    } catch (Throwable $e) {
        error_log('Paystack webhook error: ' . $e->getMessage());
        http_response_code(500); // 500 makes Paystack retry later
    }
    exit;
}

json_out(['error' => 'Not found'], 404);
