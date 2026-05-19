<?php
declare(strict_types=1);

/**
 * Interactive Database Migration Script from MySQL to MongoDB Atlas (municipal_assets).
 * Provides a stunning premium web interface to perform the migration in one click.
 */

require_once __DIR__ . '/includes/api_bootstrap.php';
require_once __DIR__ . '/includes/auth.php';

global $mysqli;
global $mongo;

// Process POST request to do migration
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'migrate') {
    if (!$mysqli) {
        api_json_error('MySQL connection is not active. Make sure XAMPP MySQL is running locally to read the source data.', 500);
    }
    if (!$mongo) {
        api_json_error('MongoDB connection is not active. Check your backend/.env.php settings.', 500);
    }

    try {
        $stats = [
            'designations' => 0,
            'usages' => 0,
            'districts' => 0,
            'neighborhoods' => 0,
            'streets' => 0,
            'users' => 0,
            'properties' => 0
        ];

        // 1. Migrate property_designations
        $mongo->deleteMany('property_designations', []);
        $res = $mysqli->query('SELECT designation_id, name_ar, name_fr, is_revenue_generating FROM property_designations');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $mongo->insertOne('property_designations', [
                    'designation_id' => (int) $row['designation_id'],
                    'name_ar' => $row['name_ar'],
                    'name_fr' => $row['name_fr'],
                    'is_revenue_generating' => (int) $row['is_revenue_generating']
                ]);
                $stats['designations']++;
            }
        }

        // 2. Migrate property_usages
        $mongo->deleteMany('property_usages', []);
        $res = $mysqli->query('SELECT usage_id, name_ar, name_fr FROM property_usages');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $mongo->insertOne('property_usages', [
                    'usage_id' => (int) $row['usage_id'],
                    'name_ar' => $row['name_ar'],
                    'name_fr' => $row['name_fr']
                ]);
                $stats['usages']++;
            }
        }

        // 3. Migrate districts
        $mongo->deleteMany('districts', []);
        $res = $mysqli->query('SELECT district_id, name_ar, name_fr FROM districts');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $mongo->insertOne('districts', [
                    'district_id' => (int) $row['district_id'],
                    'name_ar' => $row['name_ar'],
                    'name_fr' => $row['name_fr']
                ]);
                $stats['districts']++;
            }
        }

        // 4. Migrate neighborhoods
        $mongo->deleteMany('neighborhoods', []);
        $res = $mysqli->query('SELECT neighborhood_id, district_id, name_ar, name_fr FROM neighborhoods');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $mongo->insertOne('neighborhoods', [
                    'neighborhood_id' => (int) $row['neighborhood_id'],
                    'district_id' => (int) $row['district_id'],
                    'name_ar' => $row['name_ar'],
                    'name_fr' => $row['name_fr']
                ]);
                $stats['neighborhoods']++;
            }
        }

        // 5. Migrate streets
        $mongo->deleteMany('streets', []);
        $res = $mysqli->query('SELECT street_id, neighborhood_id, name_ar, name_fr FROM streets');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $mongo->insertOne('streets', [
                    'street_id' => (int) $row['street_id'],
                    'neighborhood_id' => (int) $row['neighborhood_id'],
                    'name_ar' => $row['name_ar'],
                    'name_fr' => $row['name_fr']
                ]);
                $stats['streets']++;
            }
        }

        // 6. Migrate users
        $mongo->deleteMany('users', []);
        $res = $mysqli->query('SELECT user_id, username, password_hash, full_name, role, is_active FROM users');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $mongo->insertOne('users', [
                    'user_id' => (int) $row['user_id'],
                    'username' => $row['username'],
                    'password_hash' => $row['password_hash'],
                    'full_name' => $row['full_name'],
                    'role' => $row['role'],
                    'is_active' => (int) $row['is_active']
                ]);
                $stats['users']++;
            }
        }

        // 7. Migrate properties
        $mongo->deleteMany('properties', []);
        $res = $mysqli->query('SELECT property_id, module, module_serial, inventory_number, designation_id, address_id, created_at, updated_at FROM properties');
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $pid = (int) $row['property_id'];
                
                // Fetch Address
                $address = null;
                $addrId = $row['address_id'] !== null ? (int) $row['address_id'] : null;
                if ($addrId) {
                    $aStmt = $mysqli->prepare('SELECT district_id, neighborhood_id, street_id, location_note, address_text FROM addresses WHERE address_id = ?');
                    $aStmt->bind_param('i', $addrId);
                    $aStmt->execute();
                    $aRow = $aStmt->get_result()->fetch_assoc();
                    $aStmt->close();
                    if ($aRow) {
                        $address = [
                            'address_id' => $addrId,
                            'district_id' => $aRow['district_id'] !== null ? (int) $aRow['district_id'] : null,
                            'neighborhood_id' => $aRow['neighborhood_id'] !== null ? (int) $aRow['neighborhood_id'] : null,
                            'street_id' => $aRow['street_id'] !== null ? (int) $aRow['street_id'] : null,
                            'location_note' => $aRow['location_note'],
                            'address_text' => $aRow['address_text']
                        ];
                    }
                }

                // Base doc structure
                $doc = [
                    'property_id' => $pid,
                    'module' => $row['module'],
                    'module_serial' => (int) $row['module_serial'],
                    'inventory_number' => $row['inventory_number'],
                    'designation_id' => (int) $row['designation_id'],
                    'address' => $address,
                    'created_at' => $row['created_at'],
                    'updated_at' => $row['updated_at'],
                    'attachments' => [],
                    'project_payments' => []
                ];

                // Fetch module specific info
                if ($row['module'] === 'NON_PRODUCTIVE') {
                    $npStmt = $mysqli->prepare('SELECT boundaries, coordinates_text, area_m2, components, construction_year FROM non_productive_properties WHERE property_id = ?');
                    $npStmt->bind_param('i', $pid);
                    $npStmt->execute();
                    $npRow = $npStmt->get_result()->fetch_assoc();
                    $npStmt->close();
                    if ($npRow) {
                        $doc['non_productive'] = [
                            'boundaries' => $npRow['boundaries'],
                            'coordinates' => $npRow['coordinates_text'],
                            'area_m2' => $npRow['area_m2'] !== null ? (float) $npRow['area_m2'] : null,
                            'components' => $npRow['components'],
                            'construction_year' => $npRow['construction_year'] !== null ? (int) $npRow['construction_year'] : null
                        ];
                    }
                } elseif ($row['module'] === 'PRODUCTIVE') {
                    $pStmt = $mysqli->prepare('SELECT unit_number, construction_date, usage_id FROM productive_properties WHERE property_id = ?');
                    $pStmt->bind_param('i', $pid);
                    $pStmt->execute();
                    $pRow = $pStmt->get_result()->fetch_assoc();
                    $pStmt->close();
                    if ($pRow) {
                        $doc['productive'] = [
                            'unit_number' => $pRow['unit_number'],
                            'build_date' => $pRow['construction_date'],
                            'usage_id' => $pRow['usage_id'] !== null ? (int) $pRow['usage_id'] : null
                        ];
                    }
                } elseif ($row['module'] === 'IN_PROGRESS') {
                    $ipStmt = $mysqli->prepare('SELECT status_text, ownership_document_id, contract_amount, contract_end_date FROM in_progress_projects WHERE property_id = ?');
                    $ipStmt->bind_param('i', $pid);
                    $ipStmt->execute();
                    $ipRow = $ipStmt->get_result()->fetch_assoc();
                    $ipStmt->close();
                    if ($ipRow) {
                        $deed = null;
                        $deedId = $ipRow['ownership_document_id'] !== null ? (int) $ipRow['ownership_document_id'] : null;
                        if ($deedId) {
                            $dStmt = $mysqli->prepare('SELECT deed_type, deed_number, deed_date, notes FROM ownership_documents WHERE ownership_document_id = ?');
                            $dStmt->bind_param('i', $deedId);
                            $dStmt->execute();
                            $dRow = $dStmt->get_result()->fetch_assoc();
                            $dStmt->close();
                            if ($dRow) {
                                $deed = [
                                    'deed_type' => $dRow['deed_type'],
                                    'deed_number' => $dRow['deed_number'],
                                    'deed_date' => $dRow['deed_date'],
                                    'notes' => $dRow['notes']
                                ];
                            }
                        }

                        $doc['in_progress'] = [
                            'status_text' => $ipRow['status_text'],
                            'ownership_document' => $deed,
                            'contract_amount' => $ipRow['contract_amount'] !== null ? (float) $ipRow['contract_amount'] : 0.0,
                            'contract_end_date' => $ipRow['contract_end_date']
                        ];
                    }

                    // Fetch project payments
                    $payStmt = $mysqli->prepare('SELECT project_payment_id, fiscal_year, amount, payment_date, note FROM project_payments WHERE property_id = ?');
                    $payStmt->bind_param('i', $pid);
                    $payStmt->execute();
                    $payRows = $payStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                    $payStmt->close();
                    if ($payRows) {
                        foreach ($payRows as $payRow) {
                            $doc['project_payments'][] = [
                                'project_payment_id' => (int) $payRow['project_payment_id'],
                                'property_id' => $pid,
                                'fiscal_year' => (int) $payRow['fiscal_year'],
                                'amount' => (float) $payRow['amount'],
                                'payment_date' => $payRow['payment_date'],
                                'note' => $payRow['note']
                            ];
                        }
                    }
                }

                // Fetch attachments
                $attStmt = $mysqli->prepare('SELECT attachment_id, kind, file_name, mime_type, file_url, uploaded_at FROM property_attachments WHERE property_id = ?');
                $attStmt->bind_param('i', $pid);
                $attStmt->execute();
                $attRows = $attStmt->get_result()->fetch_all(MYSQLI_ASSOC);
                $attStmt->close();
                if ($attRows) {
                    foreach ($attRows as $attRow) {
                        $doc['attachments'][] = [
                            'attachment_id' => (int) $attRow['attachment_id'],
                            'property_id' => $pid,
                            'kind' => $attRow['kind'],
                            'file_name' => $attRow['file_name'],
                            'mime_type' => $attRow['mime_type'],
                            'file_url' => $attRow['file_url'],
                            'uploaded_at' => $attRow['uploaded_at']
                        ];
                    }
                }

                // Insert into MongoDB
                $mongo->insertOne('properties', $doc);
                $stats['properties']++;
            }
        }

        api_json_success([
            'message' => 'تمت عملية الهجرة بنجاح واكتمل نقل جميع البيانات!',
            'stats' => $stats
        ]);
    } catch (Throwable $e) {
        api_json_error('فشلت الهجرة أثناء نقل البيانات.', 500, $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>هجرة البيانات من MySQL إلى MongoDB</title>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@300;400;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --bg-gradient: linear-gradient(135deg, #0f172a 0%, #1e1b4b 100%);
            --card-bg: rgba(30, 41, 59, 0.7);
            --primary: #6366f1;
            --primary-hover: #4f46e5;
            --success: #10b981;
            --danger: #ef4444;
            --text-light: #f8fafc;
            --text-muted: #94a3b8;
            --border: rgba(255, 255, 255, 0.08);
        }

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
            font-family: 'Cairo', sans-serif;
        }

        body {
            background: var(--bg-gradient);
            color: var(--text-light);
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 2rem;
            overflow-x: hidden;
        }

        .container {
            max-width: 700px;
            width: 100%;
            background: var(--card-bg);
            backdrop-filter: blur(16px);
            border: 1px solid var(--border);
            border-radius: 24px;
            padding: 3rem;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.4);
            animation: fadeIn 0.6s cubic-bezier(0.16, 1, 0.3, 1) forwards;
        }

        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .header {
            text-align: center;
            margin-bottom: 2.5rem;
        }

        .header h1 {
            font-size: 2rem;
            font-weight: 800;
            margin-bottom: 0.75rem;
            background: linear-gradient(to left, #a5b4fc, #818cf8);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }

        .header p {
            color: var(--text-muted);
            font-size: 1rem;
            font-weight: 300;
        }

        .status-indicators {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1.5rem;
            margin-bottom: 2.5rem;
        }

        .status-card {
            background: rgba(15, 23, 42, 0.4);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 1.25rem;
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            transition: all 0.3s ease;
        }

        .status-card.connected {
            border-color: rgba(16, 185, 129, 0.3);
            background: rgba(16, 185, 129, 0.05);
        }

        .status-card.disconnected {
            border-color: rgba(239, 68, 68, 0.3);
            background: rgba(239, 68, 68, 0.05);
        }

        .status-icon {
            font-size: 1.5rem;
            margin-bottom: 0.5rem;
        }

        .status-card.connected .status-icon { color: var(--success); }
        .status-card.disconnected .status-icon { color: var(--danger); }

        .status-title {
            font-weight: 600;
            font-size: 0.9rem;
            color: var(--text-light);
            margin-bottom: 0.25rem;
        }

        .status-badge {
            font-size: 0.75rem;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-weight: bold;
        }

        .connected .status-badge {
            background: rgba(16, 185, 129, 0.2);
            color: #34d399;
        }

        .disconnected .status-badge {
            background: rgba(239, 68, 68, 0.2);
            color: #f87171;
        }

        .instructions {
            background: rgba(99, 102, 241, 0.05);
            border: 1px solid rgba(99, 102, 241, 0.15);
            padding: 1.5rem;
            border-radius: 16px;
            margin-bottom: 2.5rem;
        }

        .instructions h3 {
            font-size: 1rem;
            font-weight: 700;
            color: #c7d2fe;
            margin-bottom: 0.75rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }

        .instructions ul {
            list-style: none;
            padding-right: 0.5rem;
        }

        .instructions li {
            color: var(--text-muted);
            font-size: 0.9rem;
            line-height: 1.6;
            margin-bottom: 0.5rem;
            position: relative;
            padding-right: 1.25rem;
        }

        .instructions li::before {
            content: "✦";
            position: absolute;
            right: 0;
            color: var(--primary);
        }

        .btn {
            display: block;
            width: 100%;
            padding: 1.25rem;
            background: var(--primary);
            color: white;
            border: none;
            border-radius: 16px;
            font-size: 1.1rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            box-shadow: 0 4px 12px rgba(99, 102, 241, 0.3);
            text-align: center;
        }

        .btn:hover:not(:disabled) {
            background: var(--primary-hover);
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(99, 102, 241, 0.4);
        }

        .btn:active:not(:disabled) {
            transform: translateY(0);
        }

        .btn:disabled {
            background: #475569;
            color: #94a3b8;
            cursor: not-allowed;
            box-shadow: none;
        }

        /* Results / Success State */
        .results-box {
            display: none;
            margin-top: 2rem;
            background: rgba(16, 185, 129, 0.05);
            border: 1px solid rgba(16, 185, 129, 0.2);
            border-radius: 16px;
            padding: 2rem;
            animation: fadeIn 0.4s ease forwards;
        }

        .results-header {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            color: var(--success);
            font-weight: bold;
            font-size: 1.1rem;
            margin-bottom: 1.5rem;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 1rem;
        }

        .stat-item {
            background: rgba(15, 23, 42, 0.3);
            border: 1px solid var(--border);
            padding: 1rem;
            border-radius: 12px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .stat-label {
            color: var(--text-muted);
            font-size: 0.9rem;
        }

        .stat-val {
            color: #34d399;
            font-weight: 700;
            font-size: 1.1rem;
        }

        .spinner {
            display: none;
            width: 24px;
            height: 24px;
            border: 3px solid rgba(255, 255, 255, 0.3);
            border-radius: 50%;
            border-top-color: white;
            animation: spin 1s ease-in-out infinite;
            margin: 0 auto;
        }

        @keyframes spin {
            to { transform: rotate(360deg); }
        }

        .error-box {
            display: none;
            margin-top: 2rem;
            background: rgba(239, 68, 68, 0.05);
            border: 1px solid rgba(239, 68, 68, 0.2);
            color: #f87171;
            border-radius: 16px;
            padding: 1.5rem;
            font-size: 0.95rem;
            line-height: 1.6;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>هجرة قاعدة البيانات إلى MongoDB Atlas</h1>
            <p>انقل جميع تصنيفات العقارات، المقاطعات، الشوارع، حسابات الموظفين وسجلات العقارات إلى سحابتك الاونلاين بضغطة زر واحدة</p>
        </div>

        <div class="status-indicators">
            <div class="status-card <?php echo $mysqli ? 'connected' : 'disconnected'; ?>">
                <div class="status-icon">🔌</div>
                <div class="status-title">قاعدة بيانات Local MySQL</div>
                <div class="status-badge"><?php echo $mysqli ? 'متصل' : 'غير متصل (XAMPP)'; ?></div>
            </div>

            <div class="status-card <?php echo $mongo ? 'connected' : 'disconnected'; ?>">
                <div class="status-icon">☁️</div>
                <div class="status-title">سحابة MongoDB Online</div>
                <div class="status-badge"><?php echo $mongo ? 'متصل' : 'غير متصل'; ?></div>
            </div>
        </div>

        <div class="instructions">
            <h3>📝 إرشادات مهمة قبل البدء</h3>
            <ul>
                <li>تأكد من تشغيل خادم MySQL المحلي الخاص بـ XAMPP لقراءة البيانات القديمة.</li>
                <li>تأكد من أنك قمت بوضع مفاتيح السحابة (MONGODB_URL و MONGODB_API_KEY) في ملف <code>backend/.env.php</code> بشكل صحيح.</li>
                <li>سيقوم السكريبت بمسح الجداول في MongoDB وإعادة إدراجها نظيفة ومرتبة لتجنب الازدواجية.</li>
                <li>الملفات المرفوعة (Attachments) مخزنة كروابط وستبقى سليمة على السيرفر المحلي.</li>
            </ul>
        </div>

        <button id="migrateBtn" class="btn" <?php echo ($mysqli && $mongo) ? '' : 'disabled'; ?>>
            <span id="btnText">ابدأ هجرة البيانات الآن 🚀</span>
            <div id="btnSpinner" class="spinner"></div>
        </button>

        <div id="errorBox" class="error-box"></div>

        <div id="resultsBox" class="results-box">
            <div class="results-header">
                <span>✓</span>
                <span id="successMsg">تمت الهجرة بنجاح!</span>
            </div>
            <div class="stats-grid">
                <div class="stat-item">
                    <span class="stat-label">المقاطعات والجهات:</span>
                    <span class="stat-val" id="statDistricts">0</span>
                </div>
                <div class="stat-item">
                    <span class="stat-label">الأحياء المهاجرة:</span>
                    <span class="stat-val" id="statNeighborhoods">0</span>
                </div>
                <div class="stat-item">
                    <span class="stat-label">الشوارع المهاجرة:</span>
                    <span class="stat-val" id="statStreets">0</span>
                </div>
                <div class="stat-item">
                    <span class="stat-label">تصنيفات واستخدامات العقار:</span>
                    <span class="stat-val" id="statLookups">0</span>
                </div>
                <div class="stat-item">
                    <span class="stat-label">حسابات الموظفين:</span>
                    <span class="stat-val" id="statUsers">0</span>
                </div>
                <div class="stat-item">
                    <span class="stat-label">العقارات والأملاك الإجمالية:</span>
                    <span class="stat-val" id="statProperties">0</span>
                </div>
            </div>
        </div>
    </div>

    <script>
        const migrateBtn = document.getElementById('migrateBtn');
        const btnText = document.getElementById('btnText');
        const btnSpinner = document.getElementById('btnSpinner');
        const resultsBox = document.getElementById('resultsBox');
        const errorBox = document.getElementById('errorBox');

        migrateBtn.addEventListener('click', async () => {
            migrateBtn.disabled = true;
            btnText.style.display = 'none';
            btnSpinner.style.display = 'block';
            resultsBox.style.display = 'none';
            errorBox.style.display = 'none';

            try {
                const response = await fetch('migrate_to_mongodb.php?action=migrate', {
                    method: 'POST'
                });
                const result = await response.json();

                if (result.success) {
                    document.getElementById('statDistricts').innerText = result.data.stats.districts;
                    document.getElementById('statNeighborhoods').innerText = result.data.stats.neighborhoods;
                    document.getElementById('statStreets').innerText = result.data.stats.streets;
                    document.getElementById('statLookups').innerText = (result.data.stats.designations + result.data.stats.usages);
                    document.getElementById('statUsers').innerText = result.data.stats.users;
                    document.getElementById('statProperties').innerText = result.data.stats.properties;
                    
                    document.getElementById('successMsg').innerText = result.message;
                    resultsBox.style.display = 'block';
                } else {
                    errorBox.innerText = 'حدث خطأ: ' + (result.message || result.error || 'غير معروف');
                    errorBox.style.display = 'block';
                }
            } catch (err) {
                errorBox.innerText = 'فشل الاتصال بالخادم: ' + err.message;
                errorBox.style.display = 'block';
            } finally {
                migrateBtn.disabled = false;
                btnText.style.display = 'block';
                btnSpinner.style.display = 'none';
            }
        });
    </script>
</body>
</html>
