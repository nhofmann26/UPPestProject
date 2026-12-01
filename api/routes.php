<?php
// ============================================================
// Route planning (manager only)
//   GET  api/routes.php?action=day&date=2026-12-03
//        miles and estimated day length for every crew that day
//   POST api/routes.php?action=optimize     {employee_id, date}
//        reorder that crew's stops for the shortest drive
//   POST api/routes.php?action=auto_assign
//        give every upcoming unassigned visit to the crew whose route
//        passes closest that day, then re-optimize those routes
// ============================================================

require "config.php";
require "routing.php";
require_manager();

$action = $_GET["action"] ?? "";


// One crew's stops for a day, in their current order.
// Each stop: job_id, lat, lng, minutes (on site), locked (already started/done), helper
function load_route($employee_id, $date) {
    global $conn;
    $stmt = $conn->prepare("
        SELECT j.job_id, j.status, j.start_time, j.helper_employee_id,
               p.latitude, p.longitude, p.lot_acres, p.house_sqft,
               GROUP_CONCAT(js.type_id) AS type_ids
        FROM jobs j
        JOIN properties p ON p.property_id = j.property_id
        LEFT JOIN job_services js ON js.job_id = j.job_id
        WHERE j.employee_id = ? AND j.scheduled_date = ?
        GROUP BY j.job_id, p.property_id
        ORDER BY j.route_order IS NULL, j.route_order, j.job_id
    ");
    $stmt->bind_param("is", $employee_id, $date);
    $stmt->execute();

    $stops = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $stops[] = make_stop($row);
    }
    return $stops;
}

// Turn a database row (job + property + type_ids) into a stop
function make_stop($row) {
    $minutes = 0;
    foreach (explode(",", $row["type_ids"] ?? "") as $type_id) {
        if ($type_id !== "") $minutes += service_minutes_estimate($type_id, $row);
    }
    return [
        "job_id"  => intval($row["job_id"]),
        "lat"     => $row["latitude"] === null ? null : floatval($row["latitude"]),
        "lng"     => $row["longitude"] === null ? null : floatval($row["longitude"]),
        "minutes" => $minutes,
        "locked"  => $row["status"] !== "scheduled" || $row["start_time"] !== null,
        "helper"  => $row["helper_employee_id"],
    ];
}

// Does this route have two applicators in the truck?
function is_two_person($stops) {
    foreach ($stops as $stop) {
        if ($stop["helper"]) return true;
    }
    return false;
}

// Reorder the stops not yet started, starting from the last started/done stop
// (or the shop), then save the new stop numbers. Returns [old stops, new stops].
function optimize_route($employee_id, $date) {
    global $conn;
    $stops = load_route($employee_id, $date);

    $locked = array_values(array_filter($stops, fn($s) => $s["locked"]));
    $open   = array_values(array_filter($stops, fn($s) => !$s["locked"]));
    $start  = count($locked) > 0 && $locked[count($locked) - 1]["lat"] !== null ? $locked[count($locked) - 1] : SHOP;

    $new = array_merge($locked, best_order($start, $open));

    $stmt = $conn->prepare("UPDATE jobs SET route_order = ? WHERE job_id = ?");
    foreach ($new as $i => $stop) {
        $number = $i + 1;
        $stmt->bind_param("ii", $number, $stop["job_id"]);
        $stmt->execute();
    }
    return [$stops, $new];
}

