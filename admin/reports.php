<?php // admin/reports.php
session_start(); require_once '../config.php'; require_once '../auth_guard.php'; guard('admin');
require_once __DIR__ . '/includes/course_level.php';
require_once __DIR__ . '/includes/remark_themes.php';
$active_page='reports';


// Aggregate stats
$total_alumni    = $pdo->query("SELECT COUNT(*) FROM alumni")->fetchColumn();
$employed        = $pdo->query("SELECT COUNT(DISTINCT alumni_id) FROM employment WHERE is_current=1 AND employment_type!='unemployed'")->fetchColumn();
$unemployed      = $pdo->query("SELECT COUNT(DISTINCT a.id) FROM alumni a LEFT JOIN employment e ON e.alumni_id=a.id AND e.is_current=1 WHERE (e.id IS NULL OR e.employment_type='unemployed') AND a.is_studying=0")->fetchColumn();
$students        = (int)$pdo->query("SELECT COUNT(*) FROM alumni a WHERE a.is_studying=1 AND a.id NOT IN (SELECT alumni_id FROM employment WHERE is_current=1 AND employment_type!='unemployed')")->fetchColumn();
$rated_total     = max(0, (int)$total_alumni - $students);
$emp_rate        = $rated_total > 0 ? round($employed/$rated_total*100,1) : 0;
$this_year       = date('Y');
$surveys_this_yr = $pdo->query("SELECT COUNT(*) FROM surveys WHERE survey_year=$this_year")->fetchColumn();

// Survey remark themes (tagged by Gemini via scripts/analyze_survey_remarks.php)
$theme_counts = []; $remarks_total = 0; $remarks_done = 0; $remarks_failed = 0;
try {
    remark_ensure_tables($pdo);
    $theme_counts   = $pdo->query("SELECT theme, COUNT(*) AS n FROM survey_remark_themes GROUP BY theme ORDER BY n DESC")->fetchAll(PDO::FETCH_ASSOC);
    $remarks_total  = (int)$pdo->query("SELECT COUNT(*) FROM surveys WHERE remarks IS NOT NULL AND TRIM(remarks) <> ''")->fetchColumn();
    $remarks_done   = (int)$pdo->query("SELECT COUNT(*) FROM survey_remark_analysis WHERE status='ok'")->fetchColumn();
    $remarks_failed = (int)$pdo->query("SELECT COUNT(*) FROM survey_remark_analysis WHERE status='failed'")->fetchColumn();
} catch (Throwable $e) { error_log('remark themes: ' . $e->getMessage()); }
$theme_labels = remark_theme_list();
$theme_max = $theme_counts ? max(array_column($theme_counts, 'n')) : 1;

