<?php

/**
 * Equipment Management (Module 1) - manage_equipment.php
 *
 * Quality characteristics and sub-characteristics (ISO/IEC 25010):
 *   QAS-01 Security    -> Integrity            : admin-only writes, CSRF token, allowed-value checks,
 *                                                escaped output, prepared statements, HTTP 403
 *   QAS-02 Reliability -> Fault tolerance      : duplicate-serial protection, history-protected delete,
 *                                                try/catch for database errors, Post/Redirect/Get
 *   QAS-03 Usability   -> User error protection: inline errors, values kept after an error,
 *                                                numeric checks, delete confirmation and tooltip
 */

// Initialize session securely (QAS-01: Session Integrity)
if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => isset($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Strict'
    ]);
    session_start();
}

require_once __DIR__ . '/../config/db_connection.php';
// Throw exceptions on database errors so they can be caught and handled (QAS-02)
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pageTitle = 'Equipment';
$activePage = 'eq';

// Server-side validation: Block if not logged in
if (!isset($_SESSION['role']) || !isset($_SESSION['user_id'])) {
    header("Location: ../auth/login.php");
    exit();
}

$isAdmin = ($_SESSION['role'] === 'admin');
$errors = [];
$success_msg = '';

$selfUrl = htmlspecialchars($_SERVER['PHP_SELF'], ENT_QUOTES, 'UTF-8');

function old($key, $default = '')
{
    return htmlspecialchars($_POST[$key] ?? $default);
}

function oldRaw($key, $default = '')
{
    return $_POST[$key] ?? $default;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];

// ------------------------------------------------------------
// Allowed values and helpers (QAS-01 Integrity, QAS-02 Fault tolerance)
// ------------------------------------------------------------
const ALLOWED_CATEGORIES = ['Camera Body', 'Audio', 'Accessories'];
const ALLOWED_STATUSES   = ['available', 'rented', 'reserved', 'maintenance'];

// Tables that point to equipment. CHANGE these names to match your database.
// Equipment found in any of them has history and must not be deleted.
const HISTORY_TABLES = [
    'rentals'     => 'equipment_id',
    'maintenance' => 'equipment_id',
];

function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

// Refuse the request with a real HTTP 403 (QAS-01)
function denyRequest(string $message): void
{
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}

// Post/Redirect/Get: stops a page refresh from submitting the form again (QAS-02)
function redirectSelf(): void
{
    header('Location: ' . basename($_SERVER['SCRIPT_NAME']));
    exit();
}

function equipmentHasHistory(PDO $pdo, int $id): bool
{
    foreach (HISTORY_TABLES as $table => $column) {
        $stmt = $pdo->prepare("SELECT 1 FROM `$table` WHERE `$column` = ? LIMIT 1");
        $stmt->execute([$id]);
        if ($stmt->fetchColumn()) {
            return true;
        }
    }
    return false;
}

