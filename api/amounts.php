<?php
// ============================================================
// Spray amount rules - shared by the app (jobs.php) and the data generator.
//
// Expected gallons for a service at a property:
//   1. If the property has history for that service, the average of its
//      last 3 logged visits (what this property normally takes), with each
//      visit's wind adjustment taken out and today's wind adjustment added.
//   2. Otherwise, the recommended amount for its size, adjusted for
//      woods, landscaping and wind.
// A visit is flagged when it is too far from the expected amount:
//   overspray   = too much
//   ineffective = too little (risk the treatment doesn't work)
// ============================================================

// Gallons are always logged rounded UP to the nearest half gallon (3.2 -> 3.5)
function round_up_half($gallons) {
    if ($gallons === null || $gallons === "") return null;
    return ceil(round($gallons * 2, 6)) / 2;
}

// Which size row of recommended_amounts applies to this property
//   lot basis (mosquito):     <= 0.5 ac small, <= 1.25 medium, < 1.5 medium-large, else large
//   house basis (spider/wasp): <= 3750 sq ft small, < 5000 medium, else large
function size_class($size_basis, $property) {
    if ($size_basis === "lot") {
        $acres = $property["lot_acres"];
        if ($acres === null) return "medium";
        if ($acres <= 0.5)  return "small";
        if ($acres <= 1.25) return "medium";
        if ($acres < 1.5)   return "medium_large";
        return "large";
    }
    if ($size_basis === "house") {
        $sqft = $property["house_sqft"];
        if ($sqft === null) return "medium";
        if ($sqft <= 3750) return "small";
        if ($sqft < 5000)  return "medium";
        return "large";
    }
    return "any";
}

// Extra (or fewer) gallons because of wind
//   mosquito: 8-12 mph +1.5 (drift), 12-16 mph -1 (can't reach high trees)
//   spider / wasp: over 12 mph +1.5
function wind_adjustment($size_basis, $wind) {
    if ($wind === null) return 0;
    if ($size_basis === "lot") {
        if ($wind >= 8 && $wind < 12)  return 1.5;
        if ($wind >= 12 && $wind < 16) return -1;
    }
    if ($size_basis === "house" && $wind > 12) return 1.5;
    return 0;
}

// Expected gallons from a property's past visits: [[gallons, wind], ...] oldest first
function expected_from_history($size_basis, $history, $wind) {
    $last3 = array_slice($history, -3);
    $total = 0;
    foreach ($last3 as [$gallons, $past_wind]) {
        $total += $gallons - wind_adjustment($size_basis, $past_wind);
    }
    return round_up_half(max(0.5, $total / count($last3) + wind_adjustment($size_basis, $wind)));
}

// Recommended gallons for a property with no history.
// $rec = the recommended_amounts row, $wind = mph (or null)
function recommended_gallons($size_basis, $rec, $property, $wind) {
    $min = floatval($rec["min_amount"]);
    $max = floatval($rec["max_amount"]);
    $gallons = ($min + $max) / 2;

    if ($size_basis === "lot") {
        // Large lots keep growing with acreage, up to the top of the range
        if ($rec["size_class"] === "large" && $property["lot_acres"] !== null) {
            $gallons = min($max, $min + ($property["lot_acres"] - 1.5) * 4 + 2);
        }
        if ($property["heavy_woods"])       $gallons += 4;      // up to +6
        if ($property["heavy_landscaping"]) $gallons *= 1.2;    // +20%
    }

    return round_up_half($gallons + wind_adjustment($size_basis, $wind));
}

// Compare a logged amount to the expected amount.
// Returns "ok", "overspray", "ineffective", or null if it can't be judged.
function amount_flag($actual, $expected, $rec) {
    if ($actual === null || $expected === null || $rec === null) return null;

    if ($rec["warn_gallons"] !== null) {
        $allowed = floatval($rec["warn_gallons"]);
    } else {
        // Percent rule, but never less than 1 gallon: amounts are logged in
        // half gallons, so one rounding step on a 1-gallon job isn't a problem
        $allowed = max(1.0, $expected * floatval($rec["warn_percent"]) / 100);
    }

    $diff = $actual - $expected;
    if (abs($diff) >= $allowed && $allowed > 0) {
        return $diff > 0 ? "overspray" : "ineffective";
    }
    return "ok";
}


// ---------- Database versions, used by the app ----------

// Load the recommended_amounts row for a service at a property (or null)
function find_recommended($conn, $type, $property) {
    $class = size_class($type["size_basis"], $property);
    $stmt = $conn->prepare("SELECT * FROM recommended_amounts WHERE type_id = ? AND size_class = ?");
    $stmt->bind_param("is", $type["type_id"], $class);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc();
}

// Expected gallons for one service on one visit, and the flag for what was logged.
// $job must include property_id, job_id, scheduled_date and wind_mph.
// Returns [expected_gallons, flag]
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
        return [null, null];   // bait-only services (mice) aren't judged in gallons
    }

    // 1. This property's own history: last 3 logged visits before this one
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
    foreach (array_reverse($stmt->get_result()->fetch_all(MYSQLI_ASSOC)) as $row) {   // oldest first
        $history[] = [floatval($row["gallons_applied"]), $row["wind_mph"] === null ? null : floatval($row["wind_mph"])];
    }

    $wind = $job["wind_mph"] === null ? null : floatval($job["wind_mph"]);
    if (count($history) > 0) {
        $expected = expected_from_history($type["size_basis"], $history, $wind);
    } else {
        // 2. No history: recommended amount for its size
        $expected = recommended_gallons($type["size_basis"], $rec, $property, $wind);
    }

    return [$expected, amount_flag($actual_gallons, $expected, $rec)];
}
?>
