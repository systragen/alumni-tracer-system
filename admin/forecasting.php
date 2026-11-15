<?php // admin/forecasting.php
session_start(); require_once '../config.php'; require_once '../auth_guard.php'; guard('admin');
require_once 'includes/gemini_helper.php';
require_once __DIR__ . '/includes/course_level.php';
$active_page='forecasting'; $msg=''; $msg_type='';

// ── Model reliability settings (change these if your batches are small/large) ──
const MIN_BATCH_SIZE = 10;  // a batch year needs at least this many alumni to be used
const MIN_POINTS     = 3;   // a course needs at least this many usable batch years to be forecast

// ═══════════════════════════════════════════════════════════════════
//  LINEAR REGRESSION FUNCTIONS
// ═══════════════════════════════════════════════════════════════════
function linear_regression(array $x, array $y): array {
    $n = count($x);
    if ($n < 2) return ['slope'=>0,'intercept'=>$y[0]??0,'r2'=>null,'mae'=>null,'n'=>$n];

    $sum_x = array_sum($x); $sum_y = array_sum($y);
    $sum_xy = 0; $sum_x2 = 0;
    for ($i = 0; $i < $n; $i++) {
        $sum_xy += $x[$i] * $y[$i];
        $sum_x2 += $x[$i] * $x[$i];
    }

    $denom = ($n * $sum_x2) - ($sum_x * $sum_x);
    if ($denom == 0) return ['slope'=>0,'intercept'=>round($sum_y/$n,4),'r2'=>null,'mae'=>null,'n'=>$n];

    $slope     = (($n * $sum_xy) - ($sum_x * $sum_y)) / $denom;
    $intercept = ($sum_y - ($slope * $sum_x)) / $n;

    $y_mean = $sum_y / $n;
    $ss_tot = 0; $ss_res = 0; $abs_err = 0;
    for ($i = 0; $i < $n; $i++) {
        $y_pred  = $slope * $x[$i] + $intercept;
        $ss_tot += pow($y[$i] - $y_mean, 2);
        $ss_res += pow($y[$i] - $y_pred, 2);
        $abs_err += abs($y[$i] - $y_pred);
    }

    return [
        'slope'     => round($slope, 4),
        'intercept' => round($intercept, 4),
        'r2'        => $ss_tot > 0 ? round(1 - ($ss_res/$ss_tot), 4) : null,
        'mae'       => round($abs_err/$n, 4),
        'n'         => $n,
    ];
}

function predict(array $model, float $x): float {
    return round(min(100.0, max(0.0, $model['slope'] * $x + $model['intercept'])), 2);
}

