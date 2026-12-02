<?php
require_once '../php/config.php';
$push_helper = __DIR__ . '/../php/send_push_notification.php';
if (file_exists($push_helper)) {
    require_once $push_helper;
} elseif (file_exists(__DIR__ . '/../../dasma_api/send_push_notification.php')) {
    require_once __DIR__ . '/../../dasma_api/send_push_notification.php';
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
ob_start();

require_once '../php/auth.php';
require_once __DIR__ . '/triage_helpers.php';

$auth = new Auth($pdo);

if (!$auth->is_logged_in()) {
    ob_end_clean();
    header('Content-Type: application/json');
    http_response_code(401);
    die(json_encode(['success' => false, 'message' => 'Unauthorized']));
}

$action     = $_GET['action'] ?? $_POST['action'] ?? '';
$user_id    = (int)($_SESSION['user_id'] ?? 0);
$role       = $_SESSION['role'] ?? 'user';
$admin_brgy = '';

// Always resolve live barangay and role directly from the database for the active user
if ($user_id > 0) {
    $u_stmt = $pdo->prepare("SELECT barangay, role FROM users WHERE id = ?");
    if ($u_stmt) {
        $u_stmt->execute([$user_id]);
        if ($u_row = $u_stmt->fetch()) {
            $admin_brgy = trim($u_row['barangay'] ?? '');
            if (!empty($u_row['role'])) {
                $role = trim($u_row['role']);
                $_SESSION['role'] = $role;
            }
        }
    }
} else {
    $admin_brgy = trim($_SESSION['barangay'] ?? '');
}

if (strcasecmp($admin_brgy, 'Burol Main') === 0) {
    $admin_brgy = 'Burol';
}
$_SESSION['barangay'] = $admin_brgy;

session_write_close();

if (handleTriageAdminAction($pdo, $action, $role)) {
    exit();
}

$ADMIN_TIER_ROLES = ['admin', 'barangay_admin', 'superadmin'];
function requireRole(array $allowedRoles, string $role): void {
    if (!in_array($role, $allowedRoles, true)) {
        if (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Forbidden: insufficient role.']);
        exit();
    }
}
function broadcastToAllDevices(PDO $pdo, string $title, string $body, array $extraData = [], ?string $target_brgy = null): void {
    try {
        if (!function_exists('sendPushNotification') || !function_exists('getFirebaseAccessToken')) {
            error_log('[Broadcast] send_push_notification.php was not loaded');
            return;
        }

        $params = [];
        
        // Geofenced device query: target specific barangay citizens or all
        if (!empty($target_brgy) && strcasecmp($target_brgy, 'all') !== 0) {
            $sql = "
                SELECT DISTINCT udt.device_token 
                FROM user_device_tokens udt
                JOIN users u ON udt.user_id = u.id
                WHERE udt.device_token IS NOT NULL AND udt.device_token != ''
                  AND (LOWER(TRIM(u.barangay)) = LOWER(?) OR LOWER(TRIM(u.barangay)) = LOWER(?))
            ";
            $alt_b = (strcasecmp($target_brgy, 'Burol') === 0) ? 'Burol Main' : $target_brgy;
            $params = [$target_brgy, $alt_b];
        } else {
            $sql = "SELECT DISTINCT device_token FROM user_device_tokens WHERE device_token IS NOT NULL AND device_token != ''";
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $tokens = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (empty($tokens)) {
            return;
        }

        $access_token = getFirebaseAccessToken();
        if ($access_token === '') {
            error_log('[Broadcast] No FCM access token');
            return;
        }

        $sent = 0; $failed = 0;
        foreach ($tokens as $tok) {
            if (!empty($tok)) {
                sendPushNotification($access_token, 'dasma-alert', $tok, $title, $body, $extraData)
                    ? $sent++ : $failed++;
            }
        }
        error_log("[Broadcast Geofenced] target=$target_brgy sent=$sent failed=$failed");
    } catch (Throwable $e) {
        error_log("[Broadcast Exception] " . $e->getMessage());
    }
}

function resolveBarangaySector(PDO $pdo, float $lat, float $lng, string $fallback = 'Unassigned Sector'): string {
    if (strcasecmp(trim($fallback), 'Burol Main') === 0) {
        $fallback = 'Burol';
    }

    if ($lat == 0.0 || $lng == 0.0) {
        return $fallback;
    }

    try {
        // 1. FAST INDEXED LOOKUP: Point-in-Polygon (PostGIS uses X=lng, Y=lat)
        $sql_fast = "
            SELECT name 
            FROM barangays 
            WHERE boundary IS NOT NULL 
              AND ST_Contains(boundary::geometry, ST_SetSRID(ST_MakePoint(?, ?), 4326))
            LIMIT 1
        ";
        
        $stmt = $pdo->prepare($sql_fast);
        $stmt->execute([$lng, $lat]);
        if ($row = $stmt->fetch()) {
            $sector = trim($row['name']);
            return (strcasecmp($sector, 'Burol Main') === 0) ? 'Burol' : $sector;
        }

        // 2. FALLBACK ONLY IF OUTSIDE GEOFENCE BOUNDS: Centroid distance
        $sql_fallback = "
            SELECT name
            FROM barangays
            WHERE boundary IS NOT NULL
            ORDER BY ST_DistanceSphere(ST_Centroid(boundary::geometry), ST_SetSRID(ST_MakePoint(?, ?), 4326)) ASC
            LIMIT 1
        ";

        $stmt_fb = $pdo->prepare($sql_fallback);
        $stmt_fb->execute([$lng, $lat]);
        if ($row = $stmt_fb->fetch()) {
            $sector = trim($row['name']);
            return (strcasecmp($sector, 'Burol Main') === 0) ? 'Burol' : $sector;
        }
    } catch (Throwable $e) {
        error_log("[resolveBarangaySector] " . $e->getMessage());
    }

    return $fallback;
}

// =========================================================================================
// AUTO-REPAIR SYSTEM
// =========================================================================================
try {
    $pdo->exec("ALTER TABLE incidents ADD COLUMN IF NOT EXISTS backup_requested SMALLINT DEFAULT 0");
    $pdo->exec("ALTER TABLE incidents ADD COLUMN IF NOT EXISTS is_verified SMALLINT DEFAULT 0");
    $pdo->exec("ALTER TABLE incidents ADD COLUMN IF NOT EXISTS verified_by VARCHAR(255) DEFAULT NULL");
    $pdo->exec("ALTER TABLE incidents ADD COLUMN IF NOT EXISTS severity VARCHAR(50) DEFAULT 'Pending'");
    $pdo->exec("ALTER TABLE incidents ADD COLUMN IF NOT EXISTS admin_remarks TEXT DEFAULT NULL");
    $pdo->exec("ALTER TABLE incidents ADD COLUMN IF NOT EXISTS backup_target VARCHAR(50) DEFAULT 'none'");
    $pdo->exec("ALTER TABLE incidents ADD COLUMN IF NOT EXISTS backup_status VARCHAR(50) DEFAULT 'none'");
    $pdo->exec("UPDATE response_teams SET status = 'operational' WHERE LOWER(TRIM(status)) = 'available'");
    $pdo->exec("CREATE TABLE IF NOT EXISTS incident_logs (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        incident_id INT NOT NULL,
        user_id INT NOT NULL,
        log_message TEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("ALTER TABLE user_profiles ADD COLUMN IF NOT EXISTS is_online SMALLINT DEFAULT 0");
    $pdo->exec("ALTER TABLE evacuation_centers ADD COLUMN IF NOT EXISTS facility_type VARCHAR(20) NOT NULL DEFAULT 'temporary'");
} catch (Throwable $e) {
    error_log('[Auto-Repair] ' . $e->getMessage());
}
// =========================================================================================
// Rate limiting guard for mutating administrative operations
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $pdo->exec("CREATE TABLE IF NOT EXISTS admin_action_rate_limits (
        id INT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
        admin_id INT NOT NULL,
        action VARCHAR(50) NOT NULL,
        action_time TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_admin_action ON admin_action_rate_limits (admin_id, action, action_time)");

    $tracked_action = $_POST['action'] ?? 'unknown_action';
    
    // Ignore benign non-mutating updates like audio/ui preferences
    if ($tracked_action !== 'save_preferences' && $user_id) {
        $stmt_rate = $pdo->prepare("
            SELECT COUNT(*) 
            FROM admin_action_rate_limits 
            WHERE admin_id = ? 
              AND action_time >= (NOW() - INTERVAL '10 seconds')
        ");
        $stmt_rate->execute([$user_id]);
        $rate_count = (int)$stmt_rate->fetchColumn();

        // Cap admin dispatches and mutates to max 10 requests per 10 seconds
        if ($rate_count >= 10) {
            if (ob_get_level() > 0) { ob_end_clean(); }
            header('Content-Type: application/json');
            http_response_code(429);
            echo json_encode([
                'success' => false, 
                'message' => 'Too many commands dispatched. Please wait a few seconds before retrying.'
            ]);
            exit();
        }

        // Record the executed action
        $stmt_log_act = $pdo->prepare("INSERT INTO admin_action_rate_limits (admin_id, action) VALUES (?, ?)");
        $stmt_log_act->execute([$user_id, $tracked_action]);
    }
}
// Evidence Image Upload (Public Reports)
if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
    $a_allowed_mime = ["image/jpeg", "image/png", "image/gif", "image/webp"];
    $a_finfo = finfo_open(FILEINFO_MIME_TYPE);
    $a_mime  = finfo_file($a_finfo, $_FILES["image"]["tmp_name"]);
    unset($a_finfo);

    if (!in_array($a_mime, $a_allowed_mime) || !@getimagesize($_FILES["image"]["tmp_name"])) {
        echo "invalid_file_type"; 
        exit();
    }

    $cloud_name    = 'wyxsiraw';
    $upload_preset = 'dasma_preset';

    $cfile = new CURLFile($_FILES['image']['tmp_name'], $a_mime, $_FILES['image']['name']);
    $post_fields = [
        'file'          => $cfile,
        'upload_preset' => $upload_preset,
        'folder'        => 'dasma_evidence'
    ];

    $ch = curl_init("https://api.cloudinary.com/v1_1/{$cloud_name}/image/upload");
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

    $response  = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    $json_res = json_decode($response, true);
    if ($http_code === 200 && !empty($json_res['secure_url'])) {
        $image_path = $json_res['secure_url'];
    } else {
        echo "Cloudinary Upload Failed (HTTP " . $http_code . "): " . ($response ?: 'Empty response');
        exit();
    }
}

if (isset($_POST['action']) && $_POST['action'] === 'delete_announcement') {
    requireRole($ADMIN_TIER_ROLES, $role);
    ob_end_clean();
    $id = (int)$_POST['id'];
    $stmt = $pdo->prepare("DELETE FROM announcements WHERE id=?");
    $stmt->execute([$id]);
    echo "success";
    exit();
}

if (isset($_POST['action']) && $_POST['action'] === 'save_announcement') {
    requireRole($ADMIN_TIER_ROLES, $role);
    while (ob_get_level() > 0) { ob_end_clean(); }

    try {
        $pdo->exec("ALTER TABLE announcements ADD COLUMN IF NOT EXISTS author_id INT DEFAULT NULL");
        $pdo->exec("ALTER TABLE announcements ADD COLUMN IF NOT EXISTS image_path VARCHAR(500) DEFAULT NULL");
        $pdo->exec("ALTER TABLE announcements ADD COLUMN IF NOT EXISTS target_barangay VARCHAR(100) NULL DEFAULT NULL");

        $id        = isset($_POST['id']) && !empty($_POST['id']) ? (int)$_POST['id'] : null;
        $title     = trim($_POST['title'] ?? '');
        $message   = trim($_POST['message'] ?? '');
        $author_id = !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 1;
        $image_path = null;

        // Geofence resolution: Superadmin posts city-wide; Barangay Admin posts to their jurisdiction
        $target_ann_brgy = ($role === 'superadmin') ? null : $admin_brgy;
        if (!empty($target_ann_brgy) && strcasecmp($target_ann_brgy, 'Burol Main') === 0) {
            $target_ann_brgy = 'Burol';
        }

        if (isset($_FILES['image']) && $_FILES['image']['error'] === UPLOAD_ERR_OK) {
            $a_allowed_mime = ["image/jpeg", "image/pjpeg", "image/png", "image/gif", "image/webp"];
            $a_finfo = finfo_open(FILEINFO_MIME_TYPE);
            $a_mime  = finfo_file($a_finfo, $_FILES["image"]["tmp_name"]);
            unset($a_finfo);

            $ext = strtolower(pathinfo($_FILES['image']['name'], PATHINFO_EXTENSION));
            $allowed_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'jfif'];

            if (!in_array($a_mime, $a_allowed_mime) || !in_array($ext, $allowed_exts) || !@getimagesize($_FILES["image"]["tmp_name"])) {
                echo "Invalid image format ($a_mime / .$ext).";
                exit();
            }

            $clean_ext  = ($ext === 'jfif') ? 'jpg' : $ext;
            $file_name  = time() . '_' . bin2hex(random_bytes(4)) . '.' . $clean_ext;
            $file_mime  = ($ext === 'jfif') ? 'image/jpeg' : $a_mime;
            $cloud_name = 'wyxsiraw';
            $preset     = 'dasma_preset';

            $cfile = new CURLFile($_FILES['image']['tmp_name'], $file_mime, $file_name);
            $post_fields = [
                'file'          => $cfile,
                'upload_preset' => $preset
            ];

            $ch = curl_init("https://api.cloudinary.com/v1_1/{$cloud_name}/image/upload");
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

            $response  = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);

            $json_res = json_decode($response, true);
            if ($http_code === 200 && !empty($json_res['secure_url'])) {
                $image_path = $json_res['secure_url'];
            } else {
                echo "Cloudinary Upload Failed (HTTP {$http_code}): " . ($response ?: 'No response');
                exit();
            }
        }

        if ($id) {
            if ($image_path) {
                $stmt = $pdo->prepare("UPDATE announcements SET title=?, message=?, image_path=? WHERE id=?");
                $stmt->execute([$title, $message, $image_path, $id]);
            } else {
                $stmt = $pdo->prepare("UPDATE announcements SET title=?, message=? WHERE id=?");
                $stmt->execute([$title, $message, $id]);
            }
        } else {
            $stmt = $pdo->prepare("INSERT INTO announcements (author_id, title, message, image_path, target_barangay) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$author_id, $title, $message, $image_path, $target_ann_brgy]);
        }

        // 🔔 GEOFENCED PUSH NOTIFICATION
        if (!$id) {
            $brgy_prefix = $target_ann_brgy ? "[Brgy. {$target_ann_brgy}] " : "";
            $ann_title = "📢 Advisory: " . $brgy_prefix . $title;
            broadcastToAllDevices($pdo, $ann_title, $message, [
                'type' => 'announcement',
                'target_barangay' => $target_ann_brgy ?? 'all'
            ], $target_ann_brgy);
        }

        echo "success";
    } catch (Throwable $e) {
        echo "Server Exception: " . $e->getMessage();
    }
    exit();
}

// 1. ESCALATE INCIDENT TO CDRRMO SUPERADMIN (Triggered by Barangay Admin)
if (isset($_POST['action']) && $_POST['action'] === 'escalate_to_superadmin') {
    requireRole($ADMIN_TIER_ROLES, $role);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');

    $ids_raw = $_POST['incident_id'] ?? '';
    $reason  = trim($_POST['reason'] ?? 'No local response units available.');
    $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));

    if (!empty($ids_array)) {
        $id_list = implode(',', $ids_array);
        $admin_id = (int)($_SESSION['user_id'] ?? 0);
        $admin_name = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: ($_SESSION['username'] ?? 'Barangay Admin');
        $admin_brgy = $_SESSION['barangay'] ?? 'Local';

        $pdo->beginTransaction();
        try {
            // Escalate target to superadmin
            $pdo->exec("
                UPDATE incidents 
                SET backup_requested = 1,
                    backup_target = 'superadmin',
                    backup_status = 'escalated_superadmin'
                WHERE id IN ($id_list)
            ");

            // Insert audit logs
            $log_msg = "⚠️ ESCALATION TO CDRRMO SUPERADMIN: {$admin_name} (Brgy. {$admin_brgy}) requested City Backup. Reason: {$reason}";
            $stmt_log = $pdo->prepare("INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)");
            foreach ($ids_array as $inc_id) {
                $stmt_log->execute([$inc_id, $admin_id, $log_msg]);
            }

            $pdo->commit();
            echo json_encode(['success' => true, 'message' => 'Incident successfully escalated to CDRRMO Superadmin.']);
        } catch (Throwable $e) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'No incident ID provided']);
    }
    exit();
}
if (isset($_POST['action']) && ($_POST['action'] === 'cancel_escalation' || $_POST['action'] === 'cancel_backup_request')) {
    requireRole($ADMIN_TIER_ROLES, $role);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');

    $ids_raw = $_POST['incident_id'] ?? '';
    $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));

    if (!empty($ids_array)) {
        $id_list = implode(',', $ids_array);
        $admin_id = (int)($_SESSION['user_id'] ?? 0);
        $admin_name = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: ($_SESSION['username'] ?? 'Barangay Admin');
        $admin_brgy = $_SESSION['barangay'] ?? 'Local';

        $pdo->beginTransaction();
        try {
            $pdo->exec("
                UPDATE incidents 
                SET backup_requested = 0,
                    backup_target = 'none',
                    backup_status = 'none'
                WHERE id IN ($id_list)
            ");

            $log_msg = "↩️ BACKUP CANCELLED: {$admin_name} (Brgy. {$admin_brgy}) closed/recalled the backup request.";
            $stmt_log = $pdo->prepare("INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)");
            foreach ($ids_array as $inc_id) {
                $stmt_log->execute([$inc_id, $admin_id, $log_msg]);
            }

            $pdo->commit();
            echo json_encode(['success' => true, 'message' => 'Backup request cancelled.']);
        } catch (Throwable $e) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
    } else {
        echo json_encode(['success' => false, 'message' => 'No incident ID provided']);
    }
    exit();
}
// 2. LEGACY / MANUAL BARANGAY BACKUP TRIGGER
if (isset($_POST['action']) && $_POST['action'] === 'request_backup') {
    requireRole($ADMIN_TIER_ROLES, $role);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');

    $ids_raw = $_POST['incident_id'] ?? '';
    $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));
    if (!empty($ids_array)) {
        $id_list = implode(',', $ids_array);
        $pdo->exec("
            UPDATE incidents 
            SET backup_requested = 1,
                backup_target = 'barangay',
                backup_status = 'pending_barangay'
            WHERE id IN ($id_list)
        ");
    }
    echo json_encode(['success' => true]);
    exit();
}

