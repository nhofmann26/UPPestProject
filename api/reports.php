<?php
// ============================================================
// Reports (manager only). Only completed visits are counted.
//   GET api/reports.php?action=summary&from=2026-01-01&to=2026-12-31
//   GET api/reports.php?action=export&from=2026-01-01&to=2026-12-31   (downloads a CSV)
//
// Spray gallons come from job_services (one tank per service), so a tank
// mix like Bifen + Demand is only counted once.
// ============================================================

require "config.php";
require_manager();

$action = $_GET["action"] ?? "";

// Date range, defaulting to this year so far
$from = $_GET["from"] ?? date("Y-01-01");
$to   = $_GET["to"]   ?? date("Y-m-d");
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
    send(["error" => "Invalid date range"]);
}

// Run a report query. $ranges = how many times "BETWEEN ? AND ?" (the date range) appears in it.
function run_report($sql, $ranges = 1) {
    global $conn, $from, $to;
    $types = str_repeat("ss", $ranges);
    $params = [];
    for ($i = 0; $i < $ranges; $i++) {
        $params[] = $from;
        $params[] = $to;
    }
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

// Completed visits in the range (used inside several queries)
$completed = "j.status = 'completed' AND j.scheduled_date BETWEEN ? AND ?";


if ($action === "summary") {

    // Headline numbers
    $totals = run_report("
        SELECT COUNT(*) AS visits,
               COALESCE(SUM(TIMESTAMPDIFF(MINUTE, j.start_time, j.end_time)), 0) AS minutes,
               (SELECT COALESCE(SUM(js.gallons_applied), 0)
                FROM job_services js JOIN jobs j ON j.job_id = js.job_id
                WHERE $completed) AS gallons,
               (SELECT COUNT(*)
                FROM job_services js JOIN jobs j ON j.job_id = js.job_id
                WHERE $completed AND js.amount_flag IN ('overspray', 'ineffective')) AS warnings
        FROM jobs j
        WHERE $completed
    ", 3)[0];

    // Gallons of spray per week (week starts Monday)
    $weekly = run_report("
        SELECT DATE_SUB(j.scheduled_date, INTERVAL WEEKDAY(j.scheduled_date) DAY) AS week_start,
               SUM(js.gallons_applied) AS gallons
        FROM job_services js
        JOIN jobs j ON j.job_id = js.job_id
        WHERE $completed AND js.gallons_applied IS NOT NULL
        GROUP BY week_start
        ORDER BY week_start
    ");

    // Product used
    $by_product = run_report("
        SELECT pr.name, pr.unit, pr.epa_reg_number,
               COUNT(*) AS times_used,
               SUM(sp.amount_used) AS amount
        FROM service_products sp
        JOIN products pr ON pr.product_id = sp.product_id
        JOIN job_services js ON js.job_service_id = sp.job_service_id
        JOIN jobs j ON j.job_id = js.job_id
        WHERE $completed
        GROUP BY pr.product_id, pr.name, pr.unit, pr.epa_reg_number
        ORDER BY pr.name
    ");

    // Per applicator. A visit counts for both people when two worked together.
    $by_applicator = run_report("
        SELECT e.first_name, e.last_name,
               COUNT(DISTINCT j.job_id) AS visits,
               SUM(j.helper_employee_id IS NOT NULL) AS team_visits,
               ROUND(AVG(TIMESTAMPDIFF(MINUTE, j.start_time, j.end_time))) AS avg_minutes,
               COALESCE(SUM(sv.gallons), 0) AS gallons,
               COALESCE(SUM(sv.overspray), 0) AS overspray,
               COALESCE(SUM(sv.ineffective), 0) AS ineffective
        FROM jobs j
        JOIN employees e ON e.employee_id IN (j.employee_id, j.helper_employee_id)
        LEFT JOIN (
            SELECT job_id,
                   SUM(gallons_applied) AS gallons,
                   SUM(amount_flag = 'overspray') AS overspray,
                   SUM(amount_flag = 'ineffective') AS ineffective
            FROM job_services
            GROUP BY job_id
        ) sv ON sv.job_id = j.job_id
        WHERE $completed
        GROUP BY e.employee_id, e.first_name, e.last_name
        ORDER BY e.last_name
    ");

    // Per service type: average spray, and spray per acre of lot (mosquito)
    // or per 1,000 sq ft of house (spider, wasp) - the basis for predictions.
    $by_service = run_report("
        SELECT t.name, t.size_basis,
               COUNT(*) AS times_done,
               SUM(js.gallons_applied) AS gallons,
               ROUND(AVG(js.gallons_applied), 1) AS avg_gallons,
               ROUND(AVG(js.gallons_applied / p.lot_acres), 1) AS gal_per_acre,
               ROUND(AVG(js.gallons_applied / p.house_sqft * 1000), 2) AS gal_per_1000_house,
               SUM(js.amount_flag IN ('overspray', 'ineffective')) AS warnings
        FROM job_services js
        JOIN jobs j ON j.job_id = js.job_id
        JOIN treatment_types t ON t.type_id = js.type_id
        JOIN properties p ON p.property_id = j.property_id
        WHERE $completed
        GROUP BY t.type_id, t.name, t.size_basis
        ORDER BY t.name
    ");

    // Most recent visits that were flagged
    $flagged = run_report("
        SELECT j.job_id, j.scheduled_date, t.name AS service,
               js.gallons_applied, js.expected_gallons, js.amount_flag,
               CONCAT(c.first_name, ' ', c.last_name) AS customer, p.address,
               CONCAT(e.first_name, ' ', e.last_name) AS applicator
        FROM job_services js
        JOIN jobs j ON j.job_id = js.job_id
        JOIN treatment_types t ON t.type_id = js.type_id
        JOIN properties p ON p.property_id = j.property_id
        JOIN customers c ON c.customer_id = p.customer_id
        LEFT JOIN employees e ON e.employee_id = j.employee_id
        WHERE $completed AND js.amount_flag IN ('overspray', 'ineffective')
        ORDER BY j.scheduled_date DESC
        LIMIT 50
    ");

    // Low stock right now (not tied to the date range)
    $low_stock = $conn->query("
        SELECT name, unit, quantity_on_hand, reorder_level
        FROM products
        WHERE active = 1 AND quantity_on_hand <= reorder_level
        ORDER BY name
    ")->fetch_all(MYSQLI_ASSOC);

    send([
        "from" => $from,
        "to" => $to,
        "totals" => $totals,
        "weekly" => $weekly,
        "by_product" => $by_product,
        "by_applicator" => $by_applicator,
        "by_service" => $by_service,
        "flagged" => $flagged,
        "low_stock" => $low_stock
    ]);

} elseif ($action === "export") {
    // Every product application in the range, one row each, as a CSV file
    // that opens in Excel. Services with no product still get a row.
    $rows = run_report("
        SELECT j.scheduled_date AS date,
               TIME_FORMAT(j.start_time, '%H:%i') AS start_time,
               TIME_FORMAT(j.end_time, '%H:%i') AS end_time,
               CONCAT(e.first_name, ' ', e.last_name) AS applicator,
               e.certification_number AS cert_number,
               CONCAT(h.first_name, ' ', h.last_name) AS second_applicator,
               h.certification_number AS second_cert_number,
               CONCAT(c.first_name, ' ', c.last_name) AS customer,
               p.address, p.city, p.state, p.zip, p.lot_acres, p.house_sqft,
               p.heavy_woods, p.heavy_landscaping, p.near_water,
               t.name AS service,
               js.gallons_applied, js.expected_gallons, js.amount_flag,
               pr.name AS product, pr.epa_reg_number, sp.amount_used, pr.unit,
               j.temperature_f, j.wind_mph, j.conditions, j.notes
        FROM jobs j
        JOIN properties p ON p.property_id = j.property_id
        JOIN customers c ON c.customer_id = p.customer_id
        LEFT JOIN employees e ON e.employee_id = j.employee_id
        LEFT JOIN employees h ON h.employee_id = j.helper_employee_id
        JOIN job_services js ON js.job_id = j.job_id
        JOIN treatment_types t ON t.type_id = js.type_id
        LEFT JOIN service_products sp ON sp.job_service_id = js.job_service_id
        LEFT JOIN products pr ON pr.product_id = sp.product_id
        WHERE $completed
        ORDER BY j.scheduled_date, j.start_time, t.name
    ");

    // Replace the JSON header from config.php with a file download
    header("Content-Type: text/csv");
    header("Content-Disposition: attachment; filename=\"applications_{$from}_to_{$to}.csv\"");

    $out = fopen("php://output", "w");
    fputcsv($out, [
        "Date", "Start", "End", "Applicator", "Cert #", "Second applicator", "Second cert #",
        "Customer", "Address", "City", "State", "Zip", "Lot acres", "House sq ft",
        "Heavy woods", "Heavy landscaping", "Water nearby",
        "Service", "Gallons sprayed", "Expected gallons", "Amount flag",
        "Product", "EPA Reg. No.", "Amount used", "Unit",
        "Temp F", "Wind mph", "Conditions", "Notes"
    ]);
    foreach ($rows as $row) {
        fputcsv($out, array_values($row));
    }
    fclose($out);
    exit;

} else {
    send(["error" => "Invalid action"]);
}
?>
