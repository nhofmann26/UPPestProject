<?php
// Sample data generator that writes sql/seed.sql
// Run from the pestapp folder with XAMPP PHP
// C:\xampp\php\php.exe tools\generate_data.php > sql\seed.sql
// Then import schema.sql and seed.sql in phpMyAdmin
// A made up Fox Valley company with 5 applicators, 780 properties, and two seasons
// Spray amounts follow the field patterns for lot size, house size, woods, and wind
// The same random seed gives the same data every run

// Command line only
if (php_sapi_name() !== "cli") {
    exit("Run this from the command line.");
}

require __DIR__ . "/../api/amounts.php";
require __DIR__ . "/../api/routing.php";   // distances and stop order

mt_srand(495);

const START_DATE = "2025-04-01";
const TODAY      = "2026-11-30";   // later visits stay scheduled
const END_DATE   = "2026-12-31";
const PROPERTY_COUNT = 780;
// Holidays with no work
const HOLIDAYS = ["2025-05-26", "2025-07-04", "2025-09-01", "2025-11-27", "2025-12-25",
                  "2026-01-01", "2026-05-25", "2026-07-03", "2026-09-07", "2026-11-26", "2026-12-25"];
const DEMO_HASH = '$2y$10$.mShFk1nh7LXHZgM44jUcePHuochys6s4Zk1bKav3q1iVWEEbJNam';   // demo123

// Small random helpers
function rand_float($min, $max) {
    return $min + mt_rand() / mt_getrandmax() * ($max - $min);
}

// True about percent of the time
function chance($percent) {
    return mt_rand(1, 10000) <= $percent * 100;
}

function pick($list) {
    return $list[mt_rand(0, count($list) - 1)];
}

// Bell curve random number
function normal($mean, $sd) {
    $u = max(1e-9, mt_rand() / mt_getrandmax());
    $v = mt_rand() / mt_getrandmax();
    return $mean + $sd * sqrt(-2 * log($u)) * cos(2 * M_PI * $v);
}
function add_days($date, $days) {
    return date("Y-m-d", strtotime("$date +$days days"));
}

// A value written the way SQL expects it
function sql_value($v) {
    if ($v === null) {
        return "NULL";
    }
    if (is_int($v) || is_float($v)) {
        return (string)$v;
    }
    return "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $v) . "'";
}


// People, services, products, and recommended amounts

$employees = [
    [1, "Dana",  "Krueger", "manager@pestapp.test", "manager",    "CERT-10001"],
    [2, "Tyler", "Schmidt", "tyler@pestapp.test",   "applicator", "CERT-20417"],
    [3, "Emma",  "Reinke",  "emma@pestapp.test",    "applicator", "CERT-20871"],
    [4, "Megan", "Hart",    "megan@pestapp.test",   "applicator", "CERT-21140"],
    [5, "Jake",  "Vang",    "jake@pestapp.test",    "applicator", "CERT-20533"],
    [6, "Luis",  "Ortega",  "luis@pestapp.test",    "applicator", "CERT-21362"],
];

// Jake and Luis share a truck, the rest work alone
// spray_bias is how heavy each crew sprays
$trucks = [
    0 => ["lead" => 2, "helper" => null, "speed" => 1.00, "spray_bias" => 0.98],   // Tyler, west Appleton and Greenville
    1 => ["lead" => 3, "helper" => null, "speed" => 1.00, "spray_bias" => 0.97],   // Emma, Neenah and Menasha
    2 => ["lead" => 4, "helper" => null, "speed" => 1.00, "spray_bias" => 1.06],   // Megan, Kaukauna area
    3 => ["lead" => 5, "helper" => 6,    "speed" => 1.67, "spray_bias" => 1.00],   // Jake and Luis, most of Appleton
];

// Products: id, name, unit, mix rate, on hand, reorder level
$products = [
    [1, "Demand CS",        "oz",    0.8,  1280, 256],
    [2, "Bifen I/T",        "oz",    1.0,  640,  128],
    [3, "Talstar P",        "oz",    1.0,  320,  64],
    [4, "Rodent Bait Block", "block", null, 900,  200],
    [5, "Ant Bait Trap",    "trap",  null, 140,  150],   // low on purpose to show the warning
];
const DEMAND = 1; const BIFEN = 2; const TALSTAR = 3; const BAIT_BLOCK = 4; const ANT_TRAP = 5;