if (isset($_POST['action']) && $_POST['action'] === 'admin_resolve_incident') {
    requireRole($ADMIN_TIER_ROLES, $role);
    ob_end_clean();
    $ids_raw = $_POST['incident_id'] ?? '';
    $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));
    if (!empty($ids_array)) {
        $id_list = implode(',', $ids_array);
        $pdo->exec("UPDATE incidents SET status = 'resolved', backup_requested = 0 WHERE id IN ($id_list)");
        $pdo->exec("UPDATE response_teams SET status = 'operational', current_incident_id = NULL WHERE current_incident_id IN ($id_list)");
    }
    echo json_encode(['success' => true]);
    exit();
}

if (isset($_POST['action']) && $_POST['action'] === 'confirm_verify') {
    requireRole($ADMIN_TIER_ROLES, $role);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');

    $ids_raw = $_POST['incident_id'] ?? '';
    $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));
    if (!empty($ids_array)) {
        $id_list = implode(',', $ids_array);
        $v_name = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
        if (empty($v_name)) { $v_name = $_SESSION['username'] ?? 'Barangay Admin'; }

        $stmt = $pdo->prepare("UPDATE incidents SET is_verified = 1, verified_by = ? WHERE id IN ($id_list)");
        $stmt->execute([$v_name]);

        $admin_id = (int)($_SESSION['user_id'] ?? 0);
        $log_msg = "Incident verified by {$v_name}.";
        $stmt_log = $pdo->prepare("INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)");
        foreach ($ids_array as $inc_id) {
            $stmt_log->execute([$inc_id, $admin_id, $log_msg]);
        }
    }
    echo json_encode(['success' => true]);
    exit();
}

if (isset($_POST['action']) && $_POST['action'] === 'reject_incident') {
    requireRole($ADMIN_TIER_ROLES, $role);
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json');

    $ids_raw = $_POST['incident_id'] ?? $_POST['id'] ?? '';
    $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));
    $reason_category = trim($_POST['reason_category'] ?? 'False Alarm');
    $custom_notes    = trim($_POST['notes'] ?? '');

    if (!empty($ids_array)) {
        $id_list = implode(',', $ids_array);
        $admin_id = (int)($_SESSION['user_id'] ?? 0);

        // Fetch officer name and jurisdiction
        $admin_name = '';
        $admin_brgy_label = '';
        if ($admin_id > 0) {
            $stmt_u = $pdo->prepare("SELECT first_name, last_name, username, barangay, role FROM users WHERE id = ?");
            $stmt_u->execute([$admin_id]);
            $u_row = $stmt_u->fetch();
            if ($u_row) {
                $full = trim(($u_row['first_name'] ?? '') . ' ' . ($u_row['last_name'] ?? ''));
                $admin_name = !empty($full) ? $full : ($u_row['username'] ?? 'Barangay Officer');
                $admin_brgy_label = !empty($u_row['barangay']) ? "Brgy. " . $u_row['barangay'] : "Local Command";
            }
        }
        if (empty($admin_name)) {
            $admin_name = $_SESSION['username'] ?? 'Barangay Admin';
            $admin_brgy_label = !empty($_SESSION['barangay']) ? "Brgy. " . $_SESSION['barangay'] : "Local Command";
        }

        // Tag the exact officer, their barangay, and the categorized reason
        $reject_summary = "Rejected by {$admin_name} ({$admin_brgy_label}) [{$reason_category}]" . (!empty($custom_notes) ? ": {$custom_notes}" : "");

        // 1. Mark incident as rejected
        $stmt_inc = $pdo->prepare("UPDATE incidents SET status = 'rejected', is_verified = 0, admin_remarks = ? WHERE id IN ($id_list)");
        $stmt_inc->execute([$reject_summary]);

        // 2. Free any assigned units back to operational
        $pdo->exec("UPDATE response_teams SET current_incident_id = NULL, status = 'operational' WHERE current_incident_id IN ($id_list)");

        // 3. Insert or update spam/rejection records
        $upd_sr = $pdo->prepare("UPDATE spam_reports SET reason = ? WHERE incident_id = ?");
        $ins_sr = $pdo->prepare("INSERT INTO spam_reports (incident_id, reason) VALUES (?, ?)");
        foreach ($ids_array as $inc_id) {
            $upd_sr->execute([$reject_summary, $inc_id]);
            if ($upd_sr->rowCount() === 0) {
                $ins_sr->execute([$inc_id, $reject_summary]);
            }
        }

        // 4. Record audit log
        $log_msg = "Incident rejected as {$reason_category} by {$admin_name} ({$admin_brgy_label})." . (!empty($custom_notes) ? " Notes: {$custom_notes}" : "");
        $stmt_log = $pdo->prepare("INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)");
        foreach ($ids_array as $inc_id) {
            $stmt_log->execute([$inc_id, $admin_id, $log_msg]);
        }

        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'No incident ID provided']);
    }
    exit();
}

