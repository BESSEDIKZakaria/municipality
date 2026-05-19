<?php
require 'includes/api_bootstrap.php';
global $mysqli;
$queries = [
    "ALTER TABLE ownership_documents MODIFY deed_type VARCHAR(255) NULL",
    "ALTER TABLE ownership_documents MODIFY deed_number VARCHAR(255) NULL",
    "ALTER TABLE in_progress_projects MODIFY status_text VARCHAR(255) NULL",
    "ALTER TABLE properties MODIFY module_serial INT", // Just checking
];
foreach ($queries as $q) {
    $mysqli->query($q);
}
echo "SUCCESS others";
