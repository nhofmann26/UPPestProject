<?php
// ============================================================
// Jobs (visits)
//   GET  api/jobs.php?action=day&date=2026-12-01          (manager)
//   GET  api/jobs.php?action=unassigned                   (manager)
//   POST api/jobs.php?action=assign  {job_id, employee_id, helper_employee_id,
//                                     scheduled_date, route_order}  (manager)
//   GET  api/jobs.php?action=route_count&employee_id=5&date=2026-12-03&exclude=12  (manager)
//   GET  api/jobs.php?action=backfill_options             (manager)
//   POST api/jobs.php?action=backfill  {property_id, employee_id, helper_employee_id,
//                                       date, start, end, weather...,
//                                       services: [{type_id, gallons_applied, notes, products: [...]}]}  (manager)
//   GET  api/jobs.php?action=my_route&date=2026-12-01
//   GET  api/jobs.php?action=get&id=8
//   POST api/jobs.php?action=start   {job_id}
//   POST api/jobs.php?action=finish  {job_id, temperature_f, wind_mph, conditions, notes,
//                                     services: [{job_service_id, gallons_applied, notes,
//                                                 products: [{product_id, amount_used}]}]}
//
// Products in a service: mixed products only need product_id (amount = service
// gallons x mix rate); as-is products (bait) also send amount_used.
// ============================================================

require "config.php";
require "amounts.php";
require_login();

$action = $_GET["action"] ?? "";
$me = $_SESSION["employee_id"];
$is_manager = $_SESSION["role"] === "manager";


// Load one job. Stops if it doesn't exist, or if an applicator tries
// to open a job they aren't on (as lead or second applicator).
function find_job($job_id) {
    global $conn, $me, $is_manager;

    $stmt = $conn->prepare("SELECT * FROM jobs WHERE job_id = ?");
    $stmt->bind_param("i", $job_id);
    $stmt->execute();
    $job = $stmt->get_result()->fetch_assoc();

    if (!$job) {
        send(["error" => "Job not found"]);
    }
    if (!$is_manager && $job["employee_id"] != $me && $job["helper_employee_id"] != $me) {
        send(["error" => "This job is not assigned to you"]);
    }
    return $job;
}

// "" or missing -> null, otherwise a whole number
function optional_int($value) {
    return ($value ?? "") === "" ? null : intval($value);
}