// Services: id, name, interval days, size basis, outdoor, default product
$types = [
    1 => ["Mosquito & Tick", 26,   "lot",   1, DEMAND],
    2 => ["Exterior Spider", 49,   "house", 1, DEMAND],
    3 => ["Wasp",            49,   "house", 1, DEMAND],
    4 => ["Exterior Ant",    null, "none",  1, TALSTAR],
    5 => ["Interior Spider", 60,   "none",  0, DEMAND],
    6 => ["Interior Ant",    null, "none",  0, ANT_TRAP],
    7 => ["Mice",            60,   "none",  0, BAIT_BLOCK],
];
const MOSQUITO = 1; const EXT_SPIDER = 2; const WASP = 3; const EXT_ANT = 4;
const INT_SPIDER = 5; const INT_ANT = 6; const MICE = 7;

// Recommended amounts: type, size, min, max, warn gallons, warn percent
// Mosquito warns at 2, 3, or 4 gallons off and the rest at 40 percent
$recommended = [
    [MOSQUITO, "small", 2, 4, 2, null],   [MOSQUITO, "medium", 8, 12, 3, null],
    [MOSQUITO, "medium_large", 12, 16, 3, null], [MOSQUITO, "large", 16, 24, 4, null],
    [EXT_SPIDER, "small", 2, 4, null, 40], [EXT_SPIDER, "medium", 6, 10, null, 40], [EXT_SPIDER, "large", 10, 14, null, 40],
    [WASP, "small", 2, 4, null, 40],       [WASP, "medium", 6, 10, null, 40],       [WASP, "large", 10, 14, null, 40],
    [EXT_ANT, "any", 2, 4, null, 40],
    [INT_SPIDER, "any", 1, 2, null, 40],
    [INT_ANT, "any", 1, 2, null, 40],
];
// Same rows keyed by type and size
$rec_lookup = [];
foreach ($recommended as $r) {
    $rec_lookup[$r[0]][$r[1]] = [
        "size_class" => $r[1], "min_amount" => $r[2], "max_amount" => $r[3],
        "warn_gallons" => $r[4], "warn_percent" => $r[5]
    ];
}


// Simulated weather for every day

$avg_temp = [1 => 20, 2 => 24, 3 => 36, 4 => 48, 5 => 61, 6 => 71, 7 => 76, 8 => 74, 9 => 66, 10 => 53, 11 => 40, 12 => 26];
$weather = [];
for ($d = START_DATE; $d <= END_DATE; $d = add_days($d, 1)) {
    $month = intval(substr($d, 5, 2));
    $roll = mt_rand(1, 100);
    if ($roll <= 9) {
        $conditions = "Heavy rain";   // no outdoor work
    } elseif ($roll <= 22) {
        $conditions = "Light rain";   // wait an hour after it stops
    } elseif ($roll <= 45) {
        $conditions = "Cloudy";
    } elseif ($roll <= 70) {
        $conditions = "Partly cloudy";
    } else {
        $conditions = "Sunny";
    }

    $weather[$d] = [
        "temp" => round(normal($avg_temp[$month], 6)),
        "wind" => max(0, round(normal(7, 4.5))),   // usually light, sometimes strong
        "conditions" => $conditions,
    ];
}


// Customers and properties

$first_names = ["Mark", "Lisa", "Greg", "Karen", "Brian", "Rachel", "Tom", "Amy", "Steve", "Jen", "Mike", "Sarah",
    "Dave", "Kelly", "Chris", "Laura", "Jason", "Heather", "Ryan", "Nicole", "Matt", "Angela", "Dan", "Megan",
    "Paul", "Julie", "Kevin", "Beth", "Scott", "Erin", "Joe", "Kristin", "Nate", "Amanda", "Eric", "Holly"];
$last_names = ["Jansen", "Peterson", "Wolf", "Hoffman", "Nguyen", "Brandt", "Schultz", "Krause", "Meyer", "Becker",
    "Vandenberg", "Hermann", "Lor", "Xiong", "Fischer", "Zimmerman", "Olson", "Larson", "Johnson", "Koenig",
    "Wagner", "Van Dyke", "Hansen", "Thao", "Mueller", "Schmitz", "Bauer", "Klein", "Novak", "Gauthier"];
