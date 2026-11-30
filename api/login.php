<?php
// ============================================================
// Login / logout / who is logged in
//   POST api/login.php?action=login   {email, password}
//   GET  api/login.php?action=me
//   GET  api/login.php?action=logout
// ============================================================

require "config.php";

$action = $_GET["action"] ?? "";

if ($action === "login") {
    $data = get_json();
    $email = trim($data["email"] ?? "");
    $password = $data["password"] ?? "";

    $stmt = $conn->prepare("SELECT * FROM employees WHERE email = ? AND active = 1");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $employee = $stmt->get_result()->fetch_assoc();

    if (!$employee || !password_verify($password, $employee["password_hash"])) {
        send(["error" => "Wrong email or password"]);
    }

    session_regenerate_id(true);
    $_SESSION["employee_id"] = $employee["employee_id"];
    $_SESSION["name"] = $employee["first_name"] . " " . $employee["last_name"];
    $_SESSION["role"] = $employee["role"];

    send(["message" => "Logged in", "role" => $employee["role"]]);

} elseif ($action === "me") {
    require_login();
    send([
        "employee_id" => $_SESSION["employee_id"],
        "name" => $_SESSION["name"],
        "role" => $_SESSION["role"]
    ]);

} elseif ($action === "logout") {
    session_destroy();
    send(["message" => "Logged out"]);

} else {
    send(["error" => "Invalid action"]);
}
?>
