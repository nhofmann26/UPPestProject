<?php
// ============================================================
// Shared setup - every API file starts with: require "config.php";
// Database login details live in config.local.php (not in git).
// ============================================================

header("Content-Type: application/json");
session_start();

// Fox Valley time, so start/end times on records are correct
date_default_timezone_set("America/Chicago");

// Any unexpected PHP error is sent back as JSON instead of an HTML page
set_exception_handler(function ($e) {
    http_response_code(500);
    echo json_encode(["error" => "Server error: " . $e->getMessage()]);
    exit;
});

require __DIR__ . "/config.local.php";

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
$conn->set_charset("utf8mb4");
$conn->query("SET time_zone = '" . date("P") . "'");   // MySQL uses the same time zone as PHP


// ---------- Helper functions ----------

// Send data back to the page as JSON and stop
function send($data) {
    echo json_encode($data);
    exit;
}

// Read the JSON a page sent with api(url, data)
function get_json() {
    $data = json_decode(file_get_contents("php://input"), true);
    return $data ?? [];
}

// Stop unless someone is logged in
function require_login() {
    if (!isset($_SESSION["employee_id"])) {
        send(["error" => "Not logged in"]);
    }
}

// Stop unless a manager is logged in
function require_manager() {
    require_login();
    if ($_SESSION["role"] !== "manager") {
        send(["error" => "Managers only"]);
    }
}
?>
