<?php
declare(strict_types=1);

/**
 * Database connection bootstrap (municipal_assets).
 * Initializes:
 * - $mongo: Unified MongoDB Connection object
 * - $mysqli: Reusable MySQL connection (optional fallback/migration helper)
 */

error_reporting(E_ALL);
ini_set('display_errors', '0'); // never output HTML warnings to the API response

require_once __DIR__ . '/includes/mongodb_client.php';

// 1. Initialize MongoDB Connection (Primary)
try {
    $mongo = new MongoDBConnection();
} catch (Throwable $e) {
    error_log('[municipal_assets] MongoDB client failed to initialize: ' . $e->getMessage());
    throw new RuntimeException('MongoDB connection failed.', 0, $e);
}

// 2. Initialize MySQL Connection (Optional - mainly for migration from MySQL to MongoDB)
$mysqli = null;
$DB_HOST = 'localhost';
$DB_USER = 'root';
$DB_PASS = '';
$DB_NAME = 'municipal_assets';

try {
    if (class_exists('mysqli')) {
        // Disable strict reporting temporarily so we can handle connection failure gracefully
        $driver = new mysqli_driver();
        $old_report = $driver->report_mode;
        $driver->report_mode = MYSQLI_REPORT_OFF;
        
        $mysqli = @new mysqli($DB_HOST, $DB_USER, $DB_PASS, $DB_NAME);
        if ($mysqli->connect_errno) {
            $mysqli = null;
        } else {
            $mysqli->set_charset('utf8mb4');
        }
        
        $driver->report_mode = $old_report;
    }
} catch (Throwable $e) {
    $mysqli = null;
    error_log('[municipal_assets] Optional MySQL connection skipped: ' . $e->getMessage());
}
