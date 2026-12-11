<?php
session_start();
require_once '../config/db_connection.php';

$pageTitle = 'Returns & Maintenance';
$activePage = 'mt';

// Protect Page (Must be logged in)
if (!isset($_SESSION['user_id']) || !isset($_SESSION['role'])) {
    header("Location: ../auth/login.php");
    exit();
}

$isAdmin = ($_SESSION['role'] === 'admin');
$user_id = $_SESSION['user_id'];
$errors = [];
$success = $_GET['msg'] ?? "";

// Handle Form Submissions (Create, Update, Delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // ==========================================
    // 1. CREATE & 2. UPDATE RECORD
    // ==========================================
    if ($action === 'add' || $action === 'edit') {
        $serial_number      = trim($_POST['serial_number'] ?? '');
        $equipment_id       = '';
        $rental_id          = $_POST['rental_id'] ?? '';
        $record_type        = $_POST['record_type'] ?? '';
        $date               = $_POST['date'] ?? '';
        $condition_found    = $_POST['condition_found'] ?? '';
        $maintenance_status = $_POST['maintenance_status'] ?? '';
        $repair_cost        = $_POST['repair_cost'] !== '' ? $_POST['repair_cost'] : 0;
        $notes              = trim($_POST['notes'] ?? '');

        // Validation
        if ($serial_number === '')      $errors[] = "Please select equipment.";
        else {
            $equipmentLookup = $pdo->prepare("SELECT equipment_id FROM equipment WHERE serial_number = ?");
            $equipmentLookup->execute([$serial_number]);
            $equipment_id = $equipmentLookup->fetchColumn();
            if ($equipment_id === false) $errors[] = "Selected equipment does not exist.";
        }
        if (empty($rental_id))          $errors[] = "Please select a linked rental.";
        if (empty($record_type))        $errors[] = "Please select record type.";
        if (empty($date))               $errors[] = "Please select date.";
        if (empty($condition_found))    $errors[] = "Please select condition found.";
        if (empty($maintenance_status)) $errors[] = "Please select status.";
        if ($repair_cost < 0)           $errors[] = "Repair cost cannot be negative.";

        // Prevent duplicate Return Inspection for the same rental
        if ($action === 'add' && $record_type === 'Return Inspection' && !empty($rental_id)) {
            $dupCheck = $pdo->prepare("SELECT maintenance_id FROM maintenance WHERE rental_id = ? AND record_type = 'Return Inspection'");
            $dupCheck->execute([$rental_id]);
            if ($dupCheck->fetch()) {
                $errors[] = "A return inspection record already exists for this rental.";
            }
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                if ($action === 'add') {
                    $sql = "INSERT INTO maintenance (equipment_id, user_id, rental_id, record_type, date, condition_found, repair_cost, notes, maintenance_status) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
                    $pdo->prepare($sql)->execute([$equipment_id, $user_id, $rental_id, $record_type, $date, $condition_found, $repair_cost, $notes, $maintenance_status]);
                    $success = "Maintenance record added successfully.";
                } else {
                    $id = $_POST['maintenance_id'];
                    $sql = "UPDATE maintenance 
                            SET equipment_id=?, user_id=?, rental_id=?, record_type=?, date=?, condition_found=?, repair_cost=?, notes=?, maintenance_status=? 
                            WHERE maintenance_id=?";
                    $pdo->prepare($sql)->execute([$equipment_id, $user_id, $rental_id, $record_type, $date, $condition_found, $repair_cost, $notes, $maintenance_status, $id]);
                    $success = "Maintenance record updated successfully.";
                }

                // Sync Equipment Status (Good or Completed -> available, else -> maintenance)
                $eq_status = ($condition_found === 'Good' || $maintenance_status === 'Completed') ? 'available' : 'maintenance';
                $pdo->prepare("UPDATE equipment SET equipment_status = ? WHERE equipment_id = ?")->execute([$eq_status, $equipment_id]);

                // Sync Linked Rental Status -> Returned
                $pdo->prepare("UPDATE rentals SET rental_status = 'Returned' WHERE rental_id = ?")->execute([$rental_id]);

                $pdo->commit();
                header("Location: manage_maintenance.php?msg=" . urlencode($success));
                exit();
            } catch (Exception $e) {
                $pdo->rollBack();
                $success = "";
                $errors[] = "Database error. Changes were rolled back.";
            }
        }
    }

    
    // ==========================================
    // 3. DELETE RECORD (Admin Only)
    // ==========================================
    if ($action === 'delete') {
        if (!$isAdmin) {
            die("Access Denied: Only Admin can delete records.");
        }
        $id = $_POST['maintenance_id'];
        $pdo->prepare("DELETE FROM maintenance WHERE maintenance_id = ?")->execute([$id]);
        $success = "Record deleted successfully.";
        header("Location: manage_maintenance.php?msg=" . urlencode($success));
        exit();
    }
}