// Per course stats
$course_stats = $pdo->query("
    SELECT c.code, c.name, c.department,
           COUNT(DISTINCT CASE WHEN a.is_studying=0 OR (e.is_current=1 AND e.employment_type!='unemployed') THEN a.id END) AS total,
           COUNT(DISTINCT CASE WHEN e.is_current=1 AND e.employment_type!='unemployed' THEN a.id END) AS employed,
           COUNT(DISTINCT s.id) AS surveyed
    FROM courses c
    LEFT JOIN alumni a ON a.course_id=c.id
    LEFT JOIN employment e ON e.alumni_id=a.id
    LEFT JOIN surveys s ON s.alumni_id=a.id AND s.survey_year=$this_year
    WHERE c.is_active=1
    GROUP BY c.id ORDER BY c.code
")->fetchAll(PDO::FETCH_ASSOC);

// Industry breakdown
$industries = $pdo->query("
    SELECT industry, COUNT(*) AS cnt
    FROM employment WHERE is_current=1 AND industry IS NOT NULL AND industry!=''
    GROUP BY industry ORDER BY cnt DESC LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);

// Batch year employment trend
$batch_trend = $pdo->query("
    SELECT a.batch_year,
           COUNT(DISTINCT a.id) AS total,
           COUNT(DISTINCT CASE WHEN e.is_current=1 THEN a.id END) AS employed
    FROM alumni a LEFT JOIN employment e ON e.alumni_id=a.id
    GROUP BY a.batch_year ORDER BY a.batch_year ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Options for filters
$courses = $pdo->query("SELECT id, code, name, department FROM courses WHERE is_active=1 ORDER BY code")->fetchAll(PDO::FETCH_ASSOC);

$course_groups = ['College' => [], 'Senior High School' => []];
foreach ($courses as $c) { $course_groups[course_level($c['code'], $c['name'], $c['department'] ?? '')][] = $c; }
$stat_groups = ['College' => [], 'Senior High School' => []];
foreach ($course_stats as $cs) { $stat_groups[course_level($cs['code'], $cs['name'], $cs['department'] ?? '')][] = $cs; }
$batch_years = $pdo->query("SELECT DISTINCT batch_year FROM alumni ORDER BY batch_year DESC")->fetchAll(PDO::FETCH_COLUMN);
?>
<?php
$page_title = "Reports";
$user_role = 'Staff';
ob_start(); ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<?php $head_extra = ob_get_clean();
ob_start(); ?>
<button class="btn-add" onclick="window.print()">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                Print Report
            </button>
            
<?php $topbar_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">
        <!-- Summary Stats -->
        <div class="stats-grid">
            <div class="stat-card" id="totalAlumniCard" role="button" tabindex="0" onclick="openReportModal('total-alumni')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault(); openReportModal('total-alumni');}" style="cursor:pointer;" title="View all alumni"><div class="stat-icon icon-blue"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></div><div><div class="stat-label">Total Alumni</div><div class="stat-value"><?= number_format($total_alumni) ?></div></div></div>
            <div class="stat-card" id="employedCard" style="cursor:pointer;" title="View employed alumni"><div class="stat-icon icon-green"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="7" width="20" height="14" rx="2"/><path d="M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2"/></svg></div><div><div class="stat-label">Employed</div><div class="stat-value"><?= number_format($employed) ?></div></div></div>
            <div class="stat-card" id="unemployedCard" data-report="unemployed" style="cursor:pointer;" title="View unemployed alumni"><div class="stat-icon icon-red"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><circle cx="12" cy="7" r="4"/></svg></div><div><div class="stat-label">Unemployed</div><div class="stat-value"><?= number_format($unemployed) ?></div><?php if ($students > 0): ?><div style="font-size:11px;color:var(--text-light);margin-top:2px;"><?= number_format($students) ?> still studying (not counted)</div><?php endif; ?></div></div>
            <div class="stat-card" id="employmentRateCard" role="button" tabindex="0" onclick="openReportModal('employment-rate')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault(); openReportModal('employment-rate');}" style="cursor:pointer;" title="View employment breakdown"><div class="stat-icon icon-red"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg></div><div><div class="stat-label">Employment Rate</div><div class="stat-value"><?= $emp_rate ?>%</div></div></div>
            <div class="stat-card" id="surveysCard" role="button" tabindex="0" onclick="openReportModal('surveys')" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault(); openReportModal('surveys');}" style="cursor:pointer;" title="View 2026 survey respondents"><div class="stat-icon icon-amber"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0-2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg></div><div><div class="stat-label"><?= $this_year ?> Surveys</div><div class="stat-value"><?= number_format($surveys_this_yr) ?></div></div></div>
        </div>

        <!-- Charts Row -->
        <div class="grid-2" style="margin-bottom:20px;">
            <div class="card">
                <div class="card-head"><h3>Employment Trend by Batch Year</h3></div>
                <div style="padding:16px;"><canvas id="trendChart" height="200"></canvas></div>
            </div>
            <div class="card">
                <div class="card-head"><h3>Top Industries</h3></div>
                <div style="padding:16px;"><canvas id="industryChart" height="200"></canvas></div>
            </div>
        </div>

        <!-- Survey Remark Themes -->
        <div class="card" style="margin-bottom:20px;">
            <div class="card-head" style="flex-wrap:wrap;gap:6px;">
                <h3>Survey Remark Themes</h3>
                <span style="font-size:12px;color:var(--text-light);">AI (Gemini) reads alumni's written remarks and tags each one with themes · <?= $remarks_done ?> of <?= $remarks_total ?> remarks analyzed<?= $remarks_failed ? " · $remarks_failed failed" : '' ?></span>
            </div>
            <div style="padding:16px;">
            <?php if (!$theme_counts): ?>
                <p style="color:var(--text-light);font-size:13px;margin:0;">
                    <?= $remarks_total ? 'No remarks analyzed yet.' : 'No survey remarks yet.' ?>
                </p>
            <?php else: foreach ($theme_counts as $tc): $w = max(4, round($tc['n'] / $theme_max * 100)); ?>
                <div class="bar-row" style="margin:7px 0;font-size:13px;">
                    <span><?= htmlspecialchars($theme_labels[$tc['theme']] ?? $tc['theme']) ?></span>
                    <div style="background:#eef0f8;border-radius:6px;height:14px;"><div style="width:<?= $w ?>%;height:14px;border-radius:6px;background:#2d2b8f;"></div></div>
                    <strong style="text-align:right;"><?= (int)$tc['n'] ?></strong>
                </div>
            <?php endforeach; endif; ?>
            </div>
        </div>

        <!-- Per Course Table -->
        <div class="card">
            <div class="card-head" style="flex-wrap:wrap;gap:10px;">
                <h3>Employment Summary per Course (<?= $this_year ?>)</h3>
                <div class="level-tabs" id="levelTabs" style="display:inline-flex;background:#e8ebf5;border-radius:10px;padding:3px;gap:3px;">
                    <button type="button" data-level="all" class="on">All</button>
                    <button type="button" data-level="College">College</button>
                    <button type="button" data-level="Senior High School">Senior High School</button>
                </div>
            </div>
            <style>
.level-tabs button{border:0;background:transparent;padding:6px 14px;border-radius:8px;font:inherit;font-size:12.5px;font-weight:700;color:#475569;cursor:pointer}

.level-tabs button.on{background:#1e1b6e;color:#fff;box-shadow:0 2px 6px rgba(30,27,110,.25)}
</style>
            <div class="table-scroll"><table class="data-table">
                <thead><tr><th>Course</th><th>Name</th><th>Total Alumni</th><th>Employed</th><th>Rate</th><th>Surveyed <?= $this_year ?></th><th>Survey Rate</th></tr></thead>
                <tbody>
                    <?php foreach($stat_groups as $lvl => $rows): if(!$rows) continue;
                        $g_total = array_sum(array_column($rows,'total'));
                        $g_emp   = array_sum(array_column($rows,'employed'));
                        $g_surv  = array_sum(array_column($rows,'surveyed'));
                        $g_rate  = $g_total>0 ? round($g_emp/$g_total*100,1) : 0;
                        $g_srate = $g_total>0 ? round($g_surv/$g_total*100,1) : 0;
                    ?>
                    <tr data-level="<?= htmlspecialchars($lvl) ?>"><td colspan="7" style="background:#f1f5f9;font-weight:700;font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:#1e1b6e;padding:10px 16px;"><?= htmlspecialchars($lvl) ?> <span style="font-weight:500;color:#64748b;text-transform:none;letter-spacing:0;">&middot; <?= count($rows) ?> program<?= count($rows)===1?'':'s' ?></span></td></tr>
                    <?php foreach($rows as $cs):
                        $rate = $cs['total']>0 ? round($cs['employed']/$cs['total']*100,1) : 0;
                        $survey_rate = $cs['total']>0 ? round($cs['surveyed']/$cs['total']*100,1) : 0;
                    ?>
                    <tr data-level="<?= htmlspecialchars($lvl) ?>">
                        <td><span class="chip chip-blue"><?= htmlspecialchars($cs['code']) ?></span></td>
                        <td class="t-name"><?= htmlspecialchars($cs['name']) ?></td>
                        <td><?= number_format($cs['total']) ?></td>
                        <td><?= number_format($cs['employed']) ?></td>
                        <td>
                            <div style="display:flex;align-items:center;gap:8px;">
                                <div style="flex:1;height:6px;background:#f0f2f5;border-radius:3px;min-width:60px;">
                                    <div style="width:<?= $rate ?>%;height:100%;background:<?= $rate>=70?'#2e7d32':'#f57f17' ?>;border-radius:3px;"></div>
                                </div>
                                <strong style="color:<?= $rate>=70?'var(--green)':'var(--amber)' ?>;font-size:13px;"><?= $rate ?>%</strong>
                            </div>
                        </td>
                        <td><?= number_format($cs['surveyed']) ?></td>
                        <td><span class="chip <?= $survey_rate>=50?'chip-green':'chip-amber' ?>"><?= $survey_rate ?>%</span></td>
                    </tr>
                    <?php endforeach; ?>
                    <tr data-level="<?= htmlspecialchars($lvl) ?>" style="background:#f8fafc;font-weight:700;">
                        <td colspan="2" style="text-align:right;">Total, <?= htmlspecialchars($lvl) ?></td>
                        <td><?= number_format($g_total) ?></td>
                        <td><?= number_format($g_emp) ?></td>
                        <td><?= $g_rate ?>%</td>
                        <td><?= number_format($g_surv) ?></td>
                        <td><?= $g_srate ?>%</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
        </div>
    </div>
<?php ob_start(); ?>
<!-- Shared List Modal (used for Employed / Unemployed) -->
<div class="modal-backdrop" id="listModal">
    <div class="modal" role="dialog" aria-modal="true" aria-labelledby="listTitle">
        <div class="modal-head">
            <h3 id="listTitle">List</h3>
            <div style="display:flex;gap:8px;align-items:center">
                <button id="printListBtn" class="btn-secondary btn-sm">Print</button>
                <button class="modal-close" id="closeListBtn" aria-label="Close">×</button>
            </div>
        </div>
        <div class="modal-body" id="listBody">
            <div id="listFilters" style="display:flex;gap:8px;align-items:center;margin-bottom:12px;flex-wrap:wrap;">
                <div style="flex:1;min-width:180px;"><input id="listSearch" class="search-input" placeholder="Search name, company, job title"></div>
                <div style="min-width:140px;"><select id="listLevel" class="select-field"><option value="">All Levels</option><option value="college">College</option><option value="shs">Senior High (SHS)</option></select></div>
                <div style="min-width:160px;"><select id="listCourse" class="select-field"><option value="">All Courses</option><?php foreach($course_groups as $lvl => $list): if(!$list) continue; ?><optgroup label="<?= htmlspecialchars($lvl) ?>"><?php foreach($list as $c): ?><option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['code'].' - '.$c['name']) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?></select></div>
                <div style="min-width:120px;"><select id="listBatch" class="select-field"><option value="">All Batches</option><?php foreach($batch_years as $by): ?><option value="<?= $by ?>"><?= $by ?></option><?php endforeach; ?></select></div>
                <div style="min-width:120px;"><select id="listPerPage" class="select-field"><option value="10">10 / page</option><option value="20" selected>20 / page</option><option value="50">50 / page</option></select></div>
            </div>
            <div id="listLoading" class="empty-state"><svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1"><circle cx="12" cy="12" r="10"/></svg><p>Loading…</p></div>
            <div id="listContent" style="display:none"></div>
            <div id="listEmpty" class="empty-state" style="display:none"><svg viewBox="0 0 24 24" width="56" height="56" fill="none" stroke="currentColor" stroke-width="1"><path d="M3 6h18M3 12h18M3 18h18"/></svg><p>No records found.</p></div>
            <div id="listPagination" style="margin-top:12px;display:flex;align-items:center;gap:8px;justify-content:flex-end"></div>
        </div>
    </div>
</div>

<script>

// Trend Chart
const tData = <?= json_encode($batch_trend) ?>;
new Chart(document.getElementById('trendChart'), {
    type: 'line',
    data: {
        labels: tData.map(d=>d.batch_year),
        datasets: [
            { label:'Total', data:tData.map(d=>d.total), borderColor:'#e8eaf0', backgroundColor:'#e8eaf0', borderWidth:2, fill:true, tension:.4 },
            { label:'Employed', data:tData.map(d=>d.employed), borderColor:'#1e1b6e', backgroundColor:'rgba(30,27,110,.1)', borderWidth:2.5, fill:true, tension:.4 }
        ]
    },
    options:{ responsive:true, plugins:{legend:{position:'bottom'}}, scales:{ y:{beginAtZero:true}, x:{grid:{display:false}} } }
});

// Industry Chart
const iData = <?= json_encode($industries) ?>;
new Chart(document.getElementById('industryChart'), {
    type: 'bar',
    data: {
        labels: iData.map(d=>d.industry),
        datasets: [{ label:'Alumni', data:iData.map(d=>d.cnt), backgroundColor:'#1e1b6e', borderRadius:6 }]
    },
    options:{ responsive:true, indexAxis:'y', plugins:{legend:{display:false}}, scales:{ x:{beginAtZero:true, grid:{display:false}}, y:{grid:{display:false}} } }
});

// Shared list modal logic (used for all report stat cards)
const listModal = document.getElementById('listModal');
const listTitle = document.getElementById('listTitle');
const listLoading = document.getElementById('listLoading');
const listContent = document.getElementById('listContent');
const listEmpty = document.getElementById('listEmpty');
const listFilters = document.getElementById('listFilters');
const listPagination = document.getElementById('listPagination');
const closeListBtn = document.getElementById('closeListBtn');
const printListBtn = document.getElementById('printListBtn');
const listSearch = document.getElementById('listSearch');
const listCourse = document.getElementById('listCourse');
const listBatch = document.getElementById('listBatch');
const listLevel = document.getElementById('listLevel');
const listPerPage = document.getElementById('listPerPage');

function escapeHtml(s){ return String(s||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
function formatName(r){ return escapeHtml((r.first_name||'') + (r.middle_name?(' '+r.middle_name):'') + ' ' + (r.last_name||'')); }
function buildEmployedRow(r){
    const name = formatName(r);
    const course = escapeHtml(r.course_name||'');
    const batch = escapeHtml(r.batch_year||'');
    const company = escapeHtml(r.company_name||'');
    const title = escapeHtml(r.job_title||'');
    const dateEmployed = r.start_date ? new Date(r.start_date).toLocaleDateString() : '';
    return `<tr><td class="t-name">${name}</td><td>${course}</td><td>${batch}</td><td>${company}</td><td>${title}</td><td>${dateEmployed}</td></tr>`;
}
function buildUnemployedRow(r){
    const name = formatName(r);
    const course = escapeHtml(r.course_name||'');
    const batch = escapeHtml(r.batch_year||'');
    const status = escapeHtml(r.employment_type || 'unemployed');
    const date = r.end_date || r.start_date || r.updated_at || '';
    const dateStr = date ? new Date(date).toLocaleDateString() : '';
    return `<tr><td class="t-name">${name}</td><td>${course}</td><td>${batch}</td><td>${status}</td><td>${dateStr}</td></tr>`;
}
function buildAllAlumniRow(r){
    const name = formatName(r);
    const course = escapeHtml(r.course_name||'');
    const batch = escapeHtml(r.batch_year||'');
    const status = escapeHtml(r.employment_status || 'Unemployed');
    const contact = escapeHtml(`${r.student_number || ''}${r.student_number && r.email ? ' / ' : ''}${r.email || ''}`);
    return `<tr><td class="t-name">${name}</td><td>${course}</td><td>${batch}</td><td>${status}</td><td>${contact}</td></tr>`;
}
function buildSurveyRow(r){
    const name = formatName(r);
    const course = escapeHtml(r.course_name||'');
    const batch = escapeHtml(r.batch_year||'');
    const submitted = r.submitted_at ? new Date(r.submitted_at).toLocaleDateString() : '';
    const summary = escapeHtml([ (r.is_employed ? 'Employed' : (r.is_studying ? 'Still studying' : 'Unemployed')), r.job_relevance ? `Relevance: ${r.job_relevance}` : '', r.salary_range ? `Salary: ${r.salary_range}` : '', r.is_local === 1 ? 'Local' : (r.is_local === 0 ? 'Abroad' : '') ].filter(Boolean).join(' • '));
    return `<tr><td class="t-name">${name}</td><td>${course}</td><td>${batch}</td><td>${submitted}</td><td>${summary}</td></tr>`;
}
const listState = { url:null, page:1, per_page:20, q:'', course_id:'', batch_year:'', level:'', columns:[], rowFormatter:null, mode:'table', showFilters:true, printMarkup:'' };

function buildQuery(){
    const p = new URLSearchParams();
    p.set('page', listState.page);
    p.set('per_page', listState.per_page);
    if(listState.q) p.set('q', listState.q);
    if(listState.course_id) p.set('course_id', listState.course_id);
    if(listState.batch_year) p.set('batch_year', listState.batch_year);
    if(listState.level) p.set('level', listState.level);
    return p.toString();
}

function openListModal(opts){
    listState.url = opts.url;
    listState.columns = opts.columns || [];
    listState.rowFormatter = opts.rowFormatter || null;
    listState.mode = opts.mode || 'table';
    listState.showFilters = opts.showFilters !== false;
    listState.printMarkup = '';
    listTitle.textContent = opts.title || 'List';
    listSearch.placeholder = opts.searchPlaceholder || 'Search name, company, job title';
    listSearch.value = '';
    listCourse.value = '';
    listBatch.value = '';
    listLevel.value = ''; listLevel.dispatchEvent(new Event('input'));
    listPerPage.value = '20';
    listState.page = 1; listState.per_page = 20; listState.q = ''; listState.course_id = ''; listState.batch_year = ''; listState.level = '';
    listFilters.style.display = listState.showFilters ? 'flex' : 'none';
    listPagination.style.display = listState.mode === 'summary' ? 'none' : 'flex';
    listContent.style.display = 'none';
    listEmpty.style.display = 'none';
    listLoading.style.display = 'block';
    listModal.classList.add('show');
    if(listState.mode === 'summary'){ fetchSummary(opts); } else { fetchList(); }
}

function closeListModal(){ listModal.classList.remove('show'); }

function openReportModal(type){
    switch(type){
        case 'total-alumni':
            openListModal({
                title: 'All Alumni',
                url: 'get_all_alumni.php',
                columns: ['Name','Course','Batch Year','Employment Status','Contact Info'],
                rowFormatter: buildAllAlumniRow
            });
            break;
        case 'employed':
            openListModal({
                title: 'Employed Alumni',
                url: 'get_employed_alumni.php',
                columns: ['Name','Course','Batch Year','Company/Employer','Job Title','Date Employed'],
                rowFormatter: buildEmployedRow
            });
            break;
        case 'unemployed':
            openListModal({
                title: 'Unemployed Alumni',
                url: 'get_unemployed_alumni.php',
                columns: ['Name','Course','Batch Year','Last Known Status','Date Last Updated'],
                rowFormatter: buildUnemployedRow
            });
            break;
        case 'employment-rate':
            openListModal({
                title: 'Employment Summary',
                url: 'get_employment_summary.php',
                mode: 'summary',
                showFilters: false,
                searchPlaceholder: '',
                rowFormatter: null,
                columns: []
            });
            break;
        case 'surveys':
            openListModal({
                title: '2026 Survey Respondents',
                url: 'get_2026_surveys.php',
                columns: ['Name','Course','Batch Year','Survey Date Submitted','Summary'],
                rowFormatter: buildSurveyRow
            });
            break;
    }
}

function renderTable(rows, columns, rowFormatter){
    let html = '<div style="overflow:auto"><div class="table-scroll"><table class="data-table" id="listTable"><thead><tr>' + columns.map(c=>`<th>${c}</th>`).join('') + '</tr></thead><tbody>';
    for(const r of rows){ html += rowFormatter(r); }
    html += '</tbody></table></div></div>';
    return html;
}

function fetchList(){
    if(!listState.url) return;
    listLoading.style.display = 'block'; listContent.style.display='none'; listEmpty.style.display='none';
    const qs = buildQuery();
    fetch(listState.url + (qs?('?'+qs):''))
        .then(r=>r.json())
        .then(json=>{
            listLoading.style.display = 'none';
            const rows = json.rows || [];
            if(!rows.length){ listEmpty.style.display='block'; renderPagination(json.total || 0); return; }
            listContent.style.display = 'block';
            listContent.innerHTML = renderTable(rows, listState.columns, listState.rowFormatter);
            listState.printMarkup = listContent.innerHTML;
            renderPagination(json.total || 0);
        }).catch(err=>{
            listLoading.style.display = 'none'; listEmpty.style.display = 'block'; listEmpty.querySelector('p').textContent = 'Failed to load data. Try again later.'; console.error(err);
        });
}

function fetchSummary(opts){
    if(!opts.url) return;
    fetch(opts.url)
        .then(r=>r.json())
        .then(data=>{
            listLoading.style.display = 'none';
            listContent.style.display = 'block';
            listState.printMarkup = buildSummaryMarkup(data, opts.title);
            listContent.innerHTML = listState.printMarkup;
            if(!data || (data.error)){ listEmpty.style.display='block'; listEmpty.querySelector('p').textContent = data.error || 'No records found.'; }
        }).catch(err=>{
            listLoading.style.display = 'none'; listEmpty.style.display = 'block'; listEmpty.querySelector('p').textContent = 'Failed to load data. Try again later.'; console.error(err);
        });
}

function buildSummaryMarkup(data, title){
    const employed = data.employed_count ?? 0;
    const unemployed = data.unemployed_count ?? 0;
    const rate = data.rate ?? 0;
    const actions = data.actions || [];
    const cards = `<div style="display:grid;gap:12px;">
        <div class="card" style="box-shadow:none;border:1px solid #f0f2f5;">
            <div class="card-head"><h3>${escapeHtml(title || 'Summary')}</h3></div>
            <div style="padding:16px;display:grid;gap:10px;">
                <div class="grid-3">
                    <div style="background:#f6f7fb;padding:12px;border-radius:10px;"><div style="font-size:11px;color:var(--text-light);">Employed</div><div style="font-size:20px;font-weight:800;color:var(--text-dark);">${employed}</div></div>
                    <div style="background:#f6f7fb;padding:12px;border-radius:10px;"><div style="font-size:11px;color:var(--text-light);">Unemployed</div><div style="font-size:20px;font-weight:800;color:var(--text-dark);">${unemployed}</div></div>
                    <div style="background:#f6f7fb;padding:12px;border-radius:10px;"><div style="font-size:11px;color:var(--text-light);">Rate</div><div style="font-size:20px;font-weight:800;color:var(--text-dark);">${rate}%</div></div>
                </div>
                ${actions.length ? `<div style="display:flex;gap:10px;flex-wrap:wrap;">${actions.map(a=>`<button class="btn-secondary btn-sm" type="button" onclick="${a.onclick}">${escapeHtml(a.label)}</button>`).join('')}</div>` : ''}
            </div>
        </div>
    </div>`;
    return cards;
}

function renderPagination(total){
    listPagination.innerHTML = '';
    if(listState.mode === 'summary'){ listPagination.style.display='none'; return; }
    const totalPages = Math.max(1, Math.ceil((total||0)/listState.per_page));
    listPagination.style.display='flex';
    const info = document.createElement('div'); info.className='page-info'; info.textContent = `Page ${listState.page} of ${totalPages} — ${total} records`;
    listPagination.appendChild(info);
    const prev = document.createElement('button'); prev.className='page-btn'; prev.textContent='‹'; prev.disabled = listState.page<=1; prev.addEventListener('click',()=>{ if(listState.page>1){ listState.page--; fetchList(); } });
    const next = document.createElement('button'); next.className='page-btn'; next.textContent='›'; next.disabled = listState.page>=totalPages; next.addEventListener('click',()=>{ if(listState.page<totalPages){ listState.page++; fetchList(); } });
    listPagination.appendChild(prev);
    const start = Math.max(1, listState.page-2); const end = Math.min(totalPages, start+4);
    for(let i=start;i<=end;i++){ const b=document.createElement('button'); b.className='page-btn'+(i===listState.page?' active':''); b.textContent=i; b.addEventListener('click',()=>{ if(listState.page!==i){ listState.page=i; fetchList(); }}); listPagination.appendChild(b); }
    listPagination.appendChild(next);
}

let searchTimer=null;
listSearch.addEventListener('input', function(){ clearTimeout(searchTimer); searchTimer=setTimeout(()=>{ listState.q=this.value.trim(); listState.page=1; fetchList(); }, 400); });
listCourse.addEventListener('change', function(){ listState.course_id=this.value; listState.page=1; fetchList(); });
listLevel.addEventListener('input', function(){
    // the Course list follows the Level choice
    var want = this.value === 'shs' ? 'Senior High School' : (this.value === 'college' ? 'College' : '');
    Array.prototype.forEach.call(listCourse.querySelectorAll('optgroup'), function(g){ var off = want && g.label !== want; g.hidden = off; g.disabled = off; });
});
listLevel.addEventListener('change', function(){ listState.level=this.value; listState.course_id=''; listCourse.value=''; listState.page=1; fetchList(); });
listBatch.addEventListener('change', function(){ listState.batch_year=this.value; listState.page=1; fetchList(); });
listPerPage.addEventListener('change', function(){ listState.per_page=parseInt(this.value||20,10); listState.page=1; fetchList(); });

document.getElementById('totalAlumniCard')?.addEventListener('click', function(){
    openListModal({
        title: 'All Alumni',
        url: 'get_all_alumni.php',
        columns: ['Name','Course','Batch Year','Employment Status','Contact Info'],
        rowFormatter: buildAllAlumniRow
    });
});

function bindReportCard(cardId, config){
    const card = document.getElementById(cardId);
    if(!card) return;
    card.addEventListener('click', function(){
        openListModal(config);
    });
}

bindReportCard('employedCard', {
    title: 'Employed Alumni',
    url: 'get_employed_alumni.php',
    columns: ['Name','Course','Batch Year','Company/Employer','Job Title','Date Employed'],
    rowFormatter: buildEmployedRow
});

bindReportCard('unemployedCard', {
    title: 'Unemployed Alumni',
    url: 'get_unemployed_alumni.php',
    columns: ['Name','Course','Batch Year','Last Known Status','Date Last Updated'],
    rowFormatter: buildUnemployedRow
});

document.getElementById('employmentRateCard')?.addEventListener('click', function(){
    openListModal({
        title: 'Employment Summary',
        url: 'get_employment_summary.php',
        mode: 'summary',
        showFilters: false,
        searchPlaceholder: '',
        rowFormatter: null,
        columns: []
    });
});

document.getElementById('surveysCard')?.addEventListener('click', function(){
    openListModal({
        title: '2026 Survey Respondents',
        url: 'get_2026_surveys.php',
        columns: ['Name','Course','Batch Year','Survey Date Submitted','Summary'],
        rowFormatter: buildSurveyRow
    });
});

closeListBtn && closeListBtn.addEventListener('click', closeListModal);
listModal && listModal.addEventListener('click', function(e){ if(e.target===listModal) closeListModal(); });

printListBtn && printListBtn.addEventListener('click', function(){
    const title = listTitle.textContent || 'Report';
    const content = listState.printMarkup || '';
    const w = window.open('', '_blank');
    const doc = w.document.open();
    const styles = `<link rel="stylesheet" href="../assets/css/admin.css">`;
    doc.write(`<!doctype html><html><head><meta charset="utf-8"><title>${escapeHtml(title)}</title>${styles}<style>@media print{ body{ -webkit-print-color-adjust:exact } .btn-secondary{display:none} }</style></head><body><div style="padding:20px"><h2>${escapeHtml(title)}</h2>${content}</div></body></html>`);
    doc.close(); w.focus(); setTimeout(()=>{ w.print(); },300);
});
</script>
<script>
// College / Senior High School tabs on the course table
document.querySelectorAll('#levelTabs button').forEach(function(btn){
    btn.addEventListener('click', function(){
        const want = this.dataset.level;
        document.querySelectorAll('#levelTabs button').forEach(b=>b.classList.toggle('on', b===this));
        document.querySelectorAll('.data-table tbody tr[data-level]').forEach(function(tr){
            tr.style.display = (want==='all' || tr.dataset.level===want) ? '' : 'none';
        });
    });
});
</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