// ------------------------------------------------------------
// Handle form submissions
// ------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Enforce RBAC on the server: blocks direct requests from staff (QAS-01)
    if (!$isAdmin) {
        denyRequest('Security Error: Unauthorized access. Only administrators can modify equipment.');
    }

    // Verify CSRF token (QAS-01)
    if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'], (string)$_POST['csrf_token'])) {
        denyRequest('Security Error: CSRF token validation failed. Action blocked.');
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'add' || $action === 'edit') {
        $name = trim($_POST['equipment_name'] ?? '');
        $brand = trim($_POST['brand'] ?? '');
        $category = $_POST['category'] ?? '';
        $serial = trim($_POST['serial_number'] ?? '');
        $rental = $_POST['rental_rate'] ?? '';
        $pricing_type = ($category === 'Accessories' && isset($_POST['pricing_type']) && $_POST['pricing_type'] === 'flat') ? 'flat' : 'daily';
        $with_camera_rate = ($category === 'Accessories' && $pricing_type === 'daily' && isset($_POST['with_camera_rate']) && $_POST['with_camera_rate'] !== '') ? $_POST['with_camera_rate'] : null;
        $rate_4_6 = ($category !== 'Accessories' && isset($_POST['rate_4_6']) && $_POST['rate_4_6'] !== '') ? $_POST['rate_4_6'] : null;
        $rate_7_9 = ($category !== 'Accessories' && isset($_POST['rate_7_9']) && $_POST['rate_7_9'] !== '') ? $_POST['rate_7_9'] : null;
        $rate_10_plus = ($category !== 'Accessories' && isset($_POST['rate_10_plus']) && $_POST['rate_10_plus'] !== '') ? $_POST['rate_10_plus'] : null;
        $price = $_POST['purchase_price'] ?? '';
        $supplier = trim((string)($_POST['supplier_id'] ?? ''));
        $status = $_POST['equipment_status'] ?? '';
        $specs = trim($_POST['specifications'] ?? '');
        $id = ($action === 'edit') ? filter_var($_POST['equipment_id'] ?? null, FILTER_VALIDATE_INT) : null;

        // BACKEND VALIDATION (QAS-01 Integrity, QAS-03 User error protection)

        // The record being edited must still exist
        if ($action === 'edit') {
            $exists = false;
            if ($id) {
                $chk = $pdo->prepare("SELECT 1 FROM equipment WHERE equipment_id = ?");
                $chk->execute([$id]);
                $exists = (bool)$chk->fetchColumn();
            }
            if (!$exists) $errors['general'] = "This equipment no longer exists. It may have been deleted.";
        }

        // Text fields: required + length limits (also enforced in the browser, but never trusted)
        if ($name === '') $errors['equipment_name'] = "Equipment name is required.";
        elseif (mb_strlen($name) > 100) $errors['equipment_name'] = "Equipment name must be 100 characters or fewer.";

        if ($brand === '') $errors['brand'] = "Brand is required.";
        elseif (mb_strlen($brand) > 50) $errors['brand'] = "Brand must be 50 characters or fewer.";

        if ($serial === '') $errors['serial_number'] = "Serial number is required.";
        elseif (mb_strlen($serial) > 50) $errors['serial_number'] = "Serial number must be 50 characters or fewer.";

        if (mb_strlen($specs) > 2000) $errors['specifications'] = "Specifications must be 2000 characters or fewer.";

        // Allowed-value checks: values sent by the browser are never trusted (QAS-01)
        if (!in_array($category, ALLOWED_CATEGORIES, true)) $errors['category'] = "Please select a valid category.";
        if (!in_array($status, ALLOWED_STATUSES, true)) $errors['equipment_status'] = "Please select a valid status.";

        // Rates and prices
        if (!is_numeric($rental) || $rental < 0) $errors['rental_rate'] = "Rental rate must be a positive number.";
        if ($with_camera_rate !== null && (!is_numeric($with_camera_rate) || $with_camera_rate < 0)) $errors['with_camera_rate'] = "With-camera rate must be a positive number.";

        if ($rate_4_6 !== null && (!is_numeric($rate_4_6) || $rate_4_6 < 0)) $errors['rate_4_6'] = "Rate for 4–6 days must be a positive number.";
        if ($rate_7_9 !== null && (!is_numeric($rate_7_9) || $rate_7_9 < 0)) $errors['rate_7_9'] = "Rate for 7–9 days must be a positive number.";
        if ($rate_10_plus !== null && (!is_numeric($rate_10_plus) || $rate_10_plus < 0)) $errors['rate_10_plus'] = "Rate for 10+ days must be a positive number.";

        if (!is_numeric($price) || $price < 0) $errors['purchase_price'] = "Purchase Price must be a positive number.";

        // Supplier must exist
        if ($supplier === '') {
            $errors['supplier_id'] = "Please select a supplier.";
        } elseif (!ctype_digit($supplier)) {
            $errors['supplier_id'] = "Please select a valid supplier.";
        } else {
            $supChk = $pdo->prepare("SELECT 1 FROM suppliers WHERE supplier_id = ?");
            $supChk->execute([$supplier]);
            if (!$supChk->fetchColumn()) $errors['supplier_id'] = "The selected supplier does not exist.";
        }

        // Duplicate serial number (excluding the current record when editing) (QAS-02)
        if (!isset($errors['serial_number'])) {
            $dupCheck = $pdo->prepare("SELECT 1 FROM equipment WHERE serial_number = ? AND equipment_id != ? LIMIT 1");
            $dupCheck->execute([$serial, $id ?: 0]);
            if ($dupCheck->fetchColumn()) $errors['serial_number'] = "The serial number '$serial' already exists.";
        }

        if (empty($errors)) {
            try {
                if ($action === 'add') {
                    $stmt = $pdo->prepare("INSERT INTO equipment (equipment_name, brand, category, serial_number, rental_rate, pricing_type, with_camera_rate, rate_4_6, rate_7_9, rate_10_plus, purchase_price, supplier_id, equipment_status, specifications) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$name, $brand, $category, $serial, $rental, $pricing_type, $with_camera_rate, $rate_4_6, $rate_7_9, $rate_10_plus, $price, $supplier, $status, $specs]);
                    $_SESSION['flash_success'] = "Equipment added successfully.";
                } else {
                    $stmt = $pdo->prepare("UPDATE equipment SET equipment_name=?, brand=?, category=?, serial_number=?, rental_rate=?, pricing_type=?, with_camera_rate=?, rate_4_6=?, rate_7_9=?, rate_10_plus=?, purchase_price=?, supplier_id=?, equipment_status=?, specifications=? WHERE equipment_id=?");
                    $stmt->execute([$name, $brand, $category, $serial, $rental, $pricing_type, $with_camera_rate, $rate_4_6, $rate_7_9, $rate_10_plus, $price, $supplier, $status, $specs, $id]);
                    $_SESSION['flash_success'] = "Equipment updated successfully.";
                }
                redirectSelf();
            } catch (PDOException $ex) {
                if ((int)($ex->errorInfo[1] ?? 0) === 1062) {
                    // Another user saved the same serial number first (needs the UNIQUE index)
                    $errors['serial_number'] = "The serial number '$serial' already exists.";
                } else {
                    error_log('[equipment] save failed: ' . $ex->getMessage());
                    $errors['database'] = "The record could not be saved because of a system error. Please try again.";
                }
            }
        }
    }

    if ($action === 'delete') {
        $id = filter_var($_POST['equipment_id'] ?? null, FILTER_VALIDATE_INT);
        $deleteError = null;

        if (!$id) {
            $deleteError = "Invalid equipment selected.";
        } else {
            try {
                $checkStmt = $pdo->prepare("SELECT equipment_status FROM equipment WHERE equipment_id = ?");
                $checkStmt->execute([$id]);
                $eq = $checkStmt->fetch(PDO::FETCH_ASSOC);

                if (!$eq) {
                    $deleteError = "Equipment not found. It may have already been deleted.";
                } elseif ($eq['equipment_status'] !== 'available') {
                    $deleteError = "Action failed: The selected equipment is not 'Available' and cannot be deleted.";
                } elseif (equipmentHasHistory($pdo, $id)) {
                    $deleteError = "Action failed: This equipment has rental or maintenance history and cannot be deleted.";
                } else {
                    $stmt = $pdo->prepare("DELETE FROM equipment WHERE equipment_id = ?");
                    $stmt->execute([$id]);
                }
            } catch (PDOException $ex) {
                if ((string)$ex->getCode() === '23000') {
                    // A foreign key refused the delete: the record is still in use
                    $deleteError = "Action failed: This equipment is still used by other records and cannot be deleted.";
                } else {
                    error_log('[equipment] delete failed: ' . $ex->getMessage());
                    $deleteError = "The record could not be deleted because of a system error. Please try again.";
                }
            }
        }

        if ($deleteError) {
            $_SESSION['flash_error'] = $deleteError;
        } else {
            $_SESSION['flash_success'] = "Equipment deleted successfully.";
        }
        redirectSelf();
    }
}

// Messages saved before a redirect (Post/Redirect/Get)
if (!empty($_SESSION['flash_success'])) {
    $success_msg = $_SESSION['flash_success'];
}
if (!empty($_SESSION['flash_error'])) {
    $errors['general'] = $_SESSION['flash_error'];
}
unset($_SESSION['flash_success'], $_SESSION['flash_error']);

// Determine if the current POST error belongs to the Add or Edit form (QAS-03)
// NOTE: this must run AFTER the POST block above, otherwise $errors is still empty.
$hasFormErrors = !empty($errors) && empty($errors['general']) && in_array($_POST['action'] ?? '', ['add', 'edit'], true);
$isEditError = $hasFormErrors && $_POST['action'] === 'edit' && isset($_POST['equipment_id']);
$isAddError = $hasFormErrors && $_POST['action'] === 'add';

// ------------------------------------------------------------
// Load data
// ------------------------------------------------------------
$suppliers = [];
$equipment = [];

