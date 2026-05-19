<?php
declare(strict_types=1);

/**
 * MongoDB drop-in replacement service for properties CRUD (municipal_assets).
 * Manages properties document collection with nested/embedded structures:
 * - Address
 * - Non-productive properties
 * - Productive properties
 * - In-progress projects
 * - Project payments
 * - Attachments
 */
require_once __DIR__ . '/data_crypto.php';

function property_service_normalize_inventory(mixed $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $s = trim((string) $raw);
    if ($s === '') {
        return null;
    }
    if (mb_strlen($s) > 50) {
        throw new InvalidArgumentException('رقم الجرد يجب ألا يتجاوز 50 حرفاً.');
    }

    return $s;
}

function property_service_require_designation_id(object $mongo, int $designationId): void
{
    if ($designationId <= 0) {
        throw new InvalidArgumentException('designationId is required.');
    }
    $ok = $mongo->findOne('property_designations', ['designation_id' => $designationId]);
    if (!$ok) {
        throw new InvalidArgumentException('Invalid designation_id.');
    }
}

function property_service_require_usage_id(object $mongo, int $usageId): void
{
    if ($usageId <= 0) {
        throw new InvalidArgumentException('usageId is required for productive properties.');
    }
    $ok = $mongo->findOne('property_usages', ['usage_id' => $usageId]);
    if (!$ok) {
        throw new InvalidArgumentException('Invalid usage_id.');
    }
}

/**
 * Validates optional FK chain: street ⊂ neighborhood ⊂ district.
 *
 * @return array{district_id:?int, neighborhood_id:?int, street_id:?int}
 */
function property_service_resolve_address_fks(object $mongo, ?int $districtId, ?int $neighborhoodId, ?int $streetId): array
{
    $d = $districtId !== null && $districtId > 0 ? $districtId : null;
    $n = $neighborhoodId !== null && $neighborhoodId > 0 ? $neighborhoodId : null;
    $s = $streetId !== null && $streetId > 0 ? $streetId : null;

    if ($s !== null) {
        $street = $mongo->findOne('streets', ['street_id' => $s]);
        if (!$street) {
            throw new InvalidArgumentException('Invalid street_id.');
        }
        $nFromStreet = (int) $street['neighborhood_id'];
        if ($n !== null && $n !== $nFromStreet) {
            throw new InvalidArgumentException('street_id does not match neighborhood_id.');
        }
        $n = $nFromStreet;
    }

    if ($n !== null) {
        $neighborhood = $mongo->findOne('neighborhoods', ['neighborhood_id' => $n]);
        if (!$neighborhood) {
            throw new InvalidArgumentException('Invalid neighborhood_id.');
        }
        $dFromNeighborhood = (int) $neighborhood['district_id'];
        if ($d !== null && $d !== $dFromNeighborhood) {
            throw new InvalidArgumentException('neighborhood_id does not match district_id.');
        }
        $d = $dFromNeighborhood;
    }

    if ($d !== null) {
        $district = $mongo->findOne('districts', ['district_id' => $d]);
        if (!$district) {
            throw new InvalidArgumentException('Invalid district_id.');
        }
    }

    return ['district_id' => $d, 'neighborhood_id' => $n, 'street_id' => $s];
}

/**
 * @return array<int, array{fiscal_year:int, amount:float, payment_date:?string, note:?string}>
 */
