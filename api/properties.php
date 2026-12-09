<?php
// Properties, manager only
// Actions: save, schedule, predict

require "config.php";
require_once "predict.php";
require_manager();

$action = get_value($_GET, "action");

if ($action === "save") {
    // Add or update a property and its services
    $data = get_json();
    $id = intval(get_value($data, "property_id", 0));
    $customer_id = intval(get_value($data, "customer_id", 0));
    $address = trim(get_value($data, "address"));
    $city = trim(get_value($data, "city"));
    $state = strtoupper(trim(get_value($data, "state", "WI")));
    $zip = trim(get_value($data, "zip"));
    $acres = get_number($data, "lot_acres");
    $house_sqft = get_whole_number($data, "house_sqft");
    $woods = empty($data["heavy_woods"]) ? 0 : 1;
    $landscaping = empty($data["heavy_landscaping"]) ? 0 : 1;
    $water = empty($data["near_water"]) ? 0 : 1;
    $notes = trim(get_value($data, "notes"));

    if ($address === "" || $city === "" || $zip === "") {
        send(["error" => "Address, city and zip are required"]);
    }

    // transaction saves everything together or nothing
    $conn->begin_transaction();
    try {
        if ($id > 0) {
            $stmt = $conn->prepare("
                UPDATE properties
                SET address = ?, city = ?, state = ?, zip = ?, lot_acres = ?, house_sqft = ?,
                    heavy_woods = ?, heavy_landscaping = ?, near_water = ?, notes = ?
                WHERE property_id = ?
            ");
            $stmt->bind_param("ssssdiiiisi", $address, $city, $state, $zip, $acres, $house_sqft,
                              $woods, $landscaping, $water, $notes, $id);
            $stmt->execute();
        } else {
            $stmt = $conn->prepare("
                INSERT INTO properties (customer_id, address, city, state, zip, lot_acres, house_sqft,
                                        heavy_woods, heavy_landscaping, near_water, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->bind_param("issssdiiiis", $customer_id, $address, $city, $state, $zip, $acres, $house_sqft,
                              $woods, $landscaping, $water, $notes);
            $stmt->execute();
            $id = $conn->insert_id;
        }

        // Turn all services off, then turn the checked ones back on
        // Rows are kept so past sign ups are not lost
        $stmt = $conn->prepare("UPDATE property_services SET active = 0 WHERE property_id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();

        // on duplicate key update turns it back on if the row already exists
        $stmt = $conn->prepare("
            INSERT INTO property_services (property_id, type_id, auto_reschedule, active)
            VALUES (?, ?, ?, 1)
            ON DUPLICATE KEY UPDATE auto_reschedule = VALUES(auto_reschedule), active = 1
        ");
        foreach (get_value($data, "services", []) as $service) {
            $type_id = intval($service["type_id"]);
            $auto = empty($service["auto_reschedule"]) ? 0 : 1;
            $stmt->bind_param("iii", $id, $type_id, $auto);
            $stmt->execute();
        }

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        send(["error" => $e->getMessage()]);
    }

    send(["message" => "Property saved", "property_id" => $id]);

} elseif ($action === "schedule") {
    // Create a visit by hand, like a first visit
    // It starts unassigned so the manager assigns it
    $data = get_json();
    $property_id = intval(get_value($data, "property_id", 0));
    $date = get_value($data, "scheduled_date");
    $type_ids = get_value($data, "type_ids", []);

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        send(["error" => "Pick a valid date"]);
    }
    if (count($type_ids) === 0) {
        send(["error" => "Pick at least one service"]);
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("INSERT INTO jobs (property_id, scheduled_date) VALUES (?, ?)");
        $stmt->bind_param("is", $property_id, $date);
        $stmt->execute();
        $job_id = $conn->insert_id;

        $stmt = $conn->prepare("INSERT INTO job_services (job_id, type_id) VALUES (?, ?)");
        foreach ($type_ids as $type_id) {
            $type_id = intval($type_id);
            $stmt->bind_param("ii", $job_id, $type_id);
            $stmt->execute();
        }

        $conn->commit();
    } catch (Exception $e) {
        $conn->rollback();
        send(["error" => $e->getMessage()]);
    }

    send(["message" => "Visit scheduled. Assign an applicator on the Dashboard.", "job_id" => $job_id]);

} elseif ($action === "predict") {
    $data = get_json();
    $property = [
        "lot_acres" => get_number($data, "lot_acres"),
        "house_sqft" => get_whole_number($data, "house_sqft"),
        "heavy_woods" => empty($data["heavy_woods"]) ? 0 : 1,
        "heavy_landscaping" => empty($data["heavy_landscaping"]) ? 0 : 1,
        "near_water" => empty($data["near_water"]) ? 0 : 1,
    ];
    $type_ids = [];
    foreach (get_value($data, "type_ids", []) as $type_id) {
        $type_ids[] = intval($type_id);
    }
    send(["predictions" => predict_property($conn, $property, $type_ids)]);

} else {
    send(["error" => "Invalid action"]);
}
?>