try {
    $supStmt = $pdo->query("SELECT supplier_id, supplier_name FROM suppliers ORDER BY supplier_name");
    $suppliers = $supStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    error_log('[equipment] supplier load failed: ' . $ex->getMessage());
    $errors['general'] = "Supplier data could not be loaded. Please try again later.";
}

// has_history lets the page disable Delete for equipment that has rentals or maintenance records
$historyParts = [];
foreach (HISTORY_TABLES as $table => $column) {
    $historyParts[] = "EXISTS (SELECT 1 FROM `$table` hx WHERE hx.`$column` = e.equipment_id)";
}
$equipmentSql = "SELECT e.*, s.supplier_name%s FROM equipment e LEFT JOIN suppliers s ON e.supplier_id = s.supplier_id ORDER BY e.equipment_id";

try {
    $stmt = $pdo->query(sprintf($equipmentSql, ", (" . implode(' OR ', $historyParts) . ") AS has_history"));
    $equipment = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $ex) {
    // Usually means a name in HISTORY_TABLES is wrong. Fall back to the plain list.
    error_log('[equipment] history lookup failed (check HISTORY_TABLES): ' . $ex->getMessage());
    try {
        $stmt = $pdo->query(sprintf($equipmentSql, ''));
        $equipment = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $ex2) {
        error_log('[equipment] equipment load failed: ' . $ex2->getMessage());
        $errors['general'] = "Equipment data could not be loaded. Please try again later.";
    }
}
if (!$equipment) $equipment = [];

// Build distinct category list for the filter
$categories = array_values(array_unique(array_filter(array_column($equipment, 'category'))));
sort($categories);

// Badge map for statuses
$badgeMap = ['available' => 'G', 'reserved' => 'Y', 'rented' => 'B', 'maintenance' => 'R'];

require_once '../includes/navigation.php';
?>

<style>
    .required-label::after {
        content: " *";
        color: #dc2626;
        font-weight: bold;
    }

    .error-input {
        border-color: #dc2626 !important;
        background-color: #fef2f2 !important;
    }

    .error-text {
        color: #dc2626;
        font-size: 12px;
        margin-top: 4px;
        display: block;
        font-weight: 500;
        animation: slideDown 0.2s ease-out;
    }

    .success-alert {
        transition: opacity 0.5s ease, transform 0.5s ease;
    }

    .success-alert.hidden {
        opacity: 0;
        transform: translateY(-10px);
        pointer-events: none;
    }

    @keyframes slideDown {
        from {
            opacity: 0;
            transform: translateY(-5px);
        }

        to {
            opacity: 1;
            transform: translateY(0);
        }
    }

    .btn-disabled-wrapper {
        position: relative;
        display: inline-block;
    }

    .btn-disabled-wrapper .disabled-reason {
        position: absolute;
        bottom: 120%;
        left: 50%;
        transform: translateX(-50%);
        background: #1e293b;
        color: #fff;
        padding: 6px 10px;
        border-radius: 4px;
        font-size: 11px;
        white-space: nowrap;
        z-index: 10;
        font-weight: 500;
        opacity: 0;
        pointer-events: none;
        transition: opacity .15s ease;
    }

    .btn-disabled-wrapper:hover .disabled-reason,
    .btn-disabled-wrapper:focus-within .disabled-reason {
        opacity: 1;
    }

    #formModal label {
        font-size: 13px;
        font-weight: 600;
        color: #334155;
        display: block;
        margin-bottom: 6px;
    }

    #formModal input,
    #formModal select,
    #formModal textarea {
        width: 100%;
        padding: 10px 12px;
        background-color: #f8fafc;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        font-size: 14px;
        color: #0f172a;
        box-sizing: border-box;
        transition: all 0.2s;
    }

    #formModal input:focus,
    #formModal select:focus,
    #formModal textarea:focus {
        outline: none;
        border-color: #3b82f6;
        background-color: #fff;
        box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
    }

    .ic svg {
        transition: transform .2s ease;
    }

    .ic[aria-expanded="true"] svg {
        transform: rotate(180deg);
    }

    #ratePreview {
        background: #f0f9ff;
        border: 1px solid #bae6fd;
        color: #075985;
        padding: 10px 12px;
        border-radius: 6px;
        font-size: 13px;
        margin-bottom: 20px;
        display: none;
    }
</style>

<div class="hd">
    <div>
        <h1>Equipment <?= $isAdmin ? '' : '<span class="vo">View only</span>' ?></h1>
        <div class="sub">Manage equipment details, specifications, categories, tiered rental rates, accessory pricing, and purchase prices.</div>
    </div>
    <?php if ($isAdmin): ?>
        <button class="btn" onclick="openAddModal()">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                <path d="M12 5v14M5 12h14" />
            </svg> New Equipment
        </button>
    <?php endif; ?>
</div>

<?php if (!empty($errors['general'])): ?>
    <div role="alert" style="background: #fee2e2; color: #991b1b; padding: 15px; margin-bottom: 20px; border-radius: 6px; border: 1px solid #fecaca; font-size: 13px; position: sticky; top: 0; z-index: 10; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1);">
        <strong style="display:block; margin-bottom: 5px;">Please fix the following errors:</strong>
        <ul style="margin: 0; padding-left: 20px;">
            <li><?= htmlspecialchars($errors['general']) ?></li>
        </ul>
    </div>
<?php endif; ?>

<?php if (!empty($success_msg)): ?>
    <div id="successAlert" class="success-alert" role="status" aria-live="polite" style="background: #dcfce7; color: #166534; padding: 15px; margin-bottom: 20px; border-radius: 5px; border: 1px solid #bbf7d0;">
        <?= htmlspecialchars($success_msg) ?>
    </div>
<?php endif; ?>

<div class="tb">
    <div class="sw">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="11" cy="11" r="8"></circle>
            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input type="text" id="searchInput" class="in" placeholder="Search equipment...">
    </div>
    <div class="sp"></div>
    <select id="categoryFilter" class="in">
        <option value="">All Category</option>
        <?php foreach ($categories as $cat): ?>
            <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
        <?php endforeach; ?>
    </select>
    <select id="statusFilter" class="in">
        <option value="">All Status</option>
        <option value="available">Available</option>
        <option value="rented">Rented</option>
        <option value="reserved">Reserved</option>
        <option value="maintenance">Maintenance</option>
    </select>
</div>

