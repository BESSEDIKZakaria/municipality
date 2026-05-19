<?php
require 'includes/api_bootstrap.php';
require 'includes/property_service.php';
global $mysqli;
$res = $mysqli->query('SELECT property_id, module, inventory_number, designation_text, address_text FROM properties LIMIT 5');
while($row = $res->fetch_assoc()) {
    echo $row['property_id'] . ' | ' . data_decrypt_value($row['inventory_number']) . ' | ADDR: ' . data_decrypt_value($row['address_text']) . PHP_EOL;
}
