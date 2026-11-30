<?php
// ============================================================
// Employees
//   GET api/employees.php?action=applicators   (manager)
// ============================================================

require "config.php";
require_manager();

$action = $_GET["action"] ?? "";

if ($action === "applicators") {
    // Active applicators, for the "assign to" dropdowns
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
