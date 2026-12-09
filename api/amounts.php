<?php
// Spray amount rules used by the app and the data generator
// Expected gallons come from the property's last 3 visits
// A property with no history uses the recommended amount for its size
// Visits too far from the expected amount are flagged

// Round up to the nearest half gallon
function round_up_half($gallons) {
    if ($gallons === null || $gallons === "") {
        return null;
    }
    // times 2, round up, then divide by 2 rounds up to the next half gallon
    return ceil(round($gallons * 2, 6)) / 2;
}

// Size class for a property
// Mosquito goes by lot acres, spider and wasp go by house size
function size_class($size_basis, $property) {
    if ($size_basis === "lot") {
        $acres = $property["lot_acres"];
        if ($acres === null) {
            return "medium";
        }
        if ($acres <= 0.5) {
            return "small";
        }
        if ($acres <= 1.25) {
            return "medium";
        }
        if ($acres < 1.5) {
            return "medium_large";
        }
        return "large";
    }
    if ($size_basis === "house") {
        $sqft = $property["house_sqft"];
        if ($sqft === null) {
            return "medium";
        }
        if ($sqft <= 3750) {
            return "small";
        }
        if ($sqft < 5000) {
            return "medium";
        }
        return "large";
    }
    return "any";
}

// Gallons added or taken off for wind
// Mosquito adds 1.5 at 8 to 12 mph and takes off 1 at 12 to 16 mph
// Spider and wasp add 1.5 over 12 mph
function wind_adjustment($size_basis, $wind) {
    if ($wind === null) {
        return 0;
    }
    if ($size_basis === "lot") {
        if ($wind >= 8 && $wind < 12) {
            return 1.5;
        }
        if ($wind >= 12 && $wind < 16) {
            return -1;
        }
    }
    if ($size_basis === "house" && $wind > 12) {
        return 1.5;
    }
    return 0;
}

// Expected gallons from past visits with each visit's wind taken out
function expected_from_history($size_basis, $history, $wind) {
    // array_slice with -3 keeps the last 3 visits
    $last3 = array_slice($history, -3);
    $total = 0;
    foreach ($last3 as $visit) {
        $gallons = $visit[0];
        $past_wind = $visit[1];
        $total += $gallons - wind_adjustment($size_basis, $past_wind);
    }
    // max keeps it at least half a gallon
    return round_up_half(max(0.5, $total / count($last3) + wind_adjustment($size_basis, $wind)));
}

// Recommended gallons for a property with no history
function recommended_gallons($size_basis, $rec, $property, $wind) {
    $min = floatval($rec["min_amount"]);
    $max = floatval($rec["max_amount"]);
    $gallons = ($min + $max) / 2;

    if ($size_basis === "lot") {
        // Large lots grow with acreage up to the top of the range
        if ($rec["size_class"] === "large" && $property["lot_acres"] !== null) {
            $gallons = min($max, $min + ($property["lot_acres"] - 1.5) * 4 + 2);
        }
        if ($property["heavy_woods"]) {
            $gallons += 4;
        }
        if ($property["heavy_landscaping"]) {
            $gallons *= 1.2;
        }
    }

    return round_up_half($gallons + wind_adjustment($size_basis, $wind));
}

// Compare a logged amount to the expected amount
function amount_flag($actual, $expected, $rec) {
    if ($actual === null || $expected === null || $rec === null) {
        return null;
    }

    if ($rec["warn_gallons"] !== null) {
        $allowed = floatval($rec["warn_gallons"]);
    } else {
        // Never less than 1 gallon since amounts are logged in half gallons
        // allowed is warn_percent of expected but at least 1
        $allowed = max(1.0, $expected * floatval($rec["warn_percent"]) / 100);
    }

    $diff = $actual - $expected;
    // abs ignores whether it was over or under
    if (abs($diff) >= $allowed && $allowed > 0) {
        return $diff > 0 ? "overspray" : "ineffective";
    }
    return "ok";
}

// Database versions used by the app

// Recommended amount row for a service at a property
function find_recommended($conn, $type, $property) {
    $class = size_class($type["size_basis"], $property);
    $stmt = $conn->prepare("SELECT * FROM recommended_amounts WHERE type_id = ? AND size_class = ?");
    $stmt->bind_param("is", $type["type_id"], $class);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

// Expected gallons for one service and the flag for what was logged
function check_service_amount($conn, $job, $type_id, $actual_gallons) {
    $stmt = $conn->prepare("SELECT * FROM treatment_types WHERE type_id = ?");
    $stmt->bind_param("i", $type_id);
    $stmt->execute();
    $type = $stmt->get_result()->fetch_assoc();

    $stmt = $conn->prepare("SELECT * FROM properties WHERE property_id = ?");
    $stmt->bind_param("i", $job["property_id"]);
    $stmt->execute();
    $property = $stmt->get_result()->fetch_assoc();

    $rec = find_recommended($conn, $type, $property);
    if (!$rec) {
        return ["expected" => null, "flag" => null]; // bait services are not judged in gallons
    }

    // This property's last 3 visits
    // limit 3 keeps only the 3 newest visits, <> skips this visit
    $stmt = $conn->prepare("
        SELECT js.gallons_applied, j.wind_mph
        FROM job_services js
        JOIN jobs j ON j.job_id = js.job_id
        WHERE j.property_id = ? AND js.type_id = ? AND j.status = 'completed'
            AND js.gallons_applied IS NOT NULL
            AND j.job_id <> ? AND j.scheduled_date <= ?
        ORDER BY j.scheduled_date DESC, j.job_id DESC
        LIMIT 3
    ");
    $stmt->bind_param("iiis", $job["property_id"], $type_id, $job["job_id"], $job["scheduled_date"]);
    $stmt->execute();
    $history = [];
    // array_reverse flips newest first to oldest first
    foreach (array_reverse($stmt->get_result()->fetch_all(MYSQLI_ASSOC)) as $row) { // oldest first
        $history[] = [floatval($row["gallons_applied"]), $row["wind_mph"] === null ? null : floatval($row["wind_mph"])];
    }

    $wind = $job["wind_mph"] === null ? null : floatval($job["wind_mph"]);
    if (count($history) > 0) {
        $expected = expected_from_history($type["size_basis"], $history, $wind);
    } else {
        // No history, use the recommended amount
        $expected = recommended_gallons($type["size_basis"], $rec, $property, $wind);
    }

    return ["expected" => $expected, "flag" => amount_flag($actual_gallons, $expected, $rec)];
}
?>
