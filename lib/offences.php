<?php
declare(strict_types=1);

function offences(): array {
    return [
        ['code'=>'PHONE','name'=>'USING A PHONE WHILE DRIVING','min'=>0,'max'=>600,'jail'=>'Up to 3 months','law'=>'LI 2180 Sec 3'],
        ['code'=>'DUI','name'=>'DRINK/DRUG DRIVING','min'=>600,'max'=>2400,'jail'=>'Up to 40 months','law'=>'LI 2180 Sec 5'],
        ['code'=>'REDLIGHT','name'=>'JUMPING A RED LIGHT','min'=>120,'max'=>360,'jail'=>'Up to 30 days','law'=>'LI 2180'],
        ['code'=>'STOP_YIELD','name'=>'FAILING TO STOP/YIELD','min'=>120,'max'=>360,'jail'=>'Up to 30 days'],
        ['code'=>'RACING','name'=>'STREET/DRAG RACING','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'SPEEDING','name'=>'SPEEDING','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'RAILWAY','name'=>'RAILWAY CROSSING VIOLATIONS','min'=>60,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'OVERTAKE_CROSSING','name'=>'OVERTAKING AT A PEDESTRIAN CROSSING','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'DISOBEY_OFFICER','name'=>'DISOBEYING A TRAFFIC OFFICER OR DEVICE','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'BUS_STOP','name'=>'UNAUTHORISED USE OF BUS STOP/TAXI RANK','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'DISABILITY_BAY','name'=>'PARKING IN A DISABILITY BAY','min'=>0,'max'=>300,'jail'=>'Up to 8 months'],
        ['code'=>'FUNERAL','name'=>'PROCESSION/FUNERAL TRAFFIC OFFENCES','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'WRONG_PARK_TAXI','name'=>'BUS/TAXI PARKING AT THE WRONG PLACE','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'DISABILITY_FACILITY','name'=>'FAILURE TO PROVIDE REQUIRED DISABILITY FACILITIES ON PUBLIC TRANSPORT','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'DOUBLE_PARK','name'=>'IMPROPER/DOUBLE PARKING','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'TV_MONITOR','name'=>'OPERATING A TV MONITOR WHILE DRIVING','min'=>0,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'OKADA_OPERATOR','name'=>'OKADA/ABOBOYAA OPERATING WITHOUT AUTHORISATION - Operator','min'=>600,'max'=>1200,'jail'=>'Up to 24 months'],
        ['code'=>'OKADA_RIDER','name'=>'OKADA/ABOBOYAA OPERATING WITHOUT AUTHORISATION - Rider','min'=>300,'max'=>600,'jail'=>'Up to 8 months'],
        ['code'=>'OVERCHARGE','name'=>'OVERCHARGING PASSENGERS','min'=>120,'max'=>300,'jail'=>'Up to 30 days'],
        ['code'=>'WRONG_BOARDING','name'=>'BOARDING OR ALIGHTING AT THE WRONG PLACE','min'=>0,'max'=>60,'jail'=>'Up to 7 days'],
        ['code'=>'JAYWALKING','name'=>'JAYWALKING/REFUSING TO USE A FOOTBRIDGE','min'=>0,'max'=>60,'jail'=>'Up to 7 days'],
        ['code'=>'PREACHING_HAWKING','name'=>'PREACHING OR HAWKING IN A MOVING TROTRO/BUS','min'=>120,'max'=>600,'jail'=>'Up to 8 months'],
        ['code'=>'SELLING_ROAD','name'=>'SELLING GOODS ON THE ROAD/WALKWAY','min'=>0,'max'=>600,'jail'=>'Up to 3 months'],
        ['code'=>'WASHING_VEHICLE','name'=>'WASHING OR REPAIRING A VEHICLE ON THE ROAD','min'=>0,'max'=>300,'jail'=>'Up to 30 days'],
    ];
}

/** Progressive camera fines: 1-3 = 120, 4 = 180, 5 = 240, 6+ = court. Returns a number, or an array for court. */
function camera_fine(int $count): int|array {
    if ($count <= 3) return 120;
    if ($count === 4) return 180;
    if ($count === 5) return 240;
    return ['action' => 'COURT', 'fine' => 0, 'msg' => 'Licence suspended/revoked for at least 12 months'];
}

function find_offence(?string $nameOrCode): ?array {
    foreach (offences() as $o) if ($o['name'] === $nameOrCode || $o['code'] === $nameOrCode) return $o;
    return null;
}
