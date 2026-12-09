<?php
//This page was assited in creation, formatting and filling in holes by the copilot ai in the VScode app

// Jobs, which are visits to a property
// Manager actions: day, unassigned, assign, route_count, backfill_options, backfill
// Applicator actions: my_route, get, start, finish
// Mixed products only send product_id, bait products also send amount_used


require "config.php";
require_once "amounts.php";
require_login();

$action = get_value($_GET, "action");
$me = $_SESSION["employee_id"];
$is_manager = $_SESSION["role"] === "manager";

// Load one job, applicators can only open their own
function find_job($job_id) {
    // global lets a function use variables made outside it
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

// Job ids on an applicator's route for a day in stop order
function route_job_ids($employee_id, $date, $exclude_job_id) {
    global $conn;
    // is null in order by puts stops with no order last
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

// Number a route 1, 2, 3 with no gaps or repeats
// An inserted stop pushes the later stops down one
// Started or finished stops keep their place
function renumber_route($employee_id, $date, $insert_job_id = 0, $position = null) {
    global $conn;
    $stops = route_job_ids($employee_id, $date, $insert_job_id);
    $ids = [];
    foreach ($stops as $stop) {
        $ids[] = $stop["job_id"];
    }

    if ($insert_job_id) {
        $first_open = 0; // stops already started or done
        foreach ($stops as $i => $stop) {
            if ($stop["status"] !== "scheduled" || $stop["start_time"]) {
                $first_open = $i + 1;
            }
        }
        // No position goes on the end, otherwise after the started stops
        if ($position === null) {
            $index = count($ids);
        } else {
            // min keeps the spot from going past the end of the list
            $index = min(count($ids), $position - 1);
            if ($index < $first_open) {
                $index = $first_open;
            }
        }
        // array_splice inserts the visit at index without removing anything
        array_splice($ids, $index, 0, [$insert_job_id]);
    }

    $stmt = $conn->prepare("UPDATE jobs SET route_order = ? WHERE job_id = ?");
    foreach ($ids as $i => $id) {
        $number = $i + 1;
        $stmt->bind_param("ii", $number, $id);
        $stmt->execute();
    }
}

// After a visit, schedule the next one for services with auto reschedule
// Services due the same day share one visit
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

        // Skip if it is already on a future visit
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

        // strtotime turns +N days into a date
        $next_date = date("Y-m-d", strtotime("+" . $service["interval_days"] . " days"));

        // Use a visit already on that day or create one
        // Left unassigned for the manager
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
            // insert_id is the id of the row just added
            $next_job_id = $conn->insert_id;
        }

        $add = $conn->prepare("INSERT INTO job_services (job_id, type_id) VALUES (?, ?)");
        $add->bind_param("ii", $next_job_id, $type_id);
        $add->execute();
        $scheduled++;
    }

    return $scheduled;
}

