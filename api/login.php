<?php
// Login, logout, and who is logged in
// Actions: login, me, logout

require "config.php";

$action = get_value($_GET, "action");

if ($action === "login") {
    $data = get_json();
    $email = trim(get_value($data, "email"));
    $password = get_value($data, "password");

    // prepare with ? keeps typed input out of the SQL
    $stmt = $conn->prepare("SELECT * FROM employees WHERE email = ? AND active = 1");
    // bind_param fills each ? in order, s is text i is number d is decimal
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $employee = $stmt->get_result()->fetch_assoc();

    // password_verify checks the typed password against the saved bcrypt hash
    if (!$employee || !password_verify($password, $employee["password_hash"])) {
        send(["error" => "Wrong email or password"]);
    }

    // session_regenerate_id gives a new session id after login so an old one cant be reused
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
    // session_destroy clears the login
    session_destroy();
    send(["message" => "Logged out"]);

} else {
    send(["error" => "Invalid action"]);
}
?>