if (isset($_POST['action']) && $_POST['action'] === 'verify_incident') {
    requireRole($ADMIN_TIER_ROLES, $role);
    ob_end_clean();
    $ids_raw = $_POST['incident_id'] ?? '';
    $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));
    $ALLOWED_SEVERITIES = ['Critical', 'Major', 'Minor', 'Info', 'Pending'];
    $posted_severity = $_POST['severity'] ?? '';
    $new_severity = in_array($posted_severity, $ALLOWED_SEVERITIES, true) ? $posted_severity : 'Pending';
    $remarks = trim($_POST['remarks'] ?? '');
    
    $v_name = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? ''));
    if (empty($v_name)) { $v_name = $_SESSION['username'] ?? 'Barangay Admin'; }

    if (!empty($ids_array)) {
        $id_list = implode(',', $ids_array);
        $stmt = $pdo->prepare("UPDATE incidents SET is_verified = 1, verified_by = COALESCE(verified_by, ?), severity = ?, admin_remarks = ? WHERE id IN ($id_list)");
        $stmt->execute([$v_name, $new_severity, $remarks]);
    }
    echo "success"; 
    exit();
}

// =========================================================================================
// GET REQUESTS
// =========================================================================================
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    
    // 4. DATABASE BACKUP EXPORTER
    if ($action === 'download_db_backup') {
        requireRole(['superadmin'], $role);
        while (ob_get_level() > 0) { ob_end_clean(); }

        $tables = ['users', 'user_profiles', 'incidents', 'incident_logs', 'response_teams', 'evacuation_centers', 'broadcasts', 'spam_reports', 'announcements'];
        $filename = 'dasma_alert_backup_' . date('Y-m-d_H-i-s') . '.sql';

        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
        header('Pragma: public');

        $out = fopen('php://output', 'w');

        fwrite($out, "-- ========================================================\n");
        fwrite($out, "-- DASMA ALERT SYSTEM BACKUP (PostgreSQL)\n");
        fwrite($out, "-- Generated: " . date('Y-m-d H:i:s') . "\n");
        fwrite($out, "-- ========================================================\n\n");
        fwrite($out, "BEGIN;\n\n");

        $existing_tables = $pdo->query("SELECT tablename FROM pg_tables WHERE schemaname = 'public'")->fetchAll(PDO::FETCH_COLUMN);
        $existing_set = array_flip($existing_tables);

        foreach ($tables as $table) {
            if (!isset($existing_set[$table])) continue;
            $quotedTable = '"' . str_replace('"', '""', $table) . '"';

            $data_res = $pdo->query("SELECT * FROM {$quotedTable}");
            if ($data_res) {
                $wroteHeader = false;
                while ($row = $data_res->fetch(PDO::FETCH_ASSOC)) {
                    if (!$wroteHeader) {
                        fwrite($out, "-- Dumping data for {$quotedTable}\n");
                        $wroteHeader = true;
                    }
                    $cols = array_map(fn($col) => '"' . str_replace('"', '""', $col) . '"', array_keys($row));
                    $vals = array_map(function($val) use ($pdo) {
                        if (is_null($val)) return "NULL";
                        if (is_bool($val)) return $val ? "TRUE" : "FALSE";
                        return $pdo->quote((string)$val);
                    }, array_values($row));

                    fwrite($out, "INSERT INTO {$quotedTable} (" . implode(', ', $cols) . ") VALUES (" . implode(', ', $vals) . ");\n");
                }
                if ($wroteHeader) fwrite($out, "\n");
            }
        }

        fwrite($out, "COMMIT;\n");
        fclose($out);
        exit();
    }

    if ($action === 'get_active_incidents') {
        requireRole($ADMIN_TIER_ROLES, $role);
        ob_end_clean();
        header('Content-Type: application/json');
        
        $params = [];
        $brgy_filter = "";
        
        $city_limits = " AND (latitude BETWEEN 14.2600 AND 14.3750 AND longitude BETWEEN 120.9100 AND 121.0100) ";
        
        if ($role === 'admin' || $role === 'barangay_admin') {
            $brgy_filter = " AND (barangay = ? OR LOWER(TRIM(barangay)) = LOWER(?)) ";
            $params[] = $admin_brgy;
            $params[] = $admin_brgy;
        }
        
        $query = "SELECT id, incident_type, barangay, latitude, longitude, accuracy_meters, backup_requested FROM incidents WHERE lower(status) NOT IN ('archived', 'resolved', 'rejected') $brgy_filter $city_limits ORDER BY CASE severity WHEN 'Critical' THEN 1 WHEN 'Major' THEN 2 WHEN 'Minor' THEN 3 WHEN 'Info' THEN 4 ELSE 5 END ASC, created_at DESC";
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $incidents = $stmt->fetchAll();
        echo json_encode($incidents);
        exit();
    }
    
    // =========================================================================================
    // MASTER SYNC COMPILER & SSE STREAM
    // =========================================================================================
    function compileMasterSync(PDO $pdo, string $role, string $admin_brgy, string $target_brgy, string $type, string $escalation = 'escalated'): array {
        if (!function_exists('getStrictBarangay')) {
            function getStrictBarangay(float|int|string $lat, float|int|string $lng, string $fallbackText = ''): string {
                global $pdo;
                return resolveBarangaySector($pdo, (float)$lat, (float)$lng, $fallbackText ?: 'Unassigned Sector');
            }
        }

        if (!function_exists('getDistanceMeters')) {
            function getDistanceMeters(float $lat1, float $lon1, float $lat2, float $lon2): float {
                $earth_radius = 6371000; 
                $dLat = deg2rad($lat2 - $lat1);
                $dLon = deg2rad($lon2 - $lon1);
                $a = sin($dLat/2) * sin($dLat/2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon/2) * sin($dLon/2);
                return $earth_radius * (2 * asin(sqrt($a)));
            }
        }

        $response = ['kpi' => [], 'kpi_details' => [], 'map' => [], 'evac_centers' => [], 'table' => ''];
        $params = [];
        $evac_params = [];
        $brgy_filter = "";
        $evac_brgy_filter = ""; 
        $type_clause = "";
        $escalation_clause = "";
        $target = '';

        if ($role === 'superadmin') {
            // Superadmin views city-wide unless a specific barangay was selected in the dropdown
            if (!empty($target_brgy) && strtolower(trim($target_brgy)) !== 'all' && strtolower(trim($target_brgy)) !== 'all barangays') {
                $target = trim($target_brgy);
            }

            // Superadmin ONLY sees escalated city backup incidents to prevent report overflow
            $escalation_clause = " AND (
                (i.backup_requested = 1 AND (i.backup_target = 'superadmin' OR i.backup_target IS NULL OR i.backup_target = ''))
                OR i.backup_status = 'escalated_superadmin'
                OR (i.assigned_to LIKE '%[City Backup:%')
            ) ";
        } else {
            // Barangay Admin: strictly locked to their assigned barangay
            $target = !empty($admin_brgy) ? $admin_brgy : trim($target_brgy);
            // Barangay Admin sees ALL active local incidents (no escalation restriction)
            $escalation_clause = "";
        }

        if (strcasecmp($target, 'Burol Main') === 0) {
            $target = 'Burol';
        }
        if (!empty($target)) {
            $brgy_filter = " AND (i.barangay = ? OR LOWER(TRIM(i.barangay)) = LOWER(?)) ";
            $evac_brgy_filter = " AND (barangay = ? OR LOWER(TRIM(barangay)) = LOWER(?)) ";
            $params[] = $target; $params[] = $target;
            $evac_params[] = $target; $evac_params[] = $target;
        }

        if ($type !== 'all' && !empty($type)) {
            $type_clause = " AND i.incident_type ILIKE ? ";
            $params[] = "%" . $type . "%";
        }

        $type_clause .= " AND (i.latitude BETWEEN 12.0000 AND 21.2000 AND i.longitude BETWEEN 119.5000 AND 124.5000) ";

        if (!function_exists('executeSyncQuery')) {
            function executeSyncQuery(PDO $pdo, string $sql, array $params): PDOStatement {
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                return $stmt;
            }
        }

        // KPIs
        $res1 = executeSyncQuery($pdo, "SELECT COUNT(*) FROM incidents i WHERE lower(i.status) NOT IN ('archived', 'rejected') $brgy_filter $type_clause $escalation_clause", $params);
        $response['kpi']['active'] = (int)$res1->fetchColumn();

        $res2 = executeSyncQuery($pdo, "SELECT COUNT(*) FROM response_teams rt JOIN incidents i ON rt.current_incident_id = i.id WHERE rt.current_incident_id IS NOT NULL AND rt.current_incident_id > 0 $brgy_filter $type_clause $escalation_clause", $params);
        $response['kpi']['deployed'] = (int)$res2->fetchColumn();

        $res3 = executeSyncQuery($pdo, "SELECT SUM(current_occupants) FROM evacuation_centers WHERE 1=1 $evac_brgy_filter", $evac_params);
        $response['kpi']['evacuees'] = (int)($res3->fetchColumn() ?? 0);

        $act_details = [];
        $r1 = executeSyncQuery($pdo, "SELECT incident_type, barangay FROM incidents i WHERE lower(i.status) NOT IN ('archived', 'rejected') $brgy_filter $type_clause $escalation_clause ORDER BY CASE i.severity WHEN 'Critical' THEN 1 WHEN 'Major' THEN 2 WHEN 'Minor' THEN 3 WHEN 'Info' THEN 4 ELSE 5 END ASC, i.created_at DESC LIMIT 10", $params);
        while ($row = $r1->fetch()) { $act_details[] = "<b>{$row['incident_type']}</b> • {$row['barangay']}"; }

        $dep_details = [];
        $r2 = executeSyncQuery($pdo, "SELECT rt.team_name, i.barangay FROM response_teams rt JOIN incidents i ON rt.current_incident_id = i.id WHERE rt.current_incident_id IS NOT NULL AND rt.current_incident_id > 0 $brgy_filter $type_clause $escalation_clause", $params);
        while ($row = $r2->fetch()) { $dep_details[] = "<b>{$row['team_name']}</b> • {$row['barangay']}"; }

        $evac_details = [];
        $r3 = executeSyncQuery($pdo, "SELECT name, current_occupants FROM evacuation_centers WHERE current_occupants > 0 $evac_brgy_filter", $evac_params);
        while ($row = $r3->fetch()) { $evac_details[] = "<b>{$row['current_occupants']} Pax</b> • {$row['name']}"; }

        $response['kpi_details'] = ['active' => $act_details, 'deployed' => $dep_details, 'evacuees' => $evac_details];

        $resMap = executeSyncQuery($pdo, "SELECT id, incident_type, barangay, latitude, longitude, accuracy_meters, status, severity, backup_requested FROM incidents i WHERE lower(i.status) NOT IN ('archived', 'rejected') $brgy_filter $type_clause $escalation_clause", $params);
        $response['map'] = $resMap->fetchAll();

        $resEvac = executeSyncQuery($pdo, "SELECT id, name, barangay, latitude, longitude, capacity, current_occupants, status FROM evacuation_centers WHERE 1=1 $evac_brgy_filter", $evac_params);
        $response['evac_centers'] = $resEvac->fetchAll();

        // Triage Table Data
        $query = "SELECT i.*, i.backup_requested, i.is_verified, i.verified_by, u.username, u.first_name, u.last_name, u.barangay as reporter_home,
                         (SELECT position FROM user_profiles WHERE user_id = u.id LIMIT 1) as reporter_pos, 
                         (SELECT phone_number FROM user_profiles WHERE user_id = u.id LIMIT 1) as reporter_phone,
                         (SELECT log_message FROM incident_logs WHERE incident_id = i.id ORDER BY created_at ASC LIMIT 1) as user_logs
                  FROM incidents i 
                  LEFT JOIN users u ON i.reported_by = u.id 
                  WHERE lower(i.status) NOT IN ('archived', 'rejected') $brgy_filter $type_clause $escalation_clause
                  ORDER BY CASE i.severity WHEN 'Critical' THEN 1 WHEN 'Major' THEN 2 WHEN 'Minor' THEN 3 WHEN 'Info' THEN 4 ELSE 5 END ASC, i.created_at DESC LIMIT 50";

        $resTab = executeSyncQuery($pdo, $query, $params);
        $tabRows = $resTab->fetchAll();
        $html = "";

        if (!empty($tabRows)) {
            $clustered_data = [];

            foreach ($tabRows as $inc) {
                $raw_brgy = trim((string)($inc['barangay'] ?? ''));
                $fallback_brgy = !empty($raw_brgy) ? $raw_brgy : ($inc['reporter_home'] ?? 'Unknown Location');
                $resolved_brgy = getStrictBarangay($inc['latitude'], $inc['longitude'], $fallback_brgy);

                $inc['display_brgy'] = (strcasecmp(trim($resolved_brgy), 'Burol Main') === 0) ? 'Burol' : $resolved_brgy;
                $lat = (float)$inc['latitude'];
                $lng = (float)$inc['longitude'];
                $found_cluster = false;

                foreach ($clustered_data as $key => $group) {
                    $main = $group[0];
                    if (trim($main['incident_type']) === trim($inc['incident_type'])) {
                        $dist = getDistanceMeters($lat, $lng, (float)$main['latitude'], (float)$main['longitude']);
                        if ($dist <= 100) {
                            $clustered_data[$key][] = $inc;
                            $found_cluster = true;
                            break;
                        }
                    }
                }

                if (!$found_cluster) {
                    $clustered_data["cluster_" . $inc['id']] = [$inc];
                }
            }

            $renderRow = function($inc, $role, $extraClass, $extraStyle, $targetIds = null, $isParent = false, $duplicateCount = 0, $clusterKey = '') use ($pdo, $admin_brgy) {
                $status = $inc['status'] ?? 'active';
                $coords = $inc['latitude'] . ", " . $inc['longitude'];
                $exact_time = date('h:i A', strtotime($inc['created_at']));
                $exact_date = date('M d, Y', strtotime($inc['created_at']));
                $user_logs = $inc['user_logs'] ?? 'No additional details provided by the reporter.';

                $full_name = trim(($inc['first_name'] ?? '') . ' ' . ($inc['last_name'] ?? ''));
                $reporter_display = !empty($full_name) ? $full_name : ($inc['username'] ?? 'Anonymous');
                $extra_info = (!empty($inc['reporter_pos']) ? $inc['reporter_pos'] . " | " : "") . ($inc['reporter_phone'] ?? "No Contact");

                $safe_img = htmlspecialchars(addslashes($inc['image_path'] ?? ''), ENT_QUOTES);
                $safe_type = htmlspecialchars(addslashes($inc['incident_type']), ENT_QUOTES);
                $safe_brgy = htmlspecialchars(addslashes($inc['display_brgy']), ENT_QUOTES);
                $safe_rep = htmlspecialchars(addslashes($reporter_display), ENT_QUOTES);
                $safe_logs = htmlspecialchars(addslashes(preg_replace('/\s+/', ' ', $user_logs)), ENT_QUOTES);
                $safe_extra = htmlspecialchars(addslashes($extra_info), ENT_QUOTES);
                $safe_backup = (int)$inc['backup_requested'];

                $dispatch_id = $targetIds ?: $inc['id'];

                $btn_color = (!empty($safe_img) && $safe_img !== 'NULL') ? '#424242' : '#999999';
                $btn_icon = (!empty($safe_img) && $safe_img !== 'NULL') ? 'bx-camera' : 'bx-info-circle';
                $evidence_btn = "<button class='btn-sm' style='background:$btn_color; margin: 0 auto;' onclick='event.stopPropagation(); viewEvidence(\"$safe_img\", \"$safe_type\", \"$safe_brgy\", \"$exact_date\", \"$exact_time\", \"$safe_rep\", \"$safe_logs\", \"$safe_extra\", $safe_backup)'><i class='bx $btn_icon'></i></button>";

                $sev_clean = strtolower(trim($inc['severity'] ?? 'pending'));
                if ($sev_clean === 'critical') {
                    $sev_badge = 'critical';
                } elseif ($sev_clean === 'major') {
                    $sev_badge = 'major';
                } elseif ($sev_clean === 'minor') {
                    $sev_badge = 'minor';
                } else {
                    $sev_badge = 'info';
                }
                $display_sev = htmlspecialchars(strtoupper($inc['severity'] ?? 'PENDING'));

                $status_html = "";
                if ($inc['backup_requested'] == 1) { $status_html .= "<span class='badge' style='background:#b10000; animation: blink 1s infinite; width:100%; justify-content:center; margin-top:5px;'>🚨 BACKUP NEEDED</span><style>@keyframes blink { 50% { opacity: 0; } }</style>"; }

                $status_lower = strtolower($status);
                if ($status_lower === 'on-scene') { $status_html .= "<span class='badge on-scene' style='margin-top:6px; font-size:9px; width:100%; justify-content:center;'><i class='bx bx-check-circle'></i> ON SCENE</span>"; } 
                elseif ($status_lower === 'dispatched') { $status_html .= "<span class='badge info' style='margin-top:6px; font-size:9px; width:100%; justify-content:center;'><i class='bx bxs-truck'></i> EN ROUTE</span>"; } 
                else { $status_html .= "<small style='font-size:10px; display:block; margin-top:6px; font-weight:800; color:#666;'>Status: ".strtoupper($status)."</small>"; }

                $is_pending_verification = ($inc['is_verified'] == 0);
                $verified_by_name = htmlspecialchars($inc['verified_by'] ?? 'N/A');

                $action_btns = "<div class='action-btn-container' data-incident-ids='$dispatch_id' style='display:flex; flex-direction:column; gap:6px; align-items:center; justify-content:center;'>";
                if ($status_lower === 'active' || $status_lower === 'pending') {
                    if ($role === 'superadmin') {
                        if ($inc['backup_requested'] == 0) { 
                            $action_btns .= "<span style='color:#f57c00; font-size:0.75rem; font-weight:bold; font-style:italic; text-align:center;'><i class='bx bx-radar bx-burst'></i> Awaiting Local</span>"; 
                        } else { 
                            $action_btns .= "<span style='color:#d32f2f; font-size:0.75rem; font-weight:bold; font-style:italic; text-align:center;'><i class='bx bxs-error bx-flashing'></i> Backup Needed</span>"; 
                        }

                        if (!$is_pending_verification) {
                            $action_btns .= "<div class='verified-by-text' style='color: #666; font-size: 0.75rem; font-weight: 700; margin-top: 4px; text-align: center;'>Verified by:<br><span style='color: #8e24aa;'>$verified_by_name</span></div>";
                        }
                    } else {
                        if ($is_pending_verification) {
                            $action_btns .= "
                                <div class='verify-btn-wrapper' style='width:100%; position: relative;'>
                                    <button class='btn-sm verify-btn' style='background:#8e24aa; width: 100%; justify-content: center;' onclick='event.stopPropagation(); toggleVerifyDropdown(this)'><i class='bx bx-check-shield' style='font-size: 1.1rem;'></i> Verify</button>
                                    <div class='verify-dropdown' style='display:none; position: absolute; background: white; border: 1px solid #ccc; border-radius: 8px; box-shadow: 0 4px 8px rgba(0,0,0,0.1); z-index: 100; width:150px; left:50%; transform:translateX(-50%); padding:5px;'>
                                        <button class='btn-sm confirm-verify-btn' style='background:#388e3c; color: white !important; width: 100%; justify-content: center; margin-bottom: 5px;' onclick='event.stopPropagation(); confirmVerifyIncident(\"$dispatch_id\", this)' data-confirm-ids='$dispatch_id'>Confirm</button>
                                        <button class='btn-sm cancel-verify-btn' style='background:#555555; color: white !important; width: 100%; justify-content: center;' onclick='event.stopPropagation(); hideVerifyDropdown(this)'>Cancel</button>
                                    </div>
                                </div>
                            ";
                            $action_btns .= "<button class='btn-sm reject-btn' style='background:#555555; width: 100%; justify-content: center;' onclick='event.stopPropagation(); rejectIncident(\"$dispatch_id\", \"$safe_type\")'><i class='bx bx-x-circle' style='font-size: 1.1rem;'></i> Reject</button>";
                        } else {
                            $action_btns .= "<button class='btn-sm sev-btn' style='background:#8e24aa; width: 100%; justify-content: center;' onclick='event.stopPropagation(); openVerifyModal(\"$dispatch_id\")'><i class='bx bx-slider' style='font-size: 1.1rem;'></i> Change Severity</button>";
                            $action_btns .= "<button class='btn-sm dispatch-btn' style='background:#388e3c; width: 100%; justify-content: center;' onclick='event.stopPropagation(); openDeployModal(\"$dispatch_id\", \"$safe_type\")'><i class='bx bxs-truck' style='font-size: 1.1rem;'></i> Dispatch</button>";
                        }
                    }
                } elseif ($status_lower === 'dispatched' || $status_lower === 'en route' || $status_lower === 'en_route' || $status_lower === 'on-scene') {
                    // Only Barangay Admin can recall their local units. Superadmin can only recall City Backup units.
                    if ($role !== 'superadmin') {
                        $action_btns .= "<button class='btn-sm' style='background:#d32f2f; padding: 6px 12px; font-size: 0.8rem; width: 100%; justify-content: center;' onclick='event.stopPropagation(); cancelDispatch(\"$dispatch_id\")'><i class='bx bx-undo'></i> Recall</button>";
                    } else {
                        // Superadmin viewing an active/dispatched incident handled locally
                        $action_btns .= "<span style='color:#666; font-size:0.75rem; font-weight:bold; font-style:italic;'><i class='bx bx-shield'></i> Handled Locally</span>";
                    }
                }
                $action_btns .= "</div>";

                if ($extraClass != "" && strpos($extraClass, 'cluster-row') !== false) {
                    $action_btns = "<span style='color: var(--text-muted, #888); font-size: 0.8rem; font-weight: bold; background: var(--surface-subtle, rgba(128,128,128,0.15)); border: 1px solid var(--border-color, rgba(128,128,128,0.2)); padding: 5px 10px; border-radius: 8px;'><i class='bx bx-link'></i> Merged to Primary</span>";
                }

                $incident_info = "<span style='font-weight:700;'>".htmlspecialchars($inc['incident_type'])."</span><br>
                                  <small style='color:#666; font-style:italic;'>\"".htmlspecialchars(substr($user_logs, 0, 45))."...\"</small>";

                if ($isParent && $duplicateCount > 0) {
                    $incident_info .= "<div style='margin-top: 8px;'><span style='background: rgba(25,118,210,0.1); color: #1976d2; padding: 4px 8px; border-radius: 6px; font-size: 0.75rem; font-weight: 800; border: 1px solid rgba(255,255,255,0.3); display: inline-flex; align-items: center; gap: 4px;'><i id='icon_$clusterKey' class='bx bx-folder-plus' style='font-size: 1rem;'></i> +$duplicateCount DUPLICATE</span> <small style='color: #888; margin-left: 5px; font-weight: bold;'>Click to expand</small></div>";
                }

                $clusterCall = ($isParent && $duplicateCount > 0) ? "toggleCluster(\"$clusterKey\");" : "";
                $onclick = "onclick='openMobileModal(this); toggleBackupRow({$inc['id']}); $clusterCall'";

                $rowHtml = "<tr class='$extraClass' style='cursor: pointer; $extraStyle' $onclick>
                    <td style='vertical-align: middle;'><div style='font-weight: 800; font-size: 1.1rem; color: #d32f2f;'>{$exact_time}</div><div style='font-size: 0.85rem; color: #888; font-weight: 600;'>{$exact_date}</div></td>
                    <td style='vertical-align: middle;'><div><b>".htmlspecialchars($inc['display_brgy'])."</b><br><small style='color:#d32f2f; font-weight:700;'>$coords</small><br><small style='color:#555;'>Rep: ".htmlspecialchars($reporter_display)."</small></div></td>
                    <td class='mobile-hide' style='vertical-align: middle;'>$incident_info</td>
                    <td class='mobile-hide' style='text-align:center; vertical-align: middle;'>$evidence_btn</td>
                    <td class='mobile-hide' style='text-align:center; vertical-align: middle;'><span class='badge $sev_badge' style='width:100%; justify-content:center;'>$display_sev</span><br>$status_html</td>
                    <td class='mobile-hide' style='vertical-align: middle; width: 150px; padding-right: 25px;'>$action_btns</td>
                </tr>";

                $assigned_text = (string)($inc['assigned_to'] ?? '');
                $has_city_backup = (strpos($assigned_text, '[City Backup:') !== false);
                $is_backup_requested = ((int)$inc['backup_requested'] === 1);

                $is_child_row = (strpos($extraClass, 'cluster-child') !== false);
                if (($is_backup_requested || $has_city_backup) && !$is_child_row) {
                    $safe_type_backup = htmlspecialchars(addslashes($inc['incident_type']), ENT_QUOTES);
                    $backup_target = strtolower(trim($inc['backup_target'] ?? 'barangay'));

                    if ($has_city_backup) {
                        preg_match('/\[City Backup:\s*([^\]]+)\]/', $assigned_text, $b_matches);
                        $backup_unit_name = htmlspecialchars($b_matches[1] ?? 'City Unit');

                        $desc_html = "<b style='color: #64b5f6;'>City Backup Active:</b> <span style='color:#fff;'>$backup_unit_name</span>";
                        $backup_action = ($role === 'superadmin') 
                            ? "<button class='btn-sm' style='background:#d32f2f; padding: 5px 10px; font-size: 0.75rem; border-radius: 6px;' onclick='event.stopPropagation(); recallCityBackup(\"$dispatch_id\")'><i class='bx bx-undo'></i> Recall</button>"
                            : "<span style='color:#64b5f6; font-weight:bold; font-size: 0.8rem;'><i class='bx bx-check-shield'></i> City Backup Active</span>";
                    } elseif ($backup_target === 'superadmin') {
                            $badge_html = "<span class='badge' style='background: #d32f2f; font-size: 0.7rem; padding: 4px 8px;'>🚨 CITY BACKUP REQUESTED</span>";
                            $desc_html = "<b style='color: #ef5350;'>Escalated to CDRRMO Command Center.</b>";
                            
                            if ($role === 'superadmin') {
                                $backup_action = "<button class='btn-sm' style='background:#1976d2; padding: 5px 10px; font-size: 0.75rem; font-weight: 700; border-radius: 6px;' onclick='event.stopPropagation(); openDeployModal(\"$dispatch_id\", \"$safe_type_backup\")'><i class='bx bxs-truck'></i> Deploy City Unit</button>";
                            } else {
                                $backup_action = "<div style='display: flex; gap: 6px; align-items: center;'>
                                    <span style='color:#f57c00; font-weight:700; font-size: 0.75rem;'><i class='bx bx-time-five bx-spin'></i> Awaiting City...</span>
                                    <button class='btn-sm' style='background:#555; padding: 5px 10px; font-size: 0.75rem; border-radius: 6px;' onclick='event.stopPropagation(); cancelEscalation(\"$dispatch_id\")' title='Cancel City Escalation'><i class='bx bx-undo'></i> Cancel Escalation</button>
                                </div>";
                            }
                        } else {
                        // Count with the same rule as get_available_teams: the admin's own sector, exact match
                        $count_brgy = trim((string)$admin_brgy) !== '' ? trim($admin_brgy) : trim($inc['barangay'] ?? '');
                        $check_avail = $pdo->prepare("
                            SELECT COUNT(*) 
                            FROM response_teams 
                            WHERE LOWER(TRIM(status)) IN ('operational', 'on duty')
                            AND (current_incident_id IS NULL OR current_incident_id = 0)
                            AND LOWER(TRIM(assigned_barangay)) = LOWER(?)
                        ");
                        $check_avail->execute([$count_brgy]);
                        $avail_units = (int)$check_avail->fetchColumn();

                        $badge_html = "<span class='badge' style='background: #f57c00; font-size: 0.7rem; padding: 4px 8px;'>⚠️ LOCAL BACKUP</span>";
                        $desc_html = "<span style='color: #bbb;'>Local backup active. <b style='color:#fff;'>($avail_units available)</b></span>";

                        if ($role === 'superadmin') {
                            $backup_action = "<span style='color:#888; font-size:0.75rem; font-weight:bold; font-style:italic;'><i class='bx bx-radar'></i> Handled by Barangay</span>";
                        } else {
                            $dispatch_btn = ($avail_units > 0)
                                ? "<button class='btn-sm' style='background:#2e7d32; padding: 5px 10px; font-size: 0.75rem; font-weight: 700; border-radius: 6px;' onclick='event.stopPropagation(); openDeployModal(\"$dispatch_id\", \"$safe_type_backup\")'><i class='bx bxs-plus-circle'></i>backup($avail_units)</button>"
                                : "<button class='btn-sm' style='background:#424242; padding: 5px 10px; font-size: 0.75rem; border-radius: 6px; cursor:not-allowed; opacity:0.7;' disabled><i class='bx bx-block'></i> Depleted</button>";

                            $backup_action = "<div style='display: flex; gap: 6px; align-items: center;'>
                                $dispatch_btn
                                <button class='btn-sm' style='background:#c62828; padding: 5px 10px; font-size: 0.75rem; font-weight: 700; border-radius: 6px;' onclick='event.stopPropagation(); escalateToSuperadmin(\"$dispatch_id\")'><i class='bx bx-up-arrow-circle'></i> Escalate</button>
        <button class='btn-sm' style='background:#555; padding: 5px 10px; font-size: 0.75rem; border-radius: 6px;' onclick='event.stopPropagation(); cancelEscalation(\"$dispatch_id\")' title='Cancel Backup Request'><i class='bx bx-x'></i> Cancel</button>
                            </div>";
                        }
                    }

                    $rowHtml .= "
                    <tr id='backup-row-" . $inc['id'] . "' class='" . $extraClass . " backup-subrow' style='background: rgba(245, 124, 0, 0.06);'>
                        <td colspan='6' style='padding: 8px 16px; border-left: 3px solid #f57c00;'>
                            <div style='display: flex; align-items: center; justify-content: space-between;'>
                                <div style='display: flex; align-items: center; gap: 10px;'>
                                    " . ($badge_html ?? '') . "
                                    <div style='font-size: 0.8rem; line-height: 1.2;'>
                                        " . $desc_html . "
                                    </div>
                                </div>
                                <div>
                                    " . $backup_action . "
                                </div>
                            </div>
                        </td>
                    </tr>";
                }
                return $rowHtml;
            };

            foreach ($clustered_data as $key => $group) {
    $count = count($group);
    if ($count > 1) {
        $cluster_ids = array_map(function($i) { return $i['id']; }, $group);
        $cluster_ids_str = implode(",", $cluster_ids);

        // Inherit backup request to parent row if any report in cluster requested it
        foreach ($group as $g) {
            if ((int)($g['backup_requested'] ?? 0) === 1) {
                $group[0]['backup_requested'] = 1;
                break;
            }
        }

        $html .= $renderRow($group[0], $role, "parent-row-$key", "cursor: pointer; transition: 0.2s;", $cluster_ids_str, true, $count - 1, $key);
        for ($i = 1; $i < $count; $i++) {
            $html .= $renderRow($group[$i], $role, "cluster-row-$key cluster-child", "display: none;", null, false, 0, "");
        }
    } else {
        $html .= $renderRow($group[0], $role, "", "", null, false, 0, "");
    }
}
        } else {
            $html = "<tr><td colspan='6' style='text-align:center; padding:40px; color:#888; font-weight:600;'>No active reports.</td></tr>";
        }

        $response['table'] = $html;
        return $response;
    }

    if ($action === 'master_sync') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');

        $target_brgy = $_GET['brgy'] ?? '';
        $type        = $_GET['type'] ?? 'all';
        $escalation  = $_GET['escalation'] ?? 'escalated';
        echo json_encode(compileMasterSync($pdo, $role, $admin_brgy, $target_brgy, $type, $escalation));
        exit();
    }

    if ($action === 'sse_stream') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }

        header('Content-Type: text/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');

        set_time_limit(0);
        ignore_user_abort(false);

        $target_brgy = $_GET['brgy'] ?? '';
        $type        = $_GET['type'] ?? 'all';
        $escalation  = $_GET['escalation'] ?? 'escalated';

        while (!connection_aborted()) {
            $payload = compileMasterSync($pdo, $role, $admin_brgy, $target_brgy, $type, $escalation);
            echo "data: " . json_encode($payload) . "\n\n";

            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();

            if (connection_aborted()) {
                break;
            }
            sleep(3);
        }
        exit();
    }
    
    if ($action === 'get_available_teams') {
        requireRole($ADMIN_TIER_ROLES, $role);
        ob_end_clean();
        header('Content-Type: application/json');
        
        $params = [];
        $team_brgy_filter = "";

        // Determine the authoritative barangay for this session
        $target_brgy = trim($_SESSION['barangay'] ?? '');
        
        // If session barangay is missing, fetch directly from DB using user_id
        if (empty($target_brgy) && !empty($user_id)) {
            $u_stmt = $pdo->prepare("SELECT barangay FROM users WHERE id = ?");
            $u_stmt->execute([$user_id]);
            $u_row = $u_stmt->fetch();
            $target_brgy = trim($u_row['barangay'] ?? '');
            $_SESSION['barangay'] = $target_brgy;
        }

        // Superadmin: sees all units (including City-Wide NULL units)
        // Barangay Admin: MUST strictly match their own barangay name (NO empty wildcard fallback)
        if ($role === 'admin' || $role === 'barangay_admin') {
            if (!empty($target_brgy)) {
                $team_brgy_filter = " AND (
                    LOWER(TRIM(assigned_barangay)) = LOWER(?)
                )";
                $params[] = $target_brgy;
            } else {
                // If the admin has no barangay set, return NO teams to prevent leaking other barangays
                $team_brgy_filter = " AND 1=0 ";
            }
        } 
        
        $query = "SELECT id, team_name, team_type, 
                         COALESCE(assigned_barangay, 'City-Wide') AS assigned_barangay 
                  FROM response_teams 
                  WHERE LOWER(TRIM(status)) IN ('operational','on duty')
                    AND (current_incident_id IS NULL OR current_incident_id = 0) " . $team_brgy_filter;
                  
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        
        $inc_type = strtolower($_GET['incident_type'] ?? '');
        $recommended_teams = [];
        $other_teams = [];
        
        while ($row = $stmt->fetch()) { 
            $t_type = strtolower($row['team_type']);
            $is_rec = false;

            if (strpos($inc_type, 'fire') !== false && strpos($t_type, 'fire') !== false) $is_rec = true;
            if (strpos($inc_type, 'medical') !== false && (strpos($t_type, 'medic') !== false || strpos($t_type, 'ambulance') !== false || strpos($t_type, 'rescue') !== false)) $is_rec = true;
            if (strpos($inc_type, 'rescue') !== false && strpos($t_type, 'rescue') !== false) $is_rec = true;
            if (strpos($inc_type, 'crime') !== false && strpos($t_type, 'police') !== false) $is_rec = true;

            $row['is_recommended'] = $is_rec;

            if ($is_rec) {
                $recommended_teams[] = $row;
            } else {
                $other_teams[] = $row;
            }
        }
        echo json_encode(array_merge($recommended_teams, $other_teams));
        exit();
    }

    if ($action === 'get_team_members') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');
        
        $team_id = (int)($_GET['team_id'] ?? 0);
        $members = [];
        
        $teamStmt = $pdo->prepare("SELECT id, team_name, team_type, assigned_barangay FROM response_teams WHERE id = ?");
        $teamStmt->execute([$team_id]);
        $teamData = $teamStmt->fetch();

        if ($teamData) {
            $team_name = trim($teamData['team_name']);
            $assigned_brgy = trim($teamData['assigned_barangay'] ?? '');

            $stmt = $pdo->prepare("
                SELECT 
                    u.id, 
                    u.first_name, 
                    u.last_name, 
                    u.username,
                    COALESCE(MAX(p.radio_callsign), 'Unit Responder') AS radio_callsign, 
                    u.is_online
                FROM users u 
                LEFT JOIN user_profiles p ON u.id = p.user_id 
                WHERE LOWER(TRIM(u.role)) = 'responder'
                AND (
                    LOWER(TRIM(u.department)) = LOWER(?)
                    OR (? != '' AND LOWER(TRIM(u.barangay)) = LOWER(?))
                )
                GROUP BY u.id, u.first_name, u.last_name, u.username, u.is_online
                ORDER BY u.is_online DESC, u.first_name ASC
            ");

            $stmt->execute([$team_name, $assigned_brgy, $assigned_brgy]);
            while ($row = $stmt->fetch()) {
                $row['name'] = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: $row['username'];
                $members[] = $row;
            }
        }
        
        echo json_encode($members);
        exit();
    }

    if ($action === 'get_active_count') {
        requireRole($ADMIN_TIER_ROLES, $role);
        ob_end_clean();
        header('Content-Type: application/json');
        $count = (int)$pdo->query("SELECT COUNT(*) FROM incidents WHERE lower(status) NOT IN ('archived', 'rejected') AND (latitude BETWEEN 12.0000 AND 21.2000 AND longitude BETWEEN 119.5000 AND 124.5000)")->fetchColumn();
        echo json_encode(['count' => $count]);
        exit();
    }
}

