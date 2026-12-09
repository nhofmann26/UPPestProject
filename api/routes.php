<?php
// Route planning, manager only
// Actions: day, optimize, auto_assign

require "config.php";
require "routing.php";
require_once "predict.php"; // truck load and amount rules
require_manager();

$action = get_value($_GET, "action");

// One crew's stops for a day in their current order
function load_route($employee_id, $date) {
    global $conn;
    // group_concat joins the service ids like 1,3
    // is null puts stops with no order last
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

// Turn a database row into a stop
function make_stop($row) {
    $minutes = 0;
    // explode splits 1,3 back into a list
    foreach (explode(",", get_value($row, "type_ids")) as $type_id) {
        if ($type_id !== "") {
            $minutes += service_minutes_estimate($type_id, $row);
        }
    }
    return [
        "job_id" => intval($row["job_id"]),
        "lat" => $row["latitude"] === null ? null : floatval($row["latitude"]),
        "lng" => $row["longitude"] === null ? null : floatval($row["longitude"]),
        "minutes" => $minutes,
        "locked" => $row["status"] !== "scheduled" || $row["start_time"] !== null,
        "helper" => $row["helper_employee_id"],
    ];
}

// True when two applicators share the truck
function is_two_person($stops) {
    foreach ($stops as $stop) {
        if ($stop["helper"]) {
            return true;
        }
    }
    return false;
}

// Reorder the stops not started yet and save the new numbers
function optimize_route($employee_id, $date) {
    global $conn;
    $stops = load_route($employee_id, $date);

    // Started or finished stops keep their place
    $locked = [];
    $open = [];
    foreach ($stops as $stop) {
        if ($stop["locked"]) {
            $locked[] = $stop;
        } else {
            $open[] = $stop;
        }
    }

    // Start from the last locked stop, or the shop
    $start = SHOP;
    if (count($locked) > 0) {
        $last_locked = $locked[count($locked) - 1];
        if ($last_locked["lat"] !== null) {
            $start = $last_locked;
        }
    }

    $new = array_merge($locked, best_order($start, $open));

    $stmt = $conn->prepare("UPDATE jobs SET route_order = ? WHERE job_id = ?");
    foreach ($new as $i => $stop) {
        $number = $i + 1;
        $stmt->bind_param("ii", $number, $stop["job_id"]);
        $stmt->execute();
    }
    return ["before" => $stops, "after" => $new];
}

// Each lead applicator and the partner who usually rides with them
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
        if (isset($is_helper[$id])) {
            continue; // rides with someone else
        }
        $partner = get_value($partner_of, $id, null);
        $name = $names[$id];
        if ($partner) {
            $name = $name . " + " . $names[$partner];
        }
        $crews[] = [
            "lead" => $id,
            "helper" => $partner,
            "name" => $name,
        ];
    }
    return $crews;
}

if ($action === "day") {
    // Miles, day length, and truck load for each crew
    $date = get_value($_GET, "date", date("Y-m-d"));
    // distinct lists each applicator once
    $stmt = $conn->prepare("SELECT DISTINCT employee_id FROM jobs WHERE scheduled_date = ? AND employee_id IS NOT NULL");
    $stmt->bind_param("s", $date);
    $stmt->execute();

    $summary = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $stops = load_route($row["employee_id"], $date);
        $minutes = route_minutes($stops, is_two_person($stops));

        // Count stops with no map location and stops not started yet
        $missing = 0;
        $not_started = 0;
        foreach ($stops as $stop) {
            if ($stop["lat"] === null) {
                $missing++;
            }
            if (!$stop["locked"]) {
                $not_started++;
            }
        }

        $summary[$row["employee_id"]] = [
            "miles" => round(route_miles($stops), 1),
            "minutes" => round($minutes),
            "hours" => hours_text($minutes),
            "over" => $minutes > WORKDAY_MINUTES,
            "missing_location" => $missing,
            "can_optimize" => $not_started >= 2,
            "load" => truck_load($conn, $row["employee_id"], $date),
        ];
    }
    send($summary);

} elseif ($action === "optimize") {
    $data = get_json();
    $employee_id = intval(get_value($data, "employee_id", 0));
    $date = get_value($data, "date");

    // transaction saves everything together or nothing
    $conn->begin_transaction();
    $result = optimize_route($employee_id, $date);
    $conn->commit();
    $before = $result["before"];
    $after = $result["after"];

    $before_miles = route_miles($before);
    $after_miles = route_miles($after);
    $minutes = route_minutes($after, is_two_person($after));

    if ($after_miles < $before_miles - 0.05) {
        $message = "Route reordered: " . round($after_miles, 1) . " miles, down from " . round($before_miles, 1) . ".";
    } else {
        $message = "This route was already the shortest order (" . round($after_miles, 1) . " miles).";
    }
    $message .= " Estimated day: " . hours_text($minutes) . ".";
    if ($minutes > WORKDAY_MINUTES) {
        $message .= " That's over 8 hours.";
    }
    send(["message" => $message]);

} elseif ($action === "auto_assign") {
    // Upcoming unassigned visits, earliest first
    // curdate is today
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
    $routes = []; // stops for each lead and date
    $placed = []; // where each visit went

    $conn->begin_transaction();
    try {
        $save = $conn->prepare("UPDATE jobs SET employee_id = ?, helper_employee_id = ? WHERE job_id = ?");

        foreach ($unassigned as $row) {
            $date = $row["scheduled_date"];
            $stop = make_stop($row);

            // Check every crew
            $best = null;
            foreach ($crews as $crew) {
                $key = $crew["lead"] . "|" . $date;
                if (!isset($routes[$key])) {
                    $routes[$key] = load_route($crew["lead"], $date);
                }
                $stops = $routes[$key];

                $extra_miles = detour_miles($stops, $stop);
                $insert = cheapest_insert($stops, $stop);
                $index = $insert["index"];
                $with_it = $stops;
                // array_splice tries the stop at this spot
                array_splice($with_it, $index, 0, [$stop]);
                $minutes = route_minutes($with_it, $crew["helper"] !== null);
                $fits = $minutes <= WORKDAY_MINUTES;

                // Prefer crews under 8 hours, then the closest one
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

        // Reorder the routes that got new visits
        $touched = [];
        foreach ($placed as $p) {
            $key = $p["crew"]["lead"] . "|" . $p["date"];
            $touched[$key] = ["lead" => $p["crew"]["lead"], "date" => $p["date"]];
        }
        $stop_number = [];
        $day_length = [];
        foreach ($touched as $key => $route) {
            $result = optimize_route($route["lead"], $route["date"]);
            $after = $result["after"];
            foreach ($after as $i => $s) {
                $stop_number[$s["job_id"]] = $i + 1;
            }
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
