<?php
declare(strict_types=1);

/**
 * One-time migration: encrypt existing plaintext business fields at rest.
 * Run while logged in as ADMIN, then remove this file in production.
 */

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/data_crypto.php';

global $mysqli;

auth_require_roles(['ADMIN']);

/**
 * @return array{table:string,column:string,updated:int}
 */
function encrypt_column_rows(mysqli $mysqli, string $table, string $idCol, string $column): array
{
    $updated = 0;

    $sql = "SELECT {$idCol} AS rid, {$column} AS v
            FROM {$table}
            WHERE {$column} IS NOT NULL
              AND {$column} <> ''
              AND {$column} NOT LIKE 'enc:v1:%'";
    $res = $mysqli->query($sql);
    if (!$res) {
        throw new RuntimeException($mysqli->error ?: "Failed reading {$table}.{$column}");
    }

    $up = $mysqli->prepare("UPDATE {$table} SET {$column} = ? WHERE {$idCol} = ?");
    if (!$up) {
        throw new RuntimeException($mysqli->error ?: "Failed prepare update {$table}.{$column}");
    }

    while ($row = $res->fetch_assoc()) {
        $id = (int) $row['rid'];
        $plain = (string) $row['v'];
        $enc = data_encrypt_value($plain);
        $up->bind_param('si', $enc, $id);
        $up->execute();
        $updated += $up->affected_rows > 0 ? 1 : 0;
    }
    $up->close();
    $res->free();

    return ['table' => $table, 'column' => $column, 'updated' => $updated];
}

/**
 * @return array{table:string,column:string,updated:int}
 */
function migrate_inventory_encryption(mysqli $mysqli): array
{
    $updated = 0;

    $hasCol = false;
    $res = $mysqli->query("SHOW COLUMNS FROM properties LIKE 'inventory_number_bidx'");
    if ($res instanceof mysqli_result) {
        $hasCol = $res->num_rows > 0;
        $res->free();
    }
    if (!$hasCol) {
        $mysqli->query("ALTER TABLE properties ADD COLUMN inventory_number_bidx CHAR(64) NULL AFTER inventory_number");
    }

    $hasOldUnique = false;
    $idxRes = $mysqli->query("SHOW INDEX FROM properties WHERE Key_name = 'uq_property_inventory'");
    if ($idxRes instanceof mysqli_result) {
        $hasOldUnique = $idxRes->num_rows > 0;
        $idxRes->free();
    }
    if ($hasOldUnique) {
        $mysqli->query("ALTER TABLE properties DROP INDEX uq_property_inventory");
    }
    $hasNewUnique = false;
    $idxRes2 = $mysqli->query("SHOW INDEX FROM properties WHERE Key_name = 'uq_property_inventory_bidx'");
    if ($idxRes2 instanceof mysqli_result) {
        $hasNewUnique = $idxRes2->num_rows > 0;
        $idxRes2->free();
    }
    if (!$hasNewUnique) {
        $mysqli->query("ALTER TABLE properties ADD UNIQUE KEY uq_property_inventory_bidx (inventory_number_bidx)");
    }

    $sel = $mysqli->query("SELECT property_id, inventory_number, inventory_number_bidx FROM properties");
    if (!$sel) {
        throw new RuntimeException($mysqli->error ?: 'Failed reading properties inventory');
    }
    $up = $mysqli->prepare("UPDATE properties SET inventory_number = ?, inventory_number_bidx = ? WHERE property_id = ?");
    if (!$up) {
        throw new RuntimeException($mysqli->error ?: 'Failed preparing properties inventory update');
    }
    while ($row = $sel->fetch_assoc()) {
        $id = (int) $row['property_id'];
        $raw = $row['inventory_number'] !== null ? (string) $row['inventory_number'] : null;
        $dec = data_decrypt_value($raw);
        $bidx = data_blind_index($dec);
        $enc = $dec === null ? null : data_encrypt_value($dec);
        $needsUpdate = (($raw !== null && !str_starts_with($raw, 'enc:v1:')) || ((string) ($row['inventory_number_bidx'] ?? '') !== (string) ($bidx ?? '')));
        if (!$needsUpdate) {
            continue;
        }
        $up->bind_param('ssi', $enc, $bidx, $id);
        $up->execute();
        $updated += $up->affected_rows > 0 ? 1 : 0;
    }
    $up->close();
    $sel->free();

    return ['table' => 'properties', 'column' => 'inventory_number', 'updated' => $updated];
}

try {
    $mysqli->begin_transaction();

    $report = [];
    $report[] = migrate_inventory_encryption($mysqli);
    $report[] = encrypt_column_rows($mysqli, 'addresses', 'address_id', 'address_text');
    $report[] = encrypt_column_rows($mysqli, 'addresses', 'address_id', 'location_note');
    $report[] = encrypt_column_rows($mysqli, 'non_productive_properties', 'property_id', 'boundaries');
    $report[] = encrypt_column_rows($mysqli, 'non_productive_properties', 'property_id', 'coordinates_text');
    $report[] = encrypt_column_rows($mysqli, 'non_productive_properties', 'property_id', 'components');
    $report[] = encrypt_column_rows($mysqli, 'productive_properties', 'property_id', 'unit_number');
    $report[] = encrypt_column_rows($mysqli, 'in_progress_projects', 'property_id', 'status_text');
    $report[] = encrypt_column_rows($mysqli, 'ownership_documents', 'ownership_document_id', 'deed_type');
    $report[] = encrypt_column_rows($mysqli, 'ownership_documents', 'ownership_document_id', 'deed_number');
    $report[] = encrypt_column_rows($mysqli, 'ownership_documents', 'ownership_document_id', 'notes');
    $report[] = encrypt_column_rows($mysqli, 'project_payments', 'project_payment_id', 'note');

    $mysqli->commit();

    api_json_success([
        'message' => 'تم تشفير البيانات القديمة بنجاح.',
        'data' => [
            'report' => $report,
            'warning' => 'احذف الملف encrypt_existing_data.php بعد الانتهاء.',
        ],
    ]);
} catch (Throwable $e) {
    try {
        $mysqli->rollback();
    } catch (Throwable $_) {
    }
    api_log('encrypt_existing_data', $e->getMessage());
    api_json_error('Failed to encrypt existing data.', 500, 'فشل تشفير البيانات القديمة.', $e->getMessage());
}
