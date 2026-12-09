<?php
// Deployment check, open it in the browser after uploading
// Shows if PHP has what the app needs and if the database connects

header("Content-Type: application/json");

$report = [
    "php_version" => PHP_VERSION,
    // get_result and fetch_all need mysqlnd
    "get_result_available" => method_exists("mysqli_stmt", "get_result"),
];

// try runs the code and catch shows the error instead of stopping
try {
    require __DIR__ . "/config.local.php";
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    $report["database"] = "connected";
    $report["tables"] = $conn->query("SHOW TABLES")->num_rows; // should be 12
    $report["employees"] = $conn->query("SELECT COUNT(*) AS n FROM employees")->fetch_assoc()["n"];
} catch (Throwable $e) {
    $report["database"] = "FAILED: " . $e->getMessage();
}

echo json_encode($report, JSON_PRETTY_PRINT);
?>