$streets = ["Maple Ridge Dr", "Cedar Hollow Ln", "Riverbend Ct", "Elm Park Ave", "Prairie View Rd", "Lakeshore Trl",
    "Birch St", "Oak Grove Ln", "Whispering Pines Dr", "Fox River Rd", "Meadowlark Ln", "Hickory Hill Ct",
    "Sunset Ridge Dr", "Willow Creek Rd", "Northland Ave", "Evergreen Dr", "Ballard Rd", "Butte des Morts Ln",
    "Spencer St", "Taft Ave", "Heritage Way", "Stone Ridge Ct", "Apple Orchard Ln", "Bluebird Ct"];
// Areas: city, zip, center lat and lng, how common, crew
// The two person crew gets the most
$areas = [
    ["Appleton",       "54911", 44.272, -88.385, 16, 3],
    ["Appleton",       "54913", 44.325, -88.420, 10, 3],
    ["Appleton",       "54915", 44.245, -88.365, 10, 3],
    ["Appleton",       "54914", 44.268, -88.455, 14, 0],
    ["Greenville",     "54942", 44.295, -88.537,  8, 0],
    ["Neenah",         "54956", 44.185, -88.463, 12, 1],
    ["Menasha",        "54952", 44.202, -88.445,  8, 1],
    ["Fox Crossing",   "54956", 44.225, -88.505,  6, 1],
    ["Kaukauna",       "54130", 44.278, -88.272,  9, 2],
    ["Little Chute",   "54140", 44.280, -88.318,  7, 2],
    ["Kimberly",       "54136", 44.272, -88.339,  6, 2],
    ["Combined Locks", "54113", 44.266, -88.313,  3, 2],
];
$area_weight_total = 0;
foreach ($areas as $area) {
    $area_weight_total += $area[4];
}

$customers = [];
$properties = [];       // details for each property
$property_services = [];

