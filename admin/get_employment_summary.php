<?php
session_start();
require_once '../config.php';
require_once '../auth_guard.php';
guard('admin');

header('Content-Type: application/json; charset=utf-8');
try {
    $stmt = $pdo->prepare("SELECT
        SUM(CASE WHEN e.is_current = 1 AND e.employment_type != 'unemployed' THEN 1 ELSE 0 END) AS employed_count,
        SUM(CASE WHEN (e.id IS NULL OR e.employment_type = 'unemployed') AND a.is_studying = 0 THEN 1 ELSE 0 END) AS unemployed_count,
        SUM(CASE WHEN (e.id IS NULL OR e.employment_type = 'unemployed') AND a.is_studying = 1 THEN 1 ELSE 0 END) AS studying_count
        FROM alumni a
        LEFT JOIN employment e ON e.alumni_id = a.id AND e.is_current = 1");
    $stmt->execute();
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    $employed = (int)($row['employed_count'] ?? 0);
    $unemployed = (int)($row['unemployed_count'] ?? 0);
    $total = $employed + $unemployed;
    $rate = $total > 0 ? round(($employed / $total) * 100, 1) : 0;

    echo json_encode([
        'employed_count' => $employed,
        'unemployed_count' => $unemployed,
        'studying_count' => (int)($row['studying_count'] ?? 0),
        'rate' => $rate,
        'actions' => [
            ['label' => 'View Employed', 'onclick' => "openListModal({title:'Employed Alumni',url:'get_employed_alumni.php',columns:['Name','Course','Batch Year','Company/Employer','Job Title','Date Employed'],rowFormatter:buildEmployedRow});"],
            ['label' => 'View Unemployed', 'onclick' => "openListModal({title:'Unemployed Alumni',url:'get_unemployed_alumni.php',columns:['Name','Course','Batch Year','Last Known Status','Date Last Updated'],rowFormatter:buildUnemployedRow});"]
        ]
    ]);
} catch (Exception $ex) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to fetch summary']);
}
