<?php
// Employees, manager only
// Actions: applicators

require "config.php";
require_manager();

$action = get_value($_GET, "action");

if ($action === "applicators") {
    // Active applicators for the assign dropdowns
    $result = $conn->query("
        SELECT employee_id, first_name, last_name
        FROM employees
        WHERE role = 'applicator' AND active = 1
        ORDER BY last_name, first_name
    ");
    send($result->fetch_all(MYSQLI_ASSOC));

} else {
    send(["error" => "Invalid action"]);
}
?>