for ($id = 1; $id <= PROPERTY_COUNT; $id++) {
    // Most customers have one property and a few have two
    if ($id === 1 || !chance(3)) {
        $customer_id = count($customers) + 1;
        $first = pick($first_names);
        $last = pick($last_names);
        $phone = "920-555-" . str_pad($customer_id, 4, "0", STR_PAD_LEFT);
        $email = null;
        if (chance(80)) {
            $email = strtolower($first[0] . str_replace(" ", "", $last)) . $customer_id . "@example.com";
        }
        $customers[] = [$customer_id, $first, $last, $phone, $email];
    }

    // Mostly small and medium lots with some large ones
    $roll = mt_rand(1, 100);
    if ($roll <= 40) {
        $acres = rand_float(0.15, 0.5);
    } elseif ($roll <= 75) {
        $acres = rand_float(0.51, 1.25);
    } elseif ($roll <= 83) {
        $acres = rand_float(1.26, 1.49);
    } else {
        $acres = 1.5 + min(3.5, -log(max(1e-6, mt_rand() / mt_getrandmax())) * 0.8);
    }
    $acres = round($acres, 2);

    // Bigger lots tend to have bigger houses
    $house = intval(round(normal(2900 + 700 * min($acres, 3), 650) / 50) * 50);
    $house = max(1400, min(7500, $house));

    // Bigger lots are more likely to have woods
    $woods_percent = 12;
    if ($acres >= 1) {
        $woods_percent = 35;
    }
    $woods = chance($woods_percent) ? 1 : 0;
    $landscaping = chance(15) ? 1 : 0;
    $water = chance(12) ? 1 : 0;
    // Pick an area, then a spot within about 2 miles of its center
    $roll = mt_rand(1, $area_weight_total);
    foreach ($areas as $area) {
        $roll -= $area[4];
        if ($roll <= 0) {
            break;
        }
    }
    $city = $area[0];
    $zip = $area[1];
    $center_lat = $area[2];
    $center_lng = $area[3];
    $truck = $area[5];
    $lat = round($center_lat + rand_float(-0.025, 0.025), 6);
    $lng = round($center_lng + rand_float(-0.035, 0.035), 6);

    // 30 percent everything, 45 percent mosquito only, the rest a mix
    $roll = mt_rand(1, 100);
    if ($roll <= 30) {
        $services = [MOSQUITO, EXT_SPIDER, WASP, EXT_ANT, INT_SPIDER, INT_ANT, MICE];
    } elseif ($roll <= 75) {
        $services = [MOSQUITO];
    } else {
        $services = [];
        foreach ([MOSQUITO => 60, EXT_SPIDER => 50, WASP => 40, EXT_ANT => 30, INT_SPIDER => 30, INT_ANT => 20, MICE => 35] as $type => $pct) {
            if (chance($pct)) {
                $services[] = $type;
            }
        }
        if (count($services) === 0) {
            $services = [pick([EXT_SPIDER, MICE, INT_SPIDER])];
        }
    }

    $notes = [];
    if (in_array(MICE, $services)) {
        if (chance(30)) {
            $boxes = 5;
            $notes[] = "5 bait boxes (one per side + one by the garage)";
        } else {
            $boxes = 4;
            $notes[] = "4 bait boxes (one per side)";
        }
    } else {
        $boxes = 0;
    }
    if (chance(15)) {
        $notes[] = pick(["Dog in backyard - call ahead", "Gate code 4412", "Keep side gate closed",
                         "Customer asks for text when done", "Avoid vegetable garden", "Pool in backyard"]);
    }

    $properties[$id] = [
        "property_id" => $id, "customer_id" => $customer_id,
        "address" => mt_rand(100, 4999) . " " . pick($streets), "city" => $city, "zip" => $zip,
        "lat" => $lat, "lng" => $lng,
        "lot_acres" => $acres, "house_sqft" => $house,
        "heavy_woods" => $woods, "heavy_landscaping" => $landscaping, "near_water" => $water,
        "notes" => implode(". ", $notes) ?: null,
        "services" => $services, "truck" => $truck, "boxes" => $boxes,
        "spray_factor" => normal(1.0, 0.05),   // each property is a little different
        "woods_extra"  => rand_float(3, 6),    // extra gallons for its woods
        "ant_gallons"  => rand_float(1.5, 4),  // size of its ant problem
        "int_ant_gallons" => rand_float(0.8, 2),
    ];

    foreach ($services as $type) {
        $auto = ($types[$type][1] !== null && chance(90)) ? 1 : 0;   // most opt in to auto reschedule
        $property_services[] = [$id, $type, $auto];
    }
}


// When each service is due at each property

$due = [];   // date, property, and type

function add_due(&$due, $property_id, $type, $date) {
    if ($date >= START_DATE && $date <= END_DATE) {
        $due[] = [$date, $property_id, $type];
    }
}

foreach ($properties as $pid => $p) {
    $has = array_flip($p["services"]);

    foreach ([2025, 2026] as $year) {
        // Mosquito from late May through August, about every 4 weeks
        if (isset($has[MOSQUITO])) {
            for ($d = add_days("$year-05-26", mt_rand(0, 20)); $d <= "$year-08-22"; $d = add_days($d, mt_rand(24, 28))) {
                add_due($due, $pid, MOSQUITO, $d);
            }
        }
        // Spider and wasp from May through August, every 6 to 8 weeks
        if (isset($has[EXT_SPIDER]) || isset($has[WASP])) {
            for ($d = add_days("$year-05-01", mt_rand(0, 25)); $d <= "$year-08-22"; $d = add_days($d, mt_rand(42, 56))) {
                if (isset($has[EXT_SPIDER])) {
                    add_due($due, $pid, EXT_SPIDER, $d);
                }
                if (isset($has[WASP])) {
                    add_due($due, $pid, WASP, $d);
                }
            }
        }
        // Ants once in spring, sometimes once more
        foreach ([EXT_ANT, INT_ANT] as $type) {
            if (isset($has[$type])) {
                add_due($due, $pid, $type, add_days("$year-05-01", mt_rand(0, 20)));
                if (chance(10)) {
                    add_due($due, $pid, $type, add_days("$year-07-01", mt_rand(0, 30)));
                }
            }
        }
    }

    // Interior spider all year, about every 2 months
    if (isset($has[INT_SPIDER])) {
        for ($d = add_days(START_DATE, mt_rand(0, 55)); $d <= END_DATE; $d = add_days($d, mt_rand(56, 64))) {
            add_due($due, $pid, INT_SPIDER, $d);
        }
    }
    // Mice setup, a check a month later, then every other month
    if (isset($has[MICE])) {
        $d = add_days(START_DATE, mt_rand(0, 55));
        add_due($due, $pid, MICE, $d);
        $d = add_days($d, mt_rand(28, 32));
        while ($d <= END_DATE) {
            add_due($due, $pid, MICE, $d);
            $d = add_days($d, mt_rand(56, 64));
        }
    }
}