// Save one service
// Concentrate is worked out here from gallons and mix rate
// use_stock takes product out of inventory
function save_service($job, $job_service_id, $type_id, $service, $use_stock) {
    global $conn;

    $gallons = round_up_half(get_number($service, "gallons_applied"));
    $notes = trim(get_value($service, "notes"));
    $check = check_service_amount($conn, $job, $type_id, $gallons);
    $expected = $check["expected"];
    $flag = $check["flag"];

    $stmt = $conn->prepare("
        UPDATE job_services
        SET gallons_applied = ?, expected_gallons = ?, amount_flag = ?, notes = ?
        WHERE job_service_id = ?
    ");
    $stmt->bind_param("ddssi", $gallons, $expected, $flag, $notes, $job_service_id);
    $stmt->execute();

    // Products
    $get_product = $conn->prepare("SELECT name, mix_rate FROM products WHERE product_id = ? AND active = 1");
    $save_used = $conn->prepare("INSERT INTO service_products (job_service_id, product_id, amount_used) VALUES (?, ?, ?)");
    $take_stock = $conn->prepare("UPDATE products SET quantity_on_hand = quantity_on_hand - ? WHERE product_id = ?");

    foreach (get_value($service, "products", []) as $used) {
        $product_id = intval(get_value($used, "product_id", 0));
        $get_product->bind_param("i", $product_id);
        $get_product->execute();
        $product = $get_product->get_result()->fetch_assoc();
        if (!$product) {
            // throw stops here and jumps to the catch
            throw new Exception("Unknown product");
        }

        if ($product["mix_rate"] !== null) {
            if (!$gallons) {
                throw new Exception("Enter gallons sprayed for every service that uses " . $product["name"]);
            }
            $amount = round($gallons * $product["mix_rate"], 2);
        } else {
            $amount = floatval(get_value($used, "amount_used", 0));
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

// Turn warnings into one message for the page
function warning_text($warnings) {
    $lines = [];
    foreach ($warnings as $w) {
        $label = $w["flag"] === "overspray" ? "OVERSPRAY" : "INEFFECTIVE RISK";
        $lines[] = "$label - {$w['service']}: {$w['gallons']} gal logged, about {$w['expected']} gal expected for this property.";
    }
    // implode joins the lines into one text
    return implode("\n", $lines);
}

// Jobs for the manager screens with customer and services
function list_jobs($where, $types, $params) {
    global $conn;

    // group_concat joins the service names into one text
    // sum of a true or false check counts how many services were flagged
    // left join keeps the visit even if it has no services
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
    $stmt->bind_param($types, ...$params); // ... passes each value in the list separately
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

if ($action === "day") {
    // Every job on one day
    require_manager();
    $date = get_value($_GET, "date", date("Y-m-d"));
    send(list_jobs("j.scheduled_date = ?", "s", [$date]));

} elseif ($action === "unassigned") {
    // Scheduled visits with no applicator yet
    require_manager();
    $status = "scheduled";
    // is null means no applicator yet
    send(list_jobs("j.employee_id IS NULL AND j.status = ?", "s", [$status]));

} elseif ($action === "assign") {
    // Set the applicators, date, and stop number
    require_manager();
    $data = get_json();
    $job = find_job(intval(get_value($data, "job_id", 0)));

    if ($job["status"] !== "scheduled") {
        send(["error" => "Only scheduled visits can be changed"]);
    }

    $employee_id = get_whole_number($data, "employee_id");
    $helper_id = get_whole_number($data, "helper_employee_id");
    $route_order = get_whole_number($data, "route_order");
    $date = get_value($data, "scheduled_date");

    // preg_match checks the date is in YYYY-MM-DD form
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        send(["error" => "Pick a valid date"]);
    }
    if ($helper_id !== null && $employee_id === null) {
        send(["error" => "Pick the lead applicator before a second applicator"]);
    }
    if ($helper_id !== null && $helper_id === $employee_id) {
        send(["error" => "The second applicator must be a different person"]);
    }

    // transaction saves everything together or nothing
    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("
            UPDATE jobs SET employee_id = ?, helper_employee_id = ?, scheduled_date = ?, route_order = NULL
            WHERE job_id = ?
        ");
        $stmt->bind_param("iisi", $employee_id, $helper_id, $date, $job["job_id"]);
        $stmt->execute();

        // Place it on the new route
        if ($employee_id !== null) {
            renumber_route($employee_id, $date, $job["job_id"], $route_order);
        }
        // Close the gap on the old route
        if ($job["employee_id"] && ($job["employee_id"] != $employee_id || $job["scheduled_date"] !== $date)) {
            renumber_route($job["employee_id"], $job["scheduled_date"]);
        }

        // commit saves all of it at once
        $conn->commit();
    } catch (Exception $e) {
        // rollback undoes every save since begin_transaction
        $conn->rollback();
        send(["error" => $e->getMessage()]);
    }

    send(["message" => "Saved"]);

} elseif ($action === "route_count") {
    // How many stops an applicator already has that day
    require_manager();
    $stops = route_job_ids(intval(get_value($_GET, "employee_id", 0)), get_value($_GET, "date"), intval(get_value($_GET, "exclude", 0)));
    $done = 0;
    foreach ($stops as $i => $stop) {
        if ($stop["status"] !== "scheduled" || $stop["start_time"]) {
            $done = $i + 1;
        }
    }
    send(["count" => count($stops), "first_open" => $done + 1]);

} elseif ($action === "backfill_options") {
    // Everything the past visit form needs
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
    // Save a past visit as completed
    // It does not change inventory or schedule new visits
    require_manager();
    $data = get_json();

    $property_id = intval(get_value($data, "property_id", 0));
    $employee_id = intval(get_value($data, "employee_id", 0));
    $helper_id = get_whole_number($data, "helper_employee_id");
    $date = get_value($data, "date");
    $start = get_value($data, "start");
    $end = get_value($data, "end");
    $temperature = get_number($data, "temperature_f");
    $wind = get_number($data, "wind_mph");
    $conditions = trim(get_value($data, "conditions"));
    $notes = trim(get_value($data, "notes"));
    $services = get_value($data, "services", []);

    if ($property_id === 0) {
        send(["error" => "Pick a property"]);
    }
    if ($employee_id === 0) {
        send(["error" => "Pick the applicator (needed for the record)"]);
    }
    if ($helper_id === $employee_id) {
        send(["error" => "The second applicator must be a different person"]);
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        send(["error" => "Pick a valid date"]);
    }
    if ($date > date("Y-m-d")) {
        send(["error" => "Past visits can't be in the future"]);
    }
    // preg_match checks the times are in HH:MM form
    if (!preg_match('/^\d{2}:\d{2}$/', $start) || !preg_match('/^\d{2}:\d{2}$/', $end)) {
        send(["error" => "Start and end times are required"]);
    }
    if ($end <= $start) {
        send(["error" => "End time must be after start time"]);
    }
    if (count($services) === 0) {
        send(["error" => "Check at least one service"]);
    }

    $start_time = "$date $start:00";
    $end_time = "$date $end:00";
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
            "wind_mph" => $wind,
            "temperature_f" => $temperature,
            "employee_id" => $employee_id
        ];

        $add_service = $conn->prepare("INSERT INTO job_services (job_id, type_id) VALUES (?, ?)");
        foreach ($services as $service) {
            $type_id = intval(get_value($service, "type_id", 0));
            $add_service->bind_param("ii", $job["job_id"], $type_id);
            $add_service->execute();

            $warning = save_service($job, $conn->insert_id, $type_id, $service, false);
            if ($warning) {
                $warnings[] = $warning;
            }
        }

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        send(["error" => $e->getMessage()]);
    }

    send(["message" => "Past visit saved", "job_id" => $job["job_id"], "warnings" => warning_text($warnings)]);

} elseif ($action === "my_route") {
    // The applicator's stops for one day in route order
    $date = get_value($_GET, "date", date("Y-m-d"));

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
    // Everything the visit page needs
    $job = find_job(intval(get_value($_GET, "id", 0)));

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

    // Before the visit, add the expected amount and the last visit
    // The form starts filled in from the last visit
    if ($job["status"] === "scheduled") {
        // <> means not equal so this visit is skipped
        $last_service = $conn->prepare("
            SELECT js.job_service_id, js.gallons_applied, j.scheduled_date
            FROM job_services js
            JOIN jobs j ON j.job_id = js.job_id
            WHERE j.property_id = ? AND js.type_id = ? AND j.status = 'completed' AND j.job_id <> ?
            ORDER BY j.scheduled_date DESC, j.job_id DESC
            LIMIT 1
        ");
        $last_products = $conn->prepare("
            SELECT sp.product_id, sp.amount_used, pr.mix_rate
            FROM service_products sp
            JOIN products pr ON pr.product_id = sp.product_id
            WHERE sp.job_service_id = ? AND pr.active = 1
            ORDER BY sp.service_product_id
        ");

        foreach ($services as $i => $service) {
            $check = check_service_amount($conn, $job, $service["type_id"], null);
            $services[$i]["expected_gallons"] = $check["expected"];

            $last_service->bind_param("iii", $job["property_id"], $service["type_id"], $job["job_id"]);
            $last_service->execute();
            $last = $last_service->get_result()->fetch_assoc();
            $services[$i]["last_visit"] = null;

            if ($last) {
                $last_products->bind_param("i", $last["job_service_id"]);
                $last_products->execute();
                $services[$i]["last_visit"] = [
                    "date" => $last["scheduled_date"],
                    "gallons" => $last["gallons_applied"],
                    "products" => $last_products->get_result()->fetch_all(MYSQLI_ASSOC),
                ];
            }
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

    // Applicators with cert numbers for the record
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
    // Record the start time once
    $data = get_json();
    $job = find_job(intval(get_value($data, "job_id", 0)));

    if ($job["status"] !== "scheduled") {
        send(["error" => "This visit is already " . $job["status"]]);
    }

    // now() is the current time, is null so the start is only set once
    $stmt = $conn->prepare("UPDATE jobs SET start_time = NOW() WHERE job_id = ? AND start_time IS NULL");
    $stmt->bind_param("i", $job["job_id"]);
    $stmt->execute();

    send(["message" => "Visit started"]);

} elseif ($action === "finish") {
    // Save the whole visit at once in a transaction
    // Learned and derived from the website https://cheatsheetseries.owasp.org/cheatsheets/Transaction_Authorization_Cheat_Sheet.html
    $data = get_json();
    $job = find_job(intval(get_value($data, "job_id", 0)));

    if ($job["status"] !== "scheduled") {
        send(["error" => "This visit is already " . $job["status"]]);
    }
    if (!$job["start_time"]) {
        send(["error" => "Press Start Visit before finishing"]);
    }

    // Services that belong to this job
    $stmt = $conn->prepare("SELECT job_service_id, type_id FROM job_services WHERE job_id = ?");
    $stmt->bind_param("i", $job["job_id"]);
    $stmt->execute();
    $valid_services = []; // type id for each service on this visit
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $valid_services[$row["job_service_id"]] = $row["type_id"];
    }

    $warnings = [];
    $conn->begin_transaction();
    try {
        // The visit itself
        $temperature = get_number($data, "temperature_f");
        $wind = get_number($data, "wind_mph");
        $conditions = trim(get_value($data, "conditions"));
        $notes = trim(get_value($data, "notes"));

        $stmt = $conn->prepare("
            UPDATE jobs
            SET status = 'completed', end_time = NOW(),
                temperature_f = ?, wind_mph = ?, conditions = ?, notes = ?
            WHERE job_id = ?
        ");
        $stmt->bind_param("ddssi", $temperature, $wind, $conditions, $notes, $job["job_id"]);
        $stmt->execute();
        $job["wind_mph"] = $wind;
        $job["temperature_f"] = $temperature;

        // Each service
        foreach (get_value($data, "services", []) as $service) {
            $service_id = intval(get_value($service, "job_service_id", 0));
            if (!isset($valid_services[$service_id])) {
                throw new Exception("A service does not belong to this visit");
            }
            $warning = save_service($job, $service_id, $valid_services[$service_id], $service, true);
            if ($warning) {
                $warnings[] = $warning;
            }
        }

        // Next visits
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
