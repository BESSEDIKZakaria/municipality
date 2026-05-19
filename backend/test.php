<?php
require 'includes/api_bootstrap.php';
require 'includes/property_service.php';
global $mysqli;
$res = $mysqli->query('SELECT property_id, module, inventory_number FROM properties LIMIT 5');
while($row = $res->fetch_assoc()) {
    echo $row['property_id'] . ' | ' . $row['module'] . ' | RAW: ' . $row['inventory_number'] . ' | DEC: ' . data_decrypt_value($row['inventory_number']) . PHP_EOL;
}