// Services due the same week become one visit
// Sort by property, then date
function compare_due($a, $b) {
    if ($a[1] !== $b[1]) {
        return $a[1] < $b[1] ? -1 : 1;
    }
    if ($a[0] !== $b[0]) {
        return $a[0] < $b[0] ? -1 : 1;
    }
    return 0;
}
usort($due, "compare_due");
$visits = [];   // target date, property, and services
foreach ($due as $item) {
    $date = $item[0];
    $pid = $item[1];
    $type = $item[2];
    $last = count($visits) - 1;
    if ($last >= 0 && $visits[$last]["property_id"] === $pid
        && $date <= add_days($visits[$last]["target"], 6)
        && !in_array($type, $visits[$last]["types"])) {
        $visits[$last]["types"][] = $type;
        $visits[$last]["target"] = $date;   // later date so nothing starts early
    } else {
        $visits[] = ["target" => $date, "property_id" => $pid, "types" => [$type]];
    }
}
// Sort by date
function compare_target($a, $b) {
    if ($a["target"] === $b["target"]) {
        return 0;
    }
    return $a["target"] < $b["target"] ? -1 : 1;
}
usort($visits, "compare_target");


// Visit length and spray amounts

// Minutes on site for one service
function service_minutes($type, $p, $first_mice_visit) {
    switch ($type) {
        case MOSQUITO:   return min(45, 16 + 9 * $p["lot_acres"]) + rand_float(0, 4);
        case EXT_SPIDER: return 12 + min(3, $p["house_sqft"] / 2000) + rand_float(0, 1);
        case WASP:       return 6 + rand_float(0, 3);
        case EXT_ANT:    return 8 + rand_float(0, 4);
        case INT_SPIDER: return 9 + rand_float(0, 4);
        case INT_ANT:    return 7 + rand_float(0, 3);
        case MICE:
            if ($first_mice_visit) {
                return 18 + rand_float(0, 4);
            }
            return 9 + rand_float(0, 4);
    }
    return 10;
}

// The right amount of spray for a service today
function target_gallons($type, $p, $wind) {
    $acres = $p["lot_acres"];
    $sqft = $p["house_sqft"];

    if ($type === MOSQUITO) {
        if ($acres <= 0.5) {
            $g = 2 + ($acres - 0.15) / 0.35 * 2;
        } elseif ($acres <= 1.25) {
            $g = 8 + ($acres - 0.5) / 0.75 * 4;
        } elseif ($acres < 1.5) {
            $g = 12 + ($acres - 1.25) / 0.25 * 4;
        } else {
            $g = min(26, 17 + ($acres - 1.5) * 4);
        }
        if ($p["heavy_woods"]) {
            $g += $p["woods_extra"];
        }
        if ($p["heavy_landscaping"]) {
            $g *= 1.2;
        }
        if ($wind >= 8 && $wind < 12) {
            $g += rand_float(1, 2);
        } elseif ($wind >= 12 && $wind < 16) {
            $g -= 1;
        }
        return $g;
    }
    if ($type === EXT_SPIDER || $type === WASP) {
        if ($sqft <= 3750) {
            $g = 2 + ($sqft - 1400) / 2350 * 2;
        } elseif ($sqft < 5000) {
            $g = 6 + ($sqft - 3750) / 1250 * 4;
        } else {
            $g = min(15, 10 + ($sqft - 5000) / 2500 * 4);
        }
        if ($wind > 12) {
            $g += rand_float(1, 2);
        }
        return $g;
    }
    if ($type === EXT_ANT) {
        return $p["ant_gallons"];
    }
    if ($type === INT_SPIDER) {
        return 0.7 + $sqft / 6000;   // bigger house takes a bit more
    }
    if ($type === INT_ANT) {
        return $p["int_ant_gallons"];
    }
    return null;
}

