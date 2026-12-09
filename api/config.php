<?php
// Shared setup used by every API file
// The database login is kept in config.local.php, which is not in git

header("Content-Type: application/json");
// session_start keeps who is logged in between pages
session_start();

// Fox Valley time so record times are correct
date_default_timezone_set("America/Chicago");

// Send unexpected errors back as JSON
function send_server_error($e) {
    // http_response_code sets the error status like 400 or 500
    http_response_code(500);
    echo json_encode(["error" => "Server error: " . $e->getMessage()]);
    exit;
}
// set_exception_handler runs send_server_error for any error nobody caught
set_exception_handler("send_server_error");

require __DIR__ . "/config.local.php";

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
$conn->set_charset("utf8mb4");
$conn->query("SET time_zone = '" . date("P") . "'"); // MySQL uses the same time zone

// Helper functions

// Send JSON back to the page and stop
function send($data) {
    echo json_encode($data);
    exit;
}

// Read the JSON sent by the page
function get_json() {
    // php://input is the raw JSON body sent by fetch
    $data = json_decode(file_get_contents("php://input"), true);
    if ($data === null) {
        return [];
    }
    return $data;
}

// Get one value from the page data, or the default when it is missing
function get_value($data, $key, $default = "") {
    if (isset($data[$key])) {
        return $data[$key];
    }
    return $default;
}

// Get a number from the page data, or null when the box was left empty
function get_number($data, $key) {
    if (!isset($data[$key]) || $data[$key] === "") {
        return null;
    }
    return floatval($data[$key]);
}

// Same as get_number but for whole numbers like ids
function get_whole_number($data, $key) {
    if (!isset($data[$key]) || $data[$key] === "") {
        return null;
    }
    return intval($data[$key]);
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
