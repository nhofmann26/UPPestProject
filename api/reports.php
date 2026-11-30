<?php
// ============================================================
// Reports (manager only). Only completed visits are counted.
//   GET api/reports.php?action=summary&from=2026-01-01&to=2026-12-31
//   GET api/reports.php?action=export&from=2026-01-01&to=2026-12-31   (downloads a CSV)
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

// Run a query that uses the date range twice or more: pass how many times
// "j.scheduled_date BETWEEN ? AND ?" appears in it.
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


if ($action === "summary") {

    // Headline numbers
    $totals = run_report("
        SELECT COUNT(*) AS visits,
               COALESCE(SUM(TIMESTAMPDIFF(MINUTE, j.start_time, j.end_time)), 0) AS minutes,
               (SELECT COALESCE(SUM(sp.gallons_applied), 0)
                FROM service_products sp
                JOIN job_services js ON js.job_service_id = sp.job_service_id
                JOIN jobs j ON j.job_id = js.job_id
                WHERE j.status = 'completed' AND j.scheduled_date BETWEEN ? AND ?) AS gallons
        FROM jobs j
        WHERE j.status = 'completed' AND j.scheduled_date BETWEEN ? AND ?
    ", 2)[0];

    // Gallons of spray per week (week starts Monday)
    $weekly = run_report("
        SELECT DATE_SUB(j.scheduled_date, INTERVAL WEEKDAY(j.scheduled_date) DAY) AS week_start,
               SUM(sp.gallons_applied) AS gallons
        FROM service_products sp
        JOIN job_services js ON js.job_service_id = sp.job_service_id
        JOIN jobs j ON j.job_id = js.job_id
        WHERE j.status = 'completed' AND j.scheduled_date BETWEEN ? AND ?
          AND sp.gallons_applied IS NOT NULL
        GROUP BY week_start
        ORDER BY week_start
    ");

    // Product used
    $by_product = run_report("
        SELECT pr.name, pr.unit, pr.epa_reg_number,
               COUNT(*) AS times_used,
               SUM(sp.gallons_applied) AS gallons,
               SUM(sp.amount_used) AS amount
        FROM service_products sp
        JOIN products pr ON pr.product_id = sp.product_id
        JOIN job_services js ON js.job_service_id = sp.job_service_id
        JOIN jobs j ON j.job_id = js.job_id
        WHERE j.status = 'completed' AND j.scheduled_date BETWEEN ? AND ?
        GROUP BY pr.product_id, pr.name, pr.unit, pr.epa_reg_number
        ORDER BY pr.name
    ");

    // Per applicator
    $by_applicator = run_report("
        SELECT e.first_name, e.last_name,
               COUNT(*) AS visits,
               ROUND(AVG(TIMESTAMPDIFF(MINUTE, j.start_time, j.end_time))) AS avg_minutes,
               (SELECT COALESCE(SUM(sp.gallons_applied), 0)
                FROM service_products sp
                JOIN job_services js ON js.job_service_id = sp.job_service_id
                JOIN jobs j2 ON j2.job_id = js.job_id
                WHERE j2.employee_id = e.employee_id AND j2.status = 'completed'
                  AND j2.scheduled_date BETWEEN ? AND ?) AS gallons
        FROM jobs j
        JOIN employees e ON e.employee_id = j.employee_id
        WHERE j.status = 'completed' AND j.scheduled_date BETWEEN ? AND ?
        GROUP BY e.employee_id, e.first_name, e.last_name
        ORDER BY e.last_name
    ", 2);

    // Per service type. gal_per_1000_sqft = gallons sprayed per 1,000 sq ft of lot,
    // averaged over visits - the starting point for gallon predictions.
    $by_service = run_report("
        SELECT t.name,
               COUNT(*) AS times_done,
               SUM(s.gallons) AS gallons,
               ROUND(AVG(s.gallons / p.lot_size_sqft * 1000), 3) AS gal_per_1000_sqft
        FROM (
            SELECT js.job_service_id, js.type_id, j.property_id,
                   SUM(sp.gallons_applied) AS gallons
            FROM job_services js
            JOIN jobs j ON j.job_id = js.job_id
            LEFT JOIN service_products sp ON sp.job_service_id = js.job_service_id
            WHERE j.status = 'completed' AND j.scheduled_date BETWEEN ? AND ?
            GROUP BY js.job_service_id, js.type_id, j.property_id
        ) s
        JOIN treatment_types t ON t.type_id = s.type_id
        JOIN properties p ON p.property_id = s.property_id
        GROUP BY t.type_id, t.name
        ORDER BY t.name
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
               CONCAT(c.first_name, ' ', c.last_name) AS customer,
               p.address, p.city, p.state, p.zip, p.lot_size_sqft,
               t.name AS service,
               pr.name AS product, pr.epa_reg_number,
               sp.gallons_applied, sp.amount_used, pr.unit,
               j.temperature_f, j.wind_mph, j.conditions, j.notes
        FROM jobs j
        JOIN properties p ON p.property_id = j.property_id
        JOIN customers c ON c.customer_id = p.customer_id
        LEFT JOIN employees e ON e.employee_id = j.employee_id
        JOIN job_services js ON js.job_id = j.job_id
        JOIN treatment_types t ON t.type_id = js.type_id
        LEFT JOIN service_products sp ON sp.job_service_id = js.job_service_id
        LEFT JOIN products pr ON pr.product_id = sp.product_id
        WHERE j.status = 'completed' AND j.scheduled_date BETWEEN ? AND ?
        ORDER BY j.scheduled_date, j.start_time, t.name
    ");

    // Replace the JSON header from config.php with a file download
    header("Content-Type: text/csv");
    header("Content-Disposition: attachment; filename=\"applications_{$from}_to_{$to}.csv\"");

    $out = fopen("php://output", "w");
    fputcsv($out, [
        "Date", "Start", "End", "Applicator", "Cert #", "Customer",
        "Address", "City", "State", "Zip", "Lot sq ft", "Service",
        "Product", "EPA Reg. No.", "Gallons sprayed", "Amount used", "Unit",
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