// True if the service can be done today
function can_do($type, $day_weather, $wind) {
    global $types;
    $outdoor = $types[$type][3];
    if ($outdoor && $day_weather["conditions"] === "Heavy rain") {
        return false;
    }
    if ($type === MOSQUITO && $wind >= 16) {
        return false;   // too much drift
    }
    if (($type === EXT_SPIDER || $type === WASP) && $wind >= 18) {
        return false;   // cannot reach the peaks
    }
    return true;
}


// Run the schedule day by day
// Monday through Thursday, Friday only to catch up

$jobs = [];              // rows for the jobs table
$job_services = [];
$service_products = [];
$history = [];           // past gallons and wind for expected amounts
$mice_visits_done = [];  // mice visits per property
$backlog = array_fill(0, count($trucks), []);
$next_visit = 0;
$days_late = [];         // days late for each visit
$job_id = 0; $js_id = 0;

for ($day = START_DATE; $day <= END_DATE; $day = add_days($day, 1)) {
    // Visits become due on their target date
    while ($next_visit < count($visits) && $visits[$next_visit]["target"] <= $day) {
        $v = $visits[$next_visit++];
        $backlog[$properties[$v["property_id"]]["truck"]][] = $v;
    }

    $weekday = intval(date("N", strtotime($day)));   // 1 is Monday
    if ($weekday >= 6) {
        continue;
    }
    if (in_array($day, HOLIDAYS)) {
        continue;
    }
    $w = $weather[$day];
    $future = $day > TODAY;

    foreach ($trucks as $t => $truck) {
        if (count($backlog[$t]) === 0) {
            continue;
        }

        // Friday only if visits are more than 3 days late
        if ($weekday === 5 && !$future) {
            $overdue = 0;
            foreach ($backlog[$t] as $v) {
                if ($v["target"] <= add_days($day, -3)) {
                    $overdue++;
                }
            }
            if ($overdue === 0) {
                continue;
            }
        }
        if ($future && $weekday === 5) {
            continue;
        }

        // Pick today's stops, oldest first, while they fit
        $minutes_left = 8.5 * 60;
        if ($w["conditions"] === "Light rain") {
            $minutes_left -= 75;   // wait an hour after rain
        }
        $todays = [];
        $keep = [];

        foreach ($backlog[$t] as $v) {
            $p = $properties[$v["property_id"]];
            $wind = max(0, round($w["wind"] + normal(0, 2)));

            // Every service must be possible today or the visit waits
            $possible = true;
            foreach ($v["types"] as $type) {
                if (!$future && !can_do($type, $w, $wind)) {
                    $possible = false;
                }
            }

            $on_site = 0;
            foreach ($v["types"] as $type) {
                $first_mice_visit = !isset($mice_visits_done[$p["property_id"]]);
                $on_site += service_minutes($type, $p, $first_mice_visit);
            }
            $on_site = $on_site / $truck["speed"];
            $drive = rand_float(7, 13);

            if (!$possible || $drive + $on_site > $minutes_left) {
                $keep[] = $v;
                continue;
            }
            $minutes_left -= $drive + $on_site;
            if (!$future) {
                $days_late[] = (strtotime($day) - strtotime($v["target"])) / 86400;
            }
            $todays[] = ["visit" => $v, "wind" => $wind, "on_site" => $on_site,
                         "lat" => $p["lat"], "lng" => $p["lng"], "minutes" => $on_site];
        }
        $backlog[$t] = $keep;

        // Shortest order from the shop
        $todays = best_order(SHOP, $todays);

        // Time each stop with the real distances
        $clock = strtotime("$day 07:30");
        $here = SHOP;
        $stop = 0;

        foreach ($todays as $item) {
            $v = $item["visit"];
            $p = $properties[$v["property_id"]];
            $wind = $item["wind"];
            $clock += intval(drive_minutes($here, $item) * 60);
            $start = $clock;
            $clock += intval($item["on_site"] * 60);
            $here = $item;
            $stop++;
            $job_id++;

            // Future visits stay scheduled and some are left unassigned
            if ($future) {
                $lead = $truck["lead"];
                $helper = $truck["helper"];
                $route_order = $stop;
                if (chance(12)) {
                    $lead = null;
                    $helper = null;
                    $route_order = null;
                }
                $jobs[] = [$job_id, $p["property_id"], $lead, $helper, $day, $route_order, "scheduled",
                    null, null, null, null, null, null];
                foreach ($v["types"] as $type) {
                    $job_services[] = [++$js_id, $job_id, $type, null, null, null, null];
                }
                continue;
            }

            // Completed visit
            $job_notes = [];
            if ($p["near_water"] && in_array(MOSQUITO, $v["types"])) {
                $job_notes[] = "Sprayed near water - kept spray off the water";
            }
            $conditions = $w["conditions"];
            if ($conditions === "Heavy rain") {
                $conditions = "Indoors";
            } elseif ($conditions === "Light rain") {
                $conditions = "Cloudy (after rain)";
            }
            $notes_text = null;
            if (count($job_notes) > 0) {
                $notes_text = implode(". ", $job_notes);
            }
            $jobs[] = [$job_id, $p["property_id"], $truck["lead"], $truck["helper"], $day, $stop, "completed",
                date("Y-m-d H:i:s", $start), date("Y-m-d H:i:s", $clock),
                $w["temp"] + mt_rand(-2, 2), $wind, $conditions, $notes_text];

            foreach ($v["types"] as $type) {
                $js_id++;
                $gallons = null;
                $expected = null;
                $flag = null;

                $target = target_gallons($type, $p, $wind);
                if ($type === INT_ANT && !chance(35)) {
                    $target = null;   // usually just traps
                }

                if ($target !== null) {
                    // Crew habit, this property, and a little noise
                    $amount = $target * $p["spray_factor"] * $truck["spray_bias"] * normal(1.0, 0.045);
                    // Now and then a visit goes wrong
                    if (chance(1.5)) {
                        $amount *= rand_float(0.45, 0.65);
                    } elseif (chance(1.0)) {
                        $amount *= rand_float(1.4, 1.7);
                    }
                    $gallons = round_up_half(max(0.5, $amount));

                    // Expected amount from history or the recommended amount
                    $basis = $types[$type][2];
                    $size = size_class($basis, $p);
                    $rec = null;
                    if (isset($rec_lookup[$type][$size])) {
                        $rec = $rec_lookup[$type][$size];
                    }
                    $past = [];
                    if (isset($history[$p["property_id"]][$type])) {
                        $past = $history[$p["property_id"]][$type];
                    }
                    if (count($past) > 0) {
                        $expected = expected_from_history($basis, $past, $wind);
                    } else {
                        $expected = recommended_gallons($basis, $rec, $p, $wind);
                    }
                    $flag = amount_flag($gallons, $expected, $rec);
                    $history[$p["property_id"]][$type][] = [$gallons, $wind];
                }

                $job_services[] = [$js_id, $job_id, $type, $gallons, $expected, $flag, null];

                // Products used
                if (in_array($type, [MOSQUITO, EXT_SPIDER, WASP, INT_SPIDER])) {
                    $service_products[] = [$js_id, DEMAND, round($gallons * 0.8, 2)];
                    if ($type === MOSQUITO && ($p["heavy_woods"] || $p["near_water"])) {
                        $service_products[] = [$js_id, BIFEN, round($gallons * 1.0, 2)];   // quick knockdown
                    }
                } elseif ($type === EXT_ANT) {
                    $service_products[] = [$js_id, TALSTAR, round($gallons * 1.0, 2)];
                } elseif ($type === INT_ANT) {
                    $service_products[] = [$js_id, ANT_TRAP, mt_rand(4, 8)];
                    if ($gallons !== null) {
                        $service_products[] = [$js_id, TALSTAR, round($gallons * 1.0, 2)];
                    }
                } elseif ($type === MICE) {
                    // More bait on the first visit, less once they are cleaned out
                    $done = 0;
                    if (isset($mice_visits_done[$p["property_id"]])) {
                        $done = $mice_visits_done[$p["property_id"]];
                    }
                    if ($done === 0) {
                        $per_box = mt_rand(4, 6);
                    } elseif ($done === 1) {
                        $per_box = 3;
                    } else {
                        $per_box = mt_rand(1, 2);
                    }
                    $service_products[] = [$js_id, BAIT_BLOCK, $p["boxes"] * $per_box];
                    $mice_visits_done[$p["property_id"]] = $done + 1;
                }
            }
        }
    }
}


