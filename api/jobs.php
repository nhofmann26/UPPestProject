<?php
// ============================================================
// Jobs (visits)
//   GET  api/jobs.php?action=day&date=2026-12-01          (manager)
//   GET  api/jobs.php?action=unassigned                   (manager)
//   POST api/jobs.php?action=assign  {job_id, employee_id, scheduled_date, route_order}  (manager)
//   GET  api/jobs.php?action=backfill_options             (manager)
//   POST api/jobs.php?action=backfill  {property_id, employee_id, date, start, end, weather...,
//                                       services: [{type_id, notes, products: [...]}]}  (manager)
//   GET  api/jobs.php?action=my_route&date=2026-12-01
//   GET  api/jobs.php?action=get&id=8
//   POST api/jobs.php?action=start   {job_id}
//   POST api/jobs.php?action=finish  {job_id, temperature_f, wind_mph, conditions, notes,
//                                     services: [{job_service_id, notes,
//                                                 products: [{product_id, gallons_applied | amount_used}]}]}
// ============================================================

require "config.php";
require_login();

$action = $_GET["action"] ?? "";
$me = $_SESSION["employee_id"];
$is_manager = $_SESSION["role"] === "manager";


// Load one job. Stops if it doesn't exist, or if an applicator tries
// to open a job that isn't assigned to them.
function find_job($job_id) {
    global $conn, $me, $is_manager;

    $stmt = $conn->prepare("SELECT * FROM jobs WHERE job_id = ?");
    $stmt->bind_param("i", $job_id);
    $stmt->execute();
    $job = $stmt->get_result()->fetch_assoc();

    if (!$job) {
        send(["error" => "Job not found"]);
    }
    if (!$is_manager && $job["employee_id"] != $me) {
        send(["error" => "This job is not assigned to you"]);
    }
    return $job;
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


// Save the products used for one service on a visit.
// Mixed products: concentrate = gallons x mix rate, calculated here (not trusted from the page).
// As-is products (bait, aerosol): the amount is saved and gallons stay empty.
// $use_stock = true takes the amount out of inventory (not for old visits being backfilled).
// Throws an Exception on bad input, so the caller's transaction rolls back.
function save_products($job_service_id, $products, $use_stock) {
    global $conn;

    $get_product = $conn->prepare("SELECT mix_rate FROM products WHERE product_id = ? AND active = 1");
    $save_used   = $conn->prepare("INSERT INTO service_products (job_service_id, product_id, gallons_applied, amount_used) VALUES (?, ?, ?, ?)");
    $take_stock  = $conn->prepare("UPDATE products SET quantity_on_hand = quantity_on_hand - ? WHERE product_id = ?");

    foreach ($products as $used) {
        $product_id = intval($used["product_id"] ?? 0);
        $get_product->bind_param("i", $product_id);
        $get_product->execute();
        $product = $get_product->get_result()->fetch_assoc();
        if (!$product) {
            throw new Exception("Unknown product");
        }

        if ($product["mix_rate"] !== null) {
            $gallons = floatval($used["gallons_applied"] ?? 0);
            $amount = round($gallons * $product["mix_rate"], 2);
        } else {
            $gallons = null;
            $amount = floatval($used["amount_used"] ?? 0);
        }
        if ($amount <= 0) {
            throw new Exception("Every product needs an amount greater than 0");
        }

        $save_used->bind_param("iidd", $job_service_id, $product_id, $gallons, $amount);
        $save_used->execute();

        if ($use_stock) {
            $take_stock->bind_param("di", $amount, $product_id);
            $take_stock->execute();
        }
    }
}


// List of jobs for the manager screens, with customer, address, applicator and services.
// $where is the SQL condition, $types and $params are for bind_param.
function list_jobs($where, $types, $params) {
    global $conn;

    $stmt = $conn->prepare("
        SELECT j.job_id, j.scheduled_date, j.route_order, j.status, j.employee_id,
               j.start_time, j.end_time,
               c.first_name, c.last_name, p.address, p.city,
               e.first_name AS emp_first, e.last_name AS emp_last,
               GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ') AS services
        FROM jobs j
        JOIN properties p ON p.property_id = j.property_id
        JOIN customers c ON c.customer_id = p.customer_id
        LEFT JOIN employees e ON e.employee_id = j.employee_id
        LEFT JOIN job_services js ON js.job_id = j.job_id
        LEFT JOIN treatment_types t ON t.type_id = js.type_id
        WHERE $where
        GROUP BY j.job_id, p.property_id, c.customer_id, e.employee_id
        ORDER BY j.scheduled_date, e.last_name, j.route_order IS NULL, j.route_order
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
    // Manager: set the applicator, date and stop number for a visit
    require_manager();
    $data = get_json();
    $job = find_job(intval($data["job_id"] ?? 0));

    if ($job["status"] !== "scheduled") {
        send(["error" => "Only scheduled visits can be changed"]);
    }

    $employee_id = ($data["employee_id"] ?? "") === "" ? null : intval($data["employee_id"]);
    $route_order = ($data["route_order"] ?? "") === "" ? null : intval($data["route_order"]);
    $date = $data["scheduled_date"] ?? "";

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        send(["error" => "Pick a valid date"]);
    }

    $stmt = $conn->prepare("UPDATE jobs SET employee_id = ?, scheduled_date = ?, route_order = ? WHERE job_id = ?");
    $stmt->bind_param("isii", $employee_id, $date, $route_order, $job["job_id"]);
    $stmt->execute();

    send(["message" => "Saved"]);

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
        "treatment_types" => $conn->query("SELECT type_id, name FROM treatment_types WHERE active = 1 ORDER BY name")->fetch_all(MYSQLI_ASSOC),
        "applicators" => $conn->query("SELECT employee_id, first_name, last_name, certification_number FROM employees WHERE active = 1 ORDER BY last_name")->fetch_all(MYSQLI_ASSOC),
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
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) send(["error" => "Pick a valid date"]);
    if ($date > date("Y-m-d")) send(["error" => "Past visits can't be in the future"]);
    if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
        send(["error" => "Start and end times are required"]);
    }
    if ($end <= $start) send(["error" => "End time must be after start time"]);
    if (count($services) === 0) send(["error" => "Check at least one service"]);

    $start_time = "$date $start:00";
    $end_time   = "$date $end:00";

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("
            INSERT INTO jobs (property_id, employee_id, scheduled_date, status, start_time, end_time,
                              temperature_f, wind_mph, conditions, notes)
            VALUES (?, ?, ?, 'completed', ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("iisssddss", $property_id, $employee_id, $date, $start_time, $end_time,
                          $temperature, $wind, $conditions, $notes);
        $stmt->execute();
        $job_id = $conn->insert_id;

        $add_service = $conn->prepare("INSERT INTO job_services (job_id, type_id, notes) VALUES (?, ?, ?)");
        foreach ($services as $service) {
            $type_id = intval($service["type_id"] ?? 0);
            $service_notes = trim($service["notes"] ?? "");
            $add_service->bind_param("iis", $job_id, $type_id, $service_notes);
            $add_service->execute();

            save_products($conn->insert_id, $service["products"] ?? [], false);
        }

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        send(["error" => $e->getMessage()]);
    }

    send(["message" => "Past visit saved", "job_id" => $job_id]);

} elseif ($action === "my_route") {
    // The logged-in applicator's visits for one day, in route order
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
        WHERE j.employee_id = ? AND j.scheduled_date = ?
        GROUP BY j.job_id, p.property_id, c.customer_id
        ORDER BY j.route_order IS NULL, j.route_order
    ");
    $stmt->bind_param("is", $me, $date);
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
        SELECT js.job_service_id, js.type_id, js.notes, t.name
        FROM job_services js
        JOIN treatment_types t ON t.type_id = js.type_id
        WHERE js.job_id = ?
        ORDER BY t.name
    ");
    $stmt->bind_param("i", $job["job_id"]);
    $stmt->execute();
    $services = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $stmt = $conn->prepare("
        SELECT sp.job_service_id, sp.gallons_applied, sp.amount_used, pr.name, pr.unit
        FROM service_products sp
        JOIN products pr ON pr.product_id = sp.product_id
        JOIN job_services js ON js.job_service_id = sp.job_service_id
        WHERE js.job_id = ?
    ");
    $stmt->bind_param("i", $job["job_id"]);
    $stmt->execute();
    $products_used = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $applicator = null;
    if ($job["employee_id"]) {
        $stmt = $conn->prepare("SELECT first_name, last_name, certification_number FROM employees WHERE employee_id = ?");
        $stmt->bind_param("i", $job["employee_id"]);
        $stmt->execute();
        $applicator = $stmt->get_result()->fetch_assoc();
    }

    send([
        "job" => $job,
        "property" => $property,
        "services" => $services,
        "products_used" => $products_used,
        "applicator" => $applicator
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
    // product used for every service. All or nothing (transaction).
    $data = get_json();
    $job = find_job(intval($data["job_id"] ?? 0));

    if ($job["status"] !== "scheduled") {
        send(["error" => "This visit is already " . $job["status"]]);
    }
    if (!$job["start_time"]) {
        send(["error" => "Press Start Visit before finishing"]);
    }

    // The services that really belong to this job
    $stmt = $conn->prepare("SELECT job_service_id FROM job_services WHERE job_id = ?");
    $stmt->bind_param("i", $job["job_id"]);
    $stmt->execute();
    $valid_services = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), "job_service_id");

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

        // 2. Each service and the products used for it
        $save_note = $conn->prepare("UPDATE job_services SET notes = ? WHERE job_service_id = ?");

        foreach ($data["services"] ?? [] as $service) {
            $service_id = intval($service["job_service_id"] ?? 0);
            if (!in_array($service_id, $valid_services)) {
                throw new Exception("A service does not belong to this visit");
            }

            $service_notes = trim($service["notes"] ?? "");
            $save_note->bind_param("si", $service_notes, $service_id);
            $save_note->execute();

            save_products($service_id, $service["products"] ?? [], true);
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
    send(["message" => $message]);

} else {
    send(["error" => "Invalid action"]);
}
?>
