<?php
require 'includes/api_bootstrap.php';
global $mysqli;
$mysqli->query("ALTER TABLE productive_properties MODIFY unit_number VARCHAR(255) NULL");
if ($mysqli->error) {
    echo "ERROR: " . $mysqli->error;
} else {
    echo "SUCCESS unit_number";
}