<div class="tw">
    <table id="equipmentTable">
        <thead>
            <tr>
                <!-- Displays Serial Number to the user -->
                <th>Serial Number</th>
                <th>Equipment Name</th>
                <th>Category</th>
                <th>Rate</th>
                <th>Supplier</th>
                <th>Status</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            <?php if (count($equipment) > 0): ?>
                <?php foreach ($equipment as $e): ?>
                    <?php
                    $id = $e['equipment_id'];
                    $serial = $e['serial_number'];
                    $rowId = "row-" . $id;
                    $pType = (($e['pricing_type'] ?? 'daily') === 'flat') ? 'flat' : 'daily';
                    $r1_3  = (float)($e['rental_rate'] ?? 0);
                    $hasCamRate = (isset($e['with_camera_rate']) && $e['with_camera_rate'] !== null && $e['with_camera_rate'] !== '');
                    $rCam  = $hasCamRate ? (float)$e['with_camera_rate'] : $r1_3;
                    $r4_6  = (isset($e['rate_4_6']) && $e['rate_4_6'] !== null && $e['rate_4_6'] !== '') ? (float)$e['rate_4_6'] : $r1_3;
                    $r7_9  = (isset($e['rate_7_9']) && $e['rate_7_9'] !== null && $e['rate_7_9'] !== '') ? (float)$e['rate_7_9'] : $r4_6;
                    $r10p  = (isset($e['rate_10_plus']) && $e['rate_10_plus'] !== null && $e['rate_10_plus'] !== '') ? (float)$e['rate_10_plus'] : $r7_9;
                    $status = strtolower($e['equipment_status']);
                    $badge = $badgeMap[$status] ?? 'S';
                    ?>

                    <tr class="m data-row" data-category="<?= htmlspecialchars($e['category']) ?>" data-status="<?= htmlspecialchars($status) ?>">
                        <!-- Render Serial Number visually -->
                        <td><span class="id"><?= htmlspecialchars($serial) ?></span></td>
                        <td><?= htmlspecialchars($e['equipment_name']) ?></td>
                        <td><?= htmlspecialchars($e['category']) ?></td>
                        <td>
                            <?php if ($pType === 'flat'): ?>
                                <div>RM <?= number_format($r1_3, 2) ?> <span style="color:#64748b; font-size:12px;">(flat)</span></div>
                            <?php else: ?>
                                <div>RM <?= number_format($r1_3, 2) ?> <span style="color:#64748b; font-size:12px;">(<?= $e['category'] === 'Accessories' ? 'daily' : '1–3d' ?>)</span></div>
                                <?php if ($hasCamRate): ?>
                                    <div style="color:#64748b; font-size:11px;">w/ Camera: RM<?= number_format($rCam, 2) ?></div>
                                <?php elseif ($e['category'] !== 'Accessories'): ?>
                                    <div style="color:#64748b; font-size:11px;">4–6d: RM<?= number_format($r4_6, 0) ?>, 7–9d: RM<?= number_format($r7_9, 0) ?>, 10d+: RM<?= number_format($r10p, 0) ?></div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <td><?= htmlspecialchars($e['supplier_name'] ?? 'N/A') ?></td>
                        <td>
                            <span class="bd <?= $badge ?>"><?= htmlspecialchars(ucfirst($status)) ?></span>
                        </td>
                        <td style="text-align:right; white-space: nowrap;">
                            <?php if ($isAdmin): ?>
                                <!-- Use Equipment ID in the background for safety -->
                                <button class="ic js-edit" data-id="<?= (int)$id ?>" title="Edit" aria-label="Edit equipment">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                        <path d="M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z" />
                                    </svg>
                                </button>

                                <?php if ($status === 'available' && empty($e['has_history'])): ?>
                                    <button class="ic x js-delete" title="Delete"
                                        data-id="<?= (int)$id ?>"
                                        data-name="<?= htmlspecialchars($serial . ' - ' . $e['equipment_name'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-status="available" aria-label="Delete equipment">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                            <path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                        </svg>
                                    </button>
                                <?php else: ?>
                                    <span class="btn-disabled-wrapper" tabindex="0" aria-describedby="del-reason-<?= $id ?>">
                                        <button class="ic x" disabled style="opacity: 0.3; cursor: not-allowed;" aria-label="Delete disabled">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                                <path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                            </svg>
                                        </button>
                                        <span id="del-reason-<?= $id ?>" class="disabled-reason" role="tooltip"><?= ($status === 'available') ? 'Cannot delete: Item has rental or maintenance history' : 'Cannot delete: Item is currently ' . htmlspecialchars($e['equipment_status']) ?></span>
                                    </span>
                                <?php endif; ?>
                            <?php endif; ?>
                            <button class="ic js-expand" title="Expand" aria-expanded="false" aria-controls="<?= $rowId ?>"
                                data-target="<?= $rowId ?>" aria-label="Toggle details">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                    <path d="M6 9l6 6 6-6" />
                                </svg>
                            </button>
                        </td>
                    </tr>

                    <tr id="<?= $rowId ?>" class="expand-row" style="display: none; background-color: #f8fafc;">
                        <td colspan="7" style="padding: 15px 20px; border-bottom: 1px solid #e2e8f0;">
                            <div style="display: flex; gap: 32px; align-items: flex-start; font-size: 13px; color: #475569; flex-wrap: wrap;">
                                <div style="flex: 1.5; min-width: 180px;">
                                    <div style="font-weight: 600; margin-bottom: 4px;">Pricing Breakdown</div>
                                    <div style="color: #64748b; font-size: 12px; line-height: 1.5;">
                                        <?php if ($pType === 'flat'): ?>
                                            Flat rate: <strong>RM <?= number_format($r1_3, 2) ?></strong>
                                        <?php elseif ($e['category'] === 'Accessories'): ?>
                                            Daily rate: <strong>RM <?= number_format($r1_3, 2) ?></strong>/day<br>
                                            <?php if ($hasCamRate): ?>With Camera: <strong>RM <?= number_format($rCam, 2) ?></strong>/day<?php endif; ?>
                                        <?php else: ?>
                                            1–3 days: <strong>RM <?= number_format($r1_3, 2) ?></strong>/day<br>
                                            4–6 days: <strong>RM <?= number_format($r4_6, 2) ?></strong>/day<br>
                                            7–9 days: <strong>RM <?= number_format($r7_9, 2) ?></strong>/day<br>
                                            10+ days: <strong>RM <?= number_format($r10p, 2) ?></strong>/day
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div style="flex: 2; min-width: 200px;">
                                    <div style="font-weight: 600; margin-bottom: 2px;">Specifications & Included Items</div>
                                    <div style="color: #64748b; font-size: 12px; white-space: pre-line;"><?= htmlspecialchars($e['specifications'] ?? 'No specifications provided.') ?></div>
                                </div>
                                <div style="flex: 1; min-width: 130px;">
                                    <div style="font-weight: 600; margin-bottom: 2px;">Purchase Price</div>
                                    <div style="color: #64748b; font-size: 12px;">RM <?= number_format($e['purchase_price'], 2) ?></div>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <tr id="noResults" style="display:none;">
                    <td colspan="7" style="text-align:center; padding:20px; color:#64748b; font-size:13px;">No equipment matches your filters.</td>
                </tr>
            <?php else: ?>
                <tr>
                    <td colspan="7" class="emp" style="text-align:center; padding:20px;">No equipment records found.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- Add / Edit Modal -->
