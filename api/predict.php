<?php
// The learned gallon model from ml/train_model.py and the daily truck load
// The model predicts amounts for new properties on the customer page
// gallons = intercept + sum of coefficient times feature

require_once __DIR__ . "/amounts.php";

// Features for one visit, matches build_features in train_model.py
function build_features($size_basis, $property, $temp, $wind, $lead_id) {
    $acres = $property["lot_acres"] === null ? 0.75 : floatval($property["lot_acres"]);
    $sqft = $property["house_sqft"] === null ? 3500 : intval($property["house_sqft"]);
    $size = size_class($size_basis, ["lot_acres" => $acres, "house_sqft" => $sqft]);

    $f = [];
    if ($size_basis === "lot") {
        $f["acres"] = $acres;
        $f["size_medium"] = $size === "medium" ? 1 : 0;
        $f["size_medium_large"] = $size === "medium_large" ? 1 : 0;
        $f["size_large"] = $size === "large" ? 1 : 0;
        $f["heavy_woods"] = intval($property["heavy_woods"]);
        $f["heavy_landscaping"] = intval($property["heavy_landscaping"]);
        $f["near_water"] = intval($property["near_water"]);
        $f["wind_8_12"] = ($wind >= 8 && $wind < 12) ? 1 : 0;
        $f["wind_12_16"] = ($wind >= 12 && $wind < 16) ? 1 : 0;
    } elseif ($size_basis === "house") {
        $f["house_1000_sqft"] = $sqft / 1000;
        $f["size_medium"] = $size === "medium" ? 1 : 0;
        $f["size_large"] = $size === "large" ? 1 : 0;
        $f["wind_over_12"] = $wind > 12 ? 1 : 0;
    } else {
        $f["house_1000_sqft"] = $sqft / 1000;
    }
    $f["temperature_f"] = $temp;
    $f["crew_" . $lead_id] = 1; // unknown crews add nothing
    return $f;
}

// Apply the model and round up to the half gallon
function model_gallons($model, $features) {
    $gallons = get_value($model, "(intercept)", 0);
    foreach ($features as $name => $value) {
        $gallons += get_value($model, $name, 0) * $value;
    }
    return round_up_half(max(0.5, $gallons));
}

// The saved model for a service, or null when there is none
function load_model($conn, $type_id) {
    // show tables checks the model table was imported
    $result = $conn->query("SHOW TABLES LIKE 'prediction_models'");
    if ($result->num_rows === 0) {
        return null;
    }

    $stmt = $conn->prepare("SELECT feature, coefficient FROM prediction_models WHERE type_id = ?");
    $stmt->bind_param("i", $type_id);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (count($rows) === 0) {
        return null;
    }

    $model = [];
    foreach ($rows as $row) {
        $model[$row["feature"]] = floatval($row["coefficient"]);
    }
    return $model;
}

// Predicted gallons, or null with no model
function model_prediction($conn, $type, $property, $temp, $wind, $lead_id) {
    $model = load_model($conn, $type["type_id"]);
    if ($model === null) {
        return null;
    }
    $features = build_features($type["size_basis"], $property, $temp, $wind, $lead_id);
    return model_gallons($model, $features);
}

// Predicted amounts per visit for a property
// Uses a calm 70 degree day and a typical crew
function predict_property($conn, $property, $type_ids) {
    $results = [];
    if (count($type_ids) === 0) {
        return $results;
    }

    $products = [];
    foreach ($conn->query("SELECT * FROM products")->fetch_all(MYSQLI_ASSOC) as $row) {
        $products[$row["product_id"]] = $row;
    }
    $knockdown = $conn->query("SELECT * FROM products WHERE name LIKE 'Bifen%' AND active = 1 LIMIT 1")->fetch_assoc();
    $get_type = $conn->prepare("SELECT * FROM treatment_types WHERE type_id = ?");

    foreach ($type_ids as $type_id) {
        $get_type->bind_param("i", $type_id);
        $get_type->execute();
        $type = $get_type->get_result()->fetch_assoc();
        if (!$type) {
            continue;
        }

        $gallons = model_prediction($conn, $type, $property, 70, 0, 0);
        if ($gallons === null) {
            continue; // bait services or no model
        }

        // Product amounts for those gallons
        $used = [];
        $product = get_value($products, $type["default_product_id"], null);
        if ($product && $product["mix_rate"] !== null) {
            $used[] = ["name" => $product["name"], "amount" => round($gallons * $product["mix_rate"], 2), "unit" => $product["unit"]];
            if ($type["size_basis"] === "lot" && $knockdown && ($property["heavy_woods"] || $property["near_water"])) {
                $used[] = ["name" => $knockdown["name"], "amount" => round($gallons * $knockdown["mix_rate"], 2), "unit" => $knockdown["unit"]];
            }
        }

        // Recommended range to compare with
        $rec = find_recommended($conn, $type, $property);
        $typical = null;
        if ($rec) {
            $typical = floatval($rec["min_amount"]) . " to " . floatval($rec["max_amount"]) . " gal";
        }

        $results[] = [
            "service" => $type["name"],
            "gallons" => $gallons,
            "products" => $used,
            "typical" => $typical,
        ];
    }
    return $results;
}

