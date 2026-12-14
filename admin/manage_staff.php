<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';
require_once __DIR__ . '/../config/iot.php';

sendSecurityHeaders();
initSession();
requireAuth('admin');

$db = Database::getInstance();
ensureIotTables($db);

$assignUidParam = normalizeRfidUid(isset($_GET['assign_uid']) ? (string)$_GET['assign_uid'] : null);

$successMsg = '';
$errorMsg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !validateCsrfToken($_POST['csrf_token'])) {
        $errorMsg = "Invalid CSRF token.";
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'add') {
            $username = trim($_POST['username'] ?? '');
            $fullName = trim($_POST['full_name'] ?? '');
            $password = $_POST['password'] ?? '';
            $role = $_POST['role'] ?? 'cashier';
            $rfidRaw = trim((string)($_POST['rfid_uid'] ?? ''));
            $rfidUid = $rfidRaw === '' ? null : normalizeRfidUid($rfidRaw);

            if (!preg_match('/^[a-zA-Z0-9_]{3,50}$/', $username)) {
                $errorMsg = "Username must be 3-50 alphanumeric characters.";
            } elseif (strlen($password) < 8) {
                $errorMsg = "Password must be at least 8 characters.";
            } elseif (empty($fullName)) {
                $errorMsg = "Full name is required.";
            } elseif (!in_array($role, ['admin', 'cashier'])) {
                $errorMsg = "Invalid role.";
            } elseif ($rfidRaw !== '' && $rfidUid === null) {
                $errorMsg = "Invalid RFID Card UID format. Use hex bytes like 33 50 70 21.";
            } else {
                // Check if username exists
                $stmt = $db->prepare("SELECT id FROM users WHERE username = ?");
                $stmt->execute([$username]);
                if ($stmt->fetch()) {
                    $errorMsg = "Username already exists.";
                } else {
                    if ($rfidUid !== null) {
                        $rfidCheck = $db->prepare("SELECT user_id FROM staff_rfid_cards WHERE rfid_uid = ?");
                        $rfidCheck->execute([$rfidUid]);
                        if ($rfidCheck->fetch()) {
                            $errorMsg = "That RFID Card UID is already assigned to another staff member.";
                        }
                    }

                    if ($errorMsg === '') {
                        $hash = password_hash($password, PASSWORD_BCRYPT);
                        $stmt = $db->prepare("INSERT INTO users (username, password_hash, full_name, role) VALUES (?, ?, ?, ?)");
                        if ($stmt->execute([$username, $hash, $fullName, $role])) {
                            $newStaffId = (int)$db->lastInsertId();
                            if ($rfidUid !== null) {
                                $cardIns = $db->prepare("INSERT INTO staff_rfid_cards (user_id, rfid_uid) VALUES (?, ?) ON DUPLICATE KEY UPDATE rfid_uid = VALUES(rfid_uid)");
                                $cardIns->execute([$newStaffId, $rfidUid]);
                            }
                            logAuditEvent(
                                'STAFF',
                                'STAFF_CREATE',
                                sprintf("Created new %s account @%s (%s).", strtoupper($role), $username, $fullName),
                                'SUCCESS',
                                "User @{$username}",
                                ['staff_id' => $newStaffId, 'username' => $username, 'full_name' => $fullName, 'role' => $role, 'rfid_uid' => $rfidUid]
                            );
                            $successMsg = "Staff member added successfully.";
                        } else {
                            $errorMsg = "Failed to add staff member.";
                        }
                    }
                }
            }
        } elseif ($action === 'edit') {
            $id = (int)($_POST['user_id'] ?? 0);
            $fullName = trim($_POST['full_name'] ?? '');
            $password = $_POST['password'] ?? '';
            $role = $_POST['role'] ?? 'cashier';
            $hasRfidField = array_key_exists('rfid_uid', $_POST);
            $rfidRaw = trim((string)($_POST['rfid_uid'] ?? ''));
            $rfidUid = $rfidRaw === '' ? null : normalizeRfidUid($rfidRaw);

            if (empty($fullName)) {
                $errorMsg = "Full name is required.";
            } elseif (!in_array($role, ['admin', 'cashier'])) {
                $errorMsg = "Invalid role.";
            } elseif ($id === (int)$_SESSION['user_id'] && $role !== 'admin') {
                $errorMsg = "You cannot remove administrator privileges from your own account.";
            } elseif ($hasRfidField && $rfidRaw !== '' && $rfidUid === null) {
                $errorMsg = "Invalid RFID Card UID format. Use hex bytes like 33 50 70 21.";
            } elseif ($id > 0) {
                if ($hasRfidField && $rfidUid !== null) {
                    $rfidCheck = $db->prepare("SELECT user_id FROM staff_rfid_cards WHERE rfid_uid = ? AND user_id <> ?");
                    $rfidCheck->execute([$rfidUid, $id]);
                    if ($rfidCheck->fetch()) {
                        $errorMsg = "That RFID Card UID is already assigned to another staff member.";
                    }
                }

                if ($errorMsg === '') {
                    if (!empty($password)) {
                        if (strlen($password) < 8) {
                            $errorMsg = "Password must be at least 8 characters.";
                        } else {
                            $hash = password_hash($password, PASSWORD_BCRYPT);
                            $stmt = $db->prepare("UPDATE users SET full_name = ?, role = ?, password_hash = ? WHERE id = ?");
                            if ($stmt->execute([$fullName, $role, $hash, $id])) {
                                if ($hasRfidField) {
                                    if ($rfidUid !== null) {
                                        $cardUp = $db->prepare("INSERT INTO staff_rfid_cards (user_id, rfid_uid) VALUES (?, ?) ON DUPLICATE KEY UPDATE rfid_uid = VALUES(rfid_uid)");
                                        $cardUp->execute([$id, $rfidUid]);
                                    } else {
                                        $cardDel = $db->prepare("DELETE FROM staff_rfid_cards WHERE user_id = ?");
                                        $cardDel->execute([$id]);
                                    }
                                }
                                logAuditEvent(
                                    'STAFF',
                                    'STAFF_UPDATE',
                                    sprintf("Updated staff account #%d (%s, role: %s) and reset password.", $id, $fullName, strtoupper($role)),
                                    'WARNING',
                                    "User #{$id}",
                                    ['staff_id' => $id, 'full_name' => $fullName, 'role' => $role, 'password_reset' => true, 'rfid_uid' => $rfidUid]
                                );
                                $successMsg = "Staff member updated successfully with new password.";
                            } else {
                                $errorMsg = "Failed to update staff member.";
                            }
                        }
                    } else {
                        $stmt = $db->prepare("UPDATE users SET full_name = ?, role = ? WHERE id = ?");
                        if ($stmt->execute([$fullName, $role, $id])) {
                            if ($hasRfidField) {
                                if ($rfidUid !== null) {
                                    $cardUp = $db->prepare("INSERT INTO staff_rfid_cards (user_id, rfid_uid) VALUES (?, ?) ON DUPLICATE KEY UPDATE rfid_uid = VALUES(rfid_uid)");
                                    $cardUp->execute([$id, $rfidUid]);
                                } else {
                                    $cardDel = $db->prepare("DELETE FROM staff_rfid_cards WHERE user_id = ?");
                                    $cardDel->execute([$id]);
                                }
                            }
                            logAuditEvent(
                                'STAFF',
                                'STAFF_UPDATE',
                                sprintf("Updated staff account #%d (%s, role: %s).", $id, $fullName, strtoupper($role)),
                                'INFO',
                                "User #{$id}",
                                ['staff_id' => $id, 'full_name' => $fullName, 'role' => $role, 'password_reset' => false, 'rfid_uid' => $rfidUid]
                            );
                            $successMsg = "Staff member updated successfully.";
                        } else {
                            $errorMsg = "Failed to update staff member.";
                        }
                    }
                }
            } else {
                $errorMsg = "Invalid user ID.";
            }
        } elseif ($action === 'toggle_status') {
            $id = (int)($_POST['user_id'] ?? 0);

            if ($id === (int)$_SESSION['user_id']) {
                $errorMsg = "You cannot deactivate your own account.";
            } elseif ($id > 0) {
                $stmt = $db->prepare("UPDATE users SET is_active = NOT is_active WHERE id = ?");
                if ($stmt->execute([$id])) {
                    $stStmt = $db->prepare("SELECT username, full_name, is_active FROM users WHERE id = ?");
                    $stStmt->execute([$id]);
                    $stRow = $stStmt->fetch(PDO::FETCH_ASSOC);
                    $isNowActive = (int)($stRow['is_active'] ?? 0) === 1;
                    $targetUser = (string)($stRow['username'] ?? "user#{$id}");
                    logAuditEvent(
                        'STAFF',
                        'STAFF_TOGGLE_STATUS',
                        sprintf("%s staff account @%s (%s).", $isNowActive ? 'Reactivated' : 'Deactivated', $targetUser, $stRow['full_name'] ?? ''),
                        $isNowActive ? 'SUCCESS' : 'DANGER',
                        "User @{$targetUser}",
                        ['staff_id' => $id, 'username' => $targetUser, 'is_active' => $isNowActive ? 1 : 0]
                    );
                    $successMsg = "Staff status updated successfully.";
                } else {
                    $errorMsg = "Failed to update staff status.";
                }
            } else {
                $errorMsg = "Invalid user ID.";
            }
        }
    }
}

