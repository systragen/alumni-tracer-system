<?php
// scripts/analyze_survey_remarks.php
// Reads survey remarks that have not been analyzed yet, asks Gemini to tag them with themes,
// and saves the tags. The Reports page then shows the counts.
//
//   php scripts/analyze_survey_remarks.php                  (all years, up to 200 remarks)
//   php scripts/analyze_survey_remarks.php --year=2026 --limit=20
//   php scripts/analyze_survey_remarks.php --retry          (also retry remarks that failed before)
//
// Safe to run again and again: it only does remarks that are not done yet.
// Nothing is printed about your API key. Only the remark TEXT is sent to Gemini.

if (PHP_SAPI !== 'cli') { http_response_code(403); exit('Run this from the command line.'); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../admin/includes/remark_themes.php';

$opt   = getopt('', ['year::', 'limit::', 'retry']);
$year  = isset($opt['year'])  ? (int)$opt['year']  : 0;
$limit = isset($opt['limit']) ? max(1, (int)$opt['limit']) : 200;
$retry = isset($opt['retry']);
$BATCH = 10;

if (!defined('GEMINI_API_KEY') || !GEMINI_API_KEY || !defined('GEMINI_API_URL')) {
    fwrite(STDERR, "GEMINI_API_KEY / GEMINI_API_URL are not set in config.php. Nothing was sent.\n");
    exit(1);
}

remark_ensure_tables($pdo);

$where = "s.remarks IS NOT NULL AND TRIM(s.remarks) <> ''";
$where .= $retry ? " AND (r.survey_id IS NULL OR r.status = 'failed')" : " AND r.survey_id IS NULL";
if ($year) { $where .= " AND s.survey_year = " . $year; }
$rows = $pdo->query("
    SELECT s.id, s.remarks FROM surveys s
    LEFT JOIN survey_remark_analysis r ON r.survey_id = s.id
    WHERE $where ORDER BY s.id LIMIT $limit
")->fetchAll(PDO::FETCH_ASSOC);

echo "Remarks to analyze: " . count($rows) . ($year ? " (year $year)" : '') . "\n";
if (!$rows) { echo "Nothing to do.\n"; exit(0); }

$delT = $pdo->prepare("DELETE FROM survey_remark_themes WHERE survey_id = ?");
$delA = $pdo->prepare("DELETE FROM survey_remark_analysis WHERE survey_id = ?");
$insT = $pdo->prepare("INSERT INTO survey_remark_themes (survey_id, theme) VALUES (?, ?)");
$insA = $pdo->prepare("INSERT INTO survey_remark_analysis (survey_id, status, analyzed_at) VALUES (?, ?, ?)");

$ok = 0; $failed = 0; $consecutiveFails = 0;
foreach (array_chunk($rows, $BATCH) as $chunk) {
    $texts  = array_map(fn($r) => mb_substr((string)$r['remarks'], 0, 500), $chunk);
    $result = geminiTagRemarks($texts);
    $now    = date('Y-m-d H:i:s');
    if ($result === false) {
        $failed += count($chunk); $consecutiveFails++;
        foreach ($chunk as $r) { $delA->execute([$r['id']]); $insA->execute([$r['id'], 'failed', $now]); }
        echo "  batch failed (will retry next run with --retry)\n";
        if ($consecutiveFails >= 3) { echo "Stopping: 3 failed batches in a row. Check the API key, quota and internet.\n"; break; }
        continue;
    }
    $consecutiveFails = 0;
    foreach ($chunk as $i => $r) {
        $themes = $result[$i] ?? null;
        $delT->execute([$r['id']]); $delA->execute([$r['id']]);
        if ($themes === null) { $failed++; $insA->execute([$r['id'], 'failed', $now]); continue; }
        foreach ($themes as $t) { $insT->execute([$r['id'], $t]); }
        $insA->execute([$r['id'], 'ok', $now]); $ok++;
    }
    echo "  tagged " . count($chunk) . "\n";
    sleep(1);                                  // be gentle with the free API quota
}

echo "Done. Tagged: $ok   Failed: $failed\n";
$counts = $pdo->query("SELECT theme, COUNT(*) AS n FROM survey_remark_themes GROUP BY theme ORDER BY n DESC")->fetchAll(PDO::FETCH_ASSOC);
$labels = remark_theme_list();
foreach ($counts as $c) { echo '  ' . str_pad($labels[$c['theme']] ?? $c['theme'], 32) . $c['n'] . "\n"; }
