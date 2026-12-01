<?php
// ============================================================
// Route planning rules - shared by the app (routes.php) and the data generator.
// No database code here, just math.
//
// A "point" is an array with "lat" and "lng" (either can be null if the
// property has no map location yet). A "stop" is a point plus
// "minutes" = estimated time on site.
//
// Distances are straight-line miles x 1.3 (roads aren't straight),
// driven at about 30 mph, plus a few minutes to park and get set up.
// ============================================================

// The shop: center of Kaukauna. Every route starts and ends here.
const SHOP = ["lat" => 44.2780, "lng" => -88.2721];

const WORKDAY_MINUTES = 480;   // standard 8-hour day
const ROAD_FACTOR     = 1.3;   // roads are about 30% longer than a straight line
const DRIVE_MPH       = 30;
const PARK_MINUTES    = 3;     // park, grab equipment, find the customer's yard
const CREW_SPEEDUP    = 1.67;  // two applicators get about 65-70% more done


// Road miles between two points (0 if either has no location)
function distance_miles($a, $b) {
    if ($a["lat"] === null || $b["lat"] === null) return 0;

    // Haversine formula: distance on a sphere (Earth radius 3959 miles)
    $lat1 = deg2rad($a["lat"]);
    $lat2 = deg2rad($b["lat"]);
    $dlat = $lat2 - $lat1;
    $dlng = deg2rad($b["lng"] - $a["lng"]);
    $h = sin($dlat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dlng / 2) ** 2;
    return 3959 * 2 * asin(min(1, sqrt($h))) * ROAD_FACTOR;
}

// Minutes to drive from one point to the next (10 if a location is missing)
function drive_minutes($a, $b) {
    if ($a["lat"] === null || $b["lat"] === null) return 10;
    return distance_miles($a, $b) / DRIVE_MPH * 60 + PARK_MINUTES;
}

// Total miles for a day: shop -> each stop in order -> back to the shop
function route_miles($stops) {
    $miles = 0;
    $here = SHOP;
    foreach ($stops as $stop) {
        $miles += distance_miles($here, $stop);
        $here = $stop;
    }
    return $miles + distance_miles($here, SHOP);
}

// Total minutes for a day: all the driving plus time on site.
// $two_person = true when two applicators share the truck.
function route_minutes($stops, $two_person) {
    $minutes = 0;
    $here = SHOP;
    foreach ($stops as $stop) {
        $minutes += drive_minutes($here, $stop) + $stop["minutes"] / ($two_person ? CREW_SPEEDUP : 1);
        $here = $stop;
    }
    return $minutes + drive_minutes($here, SHOP);
}

// Best order to visit $stops, starting from $start and ending at the shop.
// Returns the stops in the new order. Stops with no map location go last.
//
// Two steps:
//   1. Nearest neighbor - always drive to the closest stop not yet visited.
//   2. 2-opt - try reversing every section of the route; keep any reversal
//      that makes it shorter, and repeat until nothing improves.
function best_order($start, $stops) {
    $located = array_values(array_filter($stops, fn($s) => $s["lat"] !== null));
    $unlocated = array_values(array_filter($stops, fn($s) => $s["lat"] === null));
    if (count($located) < 2) return array_merge($located, $unlocated);

    // 1. Nearest neighbor
    $route = [];
    $left = $located;
    $here = $start;
    while (count($left) > 0) {
        $closest = 0;
        foreach ($left as $i => $stop) {
            if (distance_miles($here, $stop) < distance_miles($here, $left[$closest])) $closest = $i;
        }
        $here = $left[$closest];
        $route[] = $here;
        array_splice($left, $closest, 1);
    }

    // 2. 2-opt improvement. Points: start, the stops, then the shop.
    $points = array_merge([$start], $route, [SHOP]);
    $n = count($points);
    $improved = true;
    while ($improved) {
        $improved = false;
        for ($i = 1; $i < $n - 2; $i++) {
            for ($k = $i + 1; $k < $n - 1; $k++) {
                // Compare the two edges around the section i..k before and after reversing it
                $before = distance_miles($points[$i - 1], $points[$i]) + distance_miles($points[$k], $points[$k + 1]);
                $after  = distance_miles($points[$i - 1], $points[$k]) + distance_miles($points[$i], $points[$k + 1]);
                if ($after < $before - 0.001) {
                    $section = array_reverse(array_slice($points, $i, $k - $i + 1));
                    array_splice($points, $i, $k - $i + 1, $section);
                    $improved = true;
                }
            }
        }
    }

    return array_merge(array_slice($points, 1, $n - 2), $unlocated);
}

// How far out of the way a visit is for a crew: twice the distance to the
// closest stop they already have that day (there and back), or the round trip
// from the shop if they have no stops yet. Used to pick which crew gets a visit.
function detour_miles($stops, $new) {
    $closest = INF;
    foreach ($stops as $stop) {
        if ($stop["lat"] !== null) $closest = min($closest, distance_miles($stop, $new));
    }
    return $closest === INF ? 2 * distance_miles(SHOP, $new) : 2 * $closest;
}

// Extra miles from adding $new to a route, at the best spot in it.
// Returns [extra miles, position index where it should go].
function cheapest_insert($stops, $new) {
    $points = array_merge([SHOP], $stops, [SHOP]);
    $best = [INF, 0];
    for ($i = 0; $i < count($points) - 1; $i++) {
        $extra = distance_miles($points[$i], $new) + distance_miles($new, $points[$i + 1])
               - distance_miles($points[$i], $points[$i + 1]);
        if ($extra < $best[0]) $best = [$extra, $i];
    }
    return $best;
}

// Estimated minutes on site for one service (one applicator).
// Type ids match the seed data: 1 Mosquito & Tick, 2 Exterior Spider, 3 Wasp,
// 4 Exterior Ant, 5 Interior Spider, 6 Interior Ant, 7 Mice. New types use 12 minutes.
function service_minutes_estimate($type_id, $property) {
    $acres = $property["lot_acres"] === null ? 0.75 : floatval($property["lot_acres"]);
    $sqft  = $property["house_sqft"] === null ? 3500 : intval($property["house_sqft"]);
    switch (intval($type_id)) {
        case 1: return min(45, 18 + 9 * $acres);          // mosquito: 18-25 min, large lots up to 45
        case 2: return 12 + min(3, $sqft / 2000);         // exterior spider: 12-15 min
        case 3: return 7;                                  // wasp (usually alongside spider)
        case 4: return 10;
        case 5: return 11;
        case 6: return 8;
        case 7: return 11;
    }
    return 12;
}

// "7h 45m"
function hours_text($minutes) {
    $minutes = intval(round($minutes));
    return intdiv($minutes, 60) . "h " . str_pad($minutes % 60, 2, "0", STR_PAD_LEFT) . "m";
}
?>
