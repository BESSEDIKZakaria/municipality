<?php
require 'includes/api_bootstrap.php';
global $mysqli;
$mysqli->query("ALTER TABLE properties MODIFY inventory_number VARCHAR(255) NULL");
if ($mysqli->error) {
    echo "ERROR: " . $mysqli->error;
} else {
    echo "SUCCESS";
}
