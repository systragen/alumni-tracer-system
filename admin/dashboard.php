<?php
// admin/dashboard.php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once '../config.php';
require_once '../auth_guard.php';
guard('admin');

$this_year = date('Y');
$full_name = $_SESSION['full_name'] ?? 'Administrator';

// ── Numbers for the three views: All, College, Senior High ──
// (Alumni who are still studying and not working are not counted as unemployed.)
function dash_stats(PDO $pdo, string $cond, string $year): array {
    $total = (int)$pdo->query("SELECT COUNT(*) FROM alumni a JOIN courses c ON c.id = a.course_id WHERE $cond")->fetchColumn();
    $employed = (int)$pdo->query("
        SELECT COUNT(DISTINCT e.alumni_id) FROM employment e
        JOIN alumni a ON a.id = e.alumni_id JOIN courses c ON c.id = a.course_id
        WHERE e.is_current = 1 AND e.employment_type != 'unemployed' AND $cond
    ")->fetchColumn();
    $students = (int)$pdo->query("
        SELECT COUNT(*) FROM alumni a JOIN courses c ON c.id = a.course_id
        WHERE $cond AND a.is_studying = 1
          AND a.id NOT IN (SELECT alumni_id FROM employment WHERE is_current = 1 AND employment_type != 'unemployed')
    ")->fetchColumn();
    $rated_total = max(0, $total - $students);
    $pending = (int)$pdo->query("
        SELECT COUNT(*) FROM alumni a JOIN courses c ON c.id = a.course_id
        WHERE $cond AND a.status = 'active'
          AND a.id NOT IN (SELECT alumni_id FROM surveys WHERE survey_year = " . (int)$year . ")
    ")->fetchColumn();
    $per_course = $pdo->query("
        SELECT
            c.code,
            COUNT(DISTINCT CASE WHEN a.is_studying = 0 OR (e.is_current = 1 AND e.employment_type != 'unemployed') THEN a.id END) AS total,
            COUNT(DISTINCT CASE WHEN e.is_current = 1 AND e.employment_type != 'unemployed' THEN a.id END) AS employed
        FROM courses c
        JOIN alumni a ON a.course_id = c.id
        LEFT JOIN employment e ON e.alumni_id = a.id
        WHERE c.is_active = 1 AND $cond
        GROUP BY c.id, c.code
        ORDER BY c.code ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
    return [
        'total'    => $total,
        'employed' => $employed,
        'students' => $students,
        'rated'    => $rated_total,
        'unemp'    => max(0, $rated_total - $employed),
        'rate'     => $rated_total > 0 ? round(($employed / $rated_total) * 100, 1) : 0,
        'pending'  => $pending,
        'labels'   => array_column($per_course, 'code'),
        'totals'   => array_map('intval', array_column($per_course, 'total')),
        'emp'      => array_map('intval', array_column($per_course, 'employed')),
    ];
}
$shs_cond = "COALESCE(c.department,'') = 'Senior High School'";
$dash = [
    'all'     => dash_stats($pdo, '1=1', $this_year),
    'college' => dash_stats($pdo, "NOT ($shs_cond)", $this_year),
    'shs'     => dash_stats($pdo, $shs_cond, $this_year),
];
$total_alumni    = $dash['all']['total'];
$employed        = $dash['all']['employed'];
$students        = $dash['all']['students'];
$emp_rate        = $dash['all']['rate'];
$pending_surveys = $dash['all']['pending'];

// ── Recent alumni registrations ──
$recent_alumni = $pdo->query("
    SELECT a.first_name, a.last_name, a.batch_year, a.created_at, a.profile_photo,
           c.code AS course_code
    FROM alumni a
    JOIN courses c ON c.id = a.course_id
    ORDER BY a.created_at DESC
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);

// ── Recent audit logs — REAL DATA ──
$recent_logs = $pdo->query("
    SELECT
        al.action,
        al.table_name,
        al.created_at,
        al.ip_address,
        COALESCE(
            CONCAT(a.first_name, ' ', a.last_name),
            'Administrator'
        ) AS done_by,
        u.role AS user_role
    FROM audit_logs al
    LEFT JOIN users u  ON u.id  = al.user_id
    LEFT JOIN alumni a ON a.id  = u.alumni_id
    ORDER BY al.created_at DESC
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);
?>
<?php
$active_page = 'dashboard';
$page_title = "Dashboard";
$user_role = 'Admin';
$doc_title = "Dashboard — Alumni Tracer System";
ob_start(); ?>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

:root {
    --sidebar-bg:   #1e1b6e;
    --sidebar-w:    230px;
    --active-bg:    #c0392b;
    --accent:       #c0392b;
    --accent2:      #2ecc71;
    --white:        #ffffff;
    --body-bg:      #f0f2f8;
    --text-dark:    #1a1a2e;
    --text-mid:     #555e7a;
    --text-light:   #9ca3af;
    --card-radius:  14px;
    --shadow:       0 2px 16px rgba(30,27,110,.08);
}

.lv-select { border:1px solid #e8eaf0; background:#fff; color:var(--text-mid); border-radius:8px; padding:4px 8px; font:500 12px 'Plus Jakarta Sans',sans-serif; cursor:pointer; }

.lv-select:hover { border-color:#c9cde0; }

.topbar {
    background: var(--white);
    padding: 0 32px;
    height: 68px;
    display: flex; align-items: center;
    border-bottom: 1px solid #e8eaf0;
    position: sticky; top: 0; z-index: 50;
    gap: 16px;
}

.hamburger {
    display: none; background: none; border: none;
    cursor: pointer; color: var(--text-dark);
}

.topbar-left { flex: 1; }

.topbar-left h1 { font-size: 22px; font-weight: 800; color: var(--sidebar-bg); }

.topbar-left span { font-size: 12px; color: var(--text-light); }

.topbar-right {
    display: flex; align-items: center; gap: 14px;
}

.topbar-date {
    font-size: 13px; color: var(--text-light);
    display: flex; align-items: center; gap: 6px;
}

.user-pill {
    display: flex; align-items: center; gap: 10px;
    background: #f4f5f7;
    padding: 6px 14px 6px 6px;
    border-radius: 999px;
}

.user-avatar {
    width: 36px; height: 36px;
    background: #8bc34a;
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    font-size: 13px; font-weight: 800; color: #fff;
}

.user-details { line-height: 1.3; }

.user-name  { font-size: 13px; font-weight: 700; color: var(--text-dark); display: block; }

.user-role  { font-size: 11px; color: var(--text-light); display: block; }

.content { padding: 28px 32px; flex: 1; }

.stats-grid {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin-bottom: 24px;
}

.stat-card {
    background: var(--white);
    border-radius: var(--card-radius);
    padding: 22px 20px;
    display: flex; align-items: center; gap: 16px;
    box-shadow: var(--shadow);
    transition: transform .2s, box-shadow .2s;
    text-decoration: none;
}

.stat-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 24px rgba(30,27,110,.12);
}

.stat-icon-wrap {
    width: 52px; height: 52px;
    border-radius: 14px;
    display: flex; align-items: center; justify-content: center;
    flex-shrink: 0;
}

.stat-icon-wrap svg { width: 26px; height: 26px; }

.icon-blue   { background: #e8f0fe; color: #3d5afe; }

.icon-green  { background: #e8f5e9; color: #2e7d32; }

.icon-red    { background: #fdecea; color: #c0392b; }

.icon-amber  { background: #fff8e1; color: #f57f17; }

.stat-text {}

.stat-label { font-size: 12px; color: var(--text-light); font-weight: 500; }

.stat-value { font-size: 28px; font-weight: 800; color: var(--text-dark); line-height: 1.1; margin-top: 2px; }

.stat-sub   { font-size: 11px; color: var(--text-light); margin-top: 2px; }

.charts-row {
    display: grid;
    grid-template-columns: 2fr 1fr;
    gap: 18px;
    margin-bottom: 24px;
}

.card {
    background: var(--white);
    border-radius: var(--card-radius);
    box-shadow: var(--shadow);
    overflow: hidden;
}

.card-head {
    display: flex; align-items: center; justify-content: space-between;
    padding: 18px 22px 14px;
    border-bottom: 1px solid #f0f2f5;
}

.card-head h3  { font-size: 14px; font-weight: 700; color: var(--text-dark); }

.card-badge {
    font-size: 10px; font-weight: 700;
    padding: 3px 10px; border-radius: 999px;
    text-transform: uppercase; letter-spacing: .05em;
}

.badge-blue   { background: #e8f0fe; color: #3d5afe; }

.badge-red    { background: #fdecea; color: #c0392b; }

.badge-green  { background: #e8f5e9; color: #2e7d32; }

.card-body { padding: 18px 22px; }

.card.donut-card { display:flex; flex-direction:column; }

.card.donut-card .card-body { flex:1; display:flex; align-items:center; justify-content:center; }

.donut-wrap {
    position: relative; width:100%;
    max-width: 180px;
    margin: 0 auto 12px;
}

.donut-legend {
    display: flex; flex-direction: column; gap: 8px;
    padding: 0 22px 18px;
}

.legend-row {
    display: flex; align-items: center;
    justify-content: space-between;
    font-size: 12px;
}

.legend-dot-label { display: flex; align-items: center; gap: 8px; color: var(--text-mid); }

.legend-dot {
    width: 10px; height: 10px;
    border-radius: 50%; flex-shrink: 0;
}

.legend-val { font-weight: 700; color: var(--text-dark); }

.legend-val small { font-weight: 500; color: var(--text-light); margin-left: 4px; }

.donut-note { padding: 0 22px 18px; font-size: 11px; color: var(--text-light); line-height: 1.5; }

.bottom-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 18px;
    margin-bottom: 24px;
}

.data-table { width: 100%; border-collapse: collapse; font-size: 13px; }

.data-table th {
    padding: 10px 22px;
    text-align: left;
    font-size: 10px; font-weight: 700;
    text-transform: uppercase; letter-spacing: .07em;
    color: var(--text-light);
    background: #fafbfd;
    border-bottom: 1px solid #f0f2f5;
}

.data-table td {
    padding: 12px 22px;
    border-bottom: 1px solid #f6f7fb;
    color: var(--text-mid);
    vertical-align: middle;
}

.data-table tr:last-child td { border-bottom: none; }

.data-table tr:hover td { background: #fafbfd; }

.t-avatar {
    width: 30px; height: 30px;
    border-radius: 50%;
    background: var(--sidebar-bg);
    color: #fff; font-size: 11px; font-weight: 700;
    display: inline-flex; align-items: center; justify-content: center;
    margin-right: 8px; vertical-align: middle;
    flex-shrink: 0; overflow: hidden;
}

.td-name { display: inline-flex; align-items: center; }

.chip {
    display: inline-block;
    padding: 2px 9px;
    border-radius: 999px;
    font-size: 11px; font-weight: 600;
}

.chip-blue  { background: #e8f0fe; color: #3d5afe; }

.chip-green { background: #e8f5e9; color: #2e7d32; }

.chip-red   { background: #fdecea; color: #c0392b; }

.text-muted { color: var(--text-light); }

code {
    background: #f0f2f5; padding: 2px 7px;
    border-radius: 5px; font-size: 11px;
    font-family: monospace;
}

.act-badge {
    padding: 3px 8px; border-radius: 5px;
    font-size: 10px; font-weight: 700;
    text-transform: uppercase;
}

.act-INSERT { background: #e8f5e9; color: #2e7d32; }

.act-UPDATE { background: #e8f0fe; color: #3d5afe; }

.act-DELETE { background: #fdecea; color: #c0392b; }

.empty-cell {
    text-align: center; color: var(--text-light);
    padding: 32px !important;
}

.card-link {
    font-size: 12px; font-weight: 600;
    color: var(--sidebar-bg); text-decoration: none;
}

.card-link:hover { text-decoration: underline; }

.btn-add {
    display: inline-flex; align-items: center; gap: 6px;
    padding: 8px 18px;
    background: var(--sidebar-bg);
    color: #fff; text-decoration: none;
    border-radius: 8px; font-size: 13px; font-weight: 600;
    border: none; cursor: pointer;
    transition: opacity .15s;
}

.btn-add:hover { opacity: .85; }

.audit-list { padding: 4px 0; }

.audit-row {
    display: flex; align-items: center; gap: 12px;
    padding: 12px 22px;
    border-bottom: 1px solid #f6f7fb;
    font-size: 13px;
}

.audit-row:last-child { border-bottom: none; }

.audit-info { flex: 1; }

.audit-who  { font-weight: 600; color: var(--text-dark); }

.audit-what { color: var(--text-light); font-size: 12px; margin-top: 1px; }

.audit-time { font-size: 11px; color: var(--text-light); text-align: right; white-space: nowrap; }

@media (max-width: 1200px) {
    .stats-grid  { grid-template-columns: repeat(2,1fr); }
    .charts-row  { grid-template-columns: 1fr; }
}

@media (max-width: 900px) {
    .bottom-row { grid-template-columns: 1fr; }
}

@media (max-width: 768px) {
    .main { margin-left: 0; }
    .hamburger { display: block; }
    .topbar { padding: 0 16px; }
    .content { padding: 16px; }
    .stats-grid { grid-template-columns: 1fr 1fr; gap: 12px; }
    .topbar-date { display: none; }
}

@media (max-width: 480px) {
    .stats-grid { grid-template-columns: 1fr; }
}
</style>
<?php $head_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">

        <!-- ── STAT CARDS ── -->
        <div class="stats-grid">

            <a href="alumni.php" class="stat-card">
                <div class="stat-icon-wrap icon-blue">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/>
                        <circle cx="9" cy="7" r="4"/>
                        <path d="M23 21v-2a4 4 0 0 0-3-3.87"/>
                        <path d="M16 3.13a4 4 0 0 1 0 7.75"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Total Alumni</div>
                    <div class="stat-value" id="st-total"><?= number_format($total_alumni) ?></div>
                    <div class="stat-sub">Registered in system</div>
                </div>
            </a>

            <a href="employment.php" class="stat-card">
                <div class="stat-icon-wrap icon-green">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <rect x="2" y="7" width="20" height="14" rx="2"/>
                        <path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Currently Employed</div>
                    <div class="stat-value" id="st-emp"><?= number_format($employed) ?></div>
                    <div class="stat-sub">Active employment</div>
                </div>
            </a>

            <div class="stat-card">
                <div class="stat-icon-wrap icon-red">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Employment Rate</div>
                    <div class="stat-value" id="st-rate"><?= $emp_rate ?>%</div>
                    <div class="stat-sub">Overall this year</div>
                </div>
            </div>

            <a href="surveys.php" class="stat-card">
                <div class="stat-icon-wrap icon-amber">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                        <polyline points="14 2 14 8 20 8"/>
                    </svg>
                </div>
                <div class="stat-text">
                    <div class="stat-label">Pending Surveys</div>
                    <div class="stat-value" id="st-pend"><?= number_format($pending_surveys) ?></div>
                    <div class="stat-sub"><?= $this_year ?> tracer study</div>
                </div>
            </a>

        </div>

        <!-- ── CHARTS ── -->
        <div class="charts-row">

            <div class="card">
                <div class="card-head">
                    <h3 id="bar-title">Employment Rate per Course / Strand</h3>
                    <span style="display:flex;align-items:center;gap:8px;">
                        <select id="lv-select" class="lv-select" aria-label="Show alumni of">
                            <option value="all">All</option>
                            <option value="college">College</option>
                            <option value="shs">Senior High</option>
                        </select>
                        <span class="card-badge badge-blue">Live Data</span>
                    </span>
                </div>
                <div class="card-body">
                    <canvas id="barChart" height="180"></canvas>
                </div>
            </div>

            <div class="card donut-card">
                <div class="card-head">
                    <h3>Overall Breakdown</h3>
                    <span class="card-badge badge-blue" id="donut-badge">All alumni</span>
                </div>
                <div class="card-body" style="padding-bottom:0;">
                    <div class="donut-wrap">
                        <canvas id="donutChart"></canvas>
                    </div>
                </div>
                <div class="donut-legend">
                    <div class="legend-row">
                        <div class="legend-dot-label">
                            <div class="legend-dot" style="background:#1e1b6e;"></div>
                            Employed
                        </div>
                        <div class="legend-val"><span id="lg-emp"><?= $emp_rate ?>%</span><small id="lg-emp-n"><?= number_format($employed) ?></small></div>
                    </div>
                    <div class="legend-row">
                        <div class="legend-dot-label">
                            <div class="legend-dot" style="background:#e8eaf0;"></div>
                            Unemployed
                        </div>
                        <div class="legend-val"><span id="lg-unemp"><?= round(100 - $emp_rate, 1) ?>%</span><small id="lg-unemp-n"><?= number_format(max(0, $dash["all"]["rated"] - $employed)) ?></small></div>
                    </div>
                    <div class="legend-row" id="lg-stud-row" <?= $students > 0 ? '' : 'style="display:none;"' ?>>
                        <div class="legend-dot-label">
                            <div class="legend-dot" style="background:#90caf9;"></div>
                            Still studying
                        </div>
                        <div class="legend-val" id="lg-stud"><?= number_format($students) ?></div>
                    </div>
                </div>
                <div class="donut-note" id="lg-note">Rate = employed &divide; alumni who are not studying (<?= number_format($dash['all']['rated']) ?> alumni). Students are left out.</div>
            </div>

        </div>

        <!-- ── BOTTOM ── -->
        <div class="bottom-row">

            <!-- Recent Alumni -->
            <div class="card">
                <div class="card-head">
                    <h3>Newly Registered Alumni</h3>
                    <a href="alumni.php" class="card-link">View all</a>
                </div>
                <div class="table-scroll"><table class="data-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Course</th>
                            <th>Batch</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($recent_alumni)): ?>
                        <tr><td colspan="4" style="text-align:center;color:var(--text-light);padding:28px;">
                            No alumni records yet.
                        </td></tr>
                        <?php else: ?>
                        <?php foreach ($recent_alumni as $al): ?>
                        <tr>
                            <td>
                                <div class="td-name">
                                    <div class="t-avatar">
                                        <?= avatarHtml($al['profile_photo'] ?? null, strtoupper(substr($al['first_name'],0,1))) ?>
                                    </div>
                                    <?= htmlspecialchars($al['first_name'].' '.$al['last_name']) ?>
                                </div>
                            </td>
                            <td>
                                <span class="chip chip-blue">
                                    <?= htmlspecialchars($al['course_code']) ?>
                                </span>
                            </td>
                            <td><?= $al['batch_year'] ?></td>
                            <td class="text-muted">
                                <?= date('M j', strtotime($al['created_at'])) ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table></div>
            </div>

            <!-- Recent Activity -->
            <div class="card">
                <div class="card-head">
                    <h3>Recent System Activity</h3>
                    <a href="audit_logs.php" class="card-link">View all</a>
                </div>
                <div class="audit-list">
                    <?php if (empty($recent_logs)): ?>
                    <div style="text-align:center;padding:32px 20px;color:var(--text-light);">
                        <svg width="40" height="40" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="1.5"
                             style="display:block;margin:0 auto 12px;opacity:.35;">
                            <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
                        </svg>
                        <p style="font-size:13px;margin-bottom:8px;">No activity logs yet.</p>
                        <p style="font-size:12px;">
                            Mag-add, edit, o delete ng alumni records para lumabas dito.
                        </p>
                    </div>
                    <?php else: ?>
                    <?php foreach ($recent_logs as $log): ?>
                    <div class="audit-row">
                        <span class="act-badge act-<?= strtolower($log['action']) ?>">
                            <?= $log['action'] ?>
                        </span>
                        <div class="audit-info">
                            <div class="audit-who"><?= htmlspecialchars($log['done_by']) ?></div>
                            <div class="audit-what">
                                <?= strtolower($log['action']) === 'insert' ? 'added' : (strtolower($log['action']) === 'update' ? 'updated' : 'deleted') ?>
                                record in <code><?= htmlspecialchars($log['table_name']) ?></code>
                            </div>
                        </div>
                        <div class="audit-time">
                            <?= date('M j, g:i A', strtotime($log['created_at'])) ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

        </div>

    </div><!-- end content -->
<?php ob_start(); ?>
<script>
// ── Bar Chart ──
const DASH = <?= json_encode($dash) ?>;
const labels   = DASH.all.labels;
const totals   = DASH.all.totals;
const employed = DASH.all.emp;

const barChart = new Chart(document.getElementById('barChart'), {
    type: 'bar',
    data: {
        labels,
        datasets: [
            {
                label: 'Total',
                data: totals,
                backgroundColor: '#e8eaf0',
                borderRadius: 6,
                borderSkipped: false,
            },
            {
                label: 'Employed',
                data: employed,
                backgroundColor: '#1e1b6e',
                borderRadius: 6,
                borderSkipped: false,
            }
        ]
    },
    options: {
        responsive: true,
        plugins: {
            legend: { position: 'bottom', labels: { font: { size: 12, family: 'Plus Jakarta Sans' } } }
        },
        scales: {
            y: { beginAtZero: true, grid: { color: '#f0f2f5' } },
            x: { grid: { display: false } }
        }
    }
});

// ── Donut Chart ──
let empRate = <?= $emp_rate ?>;
const donutChart = new Chart(document.getElementById('donutChart'), {
    type: 'doughnut',
    data: {
        datasets: [{
            data: [empRate, 100 - empRate],
            backgroundColor: ['#1e1b6e', '#e8eaf0'],
            borderWidth: 0,
            hoverOffset: 4,
        }]
    },
    options: {
        cutout: '74%',
        plugins: { legend: { display: false } }
    },
    plugins: [{
        id: 'center',
        afterDraw(chart) {
            const { ctx, chartArea: { width, height, left, top } } = chart;
            const cx = left + width / 2, cy = top + height / 2;
            ctx.save();
            ctx.font = 'bold 22px Plus Jakarta Sans, sans-serif';
            ctx.fillStyle = '#1e1b6e';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(empRate + '%', cx, cy - 8);
            ctx.font = '11px Plus Jakarta Sans, sans-serif';
            ctx.fillStyle = '#9ca3af';
            ctx.fillText('Employed', cx, cy + 14);
            ctx.restore();
        }
    }]
});

// ── All / College / Senior High switch ──
const BAR_TITLES = {all: 'Employment Rate per Course / Strand', college: 'Employment Rate per Course', shs: 'Employment Rate per Strand'};
function fmt(n) { return Number(n).toLocaleString('en-US'); }
function setLevel(level) {
    const d = DASH[level] || DASH.all;
    document.getElementById('bar-title').textContent = BAR_TITLES[level] || BAR_TITLES.all;
    barChart.data.labels = d.labels;
    barChart.data.datasets[0].data = d.totals;
    barChart.data.datasets[1].data = d.emp;
    barChart.update();
    empRate = d.rate;
    donutChart.data.datasets[0].data = [d.rate, 100 - d.rate];
    donutChart.update();
    document.getElementById('lg-emp').textContent   = d.rate + '%';
    document.getElementById('lg-unemp').textContent = (Math.round((100 - d.rate) * 10) / 10) + '%';
    document.getElementById('lg-emp-n').textContent   = fmt(d.employed);
    document.getElementById('lg-unemp-n').textContent = fmt(d.unemp);
    document.getElementById('donut-badge').textContent = {all: 'All alumni', college: 'College', shs: 'Senior High'}[level] || 'All alumni';
    document.getElementById('lg-note').innerHTML = 'Rate = employed &divide; alumni who are not studying (' + fmt(d.rated) + ' alumni). Students are left out.';
    document.getElementById('lg-stud').textContent  = fmt(d.students);
    document.getElementById('lg-stud-row').style.display = d.students > 0 ? '' : 'none';
}
document.getElementById('lv-select').addEventListener('change', function () { setLevel(this.value); });

// ── Sidebar ──
</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
