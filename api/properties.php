<?php
// ============================================================
// Properties (manager only)
//   POST api/properties.php?action=save
//        {property_id (blank = new), customer_id, address, city, state, zip,
//         lot_acres, house_sqft, heavy_woods, heavy_landscaping, near_water,
//         notes, services: [{type_id, auto_reschedule}]}
//   POST api/properties.php?action=schedule  {property_id, scheduled_date, type_ids: [1, 2]}
// ============================================================

require "config.php";
require_manager();

$action = $_GET["action"] ?? "";

if ($action === "save") {
    // Add or update a property and the services it is signed up for
    $data = get_json();
    $id          = intval($data["property_id"] ?? 0);
    $customer_id = intval($data["customer_id"] ?? 0);
    $address     = trim($data["address"] ?? "");
    $city        = trim($data["city"] ?? "");
    $state       = strtoupper(trim($data["state"] ?? "WI"));
    $zip         = trim($data["zip"] ?? "");
    $acres       = ($data["lot_acres"] ?? "") === "" ? null : floatval($data["lot_acres"]);
    $house_sqft  = ($data["house_sqft"] ?? "") === "" ? null : intval($data["house_sqft"]);
    $woods       = empty($data["heavy_woods"]) ? 0 : 1;
    $landscaping = empty($data["heavy_landscaping"]) ? 0 : 1;
    $water       = empty($data["near_water"]) ? 0 : 1;
    $notes       = trim($data["notes"] ?? "");

    if ($address === "" || $city === "" || $zip === "") {
        send(["error" => "Address, city and zip are required"]);
    }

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

        // Services: turn them all off, then turn on the ones that are checked.
        // Rows are kept (not deleted) so past sign-ups aren't lost.
        $stmt = $conn->prepare("UPDATE property_services SET active = 0 WHERE property_id = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();

        $stmt = $conn->prepare("
            INSERT INTO property_services (property_id, type_id, auto_reschedule, active)
            VALUES (?, ?, ?, 1)
            ON DUPLICATE KEY UPDATE auto_reschedule = VALUES(auto_reschedule), active = 1
        ");
        foreach ($data["services"] ?? [] as $service) {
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
    // Create a visit by hand (e.g. a new customer's first visit).
    // It starts unassigned, so it shows on the dashboard to be assigned.
    $data = get_json();
    $property_id = intval($data["property_id"] ?? 0);
    $date = $data["scheduled_date"] ?? "";
    $type_ids = $data["type_ids"] ?? [];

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

} else {
    send(["error" => "Invalid action"]);
}
?>