function property_service_normalize_payments_input(array $input): array
{
    if (!empty($input['payments']) && is_array($input['payments'])) {
        $out = [];
        foreach ($input['payments'] as $p) {
            if (!is_array($p)) {
                continue;
            }
            $fy = (int) ($p['fiscal_year'] ?? 0);
            if ($fy <= 0 || $fy > 32767) {
                continue;
            }
            $amt = (float) ($p['amount'] ?? 0);
            $pd = isset($p['payment_date']) && $p['payment_date'] !== '' ? (string) $p['payment_date'] : null;
            $note = isset($p['note']) ? trim((string) $p['note']) : null;
            if ($note === '') {
                $note = null;
            }
            $out[] = [
                'fiscal_year' => $fy,
                'amount' => $amt,
                'payment_date' => $pd,
                'note' => $note,
            ];
        }

        return $out;
    }

    $y = (int) date('Y');
    $prev = $y - 1;
    $a = isset($input['prevTransfers']) && $input['prevTransfers'] !== '' ? (float) $input['prevTransfers'] : 0.0;
    $b = isset($input['currTransfers']) && $input['currTransfers'] !== '' ? (float) $input['currTransfers'] : 0.0;

    return [
        ['fiscal_year' => $prev, 'amount' => $a, 'payment_date' => null, 'note' => null],
        ['fiscal_year' => $y, 'amount' => $b, 'payment_date' => null, 'note' => null],
    ];
}

/**
 * @return list<array<string, mixed>>
 */