// Fetch all users with optional bound RFID UID
$stmt = $db->query("
    SELECT u.*, c.rfid_uid
    FROM users u
    LEFT JOIN staff_rfid_cards c ON c.user_id = u.id
    ORDER BY u.role, u.username
");
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = "Manage Staff - Nature's Touch";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<?php
$staffTotalCount = count($users);
$staffActiveCount = 0;
$staffAdminCount = 0;
$staffCashierCount = 0;
foreach ($users as $uSummary) {
    if (!empty($uSummary['is_active'])) $staffActiveCount++;
    if (($uSummary['role'] ?? '') === 'admin') {
        $staffAdminCount++;
    } else {
        $staffCashierCount++;
    }
}
?>
<div class="container-fluid px-0">
    <div class="admin-page-header admin-anim-1 d-flex flex-column flex-md-row justify-content-between align-items-md-center">
        <div>
            <h2 class="mb-1">Staff Accounts</h2>
            <p class="text-nt-muted small mb-0">
                <span class="admin-live-dot" aria-hidden="true"></span><?= $staffActiveCount ?> active of <?= $staffTotalCount ?> team member<?= $staffTotalCount === 1 ? '' : 's' ?> &bull; Role &amp; credential controls
            </p>
        </div>
        <div class="mt-3 mt-md-0 d-grid d-sm-flex">
            <button type="button" class="btn btn-garden btn-sm shadow-xs d-inline-flex align-items-center justify-content-center gap-1" data-bs-toggle="modal" data-bs-target="#addStaffModal">
                <i class="bi bi-person-plus"></i><span>Add Staff Member</span>
            </button>
        </div>
    </div>

    <!-- Staff Summary Strip -->
    <div class="row g-3 mb-4">
        <div class="col-4 col-md-4 admin-anim-1">
            <div class="staff-stat-card">
                <div class="staff-stat-icon staff-stat-primary"><i class="bi bi-people-fill"></i></div>
                <div>
                    <div class="staff-stat-label">Total Staff</div>
                    <div class="staff-stat-value font-monospace tabular-nums"><?= $staffTotalCount ?></div>
                </div>
            </div>
        </div>
        <div class="col-4 col-md-4 admin-anim-2">
            <div class="staff-stat-card">
                <div class="staff-stat-icon staff-stat-gold"><i class="bi bi-shield-fill-check"></i></div>
                <div>
                    <div class="staff-stat-label">Admins</div>
                    <div class="staff-stat-value font-monospace tabular-nums"><?= $staffAdminCount ?></div>
                </div>
            </div>
        </div>
        <div class="col-4 col-md-4 admin-anim-3">
            <div class="staff-stat-card">
                <div class="staff-stat-icon staff-stat-sage"><i class="bi bi-person-badge-fill"></i></div>
                <div>
                    <div class="staff-stat-label">Cashiers</div>
                    <div class="staff-stat-value font-monospace tabular-nums"><?= $staffCashierCount ?></div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($assignUidParam !== null): ?>
    <div class="alert alert-success border d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2 mb-3 rounded-3 shadow-2xs" role="alert">
        <div class="small">
            <i class="bi bi-credit-card-2-front-fill me-2 text-nt-primary"></i>
            Ready to bind RFID card <code class="fw-bold text-nt-dark"><?= sanitize($assignUidParam) ?></code> &mdash; click <strong>Edit</strong> on any staff row below (or <strong>Add Staff Member</strong>) to assign it.
        </div>
        <a href="<?= sanitize($basePath) ?>/admin/manage_staff.php" class="btn btn-sm btn-outline-garden-dark text-nowrap">Dismiss</a>
    </div>
    <?php endif; ?>

    <!-- Staff Table -->
    <div class="card card-garden mobile-card-wrapper admin-anim-4">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-garden table-hover align-middle mb-0" id="staffTable">
                    <thead>
                        <tr>
                            <th class="ps-4">#</th>
                            <th>Username</th>
                            <th>Full Name</th>
                            <th>Role</th>
                            <th>Status</th>
                            <th>Last Login</th>
                            <th>Created</th>
                            <th class="pe-4 text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $count = 1; foreach ($users as $user):
                            $nameWords = explode(' ', trim((string)$user['full_name']));
                            $initials = '';
                            foreach ($nameWords as $nw) {
                                if ($nw !== '') {
                                    $initials .= mb_substr($nw, 0, 1);
                                    if (mb_strlen($initials) >= 2) break;
                                }
                            }
                            $initials = strtoupper($initials ?: 'U');
                            $isAdminRole = ($user['role'] === 'admin');
                            $userRfid = trim((string)($user['rfid_uid'] ?? ''));
                        ?>
                        <tr class="staff-row">
                            <td class="staff-td-num ps-4 align-middle text-nt-muted font-monospace"><?= $count++ ?></td>
                            <td class="staff-td-user align-middle">
                                <div class="d-flex align-items-center gap-2">
                                    <span class="staff-monogram <?= $isAdminRole ? 'role-admin' : 'role-cashier' ?>" aria-hidden="true"><?= sanitize($initials) ?></span>
                                    <div>
                                        <span class="fw-bold text-nt-dark font-monospace d-block">@<?= sanitize($user['username']) ?></span>
                                        <?php if ($userRfid !== ''): ?>
                                            <span class="badge nt-badge-neutral font-monospace" style="font-size: 0.65rem;" title="Bound RFID Card UID"><i class="bi bi-credit-card-2-front me-1 text-nt-primary"></i><?= sanitize($userRfid) ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td class="staff-td-name align-middle fw-semibold text-nt-dark"><?= sanitize($user['full_name']) ?></td>
                            <td class="staff-td-role align-middle">
                                <?php if ($isAdminRole): ?>
                                    <span class="badge nt-badge-gold rounded-pill"><i class="bi bi-shield-fill me-1"></i>Admin</span>
                                <?php else: ?>
                                    <span class="badge nt-badge-sage rounded-pill"><i class="bi bi-person-badge me-1"></i>Cashier</span>
                                <?php endif; ?>
                            </td>
                            <td class="staff-td-status align-middle">
                                <?php if ($user['is_active']): ?>
                                    <span class="badge badge-available">Active</span>
                                <?php else: ?>
                                    <span class="badge nt-badge-danger rounded-pill">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td class="staff-td-login align-middle text-nt-muted small font-monospace tabular-nums">
                                <?= $user['last_login'] ? date('M j, Y h:i A', strtotime($user['last_login'])) : 'Never' ?>
                            </td>
                            <td class="staff-td-created align-middle text-nt-muted small font-monospace tabular-nums">
                                <?= date('M j, Y', strtotime($user['created_at'])) ?>
                            </td>
                            <td class="staff-td-actions pe-4 align-middle text-end">
                                <button type="button" class="btn btn-sm btn-outline-garden-dark me-1 edit-btn"
                                        onclick="editStaff(this)"
                                        data-id="<?= $user['id'] ?>"
                                        data-username="<?= sanitize($user['username']) ?>"
                                        data-fullname="<?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-role="<?= $user['role'] ?>"
                                        data-rfid="<?= sanitize($assignUidParam !== null && $userRfid === '' ? $assignUidParam : $userRfid) ?>"
                                        title="Edit Staff Member" aria-label="Edit <?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?>">
                                    <i class="bi bi-pencil"></i>
                                </button>

                                <?php if ((int)$user['id'] !== (int)$_SESSION['user_id']): ?>
                                    <button type="button" class="btn btn-sm <?= $user['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>"
                                            data-id="<?= (int)$user['id'] ?>"
                                            data-fullname="<?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?>"
                                            data-active="<?= $user['is_active'] ? '1' : '0' ?>"
                                            onclick="handleToggleStatus(this)"
                                            title="<?= $user['is_active'] ? 'Deactivate' : 'Activate' ?>"
                                            aria-label="<?= $user['is_active'] ? 'Deactivate' : 'Activate' ?> <?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="bi <?= $user['is_active'] ? 'bi-person-x' : 'bi-person-check' ?>"></i>
                                    </button>
                                <?php else: ?>
                                    <button type="button" class="btn btn-sm btn-outline-secondary disabled" title="Cannot modify own status" aria-label="Cannot modify own status">
                                        <i class="bi bi-person-slash"></i>
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($users)): ?>
                            <tr>
                                <td colspan="8" class="text-center py-5 text-nt-muted">No staff found.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- Add Staff Modal -->
