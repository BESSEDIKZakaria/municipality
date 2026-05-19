<?php
require 'includes/api_bootstrap.php';
require 'includes/property_service.php';
global $mysqli;
$res = $mysqli->query('SELECT address_id, address_text FROM addresses LIMIT 3');
while($row = $res->fetch_assoc()) {
    echo $row['address_id'] . ' | RAW ADDR: ' . $row['address_text'] . ' | DEC ADDR: ' . data_decrypt_value($row['address_text']) . PHP_EOL;
}
