<?php
session_start();
require_once '../php/config.php';
require_once '../php/auth.php';

if (!isset($auth)) { 
    $auth = new Auth($pdo); 
}

$role = $_SESSION['role'] ?? '';
if (!$auth->is_logged_in() || !in_array($role, ['admin', 'barangay_admin', 'superadmin'], true)) {
    header("Location: ../php/login.php");
    exit();
}

$user_id = (int)($_SESSION['user_id'] ?? 0);
$my_brgy = trim($_SESSION['barangay'] ?? '');

if (empty($my_brgy) && $user_id > 0) {
    $stmt = $pdo->prepare("SELECT barangay FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $res = $stmt->fetch();
    $my_brgy = trim($res['barangay'] ?? '');
    $_SESSION['barangay'] = $my_brgy;
}
if (strcasecmp($my_brgy, 'Burol Main') === 0) {
    $my_brgy = 'Burol';
}
$target_brgy = $my_brgy;
$alt_brgy    = (strcasecmp($target_brgy, 'Burol') === 0) ? 'Burol Main' : $target_brgy;

// 1. Fetch Archive Vault Incidents
if ($target_brgy !== '') {
    $query = "
        SELECT i.id, i.barangay, i.incident_type, i.severity, i.latitude, i.longitude, i.created_at, i.image_path,
        to_char(i.created_at, 'Mon DD, YYYY - HH12:MI AM') as date_str,
        to_char(i.created_at, 'HH12:MI AM') as reported_time,
        (SELECT to_char(il.created_at, 'HH12:MI AM') FROM incident_logs il WHERE il.incident_id = i.id AND (LOWER(il.log_message) LIKE '%on scene%' OR LOWER(il.log_message) LIKE '%on-scene%') ORDER BY il.created_at ASC LIMIT 1) as arrived_time,
        (SELECT to_char(il.created_at, 'HH12:MI AM') FROM incident_logs il WHERE il.incident_id = i.id AND LOWER(il.log_message) LIKE '%resolved%' ORDER BY il.created_at DESC LIMIT 1) as resolved_time,
        (SELECT trunc(extract(epoch FROM (il.created_at - i.created_at)) / 60)::int FROM incident_logs il WHERE il.incident_id = i.id AND LOWER(il.log_message) LIKE '%resolved%' ORDER BY il.created_at DESC LIMIT 1) as duration_minutes,
        (SELECT string_agg(to_char(il.created_at, 'HH12:MI AM') || '|-|' || COALESCE(u.username, 'System') || '|-|' || il.log_message, '|||' ORDER BY il.created_at ASC, il.id ASC) 
         FROM incident_logs il 
         LEFT JOIN users u ON il.user_id = u.id 
         WHERE il.incident_id = i.id) as all_logs,
        (SELECT il.log_message FROM incident_logs il WHERE il.incident_id = i.id ORDER BY il.created_at ASC LIMIT 1) as initial_reporter_log
        FROM incidents i
        WHERE lower(i.status) IN ('archived', 'resolved') 
          AND (lower(trim(i.barangay)) = lower(?) OR lower(trim(i.barangay)) = lower(?))
        ORDER BY i.created_at DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute([$target_brgy, $alt_brgy]);
    $result = $stmt->fetchAll();
} else {
    $result = [];
}

$incidents = [];
$type_counts = [];

foreach ($result as $row) {
    $incidents[] = $row;
    $type = $row['incident_type'] ?? 'Other';
    $type_counts[$type] = ($type_counts[$type] ?? 0) + 1;
}

// 2. Fetch Rejection Audit Records & Breakdown
if ($target_brgy !== '') {
    $bin_query = "
        SELECT i.id, i.barangay, i.incident_type, i.severity, i.latitude, i.longitude, i.created_at, i.image_path, i.admin_remarks,
        to_char(i.created_at, 'Mon DD, YYYY - HH12:MI AM') as date_str,
        sr.reason as spam_reason,
        (SELECT il.log_message FROM incident_logs il WHERE il.incident_id = i.id ORDER BY il.created_at ASC LIMIT 1) as initial_reporter_log,
        (SELECT string_agg(to_char(il.created_at, 'HH12:MI AM') || '|-|' || COALESCE(u.username, 'System') || '|-|' || il.log_message, '|||' ORDER BY il.created_at ASC, il.id ASC) 
         FROM incident_logs il 
         LEFT JOIN users u ON il.user_id = u.id 
         WHERE il.incident_id = i.id) as all_logs
        FROM incidents i
        LEFT JOIN spam_reports sr ON sr.incident_id = i.id
        WHERE lower(i.status) = 'rejected'
          AND (lower(trim(i.barangay)) = lower(?) OR lower(trim(i.barangay)) = lower(?))
        ORDER BY i.created_at DESC";

    $b_stmt = $pdo->prepare($bin_query);
    $b_stmt->execute([$target_brgy, $alt_brgy]);
    $b_res = $b_stmt->fetchAll();
} else {
    $b_res = [];
}

$rejected_incidents = [];
$rejection_categories = [
    'False Alarm'            => 0,
    'Out of Jurisdiction'    => 0,
    'Duplicate Report'       => 0,
    'Prank / Spam'           => 0,
    'Incomplete Information' => 0,
    'Other / Unspecified'    => 0
];

foreach ($b_res as $brow) {
    $rejected_incidents[] = $brow;
    $combined_reason = ($brow['admin_remarks'] ?? '') . ' ' . ($brow['spam_reason'] ?? '');
    
    $matched = false;
    foreach (array_keys($rejection_categories) as $cat) {
        if (stripos($combined_reason, $cat) !== false) {
            $rejection_categories[$cat]++;
            $matched = true;
            break;
        }
    }
    if (!$matched) {
        $rejection_categories['Other / Unspecified']++;
    }
}

$total_rejections = count($rejected_incidents);

function getAuditPct(int $count, int $total): int {
    return ($total > 0) ? (int)round(($count / $total) * 100) : 0;
}

$js_incidents = json_encode($incidents ?: []);
$js_rejected  = json_encode($rejected_incidents ?: []);
$pie_labels   = json_encode(array_keys($type_counts));
$pie_values   = json_encode(array_values($type_counts));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Sector Analytics | Command Center</title>
    <link href='https://unpkg.com/boxicons@2.1.4/css/boxicons.min.css' rel='stylesheet'>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="../css/client/navbar.css">
    <link rel="stylesheet" href="../css/client/analytics.css?v=<?= filemtime('../css/client/analytics.css') ?>">
</head>
<body>

    <?php include 'navbar.php'; ?>

    <main class="main-content">
        <header class="page-header">
            <div>
                <h1>Sector Analytics</h1>
                <p>Sector: <span style="color: var(--color-critical, #d32f2f); font-weight: 800;"><?php echo htmlspecialchars($my_brgy ?: 'Unassigned'); ?></span></p>
            </div>
            <div class="header-actions">
                <button type="button" class="btn-generate-report" onclick="openReportModal()">
                    <i class='bx bxs-file-pdf'></i> Generate Report
                </button>
            </div>
        </header>

        <!-- 1. FULL WIDTH: Incident Archive Vault -->
        <div class="analytics-full-width">
            <div class="sitting-panel vault-panel">
                <div class="panel-header">
                    <h2><i class='bx bxs-archive' style="color:#607d8b;"></i> Incident Archive Vault</h2>
                    <div class="filter-group">
                        <select id="vaultTimeFilter" class="filter-dropdown" onchange="filterVaultData()">
                            <option value="all">All Time</option>
                            <option value="year">Past Year</option>
                            <option value="quarter">Past Quarter</option>
                            <option value="month">Past Month</option>
                            <option value="week">Past Week</option>
                            <option value="today">Today</option>
                        </select>
                        <select id="vaultTypeFilter" class="filter-dropdown" onchange="filterVaultData()">
                            <option value="all">All Types</option>
                        </select>
                    </div>
                </div>

                <div class="table-scroll-wrapper">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th style="width: 38%;">INCIDENT & LOGS</th>
                                <th class="mobile-hide" style="width: 22%;">LOCATION & STATUS</th>
                                <th class="mobile-hide" style="width: 25%;">RESPONSE TIMELINE</th>
                                <th class="mobile-hide" style="width: 15%; text-align:center;">ACTION</th>
                            </tr>
                        </thead>
                        <tbody id="vaultTableBody">
                            <?php if (empty($incidents)): ?>
                                <tr><td colspan="4" style="text-align: center; color: #888; padding: 40px; font-weight: bold;">No historical records found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($incidents as $inc): 
                                    $badge = strtolower($inc['severity']) === 'critical' ? 'critical' : (strtolower($inc['severity']) === 'minor' ? 'minor' : 'major');
                                    $safe_img = addslashes($inc['image_path'] ?? '');
                                    $safe_type = addslashes($inc['incident_type']);
                                    $safe_brgy = addslashes($inc['barangay']);
                                    $rep_log = !empty($inc['initial_reporter_log']) ? '"' . htmlspecialchars($inc['initial_reporter_log']) . '"' : 'No initial notes';
                                    $total_time = ($inc['duration_minutes'] !== null) ? $inc['duration_minutes'] . 'm' : 'N/A';
                                ?>
                                <tr class="clickable-row" onclick="openMobileModal(this)">
                                    <td>
                                        <div class="incident-title-text"><?php echo htmlspecialchars($inc['incident_type']); ?></div>
                                        <div class="incident-date-text"><?php echo $inc['date_str']; ?></div>
                                        <div class="mobile-sub-badges">
                                            <span class="badge <?php echo $badge; ?>"><?php echo strtoupper($inc['severity']); ?></span>
                                            <span class="badge" style="background: #424242;"><?php echo htmlspecialchars($inc['barangay']); ?></span>
                                        </div>
                                        <div class="reporter-log-snippet"><?php echo $rep_log; ?></div>
                                    </td>
                                    <td class="mobile-hide">
                                        <div style="font-weight: 800; font-size: 0.95rem;"><?php echo htmlspecialchars($inc['barangay']); ?></div>
                                        <span class="badge <?php echo $badge; ?>" style="margin-top: 5px;"><?php echo strtoupper($inc['severity']); ?></span>
                                    </td>
                                    <td class="mobile-hide">
                                        <div class="timeline-meta">
                                            <div><b>Reported:</b> <span><?php echo $inc['reported_time'] ?: 'Unknown'; ?></span></div>
                                            <div><b>Arrived:</b> <span><?php echo $inc['arrived_time'] ?: 'Unknown'; ?></span></div>
                                            <div><b>Resolved:</b> <span><?php echo $inc['resolved_time'] ?: 'Pending'; ?></span></div>
                                            <div style="color: var(--color-critical, #d32f2f); font-weight: 800;"><b>Total Time:</b> <span><?php echo $total_time; ?></span></div>
                                        </div>
                                    </td>
                                    <td class="mobile-hide" style="text-align:center;">
                                        <div class="btn-action-group">
                                            <button type="button" class="btn-table-icon bg-green" onclick="event.stopPropagation(); viewEvidence(<?= htmlspecialchars(json_encode($inc['image_path'] ?? ''), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($inc['incident_type'] ?? ''), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($inc['barangay'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)"><i class='bx bx-image'></i></button>
                                            <button type="button" class="btn-table-icon bg-blue" data-logs="<?= htmlspecialchars($inc['all_logs'] ?? '', ENT_QUOTES, 'UTF-8') ?>" data-type="<?= htmlspecialchars($inc['incident_type'], ENT_QUOTES, 'UTF-8') ?>" onclick="event.stopPropagation(); openLogModal(this)"><i class='bx bx-list-ul'></i></button>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- 2. SIDE-BY-SIDE: Charts Grid -->
        <div class="analytics-charts-row">
            <div class="sitting-panel">
                <div class="panel-header">
                    <h2><i class='bx bxs-pie-chart-alt-2' style="color:#f57c00;"></i> Incident Breakdown</h2>
                </div>
                <div class="chart-wrapper">
                    <canvas id="breakdownPieChart"></canvas>
                </div>
            </div>

            <div class="sitting-panel">
                <div class="panel-header">
                    <h2><i class='bx bx-line-chart' style="color:#d32f2f;"></i> Disaster Seasonality</h2>
                    <select id="seasonalityFilter" class="filter-dropdown" onchange="renderSeasonality()">
                        <option value="all">All Time</option>
                        <option value="year">Past Year</option>
                        <option value="month">Past Month</option>
                        <option value="week">Past Week</option>
                    </select>
                </div>
                <div class="chart-wrapper">
                    <canvas id="seasonalityLineChart"></canvas>
                </div>
            </div>
        </div>

        <!-- 3. FULL WIDTH: Report Bin & Rejection Audit -->
        <div class="sitting-panel report-bin-panel">
            <div class="panel-header">
                <div>
                    <h2><i class='bx bxs-trash' style="color:#d32f2f;"></i> Report Bin & Rejection Audit</h2>
                    <p style="color: var(--text-secondary, #666); font-size: 0.82rem; font-weight: 700; margin: 4px 0 0 0;">
                        Granular breakdown of filtered false alarms, duplicates, and out-of-jurisdiction calls for <?php echo htmlspecialchars($my_brgy); ?>.
                    </p>
                </div>
                <span class="count-pill"><?php echo $total_rejections; ?> TOTAL REJECTIONS</span>
            </div>

            <!-- 6 KPI Rejection Category Cards -->
            <div class="audit-kpi-grid">
                <div class="audit-card red">
                    <span class="audit-title">FALSE ALARM</span>
                    <div class="audit-body">
                        <h3><?php echo $rejection_categories['False Alarm']; ?></h3>
                        <span class="audit-pct"><?php echo getAuditPct($rejection_categories['False Alarm'], $total_rejections); ?>%</span>
                    </div>
                </div>
                <div class="audit-card orange">
                    <span class="audit-title">OUT OF JURISDICTION</span>
                    <div class="audit-body">
                        <h3><?php echo $rejection_categories['Out of Jurisdiction']; ?></h3>
                        <span class="audit-pct"><?php echo getAuditPct($rejection_categories['Out of Jurisdiction'], $total_rejections); ?>%</span>
                    </div>
                </div>
                <div class="audit-card blue">
                    <span class="audit-title">DUPLICATE REPORT</span>
                    <div class="audit-body">
                        <h3><?php echo $rejection_categories['Duplicate Report']; ?></h3>
                        <span class="audit-pct"><?php echo getAuditPct($rejection_categories['Duplicate Report'], $total_rejections); ?>%</span>
                    </div>
                </div>
                <div class="audit-card purple">
                    <span class="audit-title">PRANK / SPAM</span>
                    <div class="audit-body">
                        <h3><?php echo $rejection_categories['Prank / Spam']; ?></h3>
                        <span class="audit-pct"><?php echo getAuditPct($rejection_categories['Prank / Spam'], $total_rejections); ?>%</span>
                    </div>
                </div>
                <div class="audit-card teal">
                    <span class="audit-title">INCOMPLETE INFO</span>
                    <div class="audit-body">
                        <h3><?php echo $rejection_categories['Incomplete Information']; ?></h3>
                        <span class="audit-pct"><?php echo getAuditPct($rejection_categories['Incomplete Information'], $total_rejections); ?>%</span>
                    </div>
                </div>
                <div class="audit-card gray">
                    <span class="audit-title">OTHER / UNSPECIFIED</span>
                    <div class="audit-body">
                        <h3><?php echo $rejection_categories['Other / Unspecified']; ?></h3>
                        <span class="audit-pct"><?php echo getAuditPct($rejection_categories['Other / Unspecified'], $total_rejections); ?>%</span>
                    </div>
                </div>
            </div>

            <!-- Rejection Audit Records Table -->
            <div class="table-scroll-wrapper" style="margin-top: 15px;">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th style="width: 32%;">INCIDENT & CITIZEN INPUT</th>
                            <th class="mobile-hide" style="width: 18%;">JURISDICTION</th>
                            <th class="mobile-hide" style="width: 36%;">REJECTION AUDIT & OFFICER REASON</th>
                            <th class="mobile-hide" style="width: 14%; text-align:center;">EVIDENCE</th>
                        </tr>
                    </thead>
                    <tbody id="binTableBody">
                        <?php if (empty($rejected_incidents)): ?>
                            <tr><td colspan="4" style="text-align: center; color: #888; padding: 35px; font-weight: bold;">Report Bin is clean. No rejected incidents recorded.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rejected_incidents as $rinc): 
                                $safe_img = addslashes($rinc['image_path'] ?? '');
                                $safe_type = addslashes($rinc['incident_type']);
                                $safe_brgy = addslashes($rinc['barangay']);
                                $reject_reason = $rinc['admin_remarks'] ?: ($rinc['spam_reason'] ?: 'Rejected without note');
                                $r_log = !empty($rinc['initial_reporter_log']) ? '"' . htmlspecialchars($rinc['initial_reporter_log']) . '"' : 'No citizen notes';
                            ?>
                            <tr class="clickable-row" onclick="openMobileModal(this)">
                                <td>
                                    <div class="incident-title-text" style="color: #d32f2f;"><?php echo htmlspecialchars($rinc['incident_type']); ?></div>
                                    <div class="incident-date-text"><?php echo $rinc['date_str']; ?></div>
                                    <div class="mobile-sub-badges">
                                        <span class="badge" style="background: #424242;"><?php echo htmlspecialchars($rinc['barangay']); ?></span>
                                        <span class="badge" style="background: #b71c1c;">REJECTED</span>
                                    </div>
                                    <div class="reporter-log-snippet"><?php echo $r_log; ?></div>
                                </td>
                                <td class="mobile-hide">
                                    <span style="font-weight: 800; font-size: 0.95rem;"><?php echo htmlspecialchars($rinc['barangay']); ?></span>
                                </td>
                                <td class="mobile-hide">
                                    <div style="font-size: 0.85rem; font-weight: 700; line-height: 1.4; color: var(--text-secondary, #475569);">
                                        <i class='bx bx-error-circle' style="color: #d32f2f; vertical-align: middle;"></i>
                                        <?php echo htmlspecialchars($reject_reason); ?>
                                    </div>
                                </td>
                                <td class="mobile-hide" style="text-align:center;">
                                    <div class="btn-action-group">
                                        <button type="button" class="btn-table-icon bg-green" onclick="event.stopPropagation(); viewEvidence(<?= htmlspecialchars(json_encode($rinc['image_path'] ?? ''), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($rinc['incident_type'] ?? ''), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(json_encode($rinc['barangay'] ?? ''), ENT_QUOTES, 'UTF-8') ?>)"><i class='bx bx-image'></i></button>
                                        <button type="button" class="btn-table-icon bg-blue" data-logs="<?= htmlspecialchars($rinc['all_logs'] ?? '', ENT_QUOTES, 'UTF-8') ?>" data-type="<?= htmlspecialchars($rinc['incident_type'], ENT_QUOTES, 'UTF-8') ?>" onclick="event.stopPropagation(); openLogModal(this)"><i class='bx bx-list-ul'></i></button>
                                        <button type="button" class="btn-table-icon bg-red" onclick="event.stopPropagation(); deleteArchived(<?php echo (int)$rinc['id']; ?>)" title="Delete record"><i class='bx bx-trash'></i></button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </main>

    <!-- GENERATE REPORT MODAL -->
    <div id="reportModal" class="modal">
        <div class="modal-content" style="max-width: 480px; text-align: left; padding: 26px;">
            <div class="close-modal" onclick="closeModal('reportModal')"><i class='bx bx-x'></i></div>
            <h3 style="margin-bottom: 18px; font-weight: 900; font-size: 1.3rem; display:flex; align-items:center; gap:8px;">
                <i class='bx bxs-file-pdf' style="color: #d32f2f;"></i> Generate Sector Analytics Report
            </h3>
            
            <div style="display: flex; flex-direction: column; gap: 14px;">
                <div>
                    <label class="modal-field-label">DATA SOURCE SCOPE</label>
                    <select id="modalReportSource" class="filter-dropdown" style="width: 100%;">
                        <option value="vault">Incident Archive Vault (Resolved & Archived)</option>
                        <option value="bin">Report Bin & Rejection Audit Only</option>
                        <option value="all">Comprehensive Audit (Vault + Rejection Bin)</option>
                    </select>
                </div>

                <div>
                    <label class="modal-field-label">TIMEFRAME QUERY</label>
                    <select id="modalReportTime" class="filter-dropdown" style="width: 100%;">
                        <option value="all">∞ All Time</option>
                        <option value="year">📅 Past Year</option>
                        <option value="quarter">📊 Past Quarter</option>
                        <option value="month">📆 Past Month</option>
                        <option value="week">🗓️ Past Week</option>
                        <option value="today">⚡ Today</option>
                    </select>
                </div>

                <div>
                    <label class="modal-field-label">INCIDENT TYPE</label>
                    <select id="modalReportType" class="filter-dropdown" style="width: 100%;">
                        <option value="all">🌍 All Types</option>
                    </select>
                </div>

                <div style="background: var(--surface-subtle, #f1f5f9); padding: 12px 14px; border-radius: 10px; border: 1px solid var(--border-color, #e2e8f0);">
                    <label style="display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 0.85rem; cursor: pointer;">
                        <input type="checkbox" id="modalGroupCategories" style="width: 18px; height: 18px; accent-color: #d32f2f;" checked>
                        <span>Group results by Incident Type (Separate category sections)</span>
                    </label>
                </div>

                <div style="display: flex; gap: 10px; margin-top: 10px;">
                    <button type="button" class="btn-generate-report" style="background: #2e7d32; flex: 1; justify-content: center;" onclick="runReportExport('csv')">
                        <i class='bx bx-table'></i> Export CSV
                    </button>
                    <button type="button" class="btn-generate-report" style="flex: 1; justify-content: center;" onclick="runReportExport('pdf')">
                        <i class='bx bxs-file-pdf'></i> Print / PDF
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- LOG MODAL -->
    <div id="viewLogsModal" class="modal">
        <div class="modal-content" style="position: relative;">
            <div class="close-modal" onclick="closeModal('viewLogsModal')"><i class='bx bx-x'></i></div>
            <div class="modal-header" style="border: none;">
                <h3 id="logTitle" style="margin:0; color:#1976d2; font-weight:800; display:flex; align-items:center; gap:8px;"></h3>
            </div>
            <div id="logContainer" style="max-height:400px; overflow-y:auto; padding-right:5px;"></div>
        </div>
    </div>

    <!-- EVIDENCE MODAL -->
    <div id="evidenceModal" class="modal" style="display:none; position:fixed; inset:0; width:100vw; height:100vh; background:rgba(0,0,0,0.88); z-index:20000; align-items:center; justify-content:center; backdrop-filter:blur(8px); padding:20px;">
        <div class="evidence-modal-box" style="position:relative; max-width:850px; width:100%; background:#18181b; border:1px solid rgba(255,255,255,0.15); border-radius:18px; padding:20px; box-shadow:0 25px 60px rgba(0,0,0,0.6); text-align:center;">
            <button type="button" class="close-modal" onclick="closeModal('evidenceModal')" style="position:absolute; top:14px; right:14px; width:36px; height:36px; border-radius:50%; background:rgba(255,255,255,0.15); border:1px solid rgba(255,255,255,0.25); color:#fff; display:flex; align-items:center; justify-content:center; cursor:pointer; font-size:1.4rem; z-index:10; transition:0.2s;">
                <i class='bx bx-x'></i>
            </button>
            <div style="margin-top:12px; min-height:200px; max-height:72vh; display:flex; align-items:center; justify-content:center; overflow:hidden; border-radius:12px; background:#09090b;">
                <img id="evidenceImageFull" src="" alt="Evidence Image" style="max-width:100%; max-height:70vh; object-fit:contain; border-radius:8px;">
            </div>
            <p id="evidenceCaption" style="color:#f4f4f5; margin:14px 0 4px; font-size:1rem; font-weight:700;"></p>
        </div>
    </div>

    <!-- UNIVERSAL ALERT/CONFIRM MODAL -->
    <div id="universalModal" class="modal" style="z-index: 10010;">
        <div class="modal-content" style="text-align: center; width: 350px; padding: 40px; position: relative;">
            <i id="uniModalIcon" class='bx bxs-help-circle' style="font-size: 4rem; margin-bottom: 15px;"></i>
            <h3 id="uniModalTitle" style="margin-bottom: 10px;">Confirm</h3>
            <p id="uniModalText" style="margin-bottom: 25px; color: #888; font-weight: 600;">Message</p>
            <div style="display: flex; gap: 12px;" id="uniModalButtons"></div>
        </div>
    </div>

    <!-- MOBILE ROW DETAILS MODAL -->
    <div id="mobileDetailsModal" class="modal" style="z-index: 10005;">
        <div class="modal-content" style="max-width: 90%; padding: 24px; position: relative;">
            <div class="close-modal" onclick="closeModal('mobileDetailsModal')"><i class='bx bx-x'></i></div>
            <h3 id="m-inc-title" style="margin-bottom: 16px; font-weight: 900; font-size: 1.3rem; padding-right: 30px; color: var(--text-primary);">Incident Log</h3>
            <div id="m-inc-body" style="display: flex; flex-direction: column;"></div>
        </div>
    </div>

<script>
    window.allIncidents      = <?= $js_incidents ?? '[]' ?>;
    window.rejectedIncidents = <?= $js_rejected ?? '[]' ?>;
    window.pieLabels         = <?= $pie_labels ?? '[]' ?>;
    window.pieValues         = <?= $pie_values ?? '[]' ?>;
    window.currentSector     = <?= json_encode($my_brgy ?: 'Sector') ?>;
</script>
<script src="../js/client/analytics.js?v=<?= filemtime('../js/client/analytics.js') ?>"></script>
</body>
</html>