<?php
require_once '../php/config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once '../php/auth.php';

if (!isset($auth) || !($auth instanceof Auth)) {
    $auth = new Auth($pdo);
}

// 🚀 LOGOUT LISTENER
if (isset($_POST['logout']) || isset($_GET['logout'])) {
    $auth->logout();
    header('Location: ../php/login.php');
    exit();
}

$role = $_SESSION['role'] ?? '';
if (!$auth->isAdmin() && !$auth->isSuperAdmin() && $role !== 'barangay_admin') {
    header("Location: ../php/login.php");
    exit();
}

$user_id = (int)($_SESSION['user_id'] ?? 0);
$stmt = $pdo->prepare("SELECT barangay FROM users WHERE id = ?");
$stmt->execute([$user_id]);
$u_data = $stmt->fetch() ?: [];

$raw_assigned_brgy = trim($u_data['barangay'] ?? '');
$locationAliases = [
    'BUROL MAIN' => 'Burol'
];

$assigned_brgy = $raw_assigned_brgy;
if (array_key_exists(strtoupper($raw_assigned_brgy), $locationAliases)) {
    $assigned_brgy = $locationAliases[strtoupper($raw_assigned_brgy)];
}
$alt_brgy = (strcasecmp($assigned_brgy, 'Burol') === 0) ? 'Burol Main' : $assigned_brgy;
$_SESSION['barangay'] = $assigned_brgy;
session_write_close();