<div class="modal fade" id="addStaffModal" tabindex="-1" aria-labelledby="addStaffModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="addStaffModalLabel"><i class="bi bi-person-plus me-2 text-nt-gold"></i>Add Staff Member</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="" id="addStaffForm">
                <?= csrfInputField() ?>
                <input type="hidden" name="action" value="add">
                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <label for="addUsername" class="form-label">Username</label>
                        <input type="text" class="form-control" id="addUsername" name="username" required minlength="3" maxlength="50" pattern="[a-zA-Z0-9_]+">
                        <div class="form-text">Alphanumeric and underscores only, 3&ndash;50 characters.</div>
                    </div>
                    <div class="mb-3">
                        <label for="addFullName" class="form-label">Full Name</label>
                        <input type="text" class="form-control" id="addFullName" name="full_name" required maxlength="100">
                    </div>
                    <div class="mb-3">
                        <label for="addPassword" class="form-label">Password</label>
                        <input type="password" class="form-control" id="addPassword" name="password" required minlength="8" autocomplete="new-password">
                    </div>
                    <div class="mb-3">
                        <label for="addConfirmPassword" class="form-label">Confirm Password</label>
                        <input type="password" class="form-control" id="addConfirmPassword" required minlength="8" autocomplete="new-password">
                        <div class="invalid-feedback">Passwords do not match.</div>
                    </div>
                    <div class="mb-3">
                        <label for="addRole" class="form-label">Role</label>
                        <select class="form-select" id="addRole" name="role" required>
                            <option value="cashier" selected>Cashier</option>
                            <option value="admin">Admin</option>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label for="addRfidUid" class="form-label"><i class="bi bi-credit-card-2-front me-1 text-nt-primary"></i>RFID Card UID <span class="text-nt-muted fw-normal">(Optional)</span></label>
                        <input type="text" class="form-control font-monospace text-uppercase" id="addRfidUid" name="rfid_uid" maxlength="32" placeholder="e.g. 33 50 70 21" value="<?= sanitize($assignUidParam ?? '') ?>">
                        <div class="form-text">Hex UID from the ESP32 RFID reader for contactless Time In / Time Out.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm">Add Staff Member</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Staff Modal -->
