<?php
declare(strict_types=1);
// Business rules: plates (including dealer plates), the 14-day pay-or-contest window, fine creation and owner notification.

const FINE_DAYS = 14;               // days a citizen has to pay or contest
const LOW_CONFIDENCE = 0.8;         // camera readings below this are flagged for the officer

// ---- plates (Ghana standard, dealer, and foreign when explicitly allowed) -------------------------------------------------------------
/** "gt 1234 22" -> GT-1234-22, "dv123" -> DV-123 */
function normalize_plate(string $p): string {
    $p = strtoupper(trim($p));
    $p = preg_replace('/[\s_]+/', '-', $p);
    $p = preg_replace('/-+/', '-', $p);
    return preg_replace('/^(DV|DP)(\d)/', '$1-$2', $p);
}
/** 'standard' (GT-1234-22), 'dealer' (DV-/DP- plates), or null when the plate is not valid. */
function plate_kind(string $plate, bool $allowForeign = false): ?string {
    if (preg_match('/^(DV|DP)-\d{1,5}(-\d{2})?$/', $plate)) return 'dealer';
    if (preg_match('/^[A-Z]{2,3}-\d{1,4}-\d{2}$/', $plate)) return 'standard';
    // Foreign plates are only accepted when an officer (or the camera) explicitly marks the vehicle as foreign.
    if ($allowForeign && preg_match('/^(?=.*[A-Z])(?=.*\d)[A-Z0-9][A-Z0-9-]{2,11}$/', $plate)) return 'foreign';
    return null;
}
const PLATE_HELP = 'Plate format GT-1234-22 (dealer plates: DV-1234 or DP-1234)';

// ---- ECOWAS card sign-up for foreign nationals -----------------------------
/** ISO code => country. Edit this list if ECOWAS membership changes. */
const ECOWAS_COUNTRIES = ['BJ'=>'Benin','BF'=>'Burkina Faso','CV'=>'Cabo Verde','CI'=>"Côte d'Ivoire",'GM'=>'Gambia','GN'=>'Guinea','GW'=>'Guinea-Bissau','LR'=>'Liberia','ML'=>'Mali','NE'=>'Niger','NG'=>'Nigeria','SN'=>'Senegal','SL'=>'Sierra Leone','TG'=>'Togo'];
/** International phone for foreign nationals: +228XXXXXXXX (8-15 digits). */
function valid_intl_phone(string $p): bool { return (bool) preg_match('/^\+[1-9]\d{7,14}$/', $p); }
/** ECOWAS card number: 6-20 letters/digits (formats differ by country, so only the shape is checked). */
function valid_ecowas_card(string $n): bool { return (bool) preg_match('/^[A-Z0-9]{6,20}$/', $n); }

// ---- dates ----------------------------------------------------------------
/** The database's own clock, so deadlines and "now" always agree whatever the PHP timezone is. */
function db_now(): string { return (string) q_one('SELECT NOW() AS n')['n']; }
/** Whole days left until $due (negative when overdue). */
function days_left(?string $due, ?string $now = null): ?int {
    if (!$due) return null;
    return (int) ceil((strtotime($due) - strtotime($now ?? db_now())) / 86400);
}
function fmt_date(?string $d): string { return $d ? date('j M Y', strtotime($d)) : '-'; }
function is_overdue(array $fine, ?string $now = null): bool {
    return $fine['fine_status'] === 'UNPAID' && !empty($fine['due_date']) && strtotime($fine['due_date']) < strtotime($now ?? db_now());
}

// ---- fines ----------------------------------------------------------------
/** Ten random digits: easy to type on any phone and impossible to guess in sequence. */
function new_ticket(): string { return str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT); }

/**
 * Minutes in which the same camera location seeing the same plate again counts as one event.
 */
function camera_repeat_minutes(): int { return max(0, (int) env('ANPR_REPEAT_MINUTES', '10')); }

/**
 * What a camera detection becomes if approved now. Only approved fines count as earlier offences.
 * @return array{count: int, status: string, amount: int, code: string, type: string}
 */
function camera_outcome(int $vehicleId): array {
    $count = offence_count_24m($vehicleId);
    $fine = camera_fine($count);
    return is_array($fine)
        ? ['count' => $count, 'status' => 'COURT', 'amount' => 0, 'code' => 'REPEAT', 'type' => '6TH+ OFFENCE WITHIN 24 MONTHS - ' . $fine['msg']]
        : ['count' => $count, 'status' => 'UNPAID', 'amount' => $fine, 'code' => 'SPEEDING', 'type' => 'SPEEDING (Camera)'];
}

/** Insert a fine whose pay-or-contest deadline is FINE_DAYS from now. Run inside a transaction. */
function insert_fine(int $vehicleId, string $code, string $type, string $location, float $amount, string $status, string $source,
                     ?int $officerId, int $count, ?float $lat = null, ?float $lng = null, ?string $image = null): int {
    q('INSERT INTO fines (vehicle_id, offence_code, offence_type, location, fine_amount, fine_status, source, officer_id, offence_count_24months, latitude, longitude, evidence_image, ticket_number, due_date)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?, DATE_ADD(NOW(), INTERVAL 14 DAY))',
        [$vehicleId, $code, $type, $location, $amount, $status, $source, $officerId, $count, $lat, $lng, $image, new_ticket()]);
    return (int) db()->lastInsertId();
}

/** Text the owner receives when a fine becomes active. Returns false when the plate has no registered owner. */
function notify_fine(int $fineId): bool {
    $f = q_one('SELECT f.fine_amount, f.offence_type, f.location, f.due_date, f.fine_status, f.ticket_number, v.plate_number, u.phone
                FROM fines f JOIN vehicles v ON f.vehicle_id=v.vehicle_id LEFT JOIN users u ON u.user_id=COALESCE(f.liable_id, v.owner_id) WHERE f.fine_id=?', [$fineId]);
    if (!$f || !$f['phone']) return false;
    if ($f['fine_status'] === 'COURT') {
        $msg = "GhanaFinePay: {$f['plate_number']} has been referred to court ({$f['offence_type']}). Log in to see details.";
    } else {
        $msg = sprintf('GhanaFinePay: %s fined GH¢%s for %s at %s. Ticket %s. Pay or contest within %d days (by %s): %s',
            $f['plate_number'], number_format((float) $f['fine_amount'], 2), $f['offence_type'], $f['location'], $f['ticket_number'], FINE_DAYS, fmt_date($f['due_date']), app_url());
    }
    send_sms($f['phone'], $msg, $fineId);
    return true;
}
