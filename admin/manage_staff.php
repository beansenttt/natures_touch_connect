<?php declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/security.php';
require_once __DIR__ . '/../config/rate_limiter.php';

sendSecurityHeaders();
initSession();
requireAuth('admin');

$db = Database::getInstance();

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
            
            if (!preg_match('/^[a-zA-Z0-9_]{3,50}$/', $username)) {
                $errorMsg = "Username must be 3-50 alphanumeric characters.";
            } elseif (strlen($password) < 8) {
                $errorMsg = "Password must be at least 8 characters.";
            } elseif (empty($fullName)) {
                $errorMsg = "Full name is required.";
            } elseif (!in_array($role, ['admin', 'cashier'])) {
                $errorMsg = "Invalid role.";
            } else {
                // Check if username exists
                $stmt = $db->prepare("SELECT id FROM users WHERE username = ?");
                $stmt->execute([$username]);
                if ($stmt->fetch()) {
                    $errorMsg = "Username already exists.";
                } else {
                    $hash = password_hash($password, PASSWORD_BCRYPT);
                    $stmt = $db->prepare("INSERT INTO users (username, password_hash, full_name, role) VALUES (?, ?, ?, ?)");
                    if ($stmt->execute([$username, $hash, $fullName, $role])) {
                        $newStaffId = (int)$db->lastInsertId();
                        logAuditEvent(
                            'STAFF',
                            'STAFF_CREATE',
                            sprintf("Created new %s account @%s (%s).", strtoupper($role), $username, $fullName),
                            'SUCCESS',
                            "User @{$username}",
                            ['staff_id' => $newStaffId, 'username' => $username, 'full_name' => $fullName, 'role' => $role]
                        );
                        $successMsg = "Staff member added successfully.";
                    } else {
                        $errorMsg = "Failed to add staff member.";
                    }
                }
            }
        } elseif ($action === 'edit') {
            $id = (int)($_POST['user_id'] ?? 0);
            $fullName = trim($_POST['full_name'] ?? '');
            $password = $_POST['password'] ?? '';
            $role = $_POST['role'] ?? 'cashier';
            
            if (empty($fullName)) {
                $errorMsg = "Full name is required.";
            } elseif (!in_array($role, ['admin', 'cashier'])) {
                $errorMsg = "Invalid role.";
            } elseif ($id === (int)$_SESSION['user_id'] && $role !== 'admin') {
                $errorMsg = "You cannot remove administrator privileges from your own account.";
            } elseif ($id > 0) {
                if (!empty($password)) {
                    if (strlen($password) < 8) {
                        $errorMsg = "Password must be at least 8 characters.";
                    } else {
                        $hash = password_hash($password, PASSWORD_BCRYPT);
                        $stmt = $db->prepare("UPDATE users SET full_name = ?, role = ?, password_hash = ? WHERE id = ?");
                        if ($stmt->execute([$fullName, $role, $hash, $id])) {
                            logAuditEvent(
                                'STAFF',
                                'STAFF_UPDATE',
                                sprintf("Updated staff account #%d (%s, role: %s) and reset password.", $id, $fullName, strtoupper($role)),
                                'WARNING',
                                "User #{$id}",
                                ['staff_id' => $id, 'full_name' => $fullName, 'role' => $role, 'password_reset' => true]
                            );
                            $successMsg = "Staff member updated successfully with new password.";
                        } else {
                            $errorMsg = "Failed to update staff member.";
                        }
                    }
                } else {
                    $stmt = $db->prepare("UPDATE users SET full_name = ?, role = ? WHERE id = ?");
                    if ($stmt->execute([$fullName, $role, $id])) {
                        logAuditEvent(
                            'STAFF',
                            'STAFF_UPDATE',
                            sprintf("Updated staff account #%d (%s, role: %s).", $id, $fullName, strtoupper($role)),
                            'INFO',
                            "User #{$id}",
                            ['staff_id' => $id, 'full_name' => $fullName, 'role' => $role, 'password_reset' => false]
                        );
                        $successMsg = "Staff member updated successfully.";
                    } else {
                        $errorMsg = "Failed to update staff member.";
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

// Fetch all users
$stmt = $db->query("SELECT * FROM users ORDER BY role, username");
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = "Manage Staff - Nature's Touch";
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/navbar.php';
?>

<div class="container-fluid px-0">
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 pb-2 border-bottom">
        <div>
            <h2 class="h3 fw-bold text-nt-dark mb-1">Staff Accounts</h2>
            <p class="text-muted small mb-0">Manage cashier and admin accounts, permissions, and security credentials.</p>
        </div>
        <div class="mt-3 mt-md-0">
            <button class="btn btn-garden shadow-sm" data-bs-toggle="modal" data-bs-target="#addStaffModal">
                <i class="bi bi-person-plus me-1"></i> Add Staff Member
            </button>
        </div>
    </div>

    <!-- Staff Table -->
    <div class="card card-garden shadow-sm border mobile-card-wrapper">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover table-garden mb-0" id="staffTable">
                    <thead>
                        <tr>
                            <th class="px-4 py-3">#</th>
                            <th class="py-3">Username</th>
                            <th class="py-3">Full Name</th>
                            <th class="py-3">Role</th>
                            <th class="py-3">Status</th>
                            <th class="py-3">Last Login</th>
                            <th class="py-3">Created</th>
                            <th class="px-4 py-3 text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $count = 1; foreach ($users as $user): ?>
                        <tr class="staff-row">
                            <td class="staff-td-num px-4 align-middle"><?= $count++ ?></td>
                            <td class="staff-td-user align-middle fw-bold"><?= sanitize($user['username']) ?></td>
                            <td class="staff-td-name align-middle"><?= sanitize($user['full_name']) ?></td>
                            <td class="staff-td-role align-middle">
                                <?php if ($user['role'] === 'admin'): ?>
                                    <span class="badge bg-success">Admin</span>
                                <?php else: ?>
                                    <span class="badge" style="background-color: var(--nt-secondary);">Cashier</span>
                                <?php endif; ?>
                            </td>
                            <td class="staff-td-status align-middle">
                                <?php if ($user['is_active']): ?>
                                    <span class="badge bg-success">Active</span>
                                <?php else: ?>
                                    <span class="badge bg-danger">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td class="staff-td-login align-middle text-muted small">
                                <?= $user['last_login'] ? date('M j, Y h:i A', strtotime($user['last_login'])) : 'Never' ?>
                            </td>
                            <td class="staff-td-created align-middle text-muted small">
                                <?= date('M j, Y', strtotime($user['created_at'])) ?>
                            </td>
                            <td class="staff-td-actions px-4 align-middle text-end">
                                <button class="btn btn-sm btn-outline-primary me-1" 
                                        onclick="editStaff(this)"
                                        data-id="<?= $user['id'] ?>"
                                        data-username="<?= sanitize($user['username']) ?>"
                                        data-fullname="<?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-role="<?= $user['role'] ?>">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                
                                <?php if ((int)$user['id'] !== (int)$_SESSION['user_id']): ?>
                                    <button class="btn btn-sm <?= $user['is_active'] ? 'btn-outline-danger' : 'btn-outline-success' ?>" 
                                            data-id="<?= (int)$user['id'] ?>"
                                            data-fullname="<?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?>"
                                            data-active="<?= $user['is_active'] ? '1' : '0' ?>"
                                            onclick="handleToggleStatus(this)"
                                            title="<?= $user['is_active'] ? 'Deactivate' : 'Activate' ?>">
                                        <i class="bi <?= $user['is_active'] ? 'bi-person-x' : 'bi-person-check' ?>"></i>
                                    </button>
                                <?php else: ?>
                                    <button class="btn btn-sm btn-outline-secondary disabled" title="Cannot modify own status">
                                        <i class="bi bi-person-slash"></i>
                                    </button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (empty($users)): ?>
                            <tr>
                                <td colspan="8" class="text-center py-4 text-muted">No staff found.</td>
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
            <div class="modal-header" style="background-color: var(--nt-primary); color: white;">
                <h5 class="modal-title" id="addStaffModalLabel">Add Staff Member</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="" id="addStaffForm">
                <?= csrfInputField() ?>
                <input type="hidden" name="action" value="add">
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="addUsername" class="form-label">Username</label>
                        <input type="text" class="form-control" id="addUsername" name="username" required minlength="3" maxlength="50" pattern="[a-zA-Z0-9_]+">
                        <div class="form-text">Alphanumeric and underscores only, 3-50 characters.</div>
                    </div>
                    <div class="mb-3">
                        <label for="addFullName" class="form-label">Full Name</label>
                        <input type="text" class="form-control" id="addFullName" name="full_name" required maxlength="100">
                    </div>
                    <div class="mb-3">
                        <label for="addPassword" class="form-label">Password</label>
                        <input type="password" class="form-control" id="addPassword" name="password" required minlength="8">
                    </div>
                    <div class="mb-3">
                        <label for="addConfirmPassword" class="form-label">Confirm Password</label>
                        <input type="password" class="form-control" id="addConfirmPassword" required minlength="8">
                        <div class="invalid-feedback">Passwords do not match.</div>
                    </div>
                    <div class="mb-3">
                        <label for="addRole" class="form-label">Role</label>
                        <select class="form-select" id="addRole" name="role" required>
                            <option value="cashier" selected>Cashier</option>
                            <option value="admin">Admin</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden">Add Staff Member</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Edit Staff Modal -->
<div class="modal fade" id="editStaffModal" tabindex="-1" aria-labelledby="editStaffModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header" style="background-color: var(--nt-primary); color: white;">
                <h5 class="modal-title" id="editStaffModalLabel">Edit Staff Member</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="">
                <?= csrfInputField() ?>
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="user_id" id="editUserId">
                <div class="modal-body">
                    <div class="mb-3">
                        <label for="editUsername" class="form-label">Username</label>
                        <input type="text" class="form-control" id="editUsername" readonly disabled>
                        <div class="form-text">Username cannot be changed.</div>
                    </div>
                    <div class="mb-3">
                        <label for="editFullName" class="form-label">Full Name</label>
                        <input type="text" class="form-control" id="editFullName" name="full_name" required maxlength="100">
                    </div>
                    <div class="mb-3">
                        <label for="editPassword" class="form-label">New Password</label>
                        <input type="password" class="form-control" id="editPassword" name="password" minlength="8">
                        <div class="form-text">Leave blank to keep current password. Minimum 8 characters.</div>
                    </div>
                    <div class="mb-3">
                        <label for="editRole" class="form-label">Role</label>
                        <select class="form-select" id="editRole" name="role" required>
                            <option value="cashier">Cashier</option>
                            <option value="admin">Admin</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-garden">Update Staff</button>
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
            confirmButtonColor: isActive ? '#dc3545' : '#198754',
            cancelButtonColor: '#6c757d',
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