// Write the SQL

// Insert in batches so the import is quick
function insert_rows($table, $columns, $rows) {
    foreach (array_chunk($rows, 400) as $chunk) {
        echo "INSERT INTO $table (" . implode(", ", $columns) . ") VALUES\n";
        $lines = [];
        foreach ($chunk as $row) {
            $values = [];
            foreach ($row as $value) {
                $values[] = sql_value($value);
            }
            $lines[] = "(" . implode(", ", $values) . ")";
        }
        echo implode(",\n", $lines) . ";\n\n";
    }
}

echo "# Sample data made by tools/generate_data.php\n";
echo "# Import after schema.sql, all names and addresses are made up\n";
echo "# Every employee logs in with the password demo123\n";
echo "# " . count($properties) . " properties, " . count($jobs) . " visits, "
    . count($job_services) . " services, " . count($service_products) . " product lines\n";
echo "\n";
echo "SET FOREIGN_KEY_CHECKS = 0;\n\n";

$employee_rows = [];
foreach ($employees as $e) {
    $employee_rows[] = [$e[0], $e[1], $e[2], $e[3], DEMO_HASH, $e[4], $e[5]];
}
insert_rows("employees",
    ["employee_id", "first_name", "last_name", "email", "password_hash", "role", "certification_number"],
    $employee_rows);