// The job ids on one applicator's route for a day, in stop order
// (stops with no number go last). $exclude_job_id is left out.
function route_job_ids($employee_id, $date, $exclude_job_id) {
    global $conn;
    $stmt = $conn->prepare("
        SELECT job_id, status, start_time
        FROM jobs
        WHERE employee_id = ? AND scheduled_date = ? AND job_id <> ?
        ORDER BY route_order IS NULL, route_order, job_id
    ");
    $stmt->bind_param("isi", $employee_id, $date, $exclude_job_id);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Number a route 1, 2, 3... with no gaps or duplicates.
// If $insert_job_id is given, it is placed at stop $position (null = at the end)
// and the stops after it move down one. Stops already started or finished keep
// their place - a new stop can't go in front of them.
function renumber_route($employee_id, $date, $insert_job_id = 0, $position = null) {
    global $conn;
    $stops = route_job_ids($employee_id, $date, $insert_job_id);
    $ids = array_column($stops, "job_id");

    if ($insert_job_id) {
        $first_open = 0;   // how many stops at the start are already started/done
        foreach ($stops as $i => $stop) {
            if ($stop["status"] !== "scheduled" || $stop["start_time"]) $first_open = $i + 1;
        }
        $index = $position === null ? count($ids) : max($first_open, min(count($ids), $position - 1));
        array_splice($ids, $index, 0, [$insert_job_id]);
    }

    $stmt = $conn->prepare("UPDATE jobs SET route_order = ? WHERE job_id = ?");
    foreach ($ids as $i => $id) {
        $number = $i + 1;
        $stmt->bind_param("ii", $number, $id);
        $stmt->execute();
    }
}


// After a visit is finished, schedule the next visit for every service
// the property has auto-reschedule turned on for.
// Services due on the same day are put on the same visit.
// Returns how many services were scheduled.
function schedule_next_visits($job) {
    global $conn;

    $stmt = $conn->prepare("
        SELECT js.type_id, t.interval_days
        FROM job_services js
        JOIN treatment_types t ON t.type_id = js.type_id
        JOIN property_services ps ON ps.property_id = ? AND ps.type_id = js.type_id
        WHERE js.job_id = ?
          AND ps.auto_reschedule = 1
          AND ps.active = 1
          AND t.interval_days IS NOT NULL
    ");
    $stmt->bind_param("ii", $job["property_id"], $job["job_id"]);
    $stmt->execute();
    $services = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $scheduled = 0;

    foreach ($services as $service) {
        $type_id = $service["type_id"];

        // Skip if this service is already on a future visit for this property
        $check = $conn->prepare("
            SELECT j.job_id
            FROM jobs j
            JOIN job_services js ON js.job_id = j.job_id
            WHERE j.property_id = ? AND js.type_id = ?
              AND j.status = 'scheduled' AND j.scheduled_date > CURDATE()
        ");
        $check->bind_param("ii", $job["property_id"], $type_id);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            continue;
        }

        $next_date = date("Y-m-d", strtotime("+" . $service["interval_days"] . " days"));

        // Use a visit already scheduled for that property on that day, or create one.
        // employee_id is left empty so the manager assigns it.
        $find = $conn->prepare("SELECT job_id FROM jobs WHERE property_id = ? AND scheduled_date = ? AND status = 'scheduled'");
        $find->bind_param("is", $job["property_id"], $next_date);
        $find->execute();
        $existing = $find->get_result()->fetch_assoc();

        if ($existing) {
            $next_job_id = $existing["job_id"];
        } else {
            $insert = $conn->prepare("INSERT INTO jobs (property_id, scheduled_date) VALUES (?, ?)");
            $insert->bind_param("is", $job["property_id"], $next_date);
            $insert->execute();
            $next_job_id = $conn->insert_id;
        }

        $add = $conn->prepare("INSERT INTO job_services (job_id, type_id) VALUES (?, ?)");
        $add->bind_param("ii", $next_job_id, $type_id);
        $add->execute();
        $scheduled++;
    }

    return $scheduled;
}


// Save one service on a visit: gallons (rounded up to the half gallon),
// notes, the expected amount + warning flag, and every product used.
//   Mixed products: amount = gallons x mix rate, calculated here (not trusted from the page)
//   As-is products (bait): the amount entered is saved
// $use_stock = true takes the amounts out of inventory (not for backfilled old visits).
// Returns a warning [service name, gallons, expected, flag] or null if it's fine.
// Throws an Exception on bad input, so the caller's transaction rolls back.
function save_service($job, $job_service_id, $type_id, $service, $use_stock) {
    global $conn;

    $gallons = round_up_half(($service["gallons_applied"] ?? "") === "" ? null : floatval($service["gallons_applied"]));
    $notes = trim($service["notes"] ?? "");
    [$expected, $flag] = check_service_amount($conn, $job, $type_id, $gallons);

    $stmt = $conn->prepare("
        UPDATE job_services
        SET gallons_applied = ?, expected_gallons = ?, amount_flag = ?, notes = ?
        WHERE job_service_id = ?
    ");
    $stmt->bind_param("ddssi", $gallons, $expected, $flag, $notes, $job_service_id);
    $stmt->execute();

    // Products
    $get_product = $conn->prepare("SELECT name, mix_rate FROM products WHERE product_id = ? AND active = 1");
    $save_used   = $conn->prepare("INSERT INTO service_products (job_service_id, product_id, amount_used) VALUES (?, ?, ?)");
    $take_stock  = $conn->prepare("UPDATE products SET quantity_on_hand = quantity_on_hand - ? WHERE product_id = ?");

    foreach ($service["products"] ?? [] as $used) {
        $product_id = intval($used["product_id"] ?? 0);
        $get_product->bind_param("i", $product_id);
        $get_product->execute();
        $product = $get_product->get_result()->fetch_assoc();
        if (!$product) {
            throw new Exception("Unknown product");
        }

        if ($product["mix_rate"] !== null) {
            if (!$gallons) {
                throw new Exception("Enter gallons sprayed for every service that uses " . $product["name"]);
            }
            $amount = round($gallons * $product["mix_rate"], 2);
        } else {
            $amount = floatval($used["amount_used"] ?? 0);
            if ($amount <= 0) {
                throw new Exception("Enter how many " . $product["name"] . " were used");
            }
        }

        $save_used->bind_param("iid", $job_service_id, $product_id, $amount);
        $save_used->execute();

        if ($use_stock) {
            $take_stock->bind_param("di", $amount, $product_id);
            $take_stock->execute();
        }
    }

    if ($flag === "overspray" || $flag === "ineffective") {
        $stmt = $conn->prepare("SELECT name FROM treatment_types WHERE type_id = ?");
        $stmt->bind_param("i", $type_id);
        $stmt->execute();
        $name = $stmt->get_result()->fetch_assoc()["name"];
        return ["service" => $name, "gallons" => $gallons, "expected" => $expected, "flag" => $flag];
    }
    return null;
}

// Turn warnings into one readable message for the page
function warning_text($warnings) {
    $lines = [];
    foreach ($warnings as $w) {
        $label = $w["flag"] === "overspray" ? "OVERSPRAY" : "INEFFECTIVE RISK";
        $lines[] = "$label - {$w['service']}: {$w['gallons']} gal logged, about {$w['expected']} gal expected for this property.";
    }
    return implode("\n", $lines);
}


// List of jobs for the manager screens, with customer, address, applicators and services.
// $where is the SQL condition, $types and $params are for bind_param.
function list_jobs($where, $types, $params) {
    global $conn;

    $stmt = $conn->prepare("
        SELECT j.job_id, j.scheduled_date, j.route_order, j.status,
               j.employee_id, j.helper_employee_id, j.start_time, j.end_time,
               c.first_name, c.last_name, p.address, p.city,
               GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ') AS services,
               SUM(js.amount_flag IN ('overspray', 'ineffective')) AS warnings
        FROM jobs j
        JOIN properties p ON p.property_id = j.property_id
        JOIN customers c ON c.customer_id = p.customer_id
        LEFT JOIN job_services js ON js.job_id = j.job_id
        LEFT JOIN treatment_types t ON t.type_id = js.type_id
        WHERE $where
        GROUP BY j.job_id, p.property_id, c.customer_id
        ORDER BY j.scheduled_date, j.route_order IS NULL, j.route_order
    ");
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}


if ($action === "day") {
    // Manager: every job on one day
    require_manager();
    $date = $_GET["date"] ?? date("Y-m-d");
    send(list_jobs("j.scheduled_date = ?", "s", [$date]));

} elseif ($action === "unassigned") {
    // Manager: scheduled visits with no applicator yet (any date)
    require_manager();
    $status = "scheduled";
    send(list_jobs("j.employee_id IS NULL AND j.status = ?", "s", [$status]));

} elseif ($action === "assign") {
    // Manager: set the applicator(s), date and stop number for a visit
    require_manager();
    $data = get_json();
    $job = find_job(intval($data["job_id"] ?? 0));

    if ($job["status"] !== "scheduled") {
        send(["error" => "Only scheduled visits can be changed"]);
    }

    $employee_id = optional_int($data["employee_id"] ?? "");
    $helper_id   = optional_int($data["helper_employee_id"] ?? "");
    $route_order = optional_int($data["route_order"] ?? "");
    $date = $data["scheduled_date"] ?? "";

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        send(["error" => "Pick a valid date"]);
    }
    if ($helper_id !== null && $employee_id === null) {
        send(["error" => "Pick the lead applicator before a second applicator"]);
    }
    if ($helper_id !== null && $helper_id === $employee_id) {
        send(["error" => "The second applicator must be a different person"]);
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("
            UPDATE jobs SET employee_id = ?, helper_employee_id = ?, scheduled_date = ?, route_order = NULL
            WHERE job_id = ?
        ");
        $stmt->bind_param("iisi", $employee_id, $helper_id, $date, $job["job_id"]);
        $stmt->execute();

        // Put it on the new route at the stop number asked for (others move down one)
        if ($employee_id !== null) {
            renumber_route($employee_id, $date, $job["job_id"], $route_order);
        }
        // Close the gap on the route it came from
        if ($job["employee_id"] && ($job["employee_id"] != $employee_id || $job["scheduled_date"] !== $date)) {
            renumber_route($job["employee_id"], $job["scheduled_date"]);
        }

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        send(["error" => $e->getMessage()]);
    }

    send(["message" => "Saved"]);

} elseif ($action === "route_count") {
    // Manager: how many stops an applicator already has on a day
    // (not counting the visit being edited), so the next stop number can be suggested
    require_manager();
    $stops = route_job_ids(intval($_GET["employee_id"] ?? 0), $_GET["date"] ?? "", intval($_GET["exclude"] ?? 0));
    $done = 0;
    foreach ($stops as $i => $stop) {
        if ($stop["status"] !== "scheduled" || $stop["start_time"]) $done = $i + 1;
    }
    send(["count" => count($stops), "first_open" => $done + 1]);

} elseif ($action === "backfill_options") {
    // Manager: everything the "Log Past Visit" form needs, in one call
    require_manager();

    $properties = $conn->query("
        SELECT p.property_id, p.address, p.city, c.first_name, c.last_name,
               GROUP_CONCAT(ps.type_id) AS type_ids
        FROM properties p
        JOIN customers c ON c.customer_id = p.customer_id
        LEFT JOIN property_services ps ON ps.property_id = p.property_id AND ps.active = 1
        GROUP BY p.property_id, c.customer_id
        ORDER BY c.last_name, c.first_name, p.address
    ")->fetch_all(MYSQLI_ASSOC);

    send([
        "properties" => $properties,
        "treatment_types" => $conn->query("SELECT type_id, name, default_product_id FROM treatment_types WHERE active = 1 ORDER BY name")->fetch_all(MYSQLI_ASSOC),
        "applicators" => $conn->query("SELECT employee_id, first_name, last_name, certification_number FROM employees WHERE active = 1 AND role = 'applicator' ORDER BY last_name")->fetch_all(MYSQLI_ASSOC),
        "products" => $conn->query("SELECT product_id, name, unit, mix_rate FROM products WHERE active = 1 ORDER BY name")->fetch_all(MYSQLI_ASSOC)
    ]);

} elseif ($action === "backfill") {
    // Manager: save a visit that already happened, all at once.
    // It is saved as completed. It does NOT take product out of current
    // inventory and does NOT auto-reschedule, because it's old history.
    require_manager();
    $data = get_json();

    $property_id = intval($data["property_id"] ?? 0);
    $employee_id = intval($data["employee_id"] ?? 0);
    $helper_id   = optional_int($data["helper_employee_id"] ?? "");
    $date        = $data["date"] ?? "";
    $start       = $data["start"] ?? "";
    $end         = $data["end"] ?? "";
    $temperature = ($data["temperature_f"] ?? "") === "" ? null : floatval($data["temperature_f"]);
    $wind        = ($data["wind_mph"] ?? "") === "" ? null : floatval($data["wind_mph"]);
    $conditions  = trim($data["conditions"] ?? "");
    $notes       = trim($data["notes"] ?? "");
    $services    = $data["services"] ?? [];

    if ($property_id === 0)  send(["error" => "Pick a property"]);
    if ($employee_id === 0)  send(["error" => "Pick the applicator (needed for the record)"]);
    if ($helper_id === $employee_id) send(["error" => "The second applicator must be a different person"]);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) send(["error" => "Pick a valid date"]);
    if ($date > date("Y-m-d")) send(["error" => "Past visits can't be in the future"]);
    if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
        send(["error" => "Start and end times are required"]);
    }
    if ($end <= $start) send(["error" => "End time must be after start time"]);
    if (count($services) === 0) send(["error" => "Check at least one service"]);

    $start_time = "$date $start:00";
    $end_time   = "$date $end:00";
    $warnings = [];

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("
            INSERT INTO jobs (property_id, employee_id, helper_employee_id, scheduled_date, status,
                              start_time, end_time, temperature_f, wind_mph, conditions, notes)
            VALUES (?, ?, ?, ?, 'completed', ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("iiisssddss", $property_id, $employee_id, $helper_id, $date, $start_time, $end_time,
                          $temperature, $wind, $conditions, $notes);
        $stmt->execute();
        $job = [
            "job_id" => $conn->insert_id,
            "property_id" => $property_id,
            "scheduled_date" => $date,
            "wind_mph" => $wind
        ];

        $add_service = $conn->prepare("INSERT INTO job_services (job_id, type_id) VALUES (?, ?)");
        foreach ($services as $service) {
            $type_id = intval($service["type_id"] ?? 0);
            $add_service->bind_param("ii", $job["job_id"], $type_id);
            $add_service->execute();

            $warning = save_service($job, $conn->insert_id, $type_id, $service, false);
            if ($warning) $warnings[] = $warning;
        }

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        send(["error" => $e->getMessage()]);
    }

    send(["message" => "Past visit saved", "job_id" => $job["job_id"], "warnings" => warning_text($warnings)]);

} elseif ($action === "my_route") {
    // The logged-in applicator's visits for one day (as lead or second applicator), in route order
    $date = $_GET["date"] ?? date("Y-m-d");

    $stmt = $conn->prepare("
        SELECT j.job_id, j.route_order, j.status, j.start_time, j.end_time,
               c.first_name, c.last_name, p.address, p.city,
               GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ') AS services
        FROM jobs j
        JOIN properties p ON p.property_id = j.property_id
        JOIN customers c ON c.customer_id = p.customer_id
        LEFT JOIN job_services js ON js.job_id = j.job_id
        LEFT JOIN treatment_types t ON t.type_id = js.type_id
        WHERE (j.employee_id = ? OR j.helper_employee_id = ?) AND j.scheduled_date = ?
        GROUP BY j.job_id, p.property_id, c.customer_id
        ORDER BY j.route_order IS NULL, j.route_order
    ");
    $stmt->bind_param("iis", $me, $me, $date);
    $stmt->execute();
    send($stmt->get_result()->fetch_all(MYSQLI_ASSOC));

} elseif ($action === "get") {
    // Everything the visit page needs for one job
    $job = find_job(intval($_GET["id"] ?? 0));

    $stmt = $conn->prepare("
        SELECT p.*, c.first_name, c.last_name, c.phone
        FROM properties p
        JOIN customers c ON c.customer_id = p.customer_id
        WHERE p.property_id = ?
    ");
    $stmt->bind_param("i", $job["property_id"]);
    $stmt->execute();
    $property = $stmt->get_result()->fetch_assoc();

    $stmt = $conn->prepare("
        SELECT js.job_service_id, js.type_id, js.gallons_applied, js.expected_gallons,
               js.amount_flag, js.notes, t.name, t.default_product_id
        FROM job_services js
        JOIN treatment_types t ON t.type_id = js.type_id
        WHERE js.job_id = ?
        ORDER BY t.name
    ");
    $stmt->bind_param("i", $job["job_id"]);
    $stmt->execute();
    $services = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    // Before the visit is done, show the applicator what this property usually takes
    if ($job["status"] === "scheduled") {
        foreach ($services as $i => $service) {
            [$expected, $flag] = check_service_amount($conn, $job, $service["type_id"], null);
            $services[$i]["expected_gallons"] = $expected;
        }
    }

    $stmt = $conn->prepare("
        SELECT sp.job_service_id, sp.amount_used, pr.name, pr.unit, pr.mix_rate, pr.epa_reg_number
        FROM service_products sp
        JOIN products pr ON pr.product_id = sp.product_id
        JOIN job_services js ON js.job_service_id = sp.job_service_id
        WHERE js.job_id = ?
    ");
    $stmt->bind_param("i", $job["job_id"]);
    $stmt->execute();
    $products_used = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    // Lead and second applicator, with cert numbers for the record
    $applicators = [];
    $stmt = $conn->prepare("SELECT first_name, last_name, certification_number FROM employees WHERE employee_id = ?");
    foreach ([$job["employee_id"], $job["helper_employee_id"]] as $employee_id) {
        if ($employee_id) {
            $stmt->bind_param("i", $employee_id);
            $stmt->execute();
            $applicators[] = $stmt->get_result()->fetch_assoc();
        }
    }

    send([
        "job" => $job,
        "property" => $property,
        "services" => $services,
        "products_used" => $products_used,
        "applicators" => $applicators
    ]);

} elseif ($action === "start") {
    // Record the start time (only the first time Start is pressed)
    $data = get_json();
    $job = find_job(intval($data["job_id"] ?? 0));

    if ($job["status"] !== "scheduled") {
        send(["error" => "This visit is already " . $job["status"]]);
    }

    $stmt = $conn->prepare("UPDATE jobs SET start_time = NOW() WHERE job_id = ? AND start_time IS NULL");
    $stmt->bind_param("i", $job["job_id"]);
    $stmt->execute();

    send(["message" => "Visit started"]);

} elseif ($action === "finish") {
    // Save the whole visit at once: end time, weather, notes, and every
    // service's gallons and products. All or nothing (transaction).
    $data = get_json();
    $job = find_job(intval($data["job_id"] ?? 0));

    if ($job["status"] !== "scheduled") {
        send(["error" => "This visit is already " . $job["status"]]);
    }
    if (!$job["start_time"]) {
        send(["error" => "Press Start Visit before finishing"]);
    }

    // The services that really belong to this job: job_service_id => type_id
    $stmt = $conn->prepare("SELECT job_service_id, type_id FROM job_services WHERE job_id = ?");
    $stmt->bind_param("i", $job["job_id"]);
    $stmt->execute();
    $valid_services = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), "type_id", "job_service_id");

    $warnings = [];
    $conn->begin_transaction();
    try {
        // 1. The visit itself
        $temperature = ($data["temperature_f"] ?? "") === "" ? null : floatval($data["temperature_f"]);
        $wind        = ($data["wind_mph"] ?? "") === "" ? null : floatval($data["wind_mph"]);
        $conditions  = trim($data["conditions"] ?? "");
        $notes       = trim($data["notes"] ?? "");

        $stmt = $conn->prepare("
            UPDATE jobs
            SET status = 'completed', end_time = NOW(),
                temperature_f = ?, wind_mph = ?, conditions = ?, notes = ?
            WHERE job_id = ?
        ");
        $stmt->bind_param("ddssi", $temperature, $wind, $conditions, $notes, $job["job_id"]);
        $stmt->execute();
        $job["wind_mph"] = $wind;

        // 2. Each service: gallons, warning check, products
        foreach ($data["services"] ?? [] as $service) {
            $service_id = intval($service["job_service_id"] ?? 0);
            if (!isset($valid_services[$service_id])) {
                throw new Exception("A service does not belong to this visit");
            }
            $warning = save_service($job, $service_id, $valid_services[$service_id], $service, true);
            if ($warning) $warnings[] = $warning;
        }

        // 3. Next visits
        $scheduled = schedule_next_visits($job);

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        send(["error" => $e->getMessage()]);
    }

    $message = "Visit saved.";
    if ($scheduled > 0) {
        $message .= " Next visit scheduled for $scheduled service(s).";
    }
    send(["message" => $message, "warnings" => warning_text($warnings)]);

} else {
    send(["error" => "Invalid action"]);
}
?>
