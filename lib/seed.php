<?php
declare(strict_types=1);
// Demo users + one sample fine for MySQL/MariaDB. Used by seed.php (command line) and public/setup.php (browser).
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/demo_foreign.php';

function seed_basic(): void {
    $hash = password_hash('123456', PASSWORD_BCRYPT, ['cost' => 12]);
    $users = [
        ['System Admin', '0240000000', 'GHA-000000000', 'admin', 'ADM001'],
        ['Officer Kofi MTTD', '0241111111', 'GHA-000000001', 'officer', 'MTTD002'],
        ['Prince Citizen', '0242222222', 'GHA-000000002', 'citizen', null],
    ];
    foreach ($users as [$name, $phone, $card, $role, $badge]) {
        q('INSERT INTO users (full_name, phone, ghana_card, password_hash, role, officer_badge) VALUES (?,?,?,?,?,?)
           ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash)', [$name, $phone, $card, $hash, $role, $badge]);
    }
    $citizen = q_one("SELECT user_id FROM users WHERE phone='0242222222'");
    $officer = q_one("SELECT user_id FROM users WHERE phone='0241111111'");
    q('INSERT IGNORE INTO vehicles (plate_number, owner_id) VALUES (?,?)', ['GT-1234-22', $citizen['user_id']]);
    $veh = q_one("SELECT vehicle_id FROM vehicles WHERE plate_number='GT-1234-22'");
    $n = (int) q_one('SELECT COUNT(*) AS n FROM fines WHERE vehicle_id=?', [$veh['vehicle_id']])['n'];
    if (!$n) q("INSERT INTO fines (vehicle_id, offence_code, offence_type, location, fine_amount, source, officer_id) VALUES (?,?,?,?,?,'OFFICER',?)",
        [$veh['vehicle_id'], 'SPEEDING', 'SPEEDING', 'Tetteh Quarshie', 200, $officer['user_id']]);
    seed_foreign($hash, (int) $officer['user_id']);
}

/** Foreign demo accounts, each with a vehicle and one unpaid fine. Safe to run more than once. */
function seed_foreign(string $hash, int $officerId): void {
    foreach (DEMO_FOREIGN as $cc => $d) {
        q("INSERT INTO users (full_name, phone, ghana_card, id_type, nationality, password_hash, role) VALUES (?,?,?,'ECOWAS_CARD',?,?,'citizen')
           ON DUPLICATE KEY UPDATE password_hash=VALUES(password_hash)", [$d['name'], $d['phone'], $d['card'], $cc, $hash]);
        $uid = q_one('SELECT user_id FROM users WHERE phone=?', [$d['phone']])['user_id'];
        q('INSERT IGNORE INTO vehicles (plate_number, owner_id, vehicle_type) VALUES (?,?,?)', [$d['plate'], $uid, $d['type']]);
        $veh = q_one('SELECT vehicle_id FROM vehicles WHERE plate_number=?', [$d['plate']]);
        $n = (int) q_one('SELECT COUNT(*) AS n FROM fines WHERE vehicle_id=?', [$veh['vehicle_id']])['n'];
        if (!$n) q("INSERT INTO fines (vehicle_id, offence_code, offence_type, location, fine_amount, source, officer_id) VALUES (?,?,?,?,?,'OFFICER',?)",
            [$veh['vehicle_id'], 'SPEEDING', 'SPEEDING', 'Aflao Border Road', 200, $officerId]);
    }
}