insert_rows("products",
    ["product_id", "name", "unit", "mix_rate", "quantity_on_hand", "reorder_level"],
    $products);

$type_rows = [];
foreach ($types as $id => $t) {
    $type_rows[] = [$id, $t[0], $t[1], $t[2], $t[3], $t[4]];
}
insert_rows("treatment_types",
    ["type_id", "name", "interval_days", "size_basis", "outdoor", "default_product_id"], $type_rows);

insert_rows("recommended_amounts",
    ["type_id", "size_class", "min_amount", "max_amount", "warn_gallons", "warn_percent"], $recommended);

insert_rows("customers", ["customer_id", "first_name", "last_name", "phone", "email"], $customers);

$property_rows = [];
foreach ($properties as $p) {
    $property_rows[] = [$p["property_id"], $p["customer_id"], $p["address"], $p["city"], "WI", $p["zip"],
        $p["lot_acres"], $p["house_sqft"], $p["heavy_woods"], $p["heavy_landscaping"], $p["near_water"],
        $p["lat"], $p["lng"], $p["notes"]];
}
insert_rows("properties",
    ["property_id", "customer_id", "address", "city", "state", "zip", "lot_acres", "house_sqft",
     "heavy_woods", "heavy_landscaping", "near_water", "latitude", "longitude", "notes"],
    $property_rows);

insert_rows("property_services", ["property_id", "type_id", "auto_reschedule"], $property_services);

insert_rows("jobs",
    ["job_id", "property_id", "employee_id", "helper_employee_id", "scheduled_date", "route_order", "status",
     "start_time", "end_time", "temperature_f", "wind_mph", "conditions", "notes"], $jobs);

insert_rows("job_services",
    ["job_service_id", "job_id", "type_id", "gallons_applied", "expected_gallons", "amount_flag", "notes"], $job_services);

insert_rows("service_products", ["job_service_id", "product_id", "amount_used"], $service_products);

echo "SET FOREIGN_KEY_CHECKS = 1;\n";

// Summary on the screen, not in the file
fwrite(STDERR, "Done: " . count($properties) . " properties, " . count($jobs) . " visits, "
    . count($job_services) . " services, " . count($service_products) . " product lines\n");
$left = 0;
foreach ($backlog as $list) {
    $left += count($list);
}
sort($days_late);
fwrite(STDERR, "Days late (target date -> done): average " . round(array_sum($days_late) / count($days_late), 1)
    . ", 90% within " . $days_late[intval(count($days_late) * 0.9)] . ", worst " . end($days_late) . "\n");
fwrite(STDERR, "Visits still waiting at the end: $left\n");
?>
