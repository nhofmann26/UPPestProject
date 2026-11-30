<?php
// ============================================================
// Products (chemicals) and inventory
//   GET  api/products.php?action=list       active products (anyone logged in, for dropdowns)
//   GET  api/products.php?action=all        every product, with stock (manager)
//   POST api/products.php?action=save       {product_id (blank = new), name, epa_reg_number, unit,
//                                            mix_rate, quantity_on_hand (new only), reorder_level, active}  (manager)
//   POST api/products.php?action=restock    {product_id, amount}  (manager)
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

} elseif ($action === "all") {
    require_manager();
    $result = $conn->query("SELECT * FROM products ORDER BY active DESC, name");
    send($result->fetch_all(MYSQLI_ASSOC));

} elseif ($action === "save") {
    require_manager();
    $data = get_json();

    $id        = intval($data["product_id"] ?? 0);
    $name      = trim($data["name"] ?? "");
    $epa       = trim($data["epa_reg_number"] ?? "");
    $unit      = trim($data["unit"] ?? "");
    $mix_rate  = ($data["mix_rate"] ?? "") === "" ? null : floatval($data["mix_rate"]);
    $on_hand   = floatval($data["quantity_on_hand"] ?? 0);
    $reorder   = floatval($data["reorder_level"] ?? 0);
    $active    = empty($data["active"]) ? 0 : 1;

    if ($name === "" || $unit === "") {
        send(["error" => "Name and unit are required"]);
    }
    if ($mix_rate !== null && $mix_rate <= 0) {
        send(["error" => "Mix rate must be greater than 0, or blank for products used as-is"]);
    }

    if ($id > 0) {
        // Stock is not edited here - use Receive Stock, so changes are deliberate
        $stmt = $conn->prepare("
            UPDATE products
            SET name = ?, epa_reg_number = ?, unit = ?, mix_rate = ?, reorder_level = ?, active = ?
            WHERE product_id = ?
        ");
        $stmt->bind_param("sssddii", $name, $epa, $unit, $mix_rate, $reorder, $active, $id);
        $stmt->execute();
    } else {
        $stmt = $conn->prepare("
            INSERT INTO products (name, epa_reg_number, unit, mix_rate, quantity_on_hand, reorder_level, active)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("sssdddi", $name, $epa, $unit, $mix_rate, $on_hand, $reorder, $active);
        $stmt->execute();
        $id = $conn->insert_id;
    }

    send(["message" => "Product saved", "product_id" => $id]);

} elseif ($action === "restock") {
    require_manager();
    $data = get_json();
    $id = intval($data["product_id"] ?? 0);
    $amount = floatval($data["amount"] ?? 0);

    if ($amount <= 0) {
        send(["error" => "Enter an amount greater than 0"]);
    }

    $stmt = $conn->prepare("UPDATE products SET quantity_on_hand = quantity_on_hand + ? WHERE product_id = ?");
    $stmt->bind_param("di", $amount, $id);
    $stmt->execute();

    send(["message" => "Stock added"]);

} else {
    send(["error" => "Invalid action"]);
}
?>