// 🚀 LIVE KPI API ENDPOINT (strictly scoped to authenticated admin's barangay)
if (isset($_GET['ajax_kpi'])) {
    header('Content-Type: application/json');
    if ($assigned_brgy === '') {
        echo json_encode([
            'active' => 0, 'deployed' => 0, 'evac' => 0,
            'active_details' => [], 'deployed_details' => [], 'evac_details' => []
        ]);
        exit();
    }

    // 1. Active Incidents & Details (exact barangay match)
    $s1 = $pdo->prepare("SELECT incident_type, barangay FROM incidents WHERE lower(status) NOT IN ('archived','rejected','spam') AND (lower(trim(barangay)) = lower(?) OR lower(trim(barangay)) = lower(?))");
    $s1->execute([$assigned_brgy, $alt_brgy]);
    $rows1 = $s1->fetchAll();
    $active_count = count($rows1);
    $active_details = [];
    foreach($rows1 as $row) { 
        $safeType = htmlspecialchars($row['incident_type'] ?? '', ENT_QUOTES, 'UTF-8');
        $safeBrgy = htmlspecialchars($row['barangay'] ?? '', ENT_QUOTES, 'UTF-8');
        $active_details[] = "<div style='display:flex; justify-content:space-between; align-items:center; padding:8px 0; border-bottom:1px solid var(--border-color);'><span><b>{$safeType}</b></span> <span style='font-size:0.7rem; color:var(--text-muted);'>{$safeBrgy}</span></div>"; 
    }

    // 2. Responders In-Zone (Checks current_incident_id)
    $s2 = $pdo->prepare("
        SELECT rt.team_name, i.incident_type 
        FROM response_teams rt 
        JOIN incidents i ON rt.current_incident_id = i.id 
        WHERE rt.current_incident_id IS NOT NULL AND rt.current_incident_id > 0
        AND (lower(trim(i.barangay)) = lower(?) OR lower(trim(i.barangay)) = lower(?))
    ");
    $s2->execute([$assigned_brgy, $alt_brgy]);
    $rows2 = $s2->fetchAll();
    $deployed_count = count($rows2);
    $deployed_details = [];
    foreach($rows2 as $row) { 
        $safeTeam = htmlspecialchars($row['team_name'] ?? '', ENT_QUOTES, 'UTF-8');
        $safeType = htmlspecialchars($row['incident_type'] ?? '', ENT_QUOTES, 'UTF-8');
        $deployed_details[] = "<div style='display:flex; justify-content:space-between; align-items:center; padding:8px 0; border-bottom:1px solid var(--border-color);'><span><b>{$safeTeam}</b></span> <span style='font-size:0.7rem; color:var(--color-info); font-weight:bold;'>{$safeType}</span></div>"; 
    }

    // 3. Evacuees & Details
    $s3 = $pdo->prepare("SELECT name, current_occupants FROM evacuation_centers WHERE current_occupants > 0 AND (lower(trim(barangay)) = lower(?) OR lower(trim(barangay)) = lower(?))");
    $s3->execute([$assigned_brgy, $alt_brgy]);
    $evac_count = 0;
    $evac_details = [];
    foreach($s3->fetchAll() as $row) { 
        $occ = (int)$row['current_occupants'];
        $evac_count += $occ; 
        $safeName = htmlspecialchars($row['name'] ?? '', ENT_QUOTES, 'UTF-8');
        $evac_details[] = "<div style='display:flex; justify-content:space-between; align-items:center; padding:8px 0; border-bottom:1px solid var(--border-color);'><span><b>{$safeName}</b></span> <span style='font-size:0.75rem; color:var(--color-warning); font-weight:bold;'>{$occ} PAX</span></div>"; 
    }
    
    echo json_encode([
        'active' => $active_count, 
        'deployed' => $deployed_count, 
        'evac' => $evac_count,
        'active_details' => $active_details,
        'deployed_details' => $deployed_details,
        'evac_details' => $evac_details
    ]);
    exit();
}

// BROADCAST LOGIC (City-wide or targeted to this barangay)
$b_stmt = $pdo->prepare("
    SELECT * FROM broadcasts
    WHERE is_active = 1
      AND (target_barangay IS NULL OR TRIM(target_barangay) = ''
           OR LOWER(TRIM(target_barangay)) = LOWER(?)
           OR LOWER(TRIM(target_barangay)) = LOWER(?))
    ORDER BY id DESC LIMIT 1
");
$b_stmt->execute([$assigned_brgy, $alt_brgy]);
$active_broadcast = $b_stmt->fetch() ?: null;

$db_dismissed = 0;
$sound_saved  = 1;
try {
    $stmt_d = $pdo->prepare("SELECT dismissed_broadcast_id, COALESCE(sound_alert, 1) AS sound_alert FROM user_profiles WHERE user_id = ?");
    $stmt_d->execute([$user_id]);
    $d_res = $stmt_d->fetch();
    $db_dismissed = (int)($d_res['dismissed_broadcast_id'] ?? 0);
    $sound_saved  = (int)($d_res['sound_alert'] ?? 1);
} catch (Throwable $e) {
    $db_dismissed = 0;
}

$cookie_dismissed = (int)($_COOKIE['dismissed_broadcast_id'] ?? 0);
$dismissed_id = max($db_dismissed, $cookie_dismissed);

$show_banner = ($active_broadcast && (int)$active_broadcast['id'] !== $dismissed_id);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Barangay Command | CDRRMO</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <link rel="stylesheet" href="../css/client/navbar.css">
    <link rel="stylesheet" href="../css/client/dashboard.css">
</head>
<body>

    <?php include 'navbar.php'; ?>

    <main class="main-content">
        <header style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 30px;">
            <div>
                <h1 style="margin: 0; font-size: 2rem;">Barangay Command</h1>
                <p style="margin-top: 5px; font-weight: 800; color: #666;">
                    Jurisdiction: <span style="color: #d32f2f;"><?php echo htmlspecialchars($assigned_brgy ?: 'Unassigned'); ?></span>
                    <?php if($raw_assigned_brgy !== $assigned_brgy): ?>
                        <small style="color: #999;">(Mapped from: <?php echo htmlspecialchars($raw_assigned_brgy); ?>)</small>
                    <?php endif; ?>
                </p>
            </div>
        </header>

        <?php if ($show_banner): 
            $bg_color = '#1976d2'; 
            if ($active_broadcast['severity'] === 'warning') $bg_color = '#f57c00';
            if ($active_broadcast['severity'] === 'critical') $bg_color = '#d32f2f';
        ?>
            <div id="global-broadcast-banner" data-broadcast-id="<?php echo $active_broadcast['id']; ?>" style="background: <?php echo $bg_color; ?>; color: white; padding: 15px 25px; border-radius: 15px; margin-bottom: 25px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 4px 15px rgba(0,0,0,0.2); position: relative; z-index: 2000;">
                <div>
                    <h3 style="margin: 0 0 5px 0; display: flex; align-items: center; gap: 10px; color: white !important;"><i class='bx bx-broadcast bx-tada'></i> <?php echo htmlspecialchars($active_broadcast['title']); ?></h3>
                    <p style="margin: 0; font-size: 0.95rem; font-weight: 600; color: white !important;"><?php echo nl2br(htmlspecialchars($active_broadcast['message'])); ?></p>
                </div>
                <button onclick="dismissBroadcast(<?php echo $active_broadcast['id']; ?>)" style="background: rgba(0,0,0,0.2); border: none; color: white; padding: 10px 18px; border-radius: 10px; cursor: pointer; font-weight: 800;">Dismiss</button>
            </div>
        <?php endif; ?>

        <div class="kpi-grid">
            <div class="kpi-card red">
                <div class="kpi-header-row">
                    <i class='bx bxs-error-circle' style="font-size:3.5rem; color:#d32f2f;"></i>
                    <div class="kpi-card-content">
                        <h3 id="live-kpi-active"><span class="skeleton skeleton-counter"></span></h3>
                        <p>Active Local Incidents</p>
                    </div>
                </div>
                <div class="kpi-details-container" id="kpi-active-details">
                    <div style="background:none; border:none; text-align:center; opacity:0.6; padding:10px;">Loading details...</div>
                </div>
            </div>
            
            <div class="kpi-card blue">
                <div class="kpi-header-row">
                    <i class='bx bxs-ambulance' style="font-size:3.5rem; color:#1976d2;"></i>
                    <div class="kpi-card-content">
                        <h3 id="live-kpi-deployed"><span class="skeleton skeleton-counter"></span></h3>
                        <p>Responders In-Zone</p>
                    </div>
                </div>
                <div class="kpi-details-container" id="kpi-deployed-details">
                    <div style="background:none; border:none; text-align:center; opacity:0.6; padding:10px;">Loading details...</div>
                </div>
            </div>

            <div class="kpi-card green">
                <div class="kpi-header-row">
                    <i class='bx bxs-group' style="font-size:3.5rem; color:#388e3c;"></i>
                    <div class="kpi-card-content">
                        <h3 id="live-kpi-evac"><span class="skeleton skeleton-counter"></span></h3>
                        <p>Local Evacuees</p>
                    </div>
                </div>
                <div class="kpi-details-container" id="kpi-evacuees-details">
                    <div style="background:none; border:none; text-align:center; opacity:0.6; padding:10px;">Loading details...</div>
                </div>
            </div>
        </div>

        <div class="dashboard-grid">
            <div class="main-col">
                <div class="sitting-panel" style="padding: 20px;">
                    <div class="panel-header">
                        <h2 style="margin: 0; font-size: 1.4rem;"><i class='bx bxs-map-pin' style="color:#d32f2f;"></i> Sector Map</h2>
                    </div>
                    <div id="dasma-map"></div>
                </div>
            </div>

            <div class="side-col">
                <div class="sitting-panel">
                    <div class="panel-header">
                        <h2 style="margin: 0; font-size: 1.4rem;"><i class='bx bx-list-ul' style="color:#1976d2;"></i> Local Incident Feed</h2>
                    </div>
                    <div class="table-scroll-wrapper">
                        <table class="triage-table">
                            <thead><tr>
                                <th style="width: 15%;">Time</th>
                                <th style="width: 25%;">Location</th>
                                <th style="width: 20%;">Incident Type</th>
                                <th style="width: 10%; text-align: center;">Evidence</th>
                                <th style="width: 15%; text-align: center;">Severity & Status</th>
                                <th style="width: 15%; text-align: center;">Actions</th>
                            </tr></thead>
                            <tbody id="local-incident-table">
                                <tr class="skeleton-row">
                                    <td><div class="skeleton skeleton-line" style="width: 60px;"></div></td>
                                    <td><div class="skeleton skeleton-line" style="width: 130px;"></div></td>
                                    <td><div class="skeleton skeleton-line" style="width: 90px;"></div></td>
                                    <td style="text-align: center;"><div class="skeleton skeleton-line" style="width: 40px; margin: 0 auto;"></div></td>
                                    <td style="text-align: center;"><div class="skeleton skeleton-line" style="width: 70px; margin: 0 auto;"></div></td>
                                    <td style="text-align: center;"><div class="skeleton skeleton-line" style="width: 50px; margin: 0 auto;"></div></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- REJECT MODAL WITH AUDIT CATEGORIES -->
        <div id="rejectModal" class="modal">
            <div class="modal-content" style="max-width: 460px;">
                <div class="close-modal" onclick="closeModal('rejectModal')"><i class='bx bx-x'></i></div>
                <div class="modal-header">
                    <h3 style="margin:0; color:#d32f2f; display:flex; align-items:center; gap:8px;">
                        <i class='bx bx-x-circle'></i> Reject Incident Report
                    </h3>
                </div>
                <div class="modal-body" style="margin-top: 15px;">
                    <input type="hidden" id="reject_incident_ids">
                    <p style="font-size: 0.85rem; color: #666; margin-bottom: 15px;">
                        Specify the reason for rejecting <b id="reject_incident_display" style="color: #222;">this incident</b>. This will be sent to the Report Bin and logged under your officer credentials.
                    </p>
                    
                    <label style="display:block; margin-bottom:6px; font-weight:800; color:#444; text-transform:uppercase; font-size:0.75rem;">Rejection Category</label>
                    <select id="reject_category" class="filter-dropdown" style="width:100%; margin-bottom:15px; padding:10px; border-radius:10px; border:1px solid #ccc; font-weight:700;">
                        <option value="False Alarm">False Alarm</option>
                        <option value="Prank / Spam">Prank / Spam Report</option>
                        <option value="Incomplete Information">Incomplete / Invalid Information</option>
                        <option value="Other / Unspecified">Other / Unspecified</option>
                    </select>

                    <label style="display:block; margin-bottom:6px; font-weight:800; color:#444; text-transform:uppercase; font-size:0.75rem;">Officer Remarks / Explanation</label>
                    <textarea id="reject_notes" class="filter-dropdown" style="width:100%; height:80px; margin-bottom:20px; resize:none; padding:10px; border-radius:10px; border:1px solid #ccc;" placeholder="Provide brief verification notes or reason for rejection..."></textarea>

                    <div style="display:flex; gap:10px;">
                        <button type="button" class="btn-sm" style="background:#777; flex:1; padding:12px; font-size:0.95rem;" onclick="closeModal('rejectModal')">Cancel</button>
                        <button type="button" class="btn-sm" style="background:#d32f2f; flex:1; padding:12px; font-size:0.95rem; font-weight:800;" onclick="submitRejectIncident()">Confirm Reject</button>
                    </div>
                </div>
            </div>
        </div>

        <div id="verifyModal" class="modal">
            <div class="modal-content" style="max-width: 450px;">
                <div class="close-modal" onclick="closeModal('verifyModal')"><i class='bx bx-x'></i></div>
                <div class="modal-header">
                    <h3 style="margin:0;"><i class='bx bx-check-shield' style="color: #8e24aa;"></i> Verification & Severity</h3>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="verify_incident_ids">
                    <label style="display:block; margin-bottom:10px; font-weight:800; color:#555; text-transform:uppercase; font-size:0.8rem;">Set Severity Level</label>
                    <select id="verify_severity" class="filter-dropdown" style="width:100%; margin-bottom:15px;">
                        <option value="Critical">Critical</option>
                        <option value="Major">Major</option>
                        <option value="Minor">Minor</option>
                        <option value="Info">Info Only</option>
                    </select>
                    <label style="display:block; margin-bottom:10px; font-weight:800; color:#555; text-transform:uppercase; font-size:0.8rem;">Admin Remarks (Optional)</label>
                    <textarea id="verify_remarks" class="filter-dropdown" style="width:100%; height:80px; margin-bottom:20px; resize:none;" placeholder="Enter verification notes..."></textarea>
                    <button class="btn-sm" style="background:#8e24aa; width:100%; padding:14px; font-size:1rem;" onclick="submitVerify()">Update Severity</button>
                </div>
            </div>
        </div>

        <div id="dispatchModal" class="modal">
            <div class="modal-content" style="max-width: 450px;">
                <div class="close-modal" onclick="closeModal('dispatchModal')"><i class='bx bx-x'></i></div>
                <div class="modal-header">
                    <h3 style="margin:0;"><i class='bx bxs-truck' style="color: #388e3c;"></i> Dispatch Units</h3>
                </div>
                <div class="modal-body">
                    <input type="hidden" id="dispatch_incident_id">
                    <p id="dispatch_incident_name" style="font-weight:900; font-size:1.2rem; margin-bottom:20px; color:#d32f2f;"></p>
                    <label style="display:block; margin-bottom:10px; font-weight:800; color:#555; text-transform:uppercase; font-size:0.8rem;">Operational Response Teams</label>
                    <div id="available_teams_list" style="max-height:220px; overflow-y:auto; margin-bottom:25px; border:1px solid #edf2f7; border-radius:15px; padding:10px; background:#fdfdfd;">
                        <div style='text-align:center; padding:20px; color:#888;'><i class='bx bx-loader-alt bx-spin'></i> Loading units...</div>
                    </div>
                    <button class="btn-sm" style="background:#388e3c; padding:14px; font-size:1rem;" onclick="submitDispatch()">Deploy Selected Teams</button>
                </div>
            </div>
        </div>

        <div id="evidenceModal" class="modal">
            <div class="modal-content" style="text-align: center; max-width: 600px; padding: 40px 24px 24px;">
                <div class="close-modal" onclick="closeModal('evidenceModal')"><i class='bx bx-x'></i></div>
                <img id="evidenceImageFull" src="" style="max-width: 100%; max-height: 70vh; border-radius: 12px; border: 1px solid var(--border-color); display: inline-block;">
                <div id="evidenceCaption" style="color: var(--text-primary); margin-top: 15px; font-size: 1rem; font-weight: 700; line-height: 1.4;"></div>
            </div>
        </div>

        <div id="universalModal" class="modal">
            <div class="modal-content" style="text-align: center; width: 350px; padding: 40px;">
                <i id="uniModalIcon" class='bx bxs-help-circle' style="font-size: 4rem; margin-bottom: 15px;"></i>
                <h3 id="uniModalTitle" style="margin-bottom: 10px;">Confirm</h3>
                <p id="uniModalText" style="margin-bottom: 25px; color: #888; font-weight: 600;">Message</p>
                <div style="display: flex; gap: 12px;" id="uniModalButtons"></div>
            </div>
        </div>

        <div id="mobileIncidentModal" class="modal">
            <div class="modal-content modal-mobile-incident-card">
                <div class="modal-mobile-header">
                    <h3 id="m-incident-title"><i class='bx bx-detail' style="color:#d32f2f;"></i> Incident Details</h3>
                    <button type="button" class="close-modal-inline" onclick="closeModal('mobileIncidentModal')" aria-label="Close modal">
                        <i class='bx bx-x'></i>
                    </button>
                </div>
                <div id="m-incident-body" class="modal-mobile-scroll"></div>
                <div class="modal-mobile-footer">
                    <button type="button" class="btn-close-modal" onclick="closeModal('mobileIncidentModal')">
                        <i class='bx bx-x'></i> Close
                    </button>
                </div>
            </div>
        </div>
        <!-- ESCALATE TO CDRRMO MODAL -->
        <div id="escalateModal" class="modal">
            <div class="modal-content" style="max-width: 460px;">
                <div class="close-modal" onclick="closeModal('escalateModal')"><i class='bx bx-x'></i></div>
                <div class="modal-header">
                    <h3 style="margin:0; color:#d32f2f; display:flex; align-items:center; gap:8px;">
                        <i class='bx bx-up-arrow-circle'></i> Escalate to CDRRMO Superadmin
                    </h3>
                </div>
                <div class="modal-body" style="margin-top: 15px;">
                    <input type="hidden" id="escalate_incident_id">
                    <p style="font-size: 0.85rem; color: #888; margin-bottom: 15px; line-height: 1.4;">
                        Transferring this incident to the <b>CDRRMO City Command Center</b>. All city-wide response units will be alerted.
                    </p>

                    <label style="display:block; margin-bottom:6px; font-weight:800; color:#bbb; text-transform:uppercase; font-size:0.75rem;">Escalation Reason</label>
                    <select id="escalate_reason_preset" class="filter-dropdown" style="width:100%; margin-bottom:12px; padding:10px; border-radius:10px; border:1px solid rgba(255,255,255,0.15); font-weight:700; background:var(--surface, #1e1e1e); color:var(--text, #fff);" onchange="document.getElementById('escalate_reason').value = this.value">
                        <option value="No local response units available.">No local response units available</option>
                        <option value="Specialized equipment needed (Heavy Rescue / HazMat / Aerial).">Specialized equipment needed</option>
                        <option value="Incident rapidly escalating / Mass casualty.">Incident rapidly escalating / Mass casualty</option>
                        <option value="Multiple concurrent incidents across barangay.">Multiple concurrent incidents in barangay</option>
                    </select>

                    <label style="display:block; margin-bottom:6px; font-weight:800; color:#bbb; text-transform:uppercase; font-size:0.75rem;">Officer Notes / Remarks</label>
                    <textarea id="escalate_reason" class="filter-dropdown" style="width:100%; height:75px; margin-bottom:20px; resize:none; padding:10px; border-radius:10px; border:1px solid rgba(255,255,255,0.15); background:var(--surface, #1e1e1e); color:var(--text, #fff);" placeholder="Describe the current field situation...">No local response units available.</textarea>

                    <div style="display:flex; gap:10px;">
                        <button type="button" class="btn-sm" style="background:#555; flex:1; padding:12px; font-size:0.95rem; justify-content:center;" onclick="closeModal('escalateModal')">Cancel</button>
                        <button type="button" id="btnConfirmEscalate" class="btn-sm" style="background:#d32f2f; flex:1; padding:12px; font-size:0.95rem; font-weight:800; justify-content:center;" onclick="submitEscalateToSuperadmin()">Confirm Escalation</button>
                    </div>
                </div>
            </div>
        </div>
    </main>
<script>
    window.soundEnabled = <?= ($sound_saved ?? 1) ? 'true' : 'false' ?>;
    window.ASSIGNED_BRGY = <?= json_encode($assigned_brgy); ?>;
</script>
<script src="../js/client/dashboard.js?v=<?= filemtime('../js/client/dashboard.js') ?>"></script>
</body>
</html>