function property_service_fetch_all(object $mongo): array
{
    $year = (int) date('Y');
    $prevYear = $year - 1;

    // Load lookups in memory for extremely fast mapping
    $designationsRaw = $mongo->find('property_designations');
    $usagesRaw = $mongo->find('property_usages');
    $districtsRaw = $mongo->find('districts');
    $neighborhoodsRaw = $mongo->find('neighborhoods');
    $streetsRaw = $mongo->find('streets');

    $designations = [];
    foreach ($designationsRaw as $d) {
        $designations[(int) $d['designation_id']] = $d;
    }
    $usages = [];
    foreach ($usagesRaw as $u) {
        $usages[(int) $u['usage_id']] = $u;
    }
    $districts = [];
    foreach ($districtsRaw as $d) {
        $districts[(int) $d['district_id']] = $d;
    }
    $neighborhoods = [];
    foreach ($neighborhoodsRaw as $n) {
        $neighborhoods[(int) $n['neighborhood_id']] = $n;
    }
    $streets = [];
    foreach ($streetsRaw as $s) {
        $streets[(int) $s['street_id']] = $s;
    }

    // Sort by module ascending, module_serial ascending
    $properties = $mongo->find('properties', [], ['module' => 1, 'module_serial' => 1]);

    $rows = [];
    foreach ($properties as $p) {
        $pid = (int) $p['property_id'];
        
        // Decrypt property fields
        $invNum = data_decrypt_value($p['inventory_number'] ?? null);
        $desigId = (int) ($p['designation_id'] ?? 0);
        $propType = isset($designations[$desigId]) ? $designations[$desigId]['name_ar'] : null;

        // Address info
        $addr = $p['address'] ?? [];
        $addrId = (int) ($addr['address_id'] ?? $pid);
        $districtId = (int) ($addr['district_id'] ?? 0);
        $neighborhoodId = (int) ($addr['neighborhood_id'] ?? 0);
        $streetId = (int) ($addr['street_id'] ?? 0);
        
        $districtName = isset($districts[$districtId]) ? $districts[$districtId]['name_ar'] : null;
        $neighborhoodName = isset($neighborhoods[$neighborhoodId]) ? $neighborhoods[$neighborhoodId]['name_ar'] : null;
        $streetName = isset($streets[$streetId]) ? $streets[$streetId]['name_ar'] : null;
        
        $addressText = data_decrypt_value($addr['address_text'] ?? null);
        $locationNote = data_decrypt_value($addr['location_note'] ?? null);

        // Non-productive details
        $np = $p['non_productive'] ?? [];
        $boundaries = data_decrypt_value($np['boundaries'] ?? null);
        $coordinates = data_decrypt_value($np['coordinates'] ?? null);
        $area = isset($np['area_m2']) ? (float) $np['area_m2'] : null;
        $components = data_decrypt_value($np['components'] ?? null);
        $constructionYear = isset($np['construction_year']) ? (int) $np['construction_year'] : null;

        // Productive details
        $prod = $p['productive'] ?? [];
        $unitNumber = data_decrypt_value($prod['unit_number'] ?? null);
        $buildDate = $prod['build_date'] ?? null;
        $usageId = (int) ($prod['usage_id'] ?? 0);
        $usageText = isset($usages[$usageId]) ? $usages[$usageId]['name_ar'] : null;

        // In-progress details
        $ip = $p['in_progress'] ?? [];
        $statusText = data_decrypt_value($ip['status_text'] ?? null);
        $deed = $ip['ownership_document'] ?? [];
        $deedType = data_decrypt_value($deed['deed_type'] ?? null);
        $deedNumber = data_decrypt_value($deed['deed_number'] ?? null);
        $deedDate = $deed['deed_date'] ?? null;
        $deedNotes = data_decrypt_value($deed['notes'] ?? null);
        $contractAmount = isset($ip['contract_amount']) ? (float) $ip['contract_amount'] : 0.0;
        $contractEndDate = $ip['contract_end_date'] ?? null;

        // Calculate prev_transfers and curr_transfers from payments array
        $payments = $p['project_payments'] ?? [];
        $prevTransfers = 0.0;
        $currTransfers = 0.0;
        $decryptedPayments = [];
        
        foreach ($payments as $pay) {
            $fy = (int) ($pay['fiscal_year'] ?? 0);
            $amt = (float) ($pay['amount'] ?? 0.0);
            if ($fy === $prevYear) {
                $prevTransfers += $amt;
            } elseif ($fy === $year) {
                $currTransfers += $amt;
            }
            
            $payDecrypted = $pay;
            $payDecrypted['note'] = data_decrypt_value($pay['note'] ?? null);
            $decryptedPayments[] = $payDecrypted;
        }

        // Sort attachments by uploaded_at DESC
        $attachments = $p['attachments'] ?? [];
        usort($attachments, function($a, $b) {
            return strcmp($b['uploaded_at'] ?? '', $a['uploaded_at'] ?? '');
        });

        $rows[] = [
            'property_id' => $pid,
            'module' => $p['module'] ?? '',
            'module_serial' => (int) ($p['module_serial'] ?? 0),
            'inventory_number' => $invNum,
            'designation_id' => $desigId,
            'property_type' => $propType,
            
            'unit_number' => $unitNumber,
            'address_id' => $addrId,
            'district_id' => $districtId > 0 ? $districtId : null,
            'neighborhood_id' => $neighborhoodId > 0 ? $neighborhoodId : null,
            'street_id' => $streetId > 0 ? $streetId : null,
            'address_text' => $addressText,
            'location_note' => $locationNote,
            'district_name' => $districtName,
            'neighborhood_name' => $neighborhoodName,
            'street_name' => $streetName,
            
            'boundaries' => $boundaries,
            'coordinates' => $coordinates,
            'area_m2' => $area,
            'components' => $components,
            'construction_year' => $constructionYear,
            
            'build_date' => $buildDate,
            'usage_id' => $usageId > 0 ? $usageId : null,
            'usage' => $usageText,
            
            'status_text' => $statusText,
            'deed_type' => $deedType,
            'deed_number' => $deedNumber,
            'deed_date' => $deedDate,
            'deed_notes' => $deedNotes,
            'contract_amount' => $contractAmount,
            
            'prev_transfers' => $prevTransfers,
            'curr_transfers' => $currTransfers,
            
            'contract_end_date' => $contractEndDate,
            'created_at' => $p['created_at'] ?? null,
            'updated_at' => $p['updated_at'] ?? null,
            
            'project_payments' => $decryptedPayments,
            'attachments' => $attachments,
        ];
    }

    return $rows;
}

/**
 * @param array<string, mixed> $input
 * @return array{property_id:int, module:string, module_serial:int, verified_in_db:bool}
 */