// The crews: each lead applicator and the partner who usually rides with them.
// Partners are found from past visits (whoever is most often the second applicator).
function load_crews() {
    global $conn;
    $applicators = $conn->query("
        SELECT employee_id, first_name, last_name FROM employees
        WHERE role = 'applicator' AND active = 1 ORDER BY last_name
    ")->fetch_all(MYSQLI_ASSOC);

    $pairs = $conn->query("
        SELECT employee_id, helper_employee_id, COUNT(*) AS times
        FROM jobs WHERE helper_employee_id IS NOT NULL AND employee_id IS NOT NULL
        GROUP BY employee_id, helper_employee_id
        ORDER BY times DESC
    ")->fetch_all(MYSQLI_ASSOC);

    $partner_of = [];
    $is_helper = [];
    foreach ($pairs as $pair) {
        if (!isset($partner_of[$pair["employee_id"]])) {
            $partner_of[$pair["employee_id"]] = intval($pair["helper_employee_id"]);
            $is_helper[$pair["helper_employee_id"]] = true;
        }
    }

    $names = [];
    foreach ($applicators as $a) {
        $names[$a["employee_id"]] = $a["first_name"] . " " . $a["last_name"];
    }

    $crews = [];
    foreach ($applicators as $a) {
        $id = intval($a["employee_id"]);
        if (isset($is_helper[$id])) continue;   // rides with someone else
        $partner = $partner_of[$id] ?? null;
        $crews[] = [
            "lead" => $id,
            "helper" => $partner,
            "name" => $names[$id] . ($partner ? " + " . $names[$partner] : ""),
        ];
    }
    return $crews;
}


if ($action === "day") {
    // Miles and estimated day length for every applicator with stops on this date
    $date = $_GET["date"] ?? date("Y-m-d");
    $stmt = $conn->prepare("SELECT DISTINCT employee_id FROM jobs WHERE scheduled_date = ? AND employee_id IS NOT NULL");
    $stmt->bind_param("s", $date);
    $stmt->execute();

    $summary = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $stops = load_route($row["employee_id"], $date);
        $minutes = route_minutes($stops, is_two_person($stops));
        $summary[$row["employee_id"]] = [
            "miles" => round(route_miles($stops), 1),
            "minutes" => round($minutes),
            "hours" => hours_text($minutes),
            "over" => $minutes > WORKDAY_MINUTES,
            "missing_location" => count(array_filter($stops, fn($s) => $s["lat"] === null)),
            "can_optimize" => count(array_filter($stops, fn($s) => !$s["locked"])) >= 2,
        ];
    }
    send($summary);

} elseif ($action === "optimize") {
    $data = get_json();
    $employee_id = intval($data["employee_id"] ?? 0);
    $date = $data["date"] ?? "";

    $conn->begin_transaction();
    [$before, $after] = optimize_route($employee_id, $date);
    $conn->commit();

    $before_miles = route_miles($before);
    $after_miles = route_miles($after);
    $minutes = route_minutes($after, is_two_person($after));

    $message = $after_miles < $before_miles - 0.05
        ? "Route reordered: " . round($after_miles, 1) . " miles, down from " . round($before_miles, 1) . "."
        : "This route was already the shortest order (" . round($after_miles, 1) . " miles).";
    $message .= " Estimated day: " . hours_text($minutes) . ".";
    if ($minutes > WORKDAY_MINUTES) $message .= " That's over 8 hours.";
    send(["message" => $message]);

} elseif ($action === "auto_assign") {
    // Every unassigned visit from today on, earliest first
    $unassigned = $conn->query("
        SELECT j.job_id, j.scheduled_date, c.first_name, c.last_name, p.address,
               p.latitude, p.longitude, p.lot_acres, p.house_sqft,
               'scheduled' AS status, NULL AS start_time, NULL AS helper_employee_id,
               GROUP_CONCAT(js.type_id) AS type_ids
        FROM jobs j
        JOIN properties p ON p.property_id = j.property_id
        JOIN customers c ON c.customer_id = p.customer_id
        LEFT JOIN job_services js ON js.job_id = j.job_id
        WHERE j.employee_id IS NULL AND j.status = 'scheduled' AND j.scheduled_date >= CURDATE()
        GROUP BY j.job_id, p.property_id, c.customer_id
        ORDER BY j.scheduled_date, j.job_id
    ")->fetch_all(MYSQLI_ASSOC);

    if (count($unassigned) === 0) {
        send(["message" => "There are no upcoming unassigned visits.", "assigned" => []]);
    }

    $crews = load_crews();
    $routes = [];      // "lead|date" => stops (kept up to date as visits are added)
    $placed = [];      // job_id => [crew, date, row]

    $conn->begin_transaction();
    try {
        $save = $conn->prepare("UPDATE jobs SET employee_id = ?, helper_employee_id = ? WHERE job_id = ?");

        foreach ($unassigned as $row) {
            $date = $row["scheduled_date"];
            $stop = make_stop($row);

            // Try every crew: how far out of their way it is, and how long their day would be
            $best = null;
            foreach ($crews as $crew) {
                $key = $crew["lead"] . "|" . $date;
                if (!isset($routes[$key])) $routes[$key] = load_route($crew["lead"], $date);
                $stops = $routes[$key];

                $extra_miles = detour_miles($stops, $stop);
                [$ignore, $index] = cheapest_insert($stops, $stop);
                $with_it = $stops;
                array_splice($with_it, $index, 0, [$stop]);
                $minutes = route_minutes($with_it, $crew["helper"] !== null);
                $fits = $minutes <= WORKDAY_MINUTES;

                // Prefer crews it fits for within 8 hours; among those, the one working closest
                if ($best === null
                    || ($fits && !$best["fits"])
                    || ($fits === $best["fits"] && $extra_miles < $best["extra"])) {
                    $best = ["crew" => $crew, "key" => $key, "route" => $with_it,
                             "extra" => $extra_miles, "fits" => $fits, "minutes" => $minutes];
                }
            }

            $routes[$best["key"]] = $best["route"];
            $save->bind_param("iii", $best["crew"]["lead"], $best["crew"]["helper"], $row["job_id"]);
            $save->execute();
            $placed[$row["job_id"]] = ["crew" => $best["crew"], "date" => $date, "row" => $row];
        }

        // Re-optimize every route that got a new visit, then read back the stop numbers
        $touched = [];
        foreach ($placed as $p) $touched[$p["crew"]["lead"] . "|" . $p["date"]] = [$p["crew"]["lead"], $p["date"]];
        $stop_number = [];
        $day_length = [];
        foreach ($touched as $key => [$lead, $date]) {
            [$before, $after] = optimize_route($lead, $date);
            foreach ($after as $i => $s) $stop_number[$s["job_id"]] = $i + 1;
            $day_length[$key] = route_minutes($after, is_two_person($after));
        }

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        send(["error" => $e->getMessage()]);
    }

    // Report where each visit went
    $assigned = [];
    foreach ($placed as $job_id => $p) {
        $key = $p["crew"]["lead"] . "|" . $p["date"];
        $assigned[] = [
            "job_id" => $job_id,
            "date" => $p["date"],
            "customer" => $p["row"]["first_name"] . " " . $p["row"]["last_name"],
            "address" => $p["row"]["address"],
            "crew" => $p["crew"]["name"],
            "stop" => $stop_number[$job_id],
            "day_length" => hours_text($day_length[$key]),
            "over" => $day_length[$key] > WORKDAY_MINUTES,
        ];
    }
    send(["message" => count($assigned) . " visits assigned.", "assigned" => $assigned]);

} else {
    send(["error" => "Invalid action"]);
}
?>
