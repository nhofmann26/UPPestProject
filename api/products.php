<?php
// ============================================================
// Products (chemicals)
//   GET api/products.php?action=list
// ============================================================

require "config.php";
require_login();

$action = $_GET["action"] ?? "list";

if ($action === "list") {
    $result = $conn->query("
        SELECT product_id, name, unit, mix_rate, quantity_on_hand, reorder_level
        FROM products
        WHERE active = 1
        ORDER BY name
    ");
    send($result->fetch_all(MYSQLI_ASSOC));

} else {
    send(["error" => "Invalid action"]);
}
?>