<div id="formModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle"
    data-form-has-errors="<?= $hasFormErrors ? 'true' : 'false' ?>"
    style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.6); z-index:1000; align-items:center; justify-content:center; overflow-y:auto; padding:20px 0;">
    <div style="background:#fff; width:750px; max-width:95%; border-radius:12px; padding:30px; position:relative; font-family: 'Inter', sans-serif; box-shadow: 0 10px 25px rgba(0,0,0,0.1); max-height:90vh; overflow-y:auto;">
        <h2 id="modalTitle" style="margin-top:0; font-size:22px; font-weight:700; color:#0f172a; margin-bottom:25px;">New Equipment</h2>

        <!-- Error Summary Box -->
        <div id="modalErrorSummary" role="alert" style="display: none; background: #fee2e2; color: #991b1b; padding: 15px; margin-bottom: 20px; border-radius: 6px; border: 1px solid #fecaca; font-size: 13px;">
            <strong style="display:block; margin-bottom: 5px;">Please fix the following errors:</strong>
            <ul style="margin: 0; padding-left: 20px;">
                <?php foreach ($errors as $key => $error): ?>
                    <?php if ($key !== 'general'): ?>
                        <li><?= htmlspecialchars($error) ?></li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </div>

        <form method="POST" action="<?= $selfUrl ?>" id="equipmentForm" novalidate>
            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
            <input type="hidden" name="action" id="formAction" value="<?= old('action', 'add') ?>">
            <input type="hidden" name="equipment_id" id="formId" value="<?= old('equipment_id') ?>">

            <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom:20px;">

                <div>
                    <label class="required-label" for="formSerial">Serial Number</label>
                    <input type="text" name="serial_number" id="formSerial" maxlength="50"
                        class="<?= isset($errors['serial_number']) ? 'error-input' : '' ?>" value="<?= old('serial_number') ?>">
                    <span class="error-text" id="err-formSerial" style="<?= isset($errors['serial_number']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['serial_number'] ?? '') ?></span>
                </div>

                <div>
                    <label class="required-label" for="formName">Equipment Name</label>
                    <input type="text" name="equipment_name" id="formName" maxlength="100"
                        class="<?= isset($errors['equipment_name']) ? 'error-input' : '' ?>" value="<?= old('equipment_name') ?>">
                    <span class="error-text" id="err-formName" style="<?= isset($errors['equipment_name']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['equipment_name'] ?? '') ?></span>
                </div>

                <div>
                    <label class="required-label" for="formBrand">Brand</label>
                    <input type="text" name="brand" id="formBrand" maxlength="50"
                        class="<?= isset($errors['brand']) ? 'error-input' : '' ?>" value="<?= old('brand') ?>">
                    <span class="error-text" id="err-formBrand" style="<?= isset($errors['brand']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['brand'] ?? '') ?></span>
                </div>

                <div>
                    <label class="required-label" for="formCategory">Category</label>
                    <select name="category" id="formCategory" onchange="updatePricingFields()">
                        <option value="Camera Body" <?= old('category') == 'Camera Body' ? 'selected' : '' ?>>Camera Body</option>
                        <option value="Audio" <?= old('category') == 'Audio' ? 'selected' : '' ?>>Audio</option>
                        <option value="Accessories" <?= old('category') == 'Accessories' ? 'selected' : '' ?>>Accessories</option>
                    </select>
                </div>

                <div>
                    <label class="required-label" id="baseRateLabel" for="formRental">1–3 Days Rate (RM / day)</label>
                    <input type="number" step="0.01" min="0" name="rental_rate" id="formRental" onkeydown="return event.key !== '-'"
                        class="<?= isset($errors['rental_rate']) ? 'error-input' : '' ?>" value="<?= old('rental_rate') ?>">
                    <span class="error-text" id="err-formRental" style="<?= isset($errors['rental_rate']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['rental_rate'] ?? '') ?></span>
                </div>

                <div id="accessoryTypeGroup" style="display:none;">
                    <label class="required-label" for="formPricingType">Pricing Type</label>
                    <select name="pricing_type" id="formPricingType" onchange="updatePricingFields()">
                        <option value="daily" <?= old('pricing_type') == 'daily' ? 'selected' : '' ?>>Daily Rate</option>
                        <option value="flat" <?= old('pricing_type') == 'flat' ? 'selected' : '' ?>>Flat (One-off)</option>
                    </select>
                </div>

                <div id="withCameraGroup" style="display:none;">
                    <label for="formWithCameraRate">With Camera Rate (RM / day)</label>
                    <input type="number" step="0.01" min="0" name="with_camera_rate" id="formWithCameraRate" placeholder="Optional (w/ camera)" onkeydown="return event.key !== '-'"
                        class="<?= isset($errors['with_camera_rate']) ? 'error-input' : '' ?>" value="<?= old('with_camera_rate') ?>">
                    <span class="error-text" id="err-formWithCameraRate" style="<?= isset($errors['with_camera_rate']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['with_camera_rate'] ?? '') ?></span>
                </div>

                <div class="tier-field">
                    <label for="formRate4_6">4–6 Days Rate (RM / day)</label>
                    <input type="number" step="0.01" min="0" name="rate_4_6" id="formRate4_6" placeholder="Defaults to 1–3d rate" value="<?= old('rate_4_6') ?>" onkeydown="return event.key !== '-'"
                        class="<?= isset($errors['rate_4_6']) ? 'error-input' : '' ?>">
                    <span class="error-text" id="err-formRate4_6" style="<?= isset($errors['rate_4_6']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['rate_4_6'] ?? '') ?></span>
                </div>
                <div class="tier-field">
                    <label for="formRate7_9">7–9 Days Rate (RM / day)</label>
                    <input type="number" step="0.01" min="0" name="rate_7_9" id="formRate7_9" placeholder="Defaults to 4–6d rate" value="<?= old('rate_7_9') ?>" onkeydown="return event.key !== '-'"
                        class="<?= isset($errors['rate_7_9']) ? 'error-input' : '' ?>">
                    <span class="error-text" id="err-formRate7_9" style="<?= isset($errors['rate_7_9']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['rate_7_9'] ?? '') ?></span>
                </div>
                <div class="tier-field">
                    <label for="formRate10Plus">10+ Days Rate (RM / day)</label>
                    <input type="number" step="0.01" min="0" name="rate_10_plus" id="formRate10Plus" placeholder="Defaults to 7–9d rate" value="<?= old('rate_10_plus') ?>" onkeydown="return event.key !== '-'"
                        class="<?= isset($errors['rate_10_plus']) ? 'error-input' : '' ?>">
                    <span class="error-text" id="err-formRate10Plus" style="<?= isset($errors['rate_10_plus']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['rate_10_plus'] ?? '') ?></span>
                </div>

                <div>
                    <label class="required-label" for="formPrice">Purchase Price (RM)</label>
                    <input type="number" step="0.01" min="0" name="purchase_price" id="formPrice" onkeydown="return event.key !== '-'"
                        class="<?= isset($errors['purchase_price']) ? 'error-input' : '' ?>" value="<?= old('purchase_price') ?>">
                    <span class="error-text" id="err-formPrice" style="<?= isset($errors['purchase_price']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['purchase_price'] ?? '') ?></span>
                </div>

                <div>
                    <label class="required-label" for="formSupplier">Supplier</label>
                    <select name="supplier_id" id="formSupplier" class="<?= isset($errors['supplier_id']) ? 'error-input' : '' ?>">
                        <option value="">Select...</option>
                        <?php foreach ($suppliers as $sup): ?>
                            <option value="<?= (int)$sup['supplier_id'] ?>" <?= old('supplier_id') == $sup['supplier_id'] ? 'selected' : '' ?>><?= htmlspecialchars($sup['supplier_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <span class="error-text" id="err-formSupplier" style="<?= isset($errors['supplier_id']) ? '' : 'display:none;' ?>"><?= htmlspecialchars($errors['supplier_id'] ?? '') ?></span>
                </div>

                <div>
                    <label class="required-label" for="formStatus">Status</label>
                    <select name="equipment_status" id="formStatus">
                        <option value="available" <?= old('equipment_status') == 'available' ? 'selected' : '' ?>>Available</option>
                        <option value="rented" <?= old('equipment_status') == 'rented' ? 'selected' : '' ?>>Rented</option>
                        <option value="reserved" <?= old('equipment_status') == 'reserved' ? 'selected' : '' ?>>Reserved</option>
                        <option value="maintenance" <?= old('equipment_status') == 'maintenance' ? 'selected' : '' ?>>Maintenance</option>
                    </select>
                </div>
            </div>

            <div id="ratePreview" aria-live="polite"></div>

            <div style="margin-bottom:25px;">
                <label for="formSpecs">Specifications & Included Items</label>
                <textarea name="specifications" id="formSpecs" rows="4" style="resize:vertical;"><?= old('specifications') ?></textarea>
            </div>

            <div style="text-align:right; display:flex; justify-content:flex-end; gap:12px;">
                <button type="button" class="js-close-modal" data-modal="formModal" style="padding:10px 20px; background:#fff; border:1px solid #cbd5e1; color:#334155; border-radius:6px; cursor:pointer; font-weight:600; font-size:14px;">Cancel</button>
                <button type="submit" style="padding:10px 20px; background:#0f172a; color:#fff; border:none; border-radius:6px; cursor:pointer; font-weight:600; font-size:14px;">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div id="deleteModal" role="dialog" aria-modal="true" aria-labelledby="deleteTitle" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.6); z-index:1000; align-items:center; justify-content:center;">
    <div style="background:#fff; width:450px; max-width:95%; border-radius:12px; padding:25px; font-family: 'Inter', sans-serif; box-shadow: 0 10px 25px rgba(0,0,0,0.1);">
        <h2 id="deleteTitle" style="margin-top:0; font-size:20px; font-weight:700; color:#0f172a;">Delete record?</h2>
        <p style="color:#475569; font-size:14px; margin-bottom:25px;"><span id="deleteName" style="font-weight:600; color:#0f172a;"></span> will be permanently removed. This cannot be undone.</p>
        <form method="POST" action="<?= $selfUrl ?>">
            <input type="hidden" name="csrf_token" value="<?= $csrf_token ?>">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="equipment_id" id="deleteId" value="">
            <div style="display:flex; justify-content:flex-end; gap:12px;">
                <button type="button" class="js-close-modal" data-modal="deleteModal" style="padding:10px 20px; background:#fff; border:1px solid #cbd5e1; border-radius:6px; cursor:pointer; font-weight:600; color:#334155;">Cancel</button>
                <button type="submit" style="padding:10px 20px; background:#dc2626; color:#fff; border:none; border-radius:6px; cursor:pointer; font-weight:600;">Delete</button>
            </div>
        </form>
    </div>
</div>

<script type="application/json" id="equipmentData">
    <?= json_encode($isAdmin ? $equipment : [], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>
</script>

<script>
    (function() {
        'use strict';

        const equipmentData = JSON.parse(document.getElementById('equipmentData').textContent);
        const byId = new Map(equipmentData.map(e => [String(e.equipment_id), e]));

        let lastFocused = null;

        function openModal(id, focusFirst) {
            const modal = document.getElementById(id);
            lastFocused = document.activeElement;
            modal.style.display = 'flex';
            const toFocus = focusFirst || modal.querySelector('input, select, textarea, button');
            if (toFocus) setTimeout(() => toFocus.focus(), 50);
        }

        function closeModal(id) {
            document.getElementById(id).style.display = 'none';
            if (lastFocused && typeof lastFocused.focus === 'function') {
                lastFocused.focus();
                lastFocused = null;
            }
        }

        document.addEventListener('click', function(e) {
            const closeBtn = e.target.closest('.js-close-modal');
            if (closeBtn) {
                closeModal(closeBtn.dataset.modal);
                if (closeBtn.dataset.modal === 'formModal') {
                    // If the user is cancelling and there are no server errors, reset the form completely.
                    const modal = document.getElementById('formModal');
                    if (modal.dataset.formHasErrors !== 'true') {
                        document.getElementById('equipmentForm').reset();
                        clearFormErrors();
                        document.getElementById('formAction').value = 'add';
                        document.getElementById('formId').value = '';
                        document.getElementById('ratePreview').style.display = 'none';
                    }
                }
            }
        });

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                ['formModal', 'deleteModal'].forEach(id => {
                    if (document.getElementById(id).style.display === 'flex') {
                        closeModal(id);
                        if (id === 'formModal') {
                            const modal = document.getElementById(id);
                            if (modal.dataset.formHasErrors !== 'true') {
                                document.getElementById('equipmentForm').reset();
                                clearFormErrors();
                                document.getElementById('formAction').value = 'add';
                                document.getElementById('formId').value = '';
                                document.getElementById('ratePreview').style.display = 'none';
                            }
                        }
                    }
                });
            }
        });

        document.querySelectorAll('.js-expand').forEach(btn => {
            btn.addEventListener('click', function() {
                const row = document.getElementById(btn.dataset.target);
                const isOpen = row.style.display === 'table-row';
                row.style.display = isOpen ? 'none' : 'table-row';
                btn.setAttribute('aria-expanded', String(!isOpen));
            });
        });

        window.updatePricingFields = function() {
            const category = document.getElementById('formCategory').value;
            const pricingType = document.getElementById('formPricingType').value;
            const isAccessory = (category === 'Accessories');

            document.getElementById('accessoryTypeGroup').style.display = isAccessory ? 'block' : 'none';
            document.getElementById('withCameraGroup').style.display = (isAccessory && pricingType === 'daily') ? 'block' : 'none';
            document.querySelectorAll('.tier-field').forEach(el => {
                el.style.display = isAccessory ? 'none' : 'block';
            });

            const baseLabel = document.getElementById('baseRateLabel');
            if (!isAccessory) baseLabel.innerText = '1–3 Days Rate (RM / day)';
            else if (pricingType === 'flat') baseLabel.innerText = 'Flat Rate (RM)';
            else baseLabel.innerText = 'Daily Rate (RM / day)';

            renderRatePreview();
        };

        function renderRatePreview() {
            const preview = document.getElementById('ratePreview');
            const category = document.getElementById('formCategory').value;
            const pricingType = document.getElementById('formPricingType').value;
            const r1 = parseFloat(document.getElementById('formRental').value);
            if (!isFinite(r1) || r1 < 0) {
                preview.style.display = 'none';
                return;
            }

            if (category === 'Accessories' && pricingType === 'flat') {
                preview.textContent = 'Flat rate: RM ' + r1.toFixed(2) + ' (one-off)';
                preview.style.display = 'block';
                return;
            }

            if (category === 'Accessories') {
                const camEl = document.getElementById('formWithCameraRate');
                const cam = parseFloat(camEl.value);
                let msg = 'Daily rate: RM ' + r1.toFixed(2) + '/day';
                if (isFinite(cam) && cam >= 0) msg += ', With camera: RM ' + cam.toFixed(2) + '/day';
                preview.textContent = msg;
                preview.style.display = 'block';
                return;
            }

            const r4 = parseFloat(document.getElementById('formRate4_6').value);
            const r7 = parseFloat(document.getElementById('formRate7_9').value);
            const r10 = parseFloat(document.getElementById('formRate10Plus').value);
            const eff4 = isFinite(r4) ? r4 : r1;
            const eff7 = isFinite(r7) ? r7 : eff4;
            const eff10 = isFinite(r10) ? r10 : eff7;

            const dayRate = eff4;
            preview.textContent = 'Example — 5-day rental: RM ' + (dayRate * 5).toFixed(2) +
                ' (RM ' + dayRate.toFixed(2) + '/day, 4–6d tier)';
            preview.style.display = 'block';
        }

        ['formRental', 'formRate4_6', 'formRate7_9', 'formRate10Plus', 'formWithCameraRate'].forEach(id => {
            const el = document.getElementById(id);
            if (el) el.addEventListener('input', renderRatePreview);
        });

        window.openAddModal = function() {
            document.getElementById('modalTitle').innerText = 'New Equipment';
            document.getElementById('formAction').value = 'add';

            // Fully reset form to clear old values, error states, and borders
            document.getElementById('equipmentForm').reset();
            document.getElementById('formId').value = '';
            document.getElementById('formSerial').value = '';
            document.getElementById('formName').value = '';
            document.getElementById('formBrand').value = '';
            document.getElementById('formRental').value = '';
            document.getElementById('formWithCameraRate').value = '';
            document.getElementById('formRate4_6').value = '';
            document.getElementById('formRate7_9').value = '';
            document.getElementById('formRate10Plus').value = '';
            document.getElementById('formPrice').value = '';
            document.getElementById('formSpecs').value = '';
            document.getElementById('formSupplier').value = '';
            document.getElementById('formStatus').value = 'available';
            document.getElementById('formCategory').value = 'Camera Body';
            document.getElementById('formPricingType').value = 'daily';

            document.getElementById('formModal').dataset.formHasErrors = 'false';
            document.getElementById('modalErrorSummary').style.display = 'none';

            clearFormErrors();
            updatePricingFields();
            openModal('formModal', document.getElementById('formSerial'));
        };

        window.openEditModal = function(data) {
            document.getElementById('modalTitle').innerText = 'Edit Equipment';
            document.getElementById('formAction').value = 'edit';
            document.getElementById('formId').value = data.equipment_id;
            document.getElementById('formSerial').value = data.serial_number || '';
            document.getElementById('formName').value = data.equipment_name || '';
            document.getElementById('formBrand').value = data.brand || '';
            document.getElementById('formPricingType').value = data.pricing_type || 'daily';
            document.getElementById('formRental').value = data.rental_rate ?? '';
            document.getElementById('formWithCameraRate').value = data.with_camera_rate ?? '';
            document.getElementById('formRate4_6').value = data.rate_4_6 ?? '';
            document.getElementById('formRate7_9').value = data.rate_7_9 ?? '';
            document.getElementById('formRate10Plus').value = data.rate_10_plus ?? '';
            document.getElementById('formPrice').value = data.purchase_price ?? '';
            document.getElementById('formSpecs').value = data.specifications || '';

            const categorySelect = document.getElementById('formCategory');
            let catExists = false;
            for (let i = 0; i < categorySelect.options.length; i++) {
                if (categorySelect.options[i].value === data.category) {
                    catExists = true;
                    break;
                }
            }
            if (!catExists && data.category) categorySelect.add(new Option(data.category, data.category));
            categorySelect.value = data.category;
            document.getElementById('formStatus').value = data.equipment_status;
            document.getElementById('formSupplier').value = data.supplier_id;

            // Hide error summary by default when switching items
            document.getElementById('modalErrorSummary').style.display = 'none';
            document.getElementById('formModal').dataset.formHasErrors = 'false';

            clearFormErrors();
            updatePricingFields();
            openModal('formModal', document.getElementById('formSerial'));

        };

        document.querySelectorAll('.js-edit').forEach(btn => {
            btn.addEventListener('click', function() {
                const data = byId.get(btn.dataset.id);
                if (data) openEditModal(data);
            });
        });

        window.initiateDelete = function(id, name, status) {
            // Delete is only offered for available equipment without history (the server checks again)
            if (status !== 'available') return;
            document.getElementById('deleteId').value = id;
            document.getElementById('deleteName').innerText = name ?
                name :
                'This equipment';
            openModal('deleteModal', document.getElementById('deleteModal').querySelector('button'));
        };

        document.querySelectorAll('.js-delete').forEach(btn => {
            btn.addEventListener('click', function() {
                initiateDelete(btn.dataset.id, btn.dataset.name, btn.dataset.status);
            });
        });

        function clearFormErrors() {
            document.querySelectorAll('#formModal input, #formModal select, #formModal textarea').forEach(el => {
                el.classList.remove('error-input');
            });
            document.querySelectorAll('#formModal .error-text').forEach(el => {
                el.textContent = '';
                el.style.display = 'none';
            });
        }

        function setFieldError(inputId, errId, msg) {
            const input = document.getElementById(inputId);
            const err = document.getElementById(errId);
            if (input) input.classList.add('error-input');
            if (err) {
                err.textContent = msg;
                err.style.display = 'block';
            }
        }

        document.getElementById('equipmentForm').addEventListener('submit', function(e) {
            clearFormErrors();
            let isValid = true;
            const required = [
                ['formSerial', 'err-formSerial', 'Serial number is required.'],
                ['formName', 'err-formName', 'Equipment name is required.'],
                ['formBrand', 'err-formBrand', 'Brand is required.'],
                ['formRental', 'err-formRental', 'Rental rate is required.'],
                ['formPrice', 'err-formPrice', 'Purchase price is required.'],
                ['formSupplier', 'err-formSupplier', 'Please select a supplier.']
            ];
            required.forEach(([inputId, errId, msg]) => {
                const input = document.getElementById(inputId);
                if (!input.value || !input.value.trim()) {
                    setFieldError(inputId, errId, msg);
                    isValid = false;
                }
            });

            // Rates and price must be numbers of 0 or more (only checked when the field is visible)
            [
                ['formRental', 'err-formRental'],
                ['formPrice', 'err-formPrice'],
                ['formWithCameraRate', 'err-formWithCameraRate'],
                ['formRate4_6', 'err-formRate4_6'],
                ['formRate7_9', 'err-formRate7_9'],
                ['formRate10Plus', 'err-formRate10Plus']
            ].forEach(([inputId, errId]) => {
                const input = document.getElementById(inputId);
                const value = input.value.trim();
                if (input.offsetParent !== null && value !== '' && !input.classList.contains('error-input') &&
                    (isNaN(value) || Number(value) < 0)) {
                    setFieldError(inputId, errId, 'Enter a number of 0 or more.');
                    isValid = false;
                }
            });

            if (!isValid) {
                e.preventDefault();
                const firstError = document.querySelector('#formModal .error-input');
                if (firstError) firstError.focus();
            }
        });

        const searchInput = document.getElementById('searchInput');
        const categoryFilter = document.getElementById('categoryFilter');
        const statusFilter = document.getElementById('statusFilter');
        const tableRows = document.querySelectorAll('.data-row');
        const noResults = document.getElementById('noResults');

        function filterTable() {
            const searchTerm = (searchInput.value || '').toLowerCase();
            const categoryTerm = (categoryFilter.value || '').toLowerCase();
            const statusTerm = (statusFilter.value || '').toLowerCase();

            let anyVisible = false;
            tableRows.forEach(row => {
                const rowText = row.innerText.toLowerCase();
                const rowCategory = (row.getAttribute('data-category') || '').toLowerCase();
                const rowStatus = (row.getAttribute('data-status') || '').toLowerCase();

                const show = rowText.includes(searchTerm) &&
                    (categoryTerm === "" || rowCategory === categoryTerm) &&
                    (statusTerm === "" || rowStatus === statusTerm);

                row.style.display = show ? '' : 'none';
                if (show) anyVisible = true;

                if (!show) {
                    const nextRow = row.nextElementSibling;
                    if (nextRow && nextRow.classList.contains('expand-row')) {
                        nextRow.style.display = 'none';
                        const expandBtn = row.querySelector('.js-expand');
                        if (expandBtn) expandBtn.setAttribute('aria-expanded', 'false');
                    }
                }
            });

            if (noResults) noResults.style.display = anyVisible ? 'none' : 'table-row';
        }

        let debounceTimer;

        function debouncedFilter() {
            clearTimeout(debounceTimer);
            debounceTimer = setTimeout(filterTable, 150);
        }

        if (searchInput) {
            searchInput.addEventListener('input', debouncedFilter);
            searchInput.addEventListener('keydown', function(e) {
                if (e.key === 'Escape') {
                    searchInput.value = '';
                    filterTable();
                }
            });
        }
        if (categoryFilter) categoryFilter.addEventListener('change', filterTable);
        if (statusFilter) statusFilter.addEventListener('change', filterTable);

        const successAlert = document.getElementById('successAlert');
        if (successAlert) {
            setTimeout(() => {
                successAlert.classList.add('hidden');
                setTimeout(() => successAlert.remove(), 600);
            }, 4000);
        }

        <?php if ($hasFormErrors): ?>
            // A server-side check failed: reopen the form with the values the user typed
            // and the error messages rendered by PHP (no openEditModal() here, it would overwrite them).
            setTimeout(() => {
                const modal = document.getElementById('formModal');
                if (!modal) return;
                document.getElementById('modalTitle').innerText = '<?= $isEditError ? 'Edit Equipment' : 'New Equipment' ?>';
                modal.style.display = 'flex';
                document.getElementById('modalErrorSummary').style.display = 'block';
                modal.dataset.formHasErrors = 'true';
                updatePricingFields();
                const modalContent = modal.querySelector('div');
                if (modalContent) modalContent.scrollTop = 0;
                const firstError = modal.querySelector('.error-input');
                if (firstError) firstError.focus();
            }, 80);
        <?php endif; ?>
    })();
</script>

</div>
</main>
</body>

</html>