// ==========================================
// 4. READ DATA FOR DROPDOWNS & TABLE
// ==========================================
$equipmentList = $pdo->query("SELECT equipment_id, serial_number, equipment_name, equipment_status FROM equipment ORDER BY serial_number")->fetchAll(PDO::FETCH_ASSOC);

$rentalList = $pdo->query("SELECT r.rental_id, r.cust_name, r.equipment_id, e.serial_number, e.equipment_name 
                           FROM rentals r 
                           JOIN equipment e ON r.equipment_id = e.equipment_id 
                           ORDER BY r.rental_id DESC")->fetchAll(PDO::FETCH_ASSOC);

$records = $pdo->query("SELECT m.*, e.equipment_name, e.serial_number, u.full_name, r.cust_name 
                        FROM maintenance m
                        LEFT JOIN equipment e ON m.equipment_id = e.equipment_id
                        LEFT JOIN users u ON m.user_id = u.user_id
                        LEFT JOIN rentals r ON m.rental_id = r.rental_id
                        ORDER BY m.maintenance_id DESC")->fetchAll(PDO::FETCH_ASSOC);

require_once '../includes/navigation.php';
?>
<!-- PAGE HEADER -->
<div class="hd">
    <div>
        <h1>Return &amp; Maintenance</h1>
        <div class="sub">Process returns, inspection reports, repair records and maintenance status.</div>
    </div>
    <button class="btn" onclick="openAddModal()">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
            <path d="M12 5v14M5 12h14" />
        </svg> New Record
    </button>
</div>

<!-- ALERT MESSAGES -->
<?php if (!empty($errors)): ?>
    <div style="background: #fee2e2; color: #991b1b; padding: 15px; margin-bottom: 20px; border-radius: 5px; border: 1px solid #fecaca;">
        <strong>Please fix the following errors:</strong>
        <ul style="margin-top: 5px; margin-bottom: 0; padding-left: 20px;">
            <?php foreach ($errors as $error): ?>
                <li><?= htmlspecialchars($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($success): ?>
    <div style="background: #dcfce7; color: #166534; padding: 15px; margin-bottom: 20px; border-radius: 5px; border: 1px solid #bbf7d0;">
        <?= htmlspecialchars($success) ?>
    </div>
<?php endif; ?>

<!-- SEARCH & FILTER TOOLBAR -->
<div class="tb">
    <div class="sw">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="11" cy="11" r="8"></circle>
            <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
        </svg>
        <input type="text" id="searchInput" class="in" placeholder="Search returns & maintenance...">
    </div>
    <div class="sp"></div>
    <select id="typeFilter" class="in">
        <option value="">All Type</option>
        <option value="Return Inspection">Return Inspection</option>
        <option value="Repair">Repair</option>
        <option value="Servicing">Servicing</option>
    </select>
    <select id="statusFilter" class="in">
        <option value="">All Status</option>
        <option value="In Progress">In Progress</option>
        <option value="Completed">Completed</option>
    </select>
</div>

<!-- RECORDS TABLE -->
<div class="tw">
    <table id="maintenanceTable">
        <thead>
            <tr>
                <th>ID</th>
                <th>Equipment</th>
                <th>Type</th>
                <th>Date</th>
                <th>Condition</th>
                <th>Cost</th>
                <th>Status</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            <?php if (count($records) > 0): ?>
                <?php foreach ($records as $row): ?>
                    <?php
                    $rowId = "det-" . $row['maintenance_id'];
                    $condBadge = ($row['condition_found'] == 'Good') ? 'G' : (($row['condition_found'] == 'Damaged') ? 'R' : 'Y');
                    $statBadge = ($row['maintenance_status'] == 'Completed') ? 'G' : 'Y';
                    ?>
                    <tr class="data-row" data-type="<?= htmlspecialchars($row['record_type']) ?>" data-status="<?= htmlspecialchars($row['maintenance_status']) ?>">
                        <td><span class="id">M-<?= str_pad($row['maintenance_id'], 3, '0', STR_PAD_LEFT) ?></span></td>
                        <td><?= htmlspecialchars($row['equipment_name']) ?> (<?= htmlspecialchars($row['serial_number'] ?? 'N/A') ?>)</td>
                        <td><?= htmlspecialchars($row['record_type']) ?></td>
                        <td><?= htmlspecialchars($row['date']) ?></td>
                        <td><span class="bd <?= $condBadge ?>"><?= htmlspecialchars($row['condition_found']) ?></span></td>
                        <td>RM <?= number_format($row['repair_cost'], 2) ?></td>
                        <td><span class="bd <?= $statBadge ?>"><?= htmlspecialchars($row['maintenance_status']) ?></span></td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="ic" title="Edit" onclick='openEditModal(<?= htmlspecialchars(json_encode($row), ENT_QUOTES, 'UTF-8') ?>)'>
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                    <path d="M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z" />
                                </svg>
                            </button>
                            <?php if ($isAdmin): ?>
                                <button class="ic x" title="Delete" onclick="openDeleteModal(<?= $row['maintenance_id'] ?>)">
                                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                        <path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                    </svg>
                                </button>
                            <?php endif; ?>
                            <button class="ic" title="Expand" onclick="toggleDetails('<?= $rowId ?>')">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                    <path d="M6 9l6 6 6-6" />
                                </svg>
                            </button>
                        </td>
                    </tr>
                    <!-- EXPANDABLE DETAILS ROW -->
                    <tr id="<?= $rowId ?>" class="expand-row" style="display:none; background:#f8fafc;">
                        <td colspan="8" style="padding:15px 20px; border-bottom:1px solid #e2e8f0;">
                            <div style="display:flex; gap:32px; align-items:flex-start; font-size:13px; color:#475569; flex-wrap:wrap;">
                                <div style="flex:1; min-width:160px;">
                                    <div style="font-weight:600; margin-bottom:2px;">Serial No &amp; Linked Rental</div>
                                    <div style="color:#64748b; font-size:12px; line-height:1.5;">
                                        <?= htmlspecialchars($row['serial_number'] ?? 'N/A') ?><br>
                                        Rental R-<?= htmlspecialchars($row['rental_id'] ?? 'N/A') ?>, <?= htmlspecialchars($row['cust_name'] ?? 'N/A') ?>
                                    </div>
                                </div>
                                <div style="flex:1; min-width:150px;">
                                    <div style="font-weight:600; margin-bottom:2px;">Recorded By</div>
                                    <div style="color:#64748b; font-size:12px;"><?= htmlspecialchars($row['full_name'] ?? 'Staff') ?></div>
                                </div>
                                <div style="flex:2; min-width:200px;">
                                    <div style="font-weight:600; margin-bottom:2px;">Inspection / Repair Notes</div>
                                    <div style="color:#64748b; font-size:12px; white-space:pre-line;"><?= htmlspecialchars($row['notes'] ?: 'No notes provided.') ?></div>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="8" class="emp" style="text-align:center; padding:20px;">No maintenance records found.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- ADD / EDIT MODAL -->
<div id="formModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.6); z-index:1000; align-items:center; justify-content:center; overflow-y:auto; padding:20px 0;">
    <div style="background:#fff; width:750px; max-width:95%; border-radius:12px; padding:30px; position:relative; font-family: 'Inter', sans-serif; box-shadow: 0 10px 25px rgba(0,0,0,0.1); max-height:90vh; overflow-y:auto;">
        <h2 id="modalTitle" style="margin-top:0; font-size:22px; font-weight:700; color:#0f172a; margin-bottom:25px; font-family: 'Inter', sans-serif;">New Return &amp; Maintenance</h2>
        <form method="POST" action="manage_maintenance.php" id="maintenanceForm">
            <input type="hidden" name="action" id="formAction" value="add">
            <input type="hidden" name="maintenance_id" id="formId" value="">

            <style>
                #formModal label {
                    font-size: 13px;
                    font-weight: 600;
                    color: #334155;
                    font-family: 'Inter', sans-serif;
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
                    font-family: 'Inter', sans-serif;
                    transition: border-color 0.2s, box-shadow 0.2s;
                    box-sizing: border-box;
                }

                #formModal input:focus,
                #formModal select:focus,
                #formModal textarea:focus {
                    outline: none;
                    border-color: #3b82f6;
                    background-color: #fff;
                    box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
                }

                #formModal select {
                    appearance: none;
                    background-image: url("data:image/svg+xml;charset=US-ASCII,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20width%3D%22292.4%22%20height%3D%22292.4%22%3E%3Cpath%20fill%3D%22%23475569%22%20d%3D%22M287%2069.4a17.6%2017.6%200%200%200-13-5.4H18.4c-5%200-9.3%201.8-12.9%205.4A17.6%2017.6%200%200%200%200%2082.2c0%205%201.8%209.3%205.4%2012.9l128%20127.9c3.6%203.6%207.8%205.4%2012.8%205.4s9.2-1.8%2012.8-5.4L287%2095c3.5-3.5%205.4-7.8%205.4-12.8%200-5-1.9-9.2-5.5-12.8z%22%2F%3E%3C%2Fsvg%3E");
                    background-repeat: no-repeat;
                    background-position: right 12px center;
                    background-size: 10px;
                    padding-right: 30px;
                }
            </style>

            <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom:20px;">
                <div>
                    <label>Equipment *</label>
                    <select name="serial_number" id="formEquipment" required>
                        <option value="">Select equipment...</option>
                        <?php foreach ($equipmentList as $eq): ?>
                            <option value="<?= htmlspecialchars($eq['serial_number'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($eq['equipment_name']) ?> (<?= htmlspecialchars($eq['serial_number']) ?>) (<?= htmlspecialchars($eq['equipment_status']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Linked Rental *</label>
                    <select name="rental_id" id="formRental" onchange="autoSelectEquipment()" required>
                        <option value="">Select rental...</option>
                        <?php foreach ($rentalList as $ren): ?>
                            <option value="<?= $ren['rental_id'] ?>" data-eq="<?= htmlspecialchars($ren['serial_number'], ENT_QUOTES, 'UTF-8') ?>">
                                R-<?= $ren['rental_id'] ?> <?= htmlspecialchars($ren['cust_name']) ?> (<?= htmlspecialchars($ren['equipment_name']) ?>, <?= htmlspecialchars($ren['serial_number']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Record Type *</label>
                    <select name="record_type" id="formType" required>
                        <option value="">Select...</option>
                        <option value="Return Inspection">Return Inspection</option>
                        <option value="Repair">Repair</option>
                        <option value="Servicing">Servicing</option>
                    </select>
                </div>
                <div>
                    <label>Date *</label>
                    <input type="date" name="date" id="formDate" required>
                </div>
                <div>
                    <label>Condition Found *</label>
                    <select name="condition_found" id="formCondition" required>
                        <option value="">Select...</option>
                        <option value="Good">Good</option>
                        <option value="Minor Damage">Minor Damage</option>
                        <option value="Damaged">Damaged</option>
                    </select>
                </div>
                <div>
                    <label>Status *</label>
                    <select name="maintenance_status" id="formStatus" required>
                        <option value="">Select...</option>
                        <option value="In Progress">In Progress</option>
                        <option value="Completed">Completed</option>
                    </select>
                </div>
                <div>
                    <label>Repair Cost (RM)</label>
                    <input type="number" step="0.01" min="0" name="repair_cost" id="formCost" placeholder="0.00">
                </div>
            </div>

            <div style="margin-bottom:20px;">
                <label>Inspection / Repair Notes</label>
                <textarea name="notes" id="formNotes" rows="4" style="resize:vertical;"></textarea>
            </div>

            <small style="color:#64748b; display:block; margin-bottom:25px;">
                Note: Good or Completed sets equipment to <strong>Available</strong>, otherwise <strong>Maintenance</strong>.
            </small>

            <div style="text-align:right; display:flex; justify-content:flex-end; gap:12px;">
                <button type="button" onclick="closeModal('formModal')" style="padding:10px 20px; background:#fff; border:1px solid #cbd5e1; color:#334155; border-radius:6px; cursor:pointer; font-weight:600; font-size:14px; font-family: 'Inter', sans-serif;">Cancel</button>
                <button type="submit" style="padding:10px 20px; background:#0f172a; color:#fff; border:none; border-radius:6px; cursor:pointer; font-weight:600; font-size:14px; font-family: 'Inter', sans-serif;">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- DELETE CONFIRMATION MODAL -->
<div id="deleteModal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(15,23,42,0.6); z-index:1000; align-items:center; justify-content:center;">
    <div style="background:#fff; width:450px; border-radius:12px; padding:25px; font-family: 'Inter', sans-serif; box-shadow: 0 10px 25px rgba(0,0,0,0.1);">
        <h2 style="margin-top:0; font-size:20px; font-weight:700; color:#0f172a;">Delete record?</h2>
        <p style="color:#475569; font-size:14px; margin-bottom:25px;"><span id="deleteLabel" style="font-weight:600; color:#0f172a;"></span> will be permanently removed. This cannot be undone.</p>
        <form method="POST" action="manage_maintenance.php">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="maintenance_id" id="deleteId" value="">
            <div style="display:flex; justify-content:flex-end; gap:12px;">
                <button type="button" onclick="closeModal('deleteModal')" style="padding:10px 20px; background:#fff; border:1px solid #cbd5e1; border-radius:6px; cursor:pointer; font-weight:600; color:#334155;">Cancel</button>
                <button type="submit" style="padding:10px 20px; background:#dc2626; color:#fff; border:none; border-radius:6px; cursor:pointer; font-weight:600;">Delete</button>
            </div>
        </form>
    </div>
</div>

<!-- JAVASCRIPT FOR MODALS & FILTERING -->
<script>
    function openModal(id) {
        document.getElementById(id).style.display = 'flex';
    }

    function closeModal(id) {
        document.getElementById(id).style.display = 'none';
    }

    function toggleDetails(id) {
        let row = document.getElementById(id);
        row.style.display = (row.style.display === 'none') ? 'table-row' : 'none';
    }

    function autoSelectEquipment() {
        let sel = document.getElementById('formRental');
        let eqId = sel.options[sel.selectedIndex].getAttribute('data-eq');
        if (eqId) document.getElementById('formEquipment').value = eqId;
    }

    function resetFormBorders() {
        var inputs = document.querySelectorAll('#formModal input, #formModal select, #formModal textarea');
        inputs.forEach(input => input.style.borderColor = '#cbd5e1');
    }

    function openAddModal() {
        document.getElementById('modalTitle').innerText = 'New Return & Maintenance';
        document.getElementById('formAction').value = 'add';
        document.getElementById('maintenanceForm').reset();
        document.getElementById('formId').value = '';
        document.getElementById('formDate').value = new Date().toISOString().split('T')[0];
        resetFormBorders();
        openModal('formModal');
    }

    function openEditModal(data) {
        document.getElementById('modalTitle').innerText = 'Edit Return & Maintenance';
        document.getElementById('formAction').value = 'edit';
        document.getElementById('formId').value = data.maintenance_id;
        document.getElementById('formEquipment').value = data.serial_number || '';
        document.getElementById('formType').value = data.record_type;
        document.getElementById('formRental').value = data.rental_id || '';
        document.getElementById('formDate').value = data.date;
        document.getElementById('formCondition').value = data.condition_found;
        document.getElementById('formStatus').value = data.maintenance_status;
        document.getElementById('formCost').value = data.repair_cost;
        document.getElementById('formNotes').value = data.notes || '';
        resetFormBorders();
        openModal('formModal');
    }

    function openDeleteModal(id) {
        document.getElementById('deleteId').value = id;
        document.getElementById('deleteLabel').innerText = 'M-' + String(id).padStart(3, '0');
        openModal('deleteModal');
    }

    document.addEventListener('DOMContentLoaded', function() {
        const searchInput = document.getElementById('searchInput');
        const typeFilter = document.getElementById('typeFilter');
        const statusFilter = document.getElementById('statusFilter');
        const tableRows = document.querySelectorAll('.data-row');

        function filterTable() {
            let search = searchInput.value.toLowerCase();
            let type = typeFilter.value;
            let status = statusFilter.value;

            tableRows.forEach(row => {
                let matchText = row.innerText.toLowerCase().includes(search);
                let matchType = !type || row.getAttribute('data-type') === type;
                let matchStatus = !status || row.getAttribute('data-status') === status;
                if (matchText && matchType && matchStatus) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                    let nextRow = row.nextElementSibling;
                    if (nextRow && nextRow.classList.contains('expand-row')) {
                        nextRow.style.display = 'none';
                    }
                }
            });
        }

        searchInput.addEventListener('keyup', filterTable);
        typeFilter.addEventListener('change', filterTable);
        statusFilter.addEventListener('change', filterTable);
    });

    document.getElementById('maintenanceForm').addEventListener('submit', function(e) {
        let isValid = true;
        const inputs = ['formEquipment', 'formRental', 'formType', 'formDate', 'formCondition', 'formStatus'];

        inputs.forEach(id => {
            let input = document.getElementById(id);
            if (!input.value.trim()) {
                input.style.borderColor = '#dc2626';
                isValid = false;
            } else {
                input.style.borderColor = '#cbd5e1';
            }
        });

        if (!isValid) {
            e.preventDefault();
            alert('Please fill in all required fields marked with *.');
        }
    });

    <?php if (!empty($errors) && isset($_POST['action']) && ($_POST['action'] == 'add' || $_POST['action'] == 'edit')): ?>
        document.addEventListener('DOMContentLoaded', function() {
            openModal('formModal');
        });
    <?php endif; ?>
</script>

</div>
</main>
</body>

</html>
