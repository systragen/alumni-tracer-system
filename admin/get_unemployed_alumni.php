<?php
// admin/get_unemployed_alumni.php
session_start();
require_once '../config.php';
require_once '../auth_guard.php';
guard('admin');

header('Content-Type: application/json; charset=utf-8');
try {
    $page = max(1, intval($_GET['page'] ?? 1));
    $per_page = max(5, min(100, intval($_GET['per_page'] ?? 20)));
    $q = trim($_GET['q'] ?? '');
    $course_id = $_GET['course_id'] ?? '';
    $batch_year = $_GET['batch_year'] ?? '';
    $level = $_GET['level'] ?? '';
    $level_sql = $level === 'shs' ? "a.course_id IN (SELECT id FROM courses WHERE department = 'Senior High School')"
               : ($level === 'college' ? "a.course_id NOT IN (SELECT id FROM courses WHERE COALESCE(department,'') = 'Senior High School')" : '');

    $params = [];
    $filters = [];
    if($q !== ''){
        $filters[] = "(a.first_name LIKE :q OR a.last_name LIKE :q OR a.middle_name LIKE :q)";
        $params[':q'] = "%$q%";
    }
    if($course_id !== ''){ $filters[] = "a.course_id = :course_id"; $params[':course_id'] = $course_id; }
    if($batch_year !== ''){ $filters[] = "a.batch_year = :batch_year"; $params[':batch_year'] = $batch_year; }
    if($level_sql !== ''){ $filters[] = $level_sql; }

    $filterSql = $filters ? ('AND '.implode(' AND ', $filters)) : '';

    $countSql = "SELECT COUNT(DISTINCT a.id)
                 FROM alumni a
                 LEFT JOIN employment e ON e.alumni_id = a.id AND e.is_current = 1
                 WHERE (e.id IS NULL OR e.employment_type = 'unemployed') AND a.is_studying = 0 $filterSql";
    $countStmt = $pdo->prepare($countSql);
    foreach($params as $k=>$v) $countStmt->bindValue($k,$v);
    $countStmt->execute();
    $total = (int)$countStmt->fetchColumn();

    $offset = ($page-1)*$per_page;
    $sql = "SELECT a.id, a.first_name, a.middle_name, a.last_name, a.batch_year, a.updated_at, c.name AS course_name, e.employment_type, e.start_date, e.end_date
            FROM alumni a
            LEFT JOIN employment e ON e.alumni_id = a.id AND e.is_current = 1
            LEFT JOIN courses c ON a.course_id = c.id
            WHERE (e.id IS NULL OR e.employment_type = 'unemployed') AND a.is_studying = 0 $filterSql
            ORDER BY a.last_name, a.first_name
            LIMIT :limit OFFSET :offset";
    $stmt = $pdo->prepare($sql);
    foreach($params as $k=>$v) $stmt->bindValue($k,$v);
    $stmt->bindValue(':limit', (int)$per_page, PDO::PARAM_INT);
    $stmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['total'=>$total,'page'=>$page,'per_page'=>$per_page,'rows'=>$rows]);
} catch (Exception $ex) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to fetch records']);
}