<div class="modal fade" id="editStaffModal" tabindex="-1" aria-labelledby="editStaffModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="editStaffModalLabel"><i class="bi bi-pencil-square me-2 text-nt-gold"></i>Edit Staff Member</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="">
                <?= csrfInputField() ?>
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="user_id" id="editUserId">
                <div class="modal-body p-4 bg-warm-surface">
                    <div class="mb-3">
                        <label for="editUsername" class="form-label">Username</label>
                        <input type="text" class="form-control bg-parchment font-monospace" id="editUsername" readonly disabled>
                        <div class="form-text">Username cannot be changed.</div>
                    </div>
                    <div class="mb-3">
                        <label for="editFullName" class="form-label">Full Name</label>
                        <input type="text" class="form-control" id="editFullName" name="full_name" required maxlength="100">
                    </div>
                    <div class="mb-3">
                        <label for="editPassword" class="form-label">New Password</label>
                        <input type="password" class="form-control" id="editPassword" name="password" minlength="8" autocomplete="new-password">
                        <div class="form-text">Leave blank to keep current password. Minimum 8 characters.</div>
                    </div>
                    <div class="mb-3">
                        <label for="editRole" class="form-label">Role</label>
                        <select class="form-select" id="editRole" name="role" required>
                            <option value="cashier">Cashier</option>
                            <option value="admin">Admin</option>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label for="editRfidUid" class="form-label"><i class="bi bi-credit-card-2-front me-1 text-nt-primary"></i>RFID Card UID <span class="text-nt-muted fw-normal">(Optional)</span></label>
                        <input type="text" class="form-control font-monospace text-uppercase" id="editRfidUid" name="rfid_uid" maxlength="32" placeholder="e.g. 33 50 70 21">
                        <div class="form-text">Leave blank to unbind RFID card from this account.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-garden-dark btn-sm" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden btn-sm">Update Staff</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Hidden Toggle Form -->