function get_course_history(PDO $pdo, int $course_id): array {
    $stmt = $pdo->prepare("
        SELECT
            a.batch_year,
            COUNT(DISTINCT CASE WHEN a.is_studying=0 OR (e.is_current=1 AND e.employment_type!='unemployed') THEN a.id END) AS total,
            COUNT(DISTINCT CASE WHEN e.is_current=1 AND e.employment_type!='unemployed' THEN a.id END) AS employed
        FROM alumni a
        LEFT JOIN employment e ON e.alumni_id=a.id
        WHERE a.course_id=:cid
        GROUP BY a.batch_year ORDER BY a.batch_year ASC
    ");
    $stmt->execute([':cid'=>$course_id]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Batches smaller than MIN_BATCH_SIZE are ignored: a batch of 1-2 alumni gives a
    // rate of 0% or 100% that is statistical noise and can flip the whole trend line.
    $years = []; $rates = []; $excluded = 0;
    foreach ($rows as $row) {
        if ($row['total'] <= 0) continue;
        if ($row['total'] < MIN_BATCH_SIZE) { $excluded++; continue; }
        $years[] = (int)$row['batch_year'];
        $rates[] = round(($row['employed']/$row['total'])*100, 2);
    }
    return ['years'=>$years,'rates'=>$rates,'excluded'=>$excluded];
}

// Confidence label shown next to each prediction
function confidence_level(int $n, ?float $r2): string {
    if ($n >= 5 && $r2 !== null && $r2 >= 0.5) return 'High';
    if ($n >= 4) return 'Medium';
    return 'Low';
}

// ═══════════════════════════════════════════════════════════════════
//  HANDLE FORM SUBMISSION
// ═══════════════════════════════════════════════════════════════════
$last_model_info = null;

if ($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='run_forecast') {
    $course_id  = (int)$_POST['course_id'];
    $batch_year = (int)$_POST['batch_year'];

    // Get actual employment rate for selected batch
    $stats = $pdo->prepare("
        SELECT
            COUNT(DISTINCT CASE WHEN a.is_studying=0 OR (e.is_current=1 AND e.employment_type!='unemployed') THEN a.id END) AS total,
            COUNT(DISTINCT CASE WHEN e.is_current=1 AND e.employment_type!='unemployed' THEN a.id END) AS employed
        FROM alumni a
        LEFT JOIN employment e ON e.alumni_id=a.id
        WHERE a.course_id=? AND a.batch_year=?
    ");
    $stats->execute([$course_id,$batch_year]);
    $data = $stats->fetch(PDO::FETCH_ASSOC);

    if (!$data || $data['total'] == 0) {
        $msg='Walang alumni data para sa selected course at batch year.';
        $msg_type='error';
    } else {
        $actual_rate = round(($data['employed']/$data['total'])*100, 2);

        // Get ALL historical data for this course (excluding selected batch year)
        // so we can train the model on past data and predict the selected year
        $history = get_course_history($pdo, $course_id);
        $years   = $history['years'];
        $rates   = $history['rates'];

        // Remove the selected batch_year from training data
        // so the model predicts it rather than memorizes it
        $train_x = []; $train_y = [];
        foreach ($years as $i => $yr) {
            if ($yr != $batch_year) {
                $train_x[] = $yr;
                $train_y[] = $rates[$i];
            }
        }

        if (count($train_x) < 2) {
            // Not enough history — fallback to actual rate
            $predicted_rate  = $actual_rate;
            $model_version   = 'v1.0-fallback';
            $last_model_info = ['warning'=>'Need at least 2 other batch years for regression.','n'=>count($train_x)];
        } else {
            $model          = linear_regression($train_x, $train_y);
            $predicted_rate = predict($model, $batch_year);
            $model_version  = 'v2.0-linear-regression';
            $last_model_info = [
                'r2'      => $model['r2'],
                'mae'     => $model['mae'],
                'slope'   => $model['slope'],
                'n'       => $model['n'],
                'warning' => null,
            ];
        }

        $pdo->prepare("
            INSERT INTO forecast_logs (course_id,batch_year,predicted_rate,actual_rate,model_version)
            VALUES (?,?,?,?,?)
            ON DUPLICATE KEY UPDATE
                predicted_rate=VALUES(predicted_rate),
                actual_rate=VALUES(actual_rate),
                model_version=VALUES(model_version)
        ")->execute([$course_id,$batch_year,$predicted_rate,$actual_rate,$model_version]);

        $msg="Forecast complete! Predicted: {$predicted_rate}% | Actual: {$actual_rate}%";
        if ($data['total'] < MIN_BATCH_SIZE) {
            $msg .= " (Note: this batch has only {$data['total']} alumni, so the actual rate is not very reliable.)";
        }
        $msg_type='success';
    }
}

// ═══════════════════════════════════════════════════════════════════
//  NEXT-YEAR PREDICTIONS (future forecast panel)
// ═══════════════════════════════════════════════════════════════════
$next_year     = (int)date('Y') + 1;
$course_trends = [];
$courses       = $pdo->query("SELECT id,code,name,department FROM courses WHERE is_active=1 ORDER BY code")->fetchAll();
$course_groups = ['College' => [], 'Senior High School' => []];
foreach ($courses as $c) { $course_groups[course_level($c['code'], $c['name'], $c['department'] ?? '')][] = $c; }

$skipped_courses = [];
foreach ($courses as $c) {
    $history = get_course_history($pdo, $c['id']);
    if (count($history['years']) >= MIN_POINTS) {
        $model = linear_regression($history['years'], $history['rates']);
        $course_trends[] = [
            'level'      => course_level($c['code'], $c['name'], $c['department'] ?? ''),
            'code'       => $c['code'],
            'name'       => $c['name'],
            'next_year'  => $next_year,
            'predicted'  => predict($model, $next_year),
            'r2'         => $model['r2'],
            'slope'      => $model['slope'],
            'n'          => $model['n'],
            'excluded'   => $history['excluded'],
            'confidence' => confidence_level($model['n'], $model['r2']),
        ];
    } else {
        $skipped_courses[] = $c['code'] . ' (' . count($history['years']) . ' usable batch' . (count($history['years']) === 1 ? '' : 'es') . ')';
    }
}

$forecasts = $pdo->query("
    SELECT f.*, c.code AS course_code, c.name AS course_name
    FROM forecast_logs f JOIN courses c ON c.id=f.course_id
    ORDER BY f.generated_at DESC LIMIT 30
")->fetchAll(PDO::FETCH_ASSOC);

$batches = $pdo->query("SELECT DISTINCT batch_year FROM alumni ORDER BY batch_year DESC")->fetchAll(PDO::FETCH_COLUMN);

// ═══════════════════════════════════════════════════════════════════
//  AI INSIGHTS LOADED ASYNCHRONOUSLY (non-blocking)
// ═══════════════════════════════════════════════════════════════════
$ai_insights = null;  // Will be loaded via AJAX to avoid page delays
?>
<?php
$page_title = "AI Forecasting";
$user_role = 'Admin';
ob_start(); ?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
<style>
.trend-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(190px,1fr));
    gap: 12px; padding: 16px;
}

.trend-card {
    background: var(--bg-soft,#f9f9f9);
    border-radius: 10px; padding: 14px;
    border: 1px solid var(--border,#e5e7eb);
}

.trend-card .course-code { font-size:11px; font-weight:700; color:#1e1b6e; margin-bottom:4px; }

.trend-card .pred-rate   { font-size:26px; font-weight:800; color:#111; line-height:1; }

.trend-card .pred-label  { font-size:11px; color:#888; margin-bottom:6px; }

.trend-card .slope-info  { font-size:11px; color:#555; }

.slope-up   { color:#2e7d32; font-weight:600; }

.slope-down { color:#c62828; font-weight:600; }

.r2-great   { color:#2e7d32; font-weight:700; }

.r2-ok      { color:#f57c00; font-weight:700; }

.r2-poor    { color:#c62828; font-weight:700; }

.model-info-bar {
    display:flex; gap:10px; flex-wrap:wrap;
    background:#f0f4ff; border:1px solid #c7d2fe;
    border-radius:8px; padding:12px 16px; margin-top:14px;
}

.model-stat { font-size:12px; color:#555; }

.model-stat strong { display:block; font-size:15px; color:#1e1b6e; }
</style>
<?php $head_extra = ob_get_clean();
require 'includes/header.php';
?>
<div class="content">
        <?php if ($msg): ?>
        <div class="alert alert-<?= $msg_type ?>"><?= htmlspecialchars($msg) ?></div>
        <?php endif; ?>

        <!-- ── Run Forecast Card ── -->
        <div class="card" style="margin-bottom:20px;">
            <div class="card-head">
                <h3>Run Employment Forecast</h3>
                <span class="chip chip-blue">Linear Regression v2.0</span>
            </div>
            <div style="padding:20px;">
                <p style="font-size:13px;color:var(--text-mid);margin-bottom:16px;">
                    Gumagamit ng <strong>linear regression</strong> batay sa historical employment rates ng bawat course.
                    Mas maraming batch year data = mas accurate ang prediction.
                </p>

                <form method="POST" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">
            <?= csrf_field() ?>
                    <input type="hidden" name="action" value="run_forecast">
                    <div class="form-group" style="margin:0;min-width:180px;">
                        <label class="form-label">Course *</label>
                        <select class="select-field" name="course_id" required>
                            <option value="">Select Course</option>
                            <?php foreach($course_groups as $lvl_name => $lvl_list): if(!$lvl_list) continue; ?>
                            <optgroup label="<?= htmlspecialchars($lvl_name) ?>">
                                <?php foreach($lvl_list as $c): ?>
                                <option value="<?= $c['id'] ?>"><?= htmlspecialchars($c['code'].' — '.$c['name']) ?></option>
                                <?php endforeach; ?>
                            </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0;min-width:130px;">
                        <label class="form-label">Batch Year *</label>
                        <select class="select-field" name="batch_year" required>
                            <option value="">Select Year</option>
                            <?php foreach($batches as $b): ?><option value="<?= $b ?>"><?= $b ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn-primary" style="margin-bottom:0;">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" width="14" height="14">
                            <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                        </svg>
                        Run Forecast
                    </button>
                </form>

                <!-- Model stats bar -->
                <div class="model-info-bar">
                    <div class="model-stat"><strong>Linear Regression</strong>Algorithm</div>
                    <div class="model-stat"><strong>Per Course</strong>Training Data</div>
                    <div class="model-stat"><strong>R² + MAE</strong>Accuracy Metrics</div>
                    <div class="model-stat"><strong>Pure PHP</strong>No dependencies</div>
                </div>

                <!-- Model accuracy after forecast -->
                <?php if ($last_model_info): ?>
                    <?php if ($last_model_info['warning']): ?>
                    <div style="margin-top:12px;font-size:12px;color:#f57c00;">
                        ⚠️ <?= htmlspecialchars($last_model_info['warning']) ?>
                        (<?= $last_model_info['n'] ?> data point/s available)
                    </div>
                    <?php else: ?>
                    <div style="margin-top:12px;font-size:12px;color:var(--text-mid);display:flex;gap:16px;flex-wrap:wrap;">
                        <span>📊 R² Score: <strong><?= $last_model_info['r2'] ?></strong></span>
                        <span>📉 MAE: <strong><?= $last_model_info['mae'] ?>%</strong></span>
                        <span>📁 Training Points: <strong><?= $last_model_info['n'] ?></strong></span>
                        <span>📈 Slope: <strong><?= $last_model_info['slope'] ?>%/yr</strong></span>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>

        <!-- ── Next-Year Predictions Panel ── -->
        <?php if (!empty($course_trends)): ?>
        <div class="card" style="margin-bottom:20px;">
            <div class="card-head">
                <h3>Predicted Employment Rates for <?= $next_year ?></h3>
                <div class="level-tabs" id="levelTabs" style="display:inline-flex;background:#e8ebf5;border-radius:10px;padding:3px;gap:3px;">
                    <button type="button" data-level="College" class="on">College</button>
                    <button type="button" data-level="Senior High School">Senior High School</button>
                    <button type="button" data-level="all">All</button>
                </div>
                <span style="font-size:12px;color:var(--text-light);">Based on historical trend per course</span>
            </div>
            <style>
                .level-tabs button{border:0;background:transparent;padding:6px 14px;border-radius:8px;font:inherit;font-size:12.5px;font-weight:700;color:#475569;cursor:pointer}
                .level-tabs button.on{background:#1e1b6e;color:#fff;box-shadow:0 2px 6px rgba(30,27,110,.25)}
            </style>
            <div class="trend-grid">
                <?php foreach($course_trends as $t):
                    $slope_class = $t['slope'] >= 0 ? 'slope-up' : 'slope-down';
                    $slope_arrow = $t['slope'] >= 0 ? '▲' : '▼';
                    $r2_class    = $t['r2'] >= 0.8 ? 'r2-great' : ($t['r2'] >= 0.5 ? 'r2-ok' : 'r2-poor');
                ?>
                <div class="trend-card" data-level="<?= htmlspecialchars($t['level']) ?>">
                    <div class="course-code"><?= htmlspecialchars($t['code']) ?></div>
                    <div class="pred-rate"><?= $t['predicted'] ?>%</div>
                    <div class="pred-label">predicted for <?= $t['next_year'] ?></div>
                    <div class="slope-info">
                        <span class="<?= $slope_class ?>"><?= $slope_arrow ?> <?= abs($t['slope']) ?>%/yr</span>
                        &nbsp;·&nbsp;
                        <span class="<?= $r2_class ?>">R²: <?= $t['r2'] ?></span>
                        &nbsp;·&nbsp;
                        <?= $t['n'] ?> pts
                    </div>
                    <?php $conf_color = ['High'=>'#2e7d32','Medium'=>'#f57c00','Low'=>'#c62828'][$t['confidence']]; ?>
                    <div style="font-size:11px;margin-top:6px;">
                        Confidence: <strong style="color:<?= $conf_color ?>;"><?= $t['confidence'] ?></strong>
                        <?php if ($t['excluded'] > 0): ?>
                        <span style="color:#888;">· <?= $t['excluded'] ?> small batch<?= $t['excluded']>1?'es':'' ?> ignored</span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <div id="levelEmpty" style="display:none;padding:18px 20px;font-size:13px;color:#64748b;">Not enough data yet for this level (a course needs at least <?= MIN_POINTS ?> batch years with <?= MIN_BATCH_SIZE ?> or more alumni each).</div>
            <div style="padding:0 20px 16px;font-size:11px;color:#888;">
                <span class="level-note" data-for="Senior High School" style="display:none;">Most Senior High graduates continue to college, so these rates only reflect the few who go straight to work. Use them with care. </span>
                <span class="level-note" data-for="all" style="display:none;">Senior High rates only reflect graduates who go straight to work, because most continue to college. </span>
                Only batch years with at least <?= MIN_BATCH_SIZE ?> alumni are used, and a course needs at least <?= MIN_POINTS ?> such years to be forecast.
                <?php if (!empty($skipped_courses)): ?>
                <br>Not enough data yet: <?= htmlspecialchars(implode(', ', $skipped_courses)) ?>.
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- ── AI Insights Card ── -->
        <div id="ai-insights-container" class="card" style="margin-bottom:20px; border-left: 4px solid #7c3aed; display:none;">
            <div class="card-head">
                <h3>🤖 AI-Powered Insights by Gemini</h3>
                <span style="font-size:12px;color:var(--text-light);">Intelligent analysis of employment trends</span>
            </div>
            <div id="ai-insights-content" style="padding:20px; background: linear-gradient(135deg, rgba(124,58,237,.04) 0%, rgba(124,58,237,.02) 100%); line-height:1.7; font-size:13px; color:var(--text-mid);"></div>
        </div>

        <div id="ai-loading-placeholder" class="card" style="margin-bottom:20px; background:#fffbeb; border-left: 4px solid #f59e0b;">
            <div style="padding:20px; display:flex; align-items:center; gap:12px;">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
                <div>
                    <strong style="color:#92400e;">AI Insights</strong>
                    <div style="font-size:12px; color:#b45309;">Gemini analysis is optional. Page works without it. Attempting to load...</div>
                </div>
            </div>
        </div>

        <!-- ── Chart ── -->
        <?php if (!empty($forecasts)): ?>
        <div class="card" style="margin-bottom:20px;">
            <div class="card-head"><h3>Predicted vs Actual Employment Rate</h3><span style="font-size:12px;color:var(--text-light);">Latest backtests: model predicted a batch it had not seen</span></div>
            <div style="padding:20px;"><canvas id="forecastChart" height="120"></canvas></div>
        </div>
        <?php endif; ?>

        <!-- ── Forecast History Table ── -->
        <div class="card">
            <div class="card-head">
                <h3>Forecast History</h3>
                <span style="font-size:12px;color:var(--text-light);"><?= count($forecasts) ?> records</span>
            </div>
            <?php if (empty($forecasts)): ?>
            <div class="empty-state">
                <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
                    <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                </svg>
                <p>Wala pang forecast data. I-run ang forecast para magsimula.</p>
            </div>
            <?php else: ?>
            <div class="table-scroll"><table class="data-table">
                <thead>
                    <tr>
                        <th>Course</th><th>Batch</th><th>Predicted</th>
                        <th>Actual</th><th>Accuracy</th><th>Model</th><th>Generated</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($forecasts as $f):
                        $accuracy = $f['actual_rate']
                            ? round(100 - abs($f['predicted_rate']-$f['actual_rate']),1)
                            : null;
                    ?>
                    <tr>
                        <td><span class="chip chip-blue"><?= htmlspecialchars($f['course_code']) ?></span></td>
                        <td><?= $f['batch_year'] ?></td>
                        <td><strong style="color:<?= $f['predicted_rate']>=70?'var(--green)':'var(--red)' ?>;"><?= $f['predicted_rate'] ?>%</strong></td>
                        <td><?= $f['actual_rate'] ? "<strong>{$f['actual_rate']}%</strong>" : '<span class="text-muted">—</span>' ?></td>
                        <td>
                            <?php if ($accuracy !== null): ?>
                            <span class="chip <?= $accuracy>=90?'chip-green':($accuracy>=75?'chip-amber':'chip-red') ?>"><?= $accuracy ?>%</span>
                            <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                        </td>
                        <td><code style="font-size:11px;"><?= htmlspecialchars($f['model_version']) ?></code></td>
                        <td class="text-muted" style="font-size:12px;"><?= date('M j, Y g:i A',strtotime($f['generated_at'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </div>

    </div>
<?php ob_start(); ?>
<script>

<?php if (!empty($forecasts)): ?>
const fData = <?php
    // Chart: the 12 most recent backtests, grouped by course then batch year
    $chart_rows = array_slice($forecasts, 0, 12);
    usort($chart_rows, fn($a, $b) => [$a['course_code'], $a['batch_year']] <=> [$b['course_code'], $b['batch_year']]);
    echo json_encode(array_values($chart_rows));
?>;
new Chart(document.getElementById('forecastChart'), {
    type: 'bar',
    data: {
        labels: fData.map(d => d.course_code + ' ' + d.batch_year),
        datasets: [
            {
                label: 'Predicted',
                data: fData.map(d => d.predicted_rate),
                backgroundColor: '#1e1b6e',
                borderRadius: 4
            },
            {
                label: 'Actual',
                data: fData.map(d => d.actual_rate === null ? null : d.actual_rate),
                backgroundColor: '#2e9d57',
                borderRadius: 4
            }
        ]
    },
    options: {
        responsive: true,
        plugins: {
            legend: { position: 'bottom' },
            tooltip: { callbacks: { label: c => c.dataset.label + ': ' + c.parsed.y + '%' } }
        },
        scales: {
            y: { beginAtZero: true, max: 100, ticks: { callback: v => v + '%' } },
            x: { grid: { display: false } }
        }
    }
});
<?php endif; ?>

// ── Load AI Insights Asynchronously (with retry logic) ──
document.addEventListener('DOMContentLoaded', function() {
    const trendsData = <?= json_encode($course_trends) ?>;
    const forecastsData = <?= json_encode($forecasts) ?>;
    
    // Only load if we have data
    if (trendsData.length === 0 || forecastsData.length === 0) {
        document.getElementById('ai-loading-placeholder').style.display = 'none';
        return;
    }
    
    // Retry logic: try up to 3 times with 30-second timeout each
    let attemptCount = 0;
    const maxAttempts = 3;
    
    function fetchInsights() {
        attemptCount++;
        const placeholder = document.getElementById('ai-loading-placeholder');
        
        if (attemptCount > 1) {
            placeholder.querySelector('div:last-child').innerHTML = `
                <strong style="color:#92400e;">Retrying AI analysis (attempt ${attemptCount}/${maxAttempts})...</strong>
                <div style="font-size:11px;color:#b45309;">Waiting for Gemini response...</div>
            `;
        }
        
        // 30-second timeout per attempt
        const abortCtrl = new AbortController();
        const timeoutId = setTimeout(() => abortCtrl.abort(), 30000);
        
        fetch('get_gemini_insights.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ trends: trendsData, forecasts: forecastsData }),
            signal: abortCtrl.signal
        })
        .then(r => r.json())
        .then(data => {
            clearTimeout(timeoutId);
            if (data.success && data.insights) {
                // Success! Show the insights
                document.getElementById('ai-insights-content').textContent = data.insights;
                document.getElementById('ai-insights-container').style.display = 'block';
                document.getElementById('ai-loading-placeholder').style.display = 'none';
                console.log('Gemini insights loaded successfully on attempt ' + attemptCount);
            } else {
                throw new Error(data.error || 'Invalid response');
            }
        })
        .catch(err => {
            clearTimeout(timeoutId);
            const isTimeout = err.name === 'AbortError';
            const errorMsg = isTimeout ? `Timeout (attempt ${attemptCount}/${maxAttempts})` : err.message;
            
            if (attemptCount < maxAttempts) {
                console.log(`Attempt ${attemptCount} failed: ${errorMsg}. Retrying...`);
                // Wait 2 seconds before retrying
                setTimeout(fetchInsights, 2000);
            } else {
                // All attempts failed
                console.error('All Gemini API attempts failed:', errorMsg);
                showError(`Failed after ${maxAttempts} attempts: ${errorMsg}`);
            }
        });
    }
    
    function showError(msg) {
        const placeholder = document.getElementById('ai-loading-placeholder');
        placeholder.style.background = '#fee2e2';
        placeholder.style.borderLeftColor = '#dc2626';
        placeholder.querySelector('strong').textContent = '❌ AI Insights Error';
        placeholder.querySelector('div:last-child').innerHTML = `
            <strong style="display:block;margin-bottom:4px;">${msg}</strong>
            <div style="font-size:11px;color:#7b1a0f;">Please check your Gemini API key and network connection.</div>
        `;
    }
    
    // Start the fetch
    fetchInsights();
});

// College / Senior High School tabs on the predictions
(function(){
    const tabs = document.querySelectorAll('#levelTabs button');
    if(!tabs.length) return;
    function show(want){
        tabs.forEach(b=>b.classList.toggle('on', b.dataset.level===want));
        let shown = 0;
        document.querySelectorAll('.trend-card[data-level]').forEach(function(c){
            const ok = (want==='all' || c.dataset.level===want);
            c.style.display = ok ? '' : 'none'; if(ok) shown++;
        });
        document.querySelectorAll('.level-note').forEach(n=>n.style.display = (n.dataset.for===want) ? 'inline' : 'none');
        const empty = document.getElementById('levelEmpty'); if(empty) empty.style.display = shown ? 'none' : 'block';
    }
    tabs.forEach(b=>b.addEventListener('click', ()=>show(b.dataset.level)));
    show('College');
})();
</script>
<?php $foot_extra = ob_get_clean();
require 'includes/footer.php';
