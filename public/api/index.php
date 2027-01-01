<?php
// JSON API for machine clients. Routes:
//   GET  /api/health
//   GET  /api/fines/offences/list
//   POST /api/anpr/detect                    (header x-api-key)
//   POST /api/payments/paystack/webhook      (Paystack signature)
//   POST /api/ussd?key=...                   (USSD gateway)
// Everything else in the app is server-rendered PHP pages.
require_once __DIR__ . '/../../lib/app.php';
require_once __DIR__ . '/../../lib/paystack.php';
require_once __DIR__ . '/../../lib/ussd.php';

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
        q('SELECT 1');
        json_out(['status' => 'GhanaFinePay API running', 'time' => date('c')]);
    } catch (Throwable $e) { error_log($e->getMessage()); json_out(['status' => 'DB error'], 500); }
}

if ($method === 'GET' && $path === '/fines/offences/list') json_out(offences());

// Camera system sends header:  x-api-key: <ANPR_API_KEY>
if ($method === 'POST' && $path === '/anpr/detect') {
    if (!allow_hit('anpr', $_SERVER['REMOTE_ADDR'] ?? '', (int) env('ANPR_MAX_PER_MINUTE', '120'), 60)) { header('Retry-After: 60'); json_out(['error' => 'Too many requests'], 429); }
    $key = env('ANPR_API_KEY');
    if (hosted() && in_array('ANPR_API_KEY', hosted_problems(), true)) $key = null; // never accept the published sample key online
    if (!$key || !hash_equals($key, (string) ($_SERVER['HTTP_X_API_KEY'] ?? ''))) json_out(['error' => 'Invalid API key'], 401);

    $b = json_body();
    $plate = normalize_plate((string) ($b['plate_number'] ?? ''));
    $location = trim((string) ($b['location'] ?? ''));
    if ($plate === '' || $location === '') json_out(['error' => 'plate_number and location required'], 400);
    $foreign = !empty($b['foreign']); // camera marks non-Ghana plates with "foreign": true
    if (!plate_kind($plate, $foreign)) json_out(['error' => PLATE_HELP], 422);
    if (mb_strlen($location) > 150) json_out(['error' => 'location is too long (150 characters at most)'], 422);
    $image = isset($b['image_url']) ? (string) $b['image_url'] : null;
    if ($image !== null && (!preg_match('#^https://[^\s"<>]+$#', $image) || strlen($image) > 255)) json_out(['error' => 'image_url must be an https link'], 422);
    $confidence = $b['confidence'] ?? null;
    if ($confidence !== null && (!is_numeric($confidence) || $confidence < 0 || $confidence > 1)) json_out(['error' => 'confidence must be between 0 and 1'], 422);
    $camera = isset($b['camera_id']) ? mb_substr((string) $b['camera_id'], 0, 40) : null;

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $vid = vehicle_id_for_plate($plate, $foreign);
        q_one('SELECT vehicle_id FROM vehicles WHERE vehicle_id=? FOR UPDATE', [$vid]); // one event per vehicle at a time
        $seen = q_one("SELECT fine_id FROM fines WHERE vehicle_id=? AND source='ANPR' AND location=? AND created_at > DATE_SUB(NOW(), INTERVAL " . camera_repeat_minutes() . ' MINUTE) ORDER BY fine_id DESC LIMIT 1', [$vid, $location]);
        if ($seen) {
            $pdo->commit();
            json_out(['message' => 'Already reported: repeat of the same event ignored', 'duplicate' => true, 'detection_id' => (int) $seen['fine_id']]);
        }
        // Amount and offence number are settled on approval, so unreviewed detections never raise a penalty
        q("INSERT INTO fines (vehicle_id, offence_code, offence_type, location, fine_amount, source, fine_status, evidence_image, camera_id, confidence)
           VALUES (?,'SPEEDING','SPEEDING (Camera)',?,0,'ANPR','REVIEW',?,?,?)", [$vid, $location, $image, $camera, $confidence]);
        $id = (int) $pdo->lastInsertId();
        $pdo->commit();
        json_out(['message' => 'Detection queued for officer review', 'duplicate' => false, 'detection_id' => $id, 'plate_number' => $plate], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log($e->getMessage());
        json_out(['error' => 'ANPR processing failed'], 500);
    }
}

// USSD gateway (Africa's Talking format). Off until USSD_KEY is set; the gateway calls /api/ussd?key=<USSD_KEY>
if ($method === 'POST' && $path === '/ussd') {
    $key = env('USSD_KEY');
    if (!$key || !hash_equals($key, (string) ($_GET['key'] ?? ''))) json_out(['error' => 'Invalid key'], 401);
    $phone = normalize_phone((string) ($_POST['phoneNumber'] ?? ''));
    header('Content-Type: text/plain; charset=utf-8');
    exit(allow_hit('ussd', $phone, 40, 900) ? ussd_reply((string) ($_POST['text'] ?? ''), $phone) : 'END Too many tries. Wait 15 minutes.');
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