<form id="toggleStatusForm" method="POST" action="" style="display: none;">
    <?= csrfInputField() ?>
    <input type="hidden" name="action" value="toggle_status">
    <input type="hidden" name="user_id" id="toggleUserId">
</form>

<script>
    // Notifications
    <?php if ($successMsg): ?>
        document.addEventListener('DOMContentLoaded', function() {
            Swal.fire({
                icon: 'success',
                title: 'Success',
                text: '<?= addslashes($successMsg) ?>',
                timer: 2000,
                showConfirmButton: false
            });
        });
    <?php endif; ?>

    <?php if ($errorMsg): ?>
        document.addEventListener('DOMContentLoaded', function() {
            Swal.fire({
                icon: 'error',
                title: 'Error',
                text: '<?= addslashes($errorMsg) ?>'
            });
        });
    <?php endif; ?>

    // Password Match Validation
    document.getElementById('addStaffForm').addEventListener('submit', function(e) {
        const pwd = document.getElementById('addPassword').value;
        const confirm = document.getElementById('addConfirmPassword').value;

        if (pwd !== confirm) {
            e.preventDefault();
            document.getElementById('addConfirmPassword').classList.add('is-invalid');
        } else {
            document.getElementById('addConfirmPassword').classList.remove('is-invalid');
        }
    });

    // Edit Staff
    function editStaff(button) {
        document.getElementById('editUserId').value = button.getAttribute('data-id');
        document.getElementById('editUsername').value = button.getAttribute('data-username');
        document.getElementById('editFullName').value = button.getAttribute('data-fullname');
        document.getElementById('editRole').value = button.getAttribute('data-role');
        document.getElementById('editPassword').value = '';
        var rfidInput = document.getElementById('editRfidUid');
        if (rfidInput) {
            rfidInput.value = button.getAttribute('data-rfid') || '';
        }

        var editModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('editStaffModal'));
        editModal.show();
    }

    function handleToggleStatus(btn) {
        const userId = parseInt(btn.getAttribute('data-id'), 10);
        const name = btn.getAttribute('data-fullname');
        const isActive = btn.getAttribute('data-active') === '1';
        toggleStatus(userId, name, isActive);
    }

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // Toggle Status
    function toggleStatus(userId, name, isActive) {
        const actionText = isActive ? 'deactivate' : 'activate';
        const newStatus = isActive ? 'inactive' : 'active';

        Swal.fire({
            title: `Are you sure?`,
            html: `You are about to <strong>${actionText}</strong> ${escapeHtml(name)}'s account.`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: isActive ? '#B83232' : '#1E6B45',
            cancelButtonColor: '#5A655C',
            confirmButtonText: `Yes, ${actionText} it!`
        }).then((result) => {
            if (result.isConfirmed) {
                document.getElementById('toggleUserId').value = userId;
                document.getElementById('toggleStatusForm').submit();
            }
        });
    }
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