function property_service_create(object $mongo, array $input): array
{
    $module = strtoupper(trim((string) ($input['module'] ?? '')));
    if (!in_array($module, ['NON_PRODUCTIVE', 'PRODUCTIVE', 'IN_PROGRESS'], true)) {
        throw new InvalidArgumentException('Invalid module.');
    }

    $inventory = property_service_normalize_inventory($input['inventoryNum'] ?? null);
    $designationId = isset($input['designationId']) ? (int) $input['designationId'] : 0;
    property_service_require_designation_id($mongo, $designationId);

    $addressText = isset($input['address']) ? trim((string) $input['address']) : '';
    $locationNote = isset($input['locationNote']) ? trim((string) $input['locationNote']) : null;
    if ($locationNote === '') {
        $locationNote = null;
    }
    $districtId = isset($input['districtId']) ? (int) $input['districtId'] : 0;
    $neighborhoodId = isset($input['neighborhoodId']) ? (int) $input['neighborhoodId'] : 0;
    $streetId = isset($input['streetId']) ? (int) $input['streetId'] : 0;
    $dOpt = $districtId > 0 ? $districtId : null;
    $nOpt = $neighborhoodId > 0 ? $neighborhoodId : null;
    $sOpt = $streetId > 0 ? $streetId : null;

    $unitNumber = isset($input['unitNumber']) ? trim((string) $input['unitNumber']) : null;
    $boundaries = isset($input['boundaries']) ? trim((string) $input['boundaries']) : null;
    $coordinates = isset($input['coordinates']) ? trim((string) $input['coordinates']) : null;
    $area = $input['area'] ?? null;
    $components = isset($input['components']) ? trim((string) $input['components']) : null;
    $year = $input['year'] ?? null;

    $buildDate = isset($input['buildDate']) && $input['buildDate'] !== '' ? (string) $input['buildDate'] : null;
    $usageId = isset($input['usageId']) ? (int) $input['usageId'] : 0;

    $statusText = isset($input['status']) ? trim((string) $input['status']) : null;
    $deedType = isset($input['deedType']) ? trim((string) $input['deedType']) : null;
    if ($deedType === '') {
        $deedType = null;
    }
    $deedNumber = isset($input['deedNumber']) ? trim((string) $input['deedNumber']) : null;
    if ($deedNumber === '') {
        $deedNumber = null;
    }
    $deedNotes = isset($input['deedNotes']) ? trim((string) $input['deedNotes']) : null;
    if ($deedNotes === '') {
        $deedNotes = null;
    }
    $deedDate = isset($input['deedDate']) && $input['deedDate'] !== '' ? (string) $input['deedDate'] : null;
    $contractAmount = $input['contractAmount'] ?? 0;
    $endDate = isset($input['endDate']) && $input['endDate'] !== '' ? (string) $input['endDate'] : null;

    if (($module === 'NON_PRODUCTIVE' || $module === 'PRODUCTIVE') && $inventory === null) {
        throw new InvalidArgumentException('inventoryNum is required.');
    }
    if (($module === 'NON_PRODUCTIVE' || $module === 'PRODUCTIVE') && $addressText === '') {
        throw new InvalidArgumentException('address is required.');
    }
    if ($module === 'NON_PRODUCTIVE' && ($area === null || $area === '')) {
        throw new InvalidArgumentException('area is required.');
    }
    if ($module === 'NON_PRODUCTIVE' && (float) $area <= 0) {
        throw new InvalidArgumentException('area must be a positive number.');
    }
    if ($module === 'PRODUCTIVE') {
        property_service_require_usage_id($mongo, $usageId);
    }

    // Generate unique property_id
    $maxPropDocs = $mongo->find('properties', [], ['property_id' => -1], 1);
    $propertyId = !empty($maxPropDocs) ? ((int) ($maxPropDocs[0]['property_id'] ?? 0)) + 1 : 1;

    // Check unique inventory_number to prevent duplicates
    if ($inventory !== null) {
        $existingDocs = $mongo->find('properties');
        foreach ($existingDocs as $exDoc) {
            $exInv = data_decrypt_value($exDoc['inventory_number'] ?? null);
            if ($exInv !== null && strcasecmp($exInv, $inventory) === 0) {
                throw new RuntimeException('رقم الجرد مُسجّل مسبقاً.');
            }
        }
    }

    // Generate serial number for module
    $maxSerialDocs = $mongo->find('properties', ['module' => $module], ['module_serial' => -1], 1);
    $moduleSerial = !empty($maxSerialDocs) ? ((int) ($maxSerialDocs[0]['module_serial'] ?? 0)) + 1 : 1;

    // Validate and resolve addresses
    $resolved = property_service_resolve_address_fks($mongo, $dOpt, $nOpt, $sOpt);

    // Build the document
    $doc = [
        'property_id' => $propertyId,
        'module' => $module,
        'module_serial' => $moduleSerial,
        'inventory_number' => data_encrypt_value($inventory),
        'designation_id' => $designationId,
        'address' => [
            'address_id' => $propertyId,
            'district_id' => $resolved['district_id'],
            'neighborhood_id' => $resolved['neighborhood_id'],
            'street_id' => $resolved['street_id'],
            'address_text' => data_encrypt_value($addressText),
            'location_note' => data_encrypt_value($locationNote)
        ],
        'created_at' => date('Y-m-d H:i:s'),
        'updated_at' => date('Y-m-d H:i:s'),
        'attachments' => [],
        'project_payments' => []
    ];

    if ($module === 'NON_PRODUCTIVE') {
        $doc['non_productive'] = [
            'boundaries' => data_encrypt_value($boundaries),
            'coordinates' => data_encrypt_value($coordinates),
            'area_m2' => (float) $area,
            'components' => data_encrypt_value($components),
            'construction_year' => ($year === null || $year === '') ? null : (int) $year
        ];
    } elseif ($module === 'PRODUCTIVE') {
        $doc['productive'] = [
            'unit_number' => data_encrypt_value($unitNumber),
            'build_date' => $buildDate,
            'usage_id' => $usageId
        ];
    } elseif ($module === 'IN_PROGRESS') {
        $ownershipDocument = null;
        $hasDeedInfo = $deedType !== null || $deedDate !== null || $deedNumber !== null || $deedNotes !== null;
        if ($hasDeedInfo) {
            $deedTypeVal = $deedType !== null && $deedType !== '' ? $deedType : '—';
            $ownershipDocument = [
                'deed_type' => data_encrypt_value($deedTypeVal),
                'deed_number' => data_encrypt_value($deedNumber),
                'deed_date' => $deedDate,
                'notes' => data_encrypt_value($deedNotes)
            ];
        }

        $doc['in_progress'] = [
            'status_text' => data_encrypt_value($statusText),
            'ownership_document' => $ownershipDocument,
            'contract_amount' => ($contractAmount === null || $contractAmount === '') ? 0.0 : (float) $contractAmount,
            'contract_end_date' => $endDate
        ];

        // Format and embed payments
        $rawPayments = property_service_normalize_payments_input($input);
        $payments = [];
        $paymentIdSeq = 1;
        foreach ($rawPayments as $p) {
            $payments[] = [
                'project_payment_id' => $paymentIdSeq++,
                'property_id' => $propertyId,
                'fiscal_year' => (int) $p['fiscal_year'],
                'amount' => (float) $p['amount'],
                'payment_date' => $p['payment_date'],
                'note' => data_encrypt_value($p['note'] ?? null),
                'created_at' => date('Y-m-d H:i:s')
            ];
        }
        $doc['project_payments'] = $payments;
    }

    $mongo->insertOne('properties', $doc);

    // Verify insertion
    $verifyDoc = $mongo->findOne('properties', ['property_id' => $propertyId]);

    return [
        'property_id' => $propertyId,
        'module' => $module,
        'module_serial' => $moduleSerial,
        'verified_in_db' => $verifyDoc !== null,
    ];
}

