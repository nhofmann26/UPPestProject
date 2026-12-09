<?php
// Customers, manager only
// Actions: list, get, save

require "config.php";
require_once "predict.php";
require_manager();

$action = get_value($_GET, "action");

if ($action === "list") {
    // Search by name, phone, or property address
    $like = "%" . trim(get_value($_GET, "search")) . "%";

    // concat lets the search match the full name
    // exists is true if any property address matches
    $stmt = $conn->prepare("
        SELECT c.*,
            (SELECT COUNT(*) FROM properties p WHERE p.customer_id = c.customer_id) AS property_count
        FROM customers c
        WHERE CONCAT(c.first_name, ' ', c.last_name) LIKE ?
            OR c.phone LIKE ?
            OR EXISTS (SELECT 1 FROM properties p WHERE p.customer_id = c.customer_id AND p.address LIKE ?)
        ORDER BY c.last_name, c.first_name
    ");
    $stmt->bind_param("sss", $like, $like, $like);
    $stmt->execute();
    send($stmt->get_result()->fetch_all(MYSQLI_ASSOC));

} elseif ($action === "get") {
    // One customer with properties, services, and visits
    $id = intval(get_value($_GET, "id", 0));

    $stmt = $conn->prepare("SELECT * FROM customers WHERE customer_id = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $customer = $stmt->get_result()->fetch_assoc();
    if (!$customer) {
        send(["error" => "Customer not found"]);
    }

    $stmt = $conn->prepare("SELECT * FROM properties WHERE customer_id = ? ORDER BY address");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $properties = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    // Services each property is signed up for
    $stmt = $conn->prepare("
        SELECT ps.property_id, ps.type_id, ps.auto_reschedule, t.name
        FROM property_services ps
        JOIN properties p ON p.property_id = ps.property_id
        JOIN treatment_types t ON t.type_id = ps.type_id
        WHERE p.customer_id = ? AND ps.active = 1
        ORDER BY t.name
    ");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $services = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    // Recent and upcoming visits
    // group_concat joins the service names into one text
    // left join keeps visits with no services
    $stmt = $conn->prepare("
        SELECT j.job_id, j.property_id, j.scheduled_date, j.status,
            GROUP_CONCAT(t.name ORDER BY t.name SEPARATOR ', ') AS service_names
        FROM jobs j
        JOIN properties p ON p.property_id = j.property_id
        LEFT JOIN job_services js ON js.job_id = j.job_id
        LEFT JOIN treatment_types t ON t.type_id = js.type_id
        WHERE p.customer_id = ?
        GROUP BY j.job_id
        ORDER BY j.scheduled_date DESC
        LIMIT 30
    ");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $jobs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    // All service types for the checkboxes
    $types = $conn->query("SELECT * FROM treatment_types WHERE active = 1 ORDER BY name")->fetch_all(MYSQLI_ASSOC);

    // Model predictions for each property
    $predictions = [];
    foreach ($properties as $property) {
        $type_ids = [];
        foreach ($services as $service) {
            if ($service["property_id"] == $property["property_id"]) {
                $type_ids[] = intval($service["type_id"]);
            }
        }
        $predictions[$property["property_id"]] = predict_property($conn, $property, $type_ids);
    }

    send([
        "customer" => $customer,
        "properties" => $properties,
        "predictions" => $predictions,
        "services" => $services,
        "jobs" => $jobs,
        "treatment_types" => $types
    ]);

} elseif ($action === "save") {
    // Add a new customer or update one
    $data = get_json();
    $id = intval(get_value($data, "customer_id", 0));
    $first = trim(get_value($data, "first_name"));
    $last = trim(get_value($data, "last_name"));
    $phone = trim(get_value($data, "phone"));
    $email = trim(get_value($data, "email"));
    $notes = trim(get_value($data, "notes"));

    if ($first === "" || $last === "") {
        send(["error" => "First and last name are required"]);
    }

    if ($id > 0) {
        $stmt = $conn->prepare("UPDATE customers SET first_name = ?, last_name = ?, phone = ?, email = ?, notes = ? WHERE customer_id = ?");
        $stmt->bind_param("sssssi", $first, $last, $phone, $email, $notes, $id);
        $stmt->execute();
    } else {
        $stmt = $conn->prepare("INSERT INTO customers (first_name, last_name, phone, email, notes) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("sssss", $first, $last, $phone, $email, $notes);
        $stmt->execute();
        // insert_id is the id of the customer just added
        $id = $conn->insert_id;
    }

    send(["message" => "Customer saved", "customer_id" => $id]);

} else {
    send(["error" => "Invalid action"]);
}
?>
