<?php
// Route math used by the app and the data generator
// Distances are straight line miles times 1.3 at about 30 mph

// The shop in the center of Kaukauna, every route starts and ends here
// const is a fixed value that never changes
const SHOP = ["lat" => 44.2780, "lng" => -88.2721];

const WORKDAY_MINUTES = 480; // 8 hour day
const ROAD_FACTOR = 1.3; // roads are longer than a straight line
const DRIVE_MPH = 30;
const PARK_MINUTES = 3; // park and get set up
const CREW_SPEEDUP = 1.67; // two applicators get more done

// Road miles between two points
function distance_miles($a, $b) {
    if ($a["lat"] === null || $b["lat"] === null) {
        return 0;
    }

    // Haversine formula for distance on the earth
    // deg2rad turns degrees into radians for the trig
    $lat1 = deg2rad($a["lat"]);
    $lat2 = deg2rad($b["lat"]);
    $dlat = $lat2 - $lat1;
    $dlng = deg2rad($b["lng"] - $a["lng"]);
    $h = sin($dlat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($dlng / 2) ** 2;
    // haversine distance in miles, 3959 is the earth radius, min keeps asin valid
    return 3959 * 2 * asin(min(1, sqrt($h))) * ROAD_FACTOR;
}

// Minutes to drive between two points
function drive_minutes($a, $b) {
    if ($a["lat"] === null || $b["lat"] === null) {
        return 10;
    }
    return distance_miles($a, $b) / DRIVE_MPH * 60 + PARK_MINUTES;
}

// Miles for a day from the shop through each stop and back
function route_miles($stops) {
    $miles = 0;
    $here = SHOP;
    foreach ($stops as $stop) {
        $miles += distance_miles($here, $stop);
        $here = $stop;
    }
    return $miles + distance_miles($here, SHOP);
}

// Minutes for a day, driving plus time on site
function route_minutes($stops, $two_person) {
    // Two people finish each stop faster
    $speedup = 1;
    if ($two_person) {
        $speedup = CREW_SPEEDUP;
    }

    $minutes = 0;
    $here = SHOP;
    foreach ($stops as $stop) {
        $minutes += drive_minutes($here, $stop) + $stop["minutes"] / $speedup;
        $here = $stop;
    }
    return $minutes + drive_minutes($here, SHOP);
}

// Best stop order, stops without a location go last
// First go to the closest stop each time, then reverse sections that shorten it
// Nearest neighbor chosen based on research and derived from the video here https://www.youtube.com/watch?v=4gP_1mObhug
function best_order($start, $stops) {
    // Stops with no map location go on the end
    $located = [];
    $unlocated = [];
    foreach ($stops as $stop) {
        if ($stop["lat"] !== null) {
            $located[] = $stop;
        } else {
            $unlocated[] = $stop;
        }
    }
    if (count($located) < 2) {
        // array_merge joins lists end to end
        return array_merge($located, $unlocated);
    }

    // Nearest neighbor
    $route = [];
    $left = $located;
    $here = $start;
    while (count($left) > 0) {
        $closest = 0;
        foreach ($left as $i => $stop) {
            if (distance_miles($here, $stop) < distance_miles($here, $left[$closest])) {
                $closest = $i;
            }
        }
        $here = $left[$closest];
        $route[] = $here;
        // array_splice removes the stop just visited
        array_splice($left, $closest, 1);
    }

    // Reverse sections while it keeps getting shorter
    $points = array_merge([$start], $route, [SHOP]);
    $n = count($points);
    $improved = true;
    while ($improved) {
        $improved = false;
        for ($i = 1; $i < $n - 2; $i++) {
            for ($k = $i + 1; $k < $n - 1; $k++) {
                // Compare the route before and after reversing this section
                $before = distance_miles($points[$i - 1], $points[$i]) + distance_miles($points[$k], $points[$k + 1]);
                $after = distance_miles($points[$i - 1], $points[$k]) + distance_miles($points[$i], $points[$k + 1]);
                if ($after < $before - 0.001) {
                    // array_slice cuts out the section and array_reverse flips it
                    $section = array_reverse(array_slice($points, $i, $k - $i + 1));
                    // array_splice puts the flipped section back
                    array_splice($points, $i, $k - $i + 1, $section);
                    $improved = true;
                }
            }
        }
    }

    return array_merge(array_slice($points, 1, $n - 2), $unlocated);
}

// How far out of the way a visit is for a crew
// Twice the distance to their closest stop, or a round trip from the shop
function detour_miles($stops, $new) {
    $closest = null;
    foreach ($stops as $stop) {
        if ($stop["lat"] === null) {
            continue;
        }
        $miles = distance_miles($stop, $new);
        if ($closest === null || $miles < $closest) {
            $closest = $miles;
        }
    }

    if ($closest === null) {
        return 2 * distance_miles(SHOP, $new);
    }
    return 2 * $closest;
}

// Extra miles and the best spot to add a stop to a route
function cheapest_insert($stops, $new) {
    $points = array_merge([SHOP], $stops, [SHOP]);
    $best = ["extra" => null, "index" => 0];
    for ($i = 0; $i < count($points) - 1; $i++) {
        $extra = distance_miles($points[$i], $new) + distance_miles($new, $points[$i + 1])
               - distance_miles($points[$i], $points[$i + 1]);
        if ($best["extra"] === null || $extra < $best["extra"]) {
            $best = ["extra" => $extra, "index" => $i];
        }
    }
    return $best;
}

// Estimated minutes on site for one service
// Type ids match the seed data, new types use 12 minutes
function service_minutes_estimate($type_id, $property) {
    $acres = $property["lot_acres"] === null ? 0.75 : floatval($property["lot_acres"]);
    $sqft = $property["house_sqft"] === null ? 3500 : intval($property["house_sqft"]);
    // switch picks the case matching the service id
    switch (intval($type_id)) {
        case 1: return min(45, 18 + 9 * $acres); // mosquito, up to 45 on large lots
        case 2: return 12 + min(3, $sqft / 2000); // exterior spider
        case 3: return 7; // wasp, usually with spider
        case 4: return 10;
        case 5: return 11;
        case 6: return 8;
        case 7: return 11;
    }
    return 12;
}

// Format minutes like 7h 45m
function hours_text($minutes) {
    $minutes = intval(round($minutes));
    // intdiv is whole hours, % is leftover minutes, str_pad adds a leading 0
    return intdiv($minutes, 60) . "h " . str_pad($minutes % 60, 2, "0", STR_PAD_LEFT) . "m";
}
?>