/**
 * @param array<string, mixed> $input
 */
function property_service_update(object $mongo, int $propertyId, array $input): void
{
    if ($propertyId <= 0) {
        throw new InvalidArgumentException('property_id is required.');
    }

    $existing = $mongo->findOne('properties', ['property_id' => $propertyId]);
    if (!$existing) {
        throw new OutOfBoundsException('Property not found.');
    }

    $module = (string) $existing['module'];

    // Values passed or fallback
    $unitNumber = array_key_exists('unitNumber', $input) ? trim((string) $input['unitNumber']) : null;
    $boundaries = array_key_exists('boundaries', $input) ? trim((string) $input['boundaries']) : null;
    $coordinates = array_key_exists('coordinates', $input) ? trim((string) $input['coordinates']) : null;
    $area = $input['area'] ?? null;
    $components = array_key_exists('components', $input) ? trim((string) $input['components']) : null;
    $year = $input['year'] ?? null;
    $buildDate = isset($input['buildDate']) && $input['buildDate'] !== '' ? (string) $input['buildDate'] : null;
    $usageIdInput = array_key_exists('usageId', $input) ? (int) $input['usageId'] : null;

    $statusText = array_key_exists('status', $input) ? trim((string) $input['status']) : null;
    $deedType = array_key_exists('deedType', $input) ? trim((string) $input['deedType']) : null;
    if ($deedType === '') {
        $deedType = null;
    }
    $deedNumber = array_key_exists('deedNumber', $input) ? trim((string) $input['deedNumber']) : null;
    if ($deedNumber === '') {
        $deedNumber = null;
    }
    $deedNotes = array_key_exists('deedNotes', $input) ? trim((string) $input['deedNotes']) : null;
    if ($deedNotes === '') {
        $deedNotes = null;
    }
    $deedDate = isset($input['deedDate']) && $input['deedDate'] !== '' ? (string) $input['deedDate'] : null;
    $contractAmount = $input['contractAmount'] ?? null;
    $endDate = isset($input['endDate']) && $input['endDate'] !== '' ? (string) $input['endDate'] : null;

    $locationNote = array_key_exists('locationNote', $input) ? trim((string) $input['locationNote']) : null;
    if ($locationNote === '') {
        $locationNote = null;
    }

    $districtId = array_key_exists('districtId', $input) ? (int) $input['districtId'] : null;
    $neighborhoodId = array_key_exists('neighborhoodId', $input) ? (int) $input['neighborhoodId'] : null;
    $streetId = array_key_exists('streetId', $input) ? (int) $input['streetId'] : null;

    // Get current address text/coordinates
    $exAddr = $existing['address'] ?? [];
    $exAddrText = data_decrypt_value($exAddr['address_text'] ?? null) ?: '';
    $exLocNote = data_decrypt_value($exAddr['location_note'] ?? null);
    $exD = isset($exAddr['district_id']) ? (int) $exAddr['district_id'] : null;
    $exN = isset($exAddr['neighborhood_id']) ? (int) $exAddr['neighborhood_id'] : null;
    $exS = isset($exAddr['street_id']) ? (int) $exAddr['street_id'] : null;

    $mergedAddrText = array_key_exists('address', $input) ? trim((string) $input['address']) : $exAddrText;
    $mergedLocNote = array_key_exists('locationNote', $input) ? $locationNote : $exLocNote;
    if ($mergedLocNote === '') {
        $mergedLocNote = null;
    }
    $mergedD = array_key_exists('districtId', $input) ? ($districtId > 0 ? $districtId : null) : $exD;
    $mergedN = array_key_exists('neighborhoodId', $input) ? ($neighborhoodId > 0 ? $neighborhoodId : null) : $exN;
    $mergedS = array_key_exists('streetId', $input) ? ($streetId > 0 ? $streetId : null) : $exS;

    if (($module === 'NON_PRODUCTIVE' || $module === 'PRODUCTIVE') && $mergedAddrText === '') {
        throw new InvalidArgumentException('address is required.');
    }

    // Resolve address
    $resolved = property_service_resolve_address_fks($mongo, $mergedD, $mergedN, $mergedS);

    // Final inventory number
    if (array_key_exists('inventoryNum', $input)) {
        $finalInventory = property_service_normalize_inventory($input['inventoryNum'] ?? null);
    } else {
        $finalInventory = data_decrypt_value($existing['inventory_number'] ?? null);
    }
    if (($module === 'NON_PRODUCTIVE' || $module === 'PRODUCTIVE') && $finalInventory === null) {
        throw new InvalidArgumentException('inventoryNum is required.');
    }

    // Check unique inventory_number for duplicates
    if ($finalInventory !== null) {
        $existingDocs = $mongo->find('properties', ['property_id' => ['$ne' => $propertyId]]);
        foreach ($existingDocs as $exDoc) {
            $exInv = data_decrypt_value($exDoc['inventory_number'] ?? null);
            if ($exInv !== null && strcasecmp($exInv, $finalInventory) === 0) {
                throw new RuntimeException('رقم الجرد مُسجّل مسبقاً.');
            }
        }
    }

    // Final designation
    if (array_key_exists('designationId', $input)) {
        $designationIdFinal = (int) $input['designationId'];
        property_service_require_designation_id($mongo, $designationIdFinal);
    } else {
        $designationIdFinal = (int) $existing['designation_id'];
    }

    // Update document parts
    $updateFields = [
        'inventory_number' => data_encrypt_value($finalInventory),
        'designation_id' => $designationIdFinal,
        'address' => [
            'address_id' => $propertyId,
            'district_id' => $resolved['district_id'],
            'neighborhood_id' => $resolved['neighborhood_id'],
            'street_id' => $resolved['street_id'],
            'address_text' => data_encrypt_value($mergedAddrText),
            'location_note' => data_encrypt_value($mergedLocNote)
        ],
        'updated_at' => date('Y-m-d H:i:s')
    ];

    if ($module === 'NON_PRODUCTIVE') {
        $exNp = $existing['non_productive'] ?? [];
        $finalBoundaries = array_key_exists('boundaries', $input) ? $boundaries : data_decrypt_value($exNp['boundaries'] ?? null);
        $finalCoordinates = array_key_exists('coordinates', $input) ? $coordinates : data_decrypt_value($exNp['coordinates'] ?? null);
        $finalComponents = array_key_exists('components', $input) ? $components : data_decrypt_value($exNp['components'] ?? null);
        
        $finalArea = ($area === null || $area === '') ? (isset($exNp['area_m2']) ? (float) $exNp['area_m2'] : null) : (float) $area;
        if ($finalArea === null || $finalArea <= 0) {
            throw new InvalidArgumentException('area must be a positive number.');
        }
        $finalYear = ($year === null || $year === '') ? (isset($exNp['construction_year']) ? (int) $exNp['construction_year'] : null) : (int) $year;

        $updateFields['non_productive'] = [
            'boundaries' => data_encrypt_value($finalBoundaries),
            'coordinates' => data_encrypt_value($finalCoordinates),
            'area_m2' => $finalArea,
            'components' => data_encrypt_value($finalComponents),
            'construction_year' => $finalYear
        ];
    } elseif ($module === 'PRODUCTIVE') {
        $exProd = $existing['productive'] ?? [];
        $finalUnit = array_key_exists('unitNumber', $input) ? $unitNumber : data_decrypt_value($exProd['unit_number'] ?? null);
        $finalBuild = array_key_exists('buildDate', $input) ? $buildDate : ($exProd['build_date'] ?? null);
        
        if (array_key_exists('usageId', $input)) {
            $finalUsage = $usageIdInput !== null && $usageIdInput > 0 ? $usageIdInput : null;
        } else {
            $finalUsage = isset($exProd['usage_id']) ? (int) $exProd['usage_id'] : null;
        }
        if ($finalUsage !== null) {
            property_service_require_usage_id($mongo, $finalUsage);
        }

        $updateFields['productive'] = [
            'unit_number' => data_encrypt_value($finalUnit),
            'build_date' => $finalBuild,
            'usage_id' => $finalUsage
        ];
    } elseif ($module === 'IN_PROGRESS') {
        $exIp = $existing['in_progress'] ?? [];
        $exDeed = $exIp['ownership_document'] ?? [];
        
        $finalStatus = array_key_exists('status', $input) ? $statusText : data_decrypt_value($exIp['status_text'] ?? null);
        $finalContractAmount = ($contractAmount === null || $contractAmount === '') ? (isset($exIp['contract_amount']) ? (float) $exIp['contract_amount'] : 0.0) : (float) $contractAmount;
        $finalEndDate = array_key_exists('endDate', $input) ? $endDate : ($exIp['contract_end_date'] ?? null);

        $finalDeedType = array_key_exists('deedType', $input) ? $deedType : data_decrypt_value($exDeed['deed_type'] ?? null);
        $finalDeedNumber = array_key_exists('deedNumber', $input) ? $deedNumber : data_decrypt_value($exDeed['deed_number'] ?? null);
        $finalDeedDate = array_key_exists('deedDate', $input) ? $deedDate : ($exDeed['deed_date'] ?? null);
        $finalDeedNotes = array_key_exists('deedNotes', $input) ? $deedNotes : data_decrypt_value($exDeed['notes'] ?? null);

        $ownershipDocument = null;
        $hasDeed = $finalDeedType !== null || $finalDeedNumber !== null || $finalDeedDate !== null || $finalDeedNotes !== null;
        if ($hasDeed) {
            $deedTypeVal = $finalDeedType !== null && $finalDeedType !== '' ? $finalDeedType : '—';
            $ownershipDocument = [
                'deed_type' => data_encrypt_value($deedTypeVal),
                'deed_number' => data_encrypt_value($finalDeedNumber),
                'deed_date' => $finalDeedDate,
                'notes' => data_encrypt_value($finalDeedNotes)
            ];
        }

        $updateFields['in_progress'] = [
            'status_text' => data_encrypt_value($finalStatus),
            'ownership_document' => $ownershipDocument,
            'contract_amount' => $finalContractAmount,
            'contract_end_date' => $finalEndDate
        ];

        // Payments sync
        if (array_key_exists('payments', $input) || array_key_exists('prevTransfers', $input) || array_key_exists('currTransfers', $input)) {
            $rawPayments = property_service_normalize_payments_input($input);
            $payments = [];
            $paymentIdSeq = 1;
            foreach ($rawPayments as $p) {
                $payments[] = [
                    'project_payment_id' => $paymentIdSeq++,
                    'property_id' => $propertyId,
                    'fiscal_year' => (int) $p['fiscal_year'],
                    'amount' => (float) $p['amount'],
                    'payment_date' => $p['payment_date'],
                    'note' => data_encrypt_value($p['note'] ?? null),
                    'created_at' => date('Y-m-d H:i:s')
                ];
            }
            $updateFields['project_payments'] = $payments;
        }
    }

    $mongo->updateOne('properties', ['property_id' => $propertyId], ['$set' => $updateFields]);
}

function property_service_delete(object $mongo, int $propertyId): void
{
    if ($propertyId <= 0) {
        throw new InvalidArgumentException('property_id is required.');
    }

    $existing = $mongo->findOne('properties', ['property_id' => $propertyId]);
    if (!$existing) {
        throw new OutOfBoundsException('Property not found.');
    }

    // Delete local attachment files
    $attachments = $existing['attachments'] ?? [];
    $root = dirname(__DIR__, 2);
    foreach ($attachments as $row) {
        $rel = (string) ($row['file_url'] ?? '');
        if ($rel === '') {
            continue;
        }
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    // Delete property document from MongoDB
    $mongo->deleteOne('properties', ['property_id' => $propertyId]);
}
