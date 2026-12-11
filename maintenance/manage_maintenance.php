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
        $equipment_id       = $_POST['equipment_id'] ?? '';
        $rental_id          = $_POST['rental_id'] ?? '';
        $record_type        = $_POST['record_type'] ?? '';
        $date               = $_POST['date'] ?? '';
        $condition_found    = $_POST['condition_found'] ?? '';
        $maintenance_status = $_POST['maintenance_status'] ?? '';
        $repair_cost        = $_POST['repair_cost'] !== '' ? $_POST['repair_cost'] : 0;
        $notes              = trim($_POST['notes'] ?? '');

        // Validation
        if (empty($equipment_id))       $errors[] = "Please select equipment.";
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
$equipmentList = $pdo->query("SELECT equipment_id, equipment_name, equipment_status FROM equipment ORDER BY equipment_id")->fetchAll(PDO::FETCH_ASSOC);

$rentalList = $pdo->query("SELECT r.rental_id, r.cust_name, r.equipment_id, e.equipment_name 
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
    <button class="btn" onclick="openAddModal()">+ New Record</button>
</div>

<!-- ALERT MESSAGES -->
<?php if (!empty($errors)): ?>
    <div style="background:#fee2e2; color:#991b1b; padding:12px; margin-bottom:15px; border-radius:6px;">
        <?= implode('<br>', array_map('htmlspecialchars', $errors)) ?>
    </div>
<?php endif; ?>

<?php if ($success): ?>
    <div style="background:#dcfce7; color:#166534; padding:12px; margin-bottom:15px; border-radius:6px;">
        <?= htmlspecialchars($success) ?>
    </div>
<?php endif; ?>

<!-- SEARCH & FILTER TOOLBAR -->
<div class="tb">
    <div class="sw">
        <input type="text" id="searchInput" class="in" placeholder="Search returns & maintenance..." onkeyup="filterTable()">
    </div>
    <div class="sp"></div>
    <select id="typeFilter" class="in" onchange="filterTable()">
        <option value="">All Type</option>
        <option value="Return Inspection">Return Inspection</option>
        <option value="Repair">Repair</option>
        <option value="Servicing">Servicing</option>
    </select>
    <select id="statusFilter" class="in" onchange="filterTable()">
        <option value="">All Status</option>
        <option value="In Progress">In Progress</option>
        <option value="Completed">Completed</option>
    </select>
</div>

<!-- RECORDS TABLE -->
<div class="tw">
    <table>
        <thead>
            <tr>
                <th>ID</th>
                <th>Equipment</th>
                <th>Type</th>
                <th>Date</th>
                <th>Condition</th>
                <th>Cost</th>
                <th>Status</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
            <?php if (count($records) > 0): ?>
                <?php foreach ($records as $row): ?>
                    <?php
                    $condBadge = ($row['condition_found'] == 'Good') ? 'G' : (($row['condition_found'] == 'Damaged') ? 'R' : 'Y');
                    $statBadge = ($row['maintenance_status'] == 'Completed') ? 'G' : 'Y';
                    ?>
                    <tr class="data-row" data-type="<?= $row['record_type'] ?>" data-status="<?= $row['maintenance_status'] ?>">
                        <td><span class="id">M-<?= str_pad($row['maintenance_id'], 3, '0', STR_PAD_LEFT) ?></span></td>
                        <td>EQ-<?= str_pad($row['equipment_id'], 3, '0', STR_PAD_LEFT) ?> · <?= htmlspecialchars($row['equipment_name']) ?></td>
                        <td><?= htmlspecialchars($row['record_type']) ?></td>
                        <td><?= htmlspecialchars($row['date']) ?></td>
                        <td><span class="bd <?= $condBadge ?>"><?= htmlspecialchars($row['condition_found']) ?></span></td>
                        <td>RM <?= number_format($row['repair_cost'], 2) ?></td>
                        <td><span class="bd <?= $statBadge ?>"><?= htmlspecialchars($row['maintenance_status']) ?></span></td>
                        <td style="text-align:right; white-space:nowrap;">
                            <button class="ic" title="Edit" onclick='openEditModal(<?= json_encode($row) ?>)'>✏️</button>
                            <?php if ($isAdmin): ?>
                                <button class="ic x" title="Delete" onclick="openDeleteModal(<?= $row['maintenance_id'] ?>)">🗑️</button>
                            <?php endif; ?>
                            <button class="ic" title="Details" onclick="toggleDetails('det-<?= $row['maintenance_id'] ?>')">▼</button>
                        </td>
                    </tr>
                    <!-- EXPANDABLE DETAILS ROW -->
                    <tr id="det-<?= $row['maintenance_id'] ?>" style="display:none; background:#f8fafc;">
                        <td colspan="8" style="padding:12px 20px; font-size:13px; color:#475569;">
                            <strong>Serial No:</strong> <?= htmlspecialchars($row['serial_number'] ?? 'N/A') ?> |
                            <strong>Linked Rental:</strong> R-<?= $row['rental_id'] ?> (<?= htmlspecialchars($row['cust_name'] ?? 'N/A') ?>) |
                            <strong>Recorded By:</strong> <?= htmlspecialchars($row['full_name'] ?? 'Staff') ?><br>
                            <strong>Notes:</strong> <?= htmlspecialchars($row['notes'] ?: 'No notes provided.') ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="8" style="text-align:center; padding:20px;">No records found.</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- ADD / EDIT MODAL -->
<div id="formModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.5); align-items:center; justify-content:center; z-index:1000;">
    <div style="background:#fff; width:600px; max-width:95%; padding:25px; border-radius:10px;">
        <h2 id="modalTitle" style="margin-top:0;">New · Return &amp; Maintenance</h2>
        <form method="POST">
            <input type="hidden" name="action" id="formAction" value="add">
            <input type="hidden" name="maintenance_id" id="formId">

            <label>Equipment *</label>
            <select name="equipment_id" id="formEquipment" class="in" style="width:100%; margin-bottom:12px;" required>
                <option value="">Select equipment...</option>
                <?php foreach ($equipmentList as $eq): ?>
                    <option value="<?= $eq['equipment_id'] ?>">
                        EQ-<?= str_pad($eq['equipment_id'], 3, '0', STR_PAD_LEFT) ?> · <?= htmlspecialchars($eq['equipment_name']) ?> (<?= $eq['equipment_status'] ?>)
                    </option>
                <?php endforeach; ?>
            </select>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:12px;">
                <div>
                    <label>Record Type *</label>
                    <select name="record_type" id="formType" class="in" style="width:100%;" required>
                        <option value="">Select...</option>
                        <option value="Return Inspection">Return Inspection</option>
                        <option value="Repair">Repair</option>
                        <option value="Servicing">Servicing</option>
                    </select>
                </div>
                <div>
                    <label>Linked Rental *</label>
                    <select name="rental_id" id="formRental" class="in" style="width:100%;" onchange="autoSelectEquipment()" required>
                        <option value="">Select rental...</option>
                        <?php foreach ($rentalList as $ren): ?>
                            <option value="<?= $ren['rental_id'] ?>" data-eq="<?= $ren['equipment_id'] ?>">
                                R-<?= $ren['rental_id'] ?> · <?= htmlspecialchars($ren['cust_name']) ?> (<?= htmlspecialchars($ren['equipment_name']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label>Date *</label>
                    <input type="date" name="date" id="formDate" class="in" style="width:100%;" required>
                </div>
                <div>
                    <label>Condition Found *</label>
                    <select name="condition_found" id="formCondition" class="in" style="width:100%;" required>
                        <option value="">Select...</option>
                        <option value="Good">Good</option>
                        <option value="Minor Damage">Minor Damage</option>
                        <option value="Damaged">Damaged</option>
                    </select>
                </div>
                <div>
                    <label>Status *</label>
                    <select name="maintenance_status" id="formStatus" class="in" style="width:100%;" required>
                        <option value="">Select...</option>
                        <option value="In Progress">In Progress</option>
                        <option value="Completed">Completed</option>
                    </select>
                </div>
                <div>
                    <label>Repair Cost (RM)</label>
                    <input type="number" step="0.01" min="0" name="repair_cost" id="formCost" class="in" style="width:100%;" placeholder="0.00">
                </div>
            </div>

            <label>Inspection / Repair Notes</label>
            <textarea name="notes" id="formNotes" rows="3" class="in" style="width:100%; margin-bottom:10px;"></textarea>

            <small style="color:#64748b; display:block; margin-bottom:15px;">
                Note: Good or Completed sets equipment to <b>Available</b>, otherwise <b>Maintenance</b>.
            </small>

            <div style="text-align:right;">
                <button type="button" onclick="closeModal('formModal')" class="in">Cancel</button>
                <button type="submit" class="btn">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- DELETE CONFIRMATION MODAL -->
<div id="deleteModal" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.5); align-items:center; justify-content:center; z-index:1000;">
    <div style="background:#fff; width:400px; padding:25px; border-radius:10px;">
        <h3 style="margin-top:0;">Delete record?</h3>
        <p>Are you sure you want to delete <strong id="deleteLabel"></strong>? This cannot be undone.</p>
        <form method="POST" style="text-align:right;">
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="maintenance_id" id="deleteId">
            <button type="button" onclick="closeModal('deleteModal')" class="in">Cancel</button>
            <button type="submit" class="btn" style="background:#dc2626;">Delete</button>
        </form>
    </div>
</div>

<!-- JAVASCRIPT FOR MODALS & FILTERING -->
<script>
    function openModal(id)  { document.getElementById(id).style.display = 'flex'; }
    function closeModal(id) { document.getElementById(id).style.display = 'none'; }

    function toggleDetails(id) {
        let row = document.getElementById(id);
        row.style.display = (row.style.display === 'none') ? 'table-row' : 'none';
    }

    function autoSelectEquipment() {
        let sel = document.getElementById('formRental');
        let eqId = sel.options[sel.selectedIndex].getAttribute('data-eq');
        if (eqId) document.getElementById('formEquipment').value = eqId;
    }

    function openAddModal() {
        document.getElementById('modalTitle').innerText = 'New · Return & Maintenance';
        document.getElementById('formAction').value = 'add';
        document.getElementById('formId').value = '';
        document.getElementById('formEquipment').value = '';
        document.getElementById('formType').value = '';
        document.getElementById('formRental').value = '';
        document.getElementById('formDate').value = new Date().toISOString().split('T')[0];
        document.getElementById('formCondition').value = '';
        document.getElementById('formStatus').value = '';
        document.getElementById('formCost').value = '';
        document.getElementById('formNotes').value = '';
        openModal('formModal');
    }

    function openEditModal(data) {
        document.getElementById('modalTitle').innerText = 'Edit · Return & Maintenance';
        document.getElementById('formAction').value = 'edit';
        document.getElementById('formId').value = data.maintenance_id;
        document.getElementById('formEquipment').value = data.equipment_id;
        document.getElementById('formType').value = data.record_type;
        document.getElementById('formRental').value = data.rental_id || '';
        document.getElementById('formDate').value = data.date;
        document.getElementById('formCondition').value = data.condition_found;
        document.getElementById('formStatus').value = data.maintenance_status;
        document.getElementById('formCost').value = data.repair_cost;
        document.getElementById('formNotes').value = data.notes || '';
        openModal('formModal');
    }

    function openDeleteModal(id) {
        document.getElementById('deleteId').value = id;
        document.getElementById('deleteLabel').innerText = 'M-' + String(id).padStart(3, '0');
        openModal('deleteModal');
    }

    function filterTable() {
        let search = document.getElementById('searchInput').value.toLowerCase();
        let type   = document.getElementById('typeFilter').value;
        let status = document.getElementById('statusFilter').value;

        document.querySelectorAll('.data-row').forEach(row => {
            let matchText   = row.innerText.toLowerCase().includes(search);
            let matchType   = !type || row.getAttribute('data-type') === type;
            let matchStatus = !status || row.getAttribute('data-status') === status;
            row.style.display = (matchText && matchType && matchStatus) ? '' : 'none';
        });
    }
</script>

</div>
</main>
</body>
</html>