// Usual bait amount at a property from its last 3 uses
function usual_amount($conn, $property_id, $product_id) {
    // avg of a subquery averages the last 3 amounts
    $stmt = $conn->prepare("
        SELECT AVG(amount_used) AS usual FROM (
            SELECT sp.amount_used
            FROM service_products sp
            JOIN job_services js ON js.job_service_id = sp.job_service_id
            JOIN jobs j ON j.job_id = js.job_id
            WHERE j.property_id = ? AND sp.product_id = ? AND j.status = 'completed'
            ORDER BY j.scheduled_date DESC
            LIMIT 3
        ) last_three
    ");
    $stmt->bind_param("ii", $property_id, $product_id);
    $stmt->execute();
    $usual = $stmt->get_result()->fetch_assoc()["usual"];
    // ? : gives null if there is no history, otherwise rounds up
    return $usual === null ? null : ceil(floatval($usual));
}

// Add an amount to one product's total
function add_amount($totals, $product_id, $amount) {
    if (!isset($totals[$product_id])) {
        $totals[$product_id] = 0;
    }
    $totals[$product_id] += $amount;
    return $totals;
}

// What a crew should load for the stops left today
// Uses the same expected amounts as the visit form
function truck_load($conn, $employee_id, $date) {
    $stmt = $conn->prepare("
        SELECT j.job_id, j.property_id, j.scheduled_date, j.employee_id, j.wind_mph, j.temperature_f,
            p.heavy_woods, p.near_water
        FROM jobs j JOIN properties p ON p.property_id = j.property_id
        WHERE j.employee_id = ? AND j.scheduled_date = ? AND j.status = 'scheduled'
    ");
    $stmt->bind_param("is", $employee_id, $date);
    $stmt->execute();
    $jobs = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $products = [];
    foreach ($conn->query("SELECT * FROM products")->fetch_all(MYSQLI_ASSOC) as $row) {
        $products[$row["product_id"]] = $row;
    }
    // Bifen is mixed in for wooded or wet properties
    $knockdown = $conn->query("SELECT * FROM products WHERE name LIKE 'Bifen%' AND active = 1 LIMIT 1")->fetch_assoc();

    $get_services = $conn->prepare("
        SELECT js.type_id, t.size_basis, t.default_product_id
        FROM job_services js JOIN treatment_types t ON t.type_id = js.type_id
        WHERE js.job_id = ?
    ");

    $gallons_total = 0;
    $totals = []; // amount for each product
    foreach ($jobs as $job) {
        $get_services->bind_param("i", $job["job_id"]);
        $get_services->execute();
        $services = $get_services->get_result()->fetch_all(MYSQLI_ASSOC);

        foreach ($services as $service) {
            $product = get_value($products, $service["default_product_id"], null);
            if (!$product) {
                continue;
            }

            // Bait goes by what this property usually takes
            if ($product["mix_rate"] === null) {
                $usual = usual_amount($conn, $job["property_id"], $product["product_id"]);
                if ($usual !== null) {
                    $totals = add_amount($totals, $product["product_id"], $usual);
                }
                continue;
            }

            // Sprays go by the expected gallons
            $check = check_service_amount($conn, $job, $service["type_id"], null);
            $gallons = $check["expected"];
            if (!$gallons) {
                continue;
            }
            $gallons_total += $gallons;
            $totals = add_amount($totals, $product["product_id"], $gallons * $product["mix_rate"]);

            $wooded_or_wet = $job["heavy_woods"] || $job["near_water"];
            if ($service["size_basis"] === "lot" && $knockdown && $wooded_or_wet) {
                $totals = add_amount($totals, $knockdown["product_id"], $gallons * $knockdown["mix_rate"]);
            }
        }
    }

    $list = [];
    foreach ($totals as $product_id => $amount) {
        $list[] = [
            "name" => $products[$product_id]["name"],
            "amount" => round($amount, 1),
            "unit" => $products[$product_id]["unit"],
        ];
    }
    return ["stops" => count($jobs), "gallons" => $gallons_total, "products" => $list];
}
?>