// =========================================================================================
// POST REQUESTS
// =========================================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if ($action === 'delete_team') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');

        $team_id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
        if ($team_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'Invalid unit ID.']);
            exit();
        }

        $checkStmt = $pdo->prepare("SELECT current_incident_id, status FROM response_teams WHERE id = ?");
        $checkStmt->execute([$team_id]);
        $team = $checkStmt->fetch();

        if (!$team) {
            echo json_encode(['success' => false, 'message' => 'Unit not found.']);
            exit();
        }

        $teamStatus = strtolower(trim($team['status'] ?? ''));
        if (!empty($team['current_incident_id']) || $teamStatus === 'deployed' || $teamStatus === 'on-scene') {
            echo json_encode(['success' => false, 'message' => 'Cannot delete an active or deployed unit. Recall unit first.']);
            exit();
        }

        try {
            $delStmt = $pdo->prepare("DELETE FROM response_teams WHERE id = ?");
            $delStmt->execute([$team_id]);
            echo json_encode(['success' => true]);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit();
    }
    if ($action === 'save_guideline') {
        requireRole(['superadmin'], $role);
        $id = (int)($_POST['id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $content = trim($_POST['content'] ?? '');
        if ($id > 0) {
            $stmt = $pdo->prepare("UPDATE disaster_guidelines SET title=?, content=? WHERE id=?");
            $stmt->execute([$title, $content, $id]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO disaster_guidelines (title, content) VALUES (?, ?)");
            $stmt->execute([$title, $content]);
        }
        ob_end_clean(); echo "success";
        exit();
    }

    if ($action === 'delete_guideline') {
        requireRole(['superadmin'], $role);
        $id = (int)$_POST['id'];
        $stmt = $pdo->prepare("DELETE FROM disaster_guidelines WHERE id=?");
        $stmt->execute([$id]);
        ob_end_clean(); echo "success";
        exit();
    }

    // --- EMERGENCY TYPES ---
    if ($action === 'save_emergency_type') {
        requireRole(['superadmin'], $role);
        while (ob_get_level() > 0) { ob_end_clean(); }

        $id        = (int)($_POST['id'] ?? 0);
        $name      = trim($_POST['name'] ?? '');
        $icon      = trim($_POST['icon'] ?? 'bx-error');
        $incidents = trim($_POST['incidents'] ?? '');

        try {
            if ($id > 0) {
                $stmt = $pdo->prepare("UPDATE emergency_types SET name=?, icon=?, incidents=? WHERE id=?");
                $stmt->execute([$name, $icon, $incidents, $id]);
                $typeId = $id;
            } else {
                $stmt = $pdo->prepare("INSERT INTO emergency_types (name, icon, incidents) VALUES (?, ?, ?) RETURNING id");
                $stmt->execute([$name, $icon, $incidents]);
                $typeId = (int)$stmt->fetchColumn();
            }

            try {
                triageEnsureSchema($pdo);
                syncEmergencyIncidents($pdo, $typeId, $incidents);
            } catch (Throwable $e) {
                error_log('[triage sync] ' . $e->getMessage());
            }
            echo "success";
        } catch (Throwable $e) {
            echo "Database Error: " . $e->getMessage();
        }
        exit();
    }

    if ($action === 'delete_emergency_type') {
        requireRole(['superadmin'], $role);
        $id = (int)$_POST['id'];
        $stmt = $pdo->prepare("DELETE FROM emergency_types WHERE id=?");
        $stmt->execute([$id]);
        ob_end_clean(); echo "success";
        exit();
    }
    if ($action === 'recall_team' || $action === 'cancel_dispatch') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $incident_id = isset($_POST['incident_id']) ? (int)$_POST['incident_id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);

        if (!$incident_id) {
            ob_end_clean();
            echo json_encode(['success' => false, 'message' => 'Invalid incident ID']);
            exit();
        }

        // Return to operational
        $stmt_rt = $pdo->prepare("UPDATE response_teams SET status = 'operational', current_incident_id = NULL WHERE current_incident_id = ?");
        $stmt_rt->execute([$incident_id]);

        $stmt_inc = $pdo->prepare("UPDATE incidents SET status = 'active', assigned_to = NULL WHERE id = ?");
        $stmt_inc->execute([$incident_id]);

        $admin_id = (int)($_SESSION['user_id'] ?? 0);
        $log_msg = "Dispatched unit was recalled by admin.";
        $stmt_log = $pdo->prepare("INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)");
        $stmt_log->execute([$incident_id, $admin_id, $log_msg]);

        ob_end_clean();
        echo json_encode(['success' => true]);
        exit();
    }
    if ($action === 'toggle_all_evac_centers') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');

        $status = strtolower(trim($_POST['status'] ?? ''));
        if (!in_array($status, ['open', 'closed'], true)) {
            echo json_encode(['success' => false, 'message' => 'Invalid status specified. Must be open or closed.']);
            exit();
        }

        try {
            // Superadmin updates city-wide; Barangay Admin updates only within their jurisdiction
            if ($role === 'superadmin') {
                $stmt = $pdo->prepare("UPDATE evacuation_centers SET status = ?, last_updated = CURRENT_TIMESTAMP");
                $stmt->execute([$status]);
            } else {
                $target_brgy = trim($admin_brgy);
                if (empty($target_brgy)) {
                    $target_brgy = trim($_SESSION['barangay'] ?? '');
                }
                if (strcasecmp($target_brgy, 'Burol Main') === 0) {
                    $target_brgy = 'Burol';
                }

                if (empty($target_brgy)) {
                    echo json_encode(['success' => false, 'message' => 'No assigned barangay found for your administrator account.']);
                    exit();
                }

                $stmt = $pdo->prepare("UPDATE evacuation_centers SET status = ?, last_updated = CURRENT_TIMESTAMP WHERE TRIM(barangay) = ? OR LOWER(TRIM(barangay)) = LOWER(?)");
                $stmt->execute([$status, $target_brgy, $target_brgy]);
            }

            $affected = $stmt->rowCount();
            echo json_encode([
                'success' => true, 
                'message' => "Successfully marked all shelters as " . strtoupper($status) . " ($affected updated)."
            ]);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => 'Database Error: ' . $e->getMessage()]);
        }
        exit();
    }
    if ($action === 'update_team_status') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $id = (int)$_POST['id'];
        $status = strtolower(trim($_POST['status']));
        if ($status === 'available') { $status = 'operational'; }

        // Only allow statuses this endpoint is meant to set
        if (!in_array($status, ['operational', 'on duty', 'maintenance'], true)) {
            ob_end_clean(); echo "Invalid status."; exit();
        }

        // Barangay admins can only change their own sector's units
        if ($role === 'admin' || $role === 'barangay_admin') {
            $g = $pdo->prepare("SELECT id FROM response_teams WHERE id = ? AND LOWER(TRIM(assigned_barangay)) = LOWER(?)");
            $g->execute([$id, $admin_brgy]);
            if (!$g->fetch()) { ob_end_clean(); echo "Permission denied."; exit(); }
        }

        try {
            if ($status === 'operational') {
                $stmt = $pdo->prepare("UPDATE response_teams SET status = 'operational', current_incident_id = NULL WHERE id = ?");
                $stmt->execute([$id]);
            } else {
                $stmt = $pdo->prepare("UPDATE response_teams SET status = ? WHERE id = ?");
                $stmt->execute([$status, $id]);
            }
            ob_end_clean(); echo "success";
        } catch (Throwable $e) {
            ob_end_clean(); echo "error";
        }
        exit();
    }

    // In the add_team block:
    if ($action === 'add_team') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }

        $name     = trim($_POST['team_name'] ?? '');
        $type     = trim($_POST['team_type'] ?? '');
        $raw_brgy = trim($_POST['assigned_barangay'] ?? '');

        if (($role === 'admin' || $role === 'barangay_admin') && empty($raw_brgy)) {
            $raw_brgy = trim($admin_brgy);
        }
        if (strcasecmp($raw_brgy, 'Burol Main') === 0) {
            $raw_brgy = 'Burol';
        }

        $assigned_brgy = null;
        if (!empty($raw_brgy) && strcasecmp($raw_brgy, 'city-wide') !== 0 && strcasecmp($raw_brgy, 'unassigned') !== 0) {
            $b_chk = $pdo->prepare("SELECT name FROM barangays WHERE lower(name) = lower(?) LIMIT 1");
            $b_chk->execute([$raw_brgy]);
            if ($b_row = $b_chk->fetch()) {
                $assigned_brgy = $b_row['name'];
            }
        }

        try {
            $unit_status = 'operational';
            $stmt = $pdo->prepare("INSERT INTO response_teams (team_name, team_type, assigned_barangay, status) VALUES (?, ?, ?, ?)");
            $stmt->execute([$name, $type, $assigned_brgy, $unit_status]);
            echo "success";
        } catch (Throwable $e) {
            echo "Database Error: " . $e->getMessage();
        }
        exit();
    }

    if ($action === 'dismiss_broadcast') {
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');

        $b_id = (int)($_POST['broadcast_id'] ?? 0);
        $uid  = (int)($_SESSION['user_id'] ?? 0);

        if ($b_id > 0 && $uid > 0) {
            $pdo->exec("ALTER TABLE user_profiles ADD COLUMN IF NOT EXISTS dismissed_broadcast_id INT DEFAULT 0");

            $stmt = $pdo->prepare("UPDATE user_profiles SET dismissed_broadcast_id = ? WHERE user_id = ?");
            $stmt->execute([$b_id, $uid]);
        }
        echo json_encode(['success' => true]);
        exit();
    }

    if (isset($_POST['action']) && $_POST['action'] === 'send_broadcast') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }

        $title    = trim($_POST['title'] ?? '');
        $message  = trim($_POST['message'] ?? '');
        $severity = trim($_POST['severity'] ?? 'info');

        // Superadmin can broadcast city-wide or choose a barangay; Barangay Admin is strictly locked to their sector
        if ($role === 'superadmin') {
            $target_brgy = trim($_POST['target_barangay'] ?? 'all');
            if (empty($target_brgy) || strcasecmp($target_brgy, 'all') === 0) {
                $target_brgy = null; // City-wide
            }
        } else {
            $target_brgy = !empty($admin_brgy) ? $admin_brgy : ($_SESSION['barangay'] ?? null);
        }

        if (!empty($title) && !empty($message)) {
            try {
                $pdo->exec("ALTER TABLE broadcasts ADD COLUMN IF NOT EXISTS target_barangay VARCHAR(100) NULL DEFAULT NULL");

                $stmt = $pdo->prepare("INSERT INTO broadcasts (title, message, severity, target_barangay, is_active) VALUES (?, ?, ?, ?, 1)");
                $stmt->execute([$title, $message, $severity, $target_brgy]);

                $brgy_label = $target_brgy ? " [Brgy. {$target_brgy}]" : " [City-Wide]";
                $broadcast_title = "🚨 [" . strtoupper($severity) . "]{$brgy_label} " . $title;
                
                broadcastToAllDevices($pdo, $broadcast_title, $message, [
                    'type' => 'broadcast',
                    'severity' => $severity,
                    'target_barangay' => $target_brgy ?? 'all'
                ], $target_brgy);

                echo json_encode(['success' => true]);
            } catch (Throwable $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'Missing title or message']);
        }
        exit();
    }

    if ($action === 'verify_incident_single') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $id = (int)$_POST['id']; 
        $stmt = $pdo->prepare("UPDATE incidents SET is_verified = 1, verified_by = ? WHERE id = ?"); 
        $stmt->execute([(string)$user_id, $id]); 
        ob_end_clean(); echo "success"; exit();
    }

    if ($action === 'deploy_team') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');

        $ids_raw = $_POST['incident_id'] ?? '';
        $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));
        $team_ids = json_decode($_POST['team_ids'] ?? '[]', true);
        $new_team_names = trim($_POST['team_names'] ?? '');

        // 1. Basic validation
        if (empty($ids_array) || !is_array($team_ids) || empty($team_ids)) {
            echo json_encode(['success' => false, 'message' => 'No teams or incidents selected.']);
            exit();
        }

        // Clean and sanitize team IDs
        $team_ids = array_values(array_filter(array_map('intval', $team_ids)));
        if (empty($team_ids)) {
            echo json_encode(['success' => false, 'message' => 'Invalid team IDs provided.']);
            exit();
        }

        // 2. Strict Jurisdictional Geofence Guard (Barangay Admins cannot deploy external or City-Wide teams)
        if ($role === 'admin' || $role === 'barangay_admin') {
            $check_ph = implode(',', array_fill(0, count($team_ids), '?'));
            $like_b = $admin_brgy;

            $stmt_guard = $pdo->prepare("
                SELECT COUNT(*) 
                FROM response_teams 
                WHERE id IN ($check_ph) 
                  AND (TRIM(assigned_barangay) = ? OR LOWER(TRIM(assigned_barangay)) = LOWER(?))
            ");
            $guard_params = array_merge($team_ids, [$admin_brgy, $like_b]);
            $stmt_guard->execute($guard_params);
            $valid_count = (int)$stmt_guard->fetchColumn();

            if ($valid_count !== count($team_ids)) {
                echo json_encode([
                    'success' => false, 
                    'message' => 'Permission denied: Cannot dispatch units outside your barangay jurisdiction.'
                ]);
                exit();
            }
        }

        $id_list = implode(',', $ids_array);
        $primary_id = $ids_array[0];

        // 3. Fetch existing assignment state
        $stmt_chk = $pdo->prepare("SELECT assigned_to, backup_requested, backup_target, status FROM incidents WHERE id = ?");
        $stmt_chk->execute([$primary_id]);
        $curr = $stmt_chk->fetch();

        if (!$curr) {
            echo json_encode(['success' => false, 'message' => 'Target incident not found.']);
            exit();
        }

        $existing_assigned = trim($curr['assigned_to'] ?? '');
        $is_backup_deploy  = ((int)($curr['backup_requested'] ?? 0) === 1);

        // 4. Determine status & merged assignment text based on role
        if ($role === 'superadmin') {
            if (!empty($existing_assigned) && $existing_assigned !== 'NULL') {
                $merged_teams = $existing_assigned . " | [City Backup: " . $new_team_names . "]";
            } else {
                $merged_teams = "[City Backup: " . $new_team_names . "]";
            }
            $upd_sql = "UPDATE incidents 
                        SET status = 'dispatched', 
                            assigned_to = ?, 
                            backup_requested = 0, 
                            backup_status = 'dispatched' 
                        WHERE id IN ($id_list)";
        } else {
            if (!empty($existing_assigned) && $existing_assigned !== 'NULL') {
                $merged_teams = $existing_assigned . ", " . $new_team_names;
            } else {
                $merged_teams = $new_team_names;
            }
            $keep_backup = $is_backup_deploy ? 1 : 0;
            $upd_sql = "UPDATE incidents 
                        SET status = 'dispatched', 
                            assigned_to = ?, 
                            backup_requested = $keep_backup, 
                            backup_target = 'barangay', 
                            backup_status = 'pending_barangay' 
                        WHERE id IN ($id_list)";
        }

        // 5. Execute transaction
        $pdo->beginTransaction();
        try {
            // Update Incidents
            $stmt_inc = $pdo->prepare($upd_sql);
            $stmt_inc->execute([$merged_teams]);

            // Update Response Teams to 'deployed'
            $stmt_team = $pdo->prepare("UPDATE response_teams SET current_incident_id = ?, status = 'deployed' WHERE id = ?");
            foreach ($team_ids as $tid) {
                $stmt_team->execute([$primary_id, (int)$tid]);
            }

            // Audit Trail Log
            $admin_name = trim(($_SESSION['first_name'] ?? '') . ' ' . ($_SESSION['last_name'] ?? '')) ?: ($_SESSION['username'] ?? 'Dispatch Admin');
            $admin_label = ($role === 'superadmin') ? "CDRRMO Superadmin" : "Brgy. {$admin_brgy} Admin";
            $log_msg = "🚒 UNIT DISPATCH: {$admin_name} ({$admin_label}) deployed unit(s) [{$new_team_names}] to incident.";

            $stmt_log = $pdo->prepare("INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)");
            $admin_id = (int)($_SESSION['user_id'] ?? 0);
            foreach ($ids_array as $inc_id) {
                $stmt_log->execute([$inc_id, $admin_id, $log_msg]);
            }

            $pdo->commit();
            echo json_encode(['success' => true, 'message' => 'Units successfully dispatched.']);
        } catch (Throwable $e) {
            $pdo->rollBack();
            echo json_encode(['success' => false, 'message' => 'Dispatch failed: ' . $e->getMessage()]);
        }
        exit();
    }

    if ($action === 'mark_on_scene') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $ids_raw = $_POST['id'] ?? '';
        $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));
        if (!empty($ids_array)) {
            $id_list = implode(',', $ids_array);
            $pdo->exec("UPDATE incidents SET status = 'on-scene' WHERE id IN ($id_list)");
            $pdo->exec("UPDATE response_teams SET status = 'on-scene' WHERE current_incident_id IN ($id_list)");
        }
        ob_end_clean(); echo "success"; exit();
    }

    if ($action === 'archive') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $ids_raw = $_POST['id'] ?? '';
        $ids_array = array_filter(array_map('intval', explode(',', $ids_raw)));
        if (!empty($ids_array)) {
            $id_list = implode(',', $ids_array);
            $pdo->exec("UPDATE incidents SET status = 'archived' WHERE id IN ($id_list)");
            $pdo->exec("UPDATE response_teams SET current_incident_id = NULL, status = 'operational' WHERE current_incident_id IN ($id_list)");
        }
        ob_end_clean(); echo "success"; exit();
    }

    if ($action === 'cancel_backup_dispatch') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $incident_id = (int)($_POST['incident_id'] ?? 0);

        if ($incident_id > 0) {
            $stmt = $pdo->prepare("SELECT assigned_to FROM incidents WHERE id = ?");
            $stmt->execute([$incident_id]);
            $inc = $stmt->fetch();

            if ($inc && !empty($inc['assigned_to'])) {
                $assigned_str = $inc['assigned_to'];

                if (preg_match('/\|\s*\[City Backup:\s*([^\]]+)\]/', $assigned_str, $matches)) {
                    $backup_teams_str = $matches[1];
                    $backup_team_names = array_map('trim', explode(',', $backup_teams_str));

                    $clean_assigned = trim(preg_replace('/\|\s*\[City Backup:\s*[^\]]+\]/', '', $assigned_str));
                    $clean_assigned = rtrim($clean_assigned, " ,|");

                    if (!empty($backup_team_names)) {
                        $placeholders = implode(',', array_fill(0, count($backup_team_names), '?'));
                        
                        $rt_sql = "UPDATE response_teams SET current_incident_id = NULL, status = 'operational' 
                                   WHERE current_incident_id = ? AND team_name IN ($placeholders)";
                        $stmt_rt = $pdo->prepare($rt_sql);
                        $stmt_rt->execute(array_merge([$incident_id], $backup_team_names));
                    }

                    $upd_stmt = $pdo->prepare("UPDATE incidents SET assigned_to = ?, backup_requested = 1 WHERE id = ?");
                    $upd_stmt->execute([$clean_assigned, $incident_id]);
                }
            }
        }
        ob_end_clean();
        echo json_encode(['success' => true]);
        exit();
    }

    if ($action === 'add_log') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $incident_id = (int)$_POST['incident_id'];
        $message = $_POST['message'];
        $stmt = $pdo->prepare("INSERT INTO incident_logs (incident_id, user_id, log_message) VALUES (?, ?, ?)");
        $stmt->execute([$incident_id, $user_id, $message]);
        ob_end_clean(); echo "success"; exit();
    }

    if ($action === 'update_admin_account') {
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');

        $user_id        = (int)($_SESSION['user_id'] ?? 0);
        $first_name     = trim($_POST['first_name'] ?? '');
        $last_name      = trim($_POST['last_name'] ?? '');
        $phone_number   = trim($_POST['phone_number'] ?? '');
        $position       = trim($_POST['position'] ?? '');
        $radio_callsign = trim($_POST['radio_callsign'] ?? '');
        $department     = trim($_POST['department'] ?? '');
        $barangay_raw   = trim($_POST['barangay'] ?? '');
        $current_pwd    = $_POST['current_password'] ?? '';
        $new_pwd        = $_POST['new_password'] ?? '';

        $stmt = $pdo->prepare("SELECT password, barangay FROM users WHERE id = ?");
        $stmt->execute([$user_id]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($current_pwd, $user['password'])) {
            echo json_encode(['success' => false, 'message' => 'Incorrect current password!']);
            exit();
        }

        $barangay = ($role === 'superadmin' && !empty($barangay_raw)) ? $barangay_raw : ($user['barangay'] ?? null);

        if (!empty($new_pwd)) {
            $hashed_pwd = password_hash($new_pwd, PASSWORD_DEFAULT);
            $stmt_u = $pdo->prepare("UPDATE users SET first_name=?, last_name=?, barangay=?, department=?, password=? WHERE id=?");
            $stmt_u->execute([$first_name, $last_name, $barangay, $department, $hashed_pwd, $user_id]);
        } else {
            $stmt_u = $pdo->prepare("UPDATE users SET first_name=?, last_name=?, barangay=?, department=? WHERE id=?");
            $stmt_u->execute([$first_name, $last_name, $barangay, $department, $user_id]);
        }

        if (!empty($barangay)) { 
            $_SESSION['barangay'] = $barangay; 
        }
        $_SESSION['first_name'] = $first_name;
        $_SESSION['last_name']  = $last_name;

        $stmt_p = $pdo->prepare("
            INSERT INTO user_profiles (user_id, phone_number, position, radio_callsign)
            VALUES (?, ?, ?, ?)
            ON CONFLICT (user_id) DO UPDATE SET
                phone_number = EXCLUDED.phone_number,
                position = EXCLUDED.position,
                radio_callsign = EXCLUDED.radio_callsign
        ");
        $stmt_p->execute([$user_id, $phone_number, $position, $radio_callsign]);

        if (isset($_FILES['profile_picture']) && $_FILES['profile_picture']['error'] === UPLOAD_ERR_OK) {
            $tmp_path = $_FILES['profile_picture']['tmp_name'];
            $orig_name = $_FILES['profile_picture']['name'];

            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime  = finfo_file($finfo, $tmp_path);
            unset($finfo);

            $allowed_mimes = ['image/jpeg', 'image/pjpeg', 'image/png', 'image/webp', 'image/gif'];
            $ext = strtolower(pathinfo($orig_name, PATHINFO_EXTENSION));
            $allowed_exts = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'jfif'];

            $img_info = @getimagesize($tmp_path);
            if (!in_array($mime, $allowed_mimes, true) || !in_array($ext, $allowed_exts, true) || $img_info === false) {
                echo json_encode(['success' => false, 'message' => 'Security Error: Invalid or malicious image file.']);
                exit();
            }

            $clean_ext  = ($ext === 'jfif') ? 'jpg' : $ext;
            $clean_mime = ($ext === 'jfif') ? 'image/jpeg' : $mime;
            $file_id    = 'profile_' . (int)$user_id . '_' . time();

            $cloud_name    = 'wyxsiraw';
            $upload_preset = 'dasma_preset';

            $cfile = new CURLFile($tmp_path, $clean_mime, $file_id . '.' . $clean_ext);
            $post_fields = [
                'file'          => $cfile,
                'upload_preset' => $upload_preset,
                'folder'        => 'dasma_profiles',
                'asset_folder'  => 'dasma_profiles',
                'public_id'     => 'dasma_profiles/' . $file_id
            ];

            $ch = curl_init("https://api.cloudinary.com/v1_1/{$cloud_name}/image/upload");
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $post_fields);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

            $response  = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);

            $json_res = json_decode($response, true);
            if ($http_code === 200 && !empty($json_res['secure_url'])) {
                $cloud_photo_url = $json_res['secure_url'];

                $stmt_img = $pdo->prepare("UPDATE user_profiles SET profile_photo=? WHERE user_id=?");
                $stmt_img->execute([$cloud_photo_url, $user_id]);

                $_SESSION['profile_photo'] = $cloud_photo_url;
            } else {
                echo json_encode(['success' => false, 'message' => 'Cloudinary upload failed: ' . ($response ?: 'HTTP ' . $http_code)]);
                exit();
            }
        }

        echo json_encode(['success' => true, 'message' => 'Profile completely updated!']);
        exit();
    }

    if ($action === 'save_preferences') {
        $theme       = strtolower(trim($_POST['theme'] ?? 'light'));
        $font_size   = trim($_POST['font_size'] ?? '16px');
        $sound_alert = isset($_POST['sound_alert']) ? (int)$_POST['sound_alert'] : 1;
        $target_uid  = !empty($user_id) ? (int)$user_id : (int)($_SESSION['user_id'] ?? $_SESSION['admin_id'] ?? 0);

        if ($target_uid > 0) {
            $stmt = $pdo->prepare("
                INSERT INTO user_profiles (user_id, theme, font_size, sound_alert) 
                VALUES (?, ?, ?, ?)
                ON CONFLICT (user_id) DO UPDATE SET 
                    theme = EXCLUDED.theme, 
                    font_size = EXCLUDED.font_size, 
                    sound_alert = EXCLUDED.sound_alert
            ");
            $stmt->execute([$target_uid, $theme, $font_size, $sound_alert]);

            $_SESSION['theme'] = $theme;
            $_SESSION['font_size'] = $font_size;
            $_SESSION['sound_alert'] = $sound_alert;
        }

        while (ob_get_level() > 0) { ob_end_clean(); }
        echo json_encode(['success' => true]);
        exit();
    }

    if ($action === 'add_center') { 
        requireRole(['superadmin'], $role); // Strictly restricted to Superadmin
        $name          = trim($_POST['name'] ?? '');
        $barangay      = trim($_POST['barangay'] ?? '');
        $capacity      = (int)($_POST['capacity'] ?? 0);
        $lat           = (float)($_POST['latitude'] ?? 0.0);
        $lng           = (float)($_POST['longitude'] ?? 0.0);
        $facility_type = strtolower(trim($_POST['facility_type'] ?? 'temporary'));
        if (!in_array($facility_type, ['permanent', 'temporary'], true)) {
            $facility_type = 'temporary';
        }
        
        $occupants = 0; $status = 'closed';
        try {
            $stmt = $pdo->prepare("INSERT INTO evacuation_centers (name, barangay, latitude, longitude, capacity, current_occupants, status, facility_type, geo_point) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ST_SetSRID(ST_MakePoint(?, ?), 4326))");
            $stmt->execute([$name, $barangay, $lat, $lng, $capacity, $occupants, $status, $facility_type, $lng, $lat]);
            ob_end_clean(); echo "success";
        } catch (Throwable $e) {
            ob_end_clean(); echo "Database Error: " . $e->getMessage();
        }
        exit();
    }
    if ($action === 'brgy_add_temporary_center') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');

        $name     = trim($_POST['name'] ?? '');
        $capacity = (int)($_POST['capacity'] ?? 0);
        $lat      = (float)($_POST['latitude'] ?? 0.0);
        $lng      = (float)($_POST['longitude'] ?? 0.0);

        // 1. Authoritative Barangay: Force the Barangay Admin's jurisdiction (cannot be spoofed)
        $target_brgy = trim($admin_brgy);
        if (empty($target_brgy) && !empty($user_id)) {
            $u_stmt = $pdo->prepare("SELECT barangay FROM users WHERE id = ?");
            $u_stmt->execute([$user_id]);
            if ($u_row = $u_stmt->fetch()) {
                $target_brgy = trim($u_row['barangay'] ?? '');
            }
        }

        if (strcasecmp($target_brgy, 'Burol Main') === 0) {
            $target_brgy = 'Burol';
        }

        if (empty($name) || empty($target_brgy) || $capacity <= 0 || $lat == 0.0 || $lng == 0.0) {
            echo json_encode(['success' => false, 'message' => 'Please fill in all facility fields and pin the location on the map.']);
            exit();
        }

        // 2. Hardcode strictly as temporary
        $facility_type = 'temporary';
        $occupants     = 0;
        $status        = 'closed';

        try {
            // Check if managed_by column exists in evacuation_centers
            $chk_m = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'evacuation_centers' AND column_name = 'managed_by'");
            if ($chk_m && $chk_m->fetchColumn()) {
                $stmt = $pdo->prepare("
                    INSERT INTO evacuation_centers 
                        (managed_by, name, barangay, latitude, longitude, capacity, current_occupants, status, facility_type, geo_point) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ST_SetSRID(ST_MakePoint(?, ?), 4326))
                ");
                $stmt->execute([$user_id, $name, $target_brgy, $lat, $lng, $capacity, $occupants, $status, $facility_type, $lng, $lat]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO evacuation_centers 
                        (name, barangay, latitude, longitude, capacity, current_occupants, status, facility_type, geo_point) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ST_SetSRID(ST_MakePoint(?, ?), 4326))
                ");
                $stmt->execute([$name, $target_brgy, $lat, $lng, $capacity, $occupants, $status, $facility_type, $lng, $lat]);
            }
            echo json_encode(['success' => true, 'message' => 'Temporary evacuation facility registered successfully.']);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => 'Database Error: ' . $e->getMessage()]);
        }
        exit();
    }
    if ($action === 'update_evac_center') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $id            = isset($_POST['id']) ? (int)$_POST['id'] : 0;
        $occupants     = isset($_POST['occupants']) ? (int)$_POST['occupants'] : 0;
        $status        = isset($_POST['status']) ? $_POST['status'] : 'closed';
        $facility_type = strtolower(trim($_POST['facility_type'] ?? 'temporary'));
        if (!in_array($facility_type, ['permanent', 'temporary'], true)) {
            $facility_type = 'temporary';
        }

        if ($id > 0) {
            try {
                $stmt = $pdo->prepare("UPDATE evacuation_centers SET current_occupants = ?, status = ?, facility_type = ?, last_updated = CURRENT_TIMESTAMP WHERE id = ?");
                $stmt->execute([$occupants, $status, $facility_type, $id]);
                echo "success";
            } catch (Throwable $e) {
                echo "Database Error: " . $e->getMessage();
            }
        } else {
            echo "Invalid Facility ID.";
        }
        exit();
    }

    if ($action === 'delete_center') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $id = (int)$_POST['id'];
        $stmt = $pdo->prepare("DELETE FROM evacuation_centers WHERE id = ?");
        $stmt->execute([$id]);
        ob_end_clean(); echo "success";
        exit();
    }
    
    if (isset($_POST['action']) && $_POST['action'] === 'end_broadcast') {
        requireRole($ADMIN_TIER_ROLES, $role);
        while (ob_get_level() > 0) { ob_end_clean(); }
        $id = (int)$_POST['id'];

        try {
            if ($role === 'superadmin') {
                $stmt = $pdo->prepare("UPDATE broadcasts SET is_active = 0 WHERE id = ?");
                $stmt->execute([$id]);
            } else {
                $stmt = $pdo->prepare("UPDATE broadcasts SET is_active = 0 WHERE id = ? AND (LOWER(TRIM(target_barangay)) = LOWER(?) OR target_barangay IS NULL)");
                $stmt->execute([$id, $admin_brgy]);
            }
            echo "success";
        } catch (Throwable $e) {
            echo "error";
        }
        exit();
    }

    if ($action === 'delete_archived') {
        requireRole($ADMIN_TIER_ROLES, $role);
        $id = (int)$_POST['id'];
        $stmt = $pdo->prepare("DELETE FROM incidents WHERE id = ?");
        $stmt->execute([$id]);
        ob_end_clean(); echo "success";
        exit();
    }

    if ($action === 'update_role') {
        requireRole(['superadmin'], $role);
        while (ob_get_level() > 0) { ob_end_clean(); }
        header('Content-Type: application/json');

        $target_user   = (int)($_POST['user_id'] ?? 0);
        $new_role      = trim($_POST['role'] ?? '');
        $allowed_roles = ['admin', 'user', 'responder', 'superadmin'];
        
        if (!in_array($new_role, $allowed_roles, true)) {
            echo json_encode(['success' => false, 'message' => 'Invalid role specified.']);
            exit();
        }
        if ($target_user === (int)$user_id) {
            echo json_encode(['success' => false, 'message' => 'Cannot change your own role.']);
            exit();
        }
        
        try {
            $stmt = $pdo->prepare("UPDATE users SET role = ? WHERE id = ?");
            $stmt->execute([$new_role, $target_user]);
            echo json_encode(['success' => true]);
        } catch (Throwable $e) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit();
    }

    if ($action === 'toggle_user_status') {
        requireRole(['superadmin'], $role);
        $target_user = (int)$_POST['user_id'];
        $current_status = $_POST['current_status'];
        $new_status = ($current_status === 'Active') ? 'Suspended' : 'Active';
        try {
            $stmt = $pdo->prepare("UPDATE users SET status = ? WHERE id = ?");
            $stmt->execute([$new_status, $target_user]);
            ob_end_clean(); echo json_encode(['success' => true]);
        } catch (Throwable $e) {
            ob_end_clean(); echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit();
    }

    if ($action === 'delete_user') {
        requireRole(['superadmin'], $role);
        $target_user = (int)($_POST['user_id'] ?? 0);

        if ($target_user === (int)$user_id) {
            ob_end_clean(); 
            echo json_encode(['success' => false, 'message' => 'Cannot delete your own account.']); 
            exit();
        }

        $chk = $pdo->prepare("SELECT role FROM users WHERE id = ?");
        $chk->execute([$target_user]);
        $user_row = $chk->fetch();

        if (!$user_row) {
            ob_end_clean();
            echo json_encode(['success' => false, 'message' => 'User not found.']);
            exit();
        }

        if ($user_row['role'] === 'superadmin') {
            ob_end_clean();
            echo json_encode(['success' => false, 'message' => 'Superadmin accounts cannot be deleted.']);
            exit();
        }

        $pdo->beginTransaction();
        try {
            $del_prof = $pdo->prepare("DELETE FROM user_profiles WHERE user_id = ?");
            $del_prof->execute([$target_user]);

            $upd_inc = $pdo->prepare("UPDATE incidents SET reported_by = NULL WHERE reported_by = ?");
            $upd_inc->execute([$target_user]);

            $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
            $stmt->execute([$target_user]);

            $pdo->commit();
            ob_end_clean();
            echo json_encode(['success' => true]);
        } catch (Throwable $e) {
            $pdo->rollBack();
            ob_end_clean();
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        }
        exit();
    }
}
?>