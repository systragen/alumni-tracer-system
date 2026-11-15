<?php
// admin/includes/course_level.php
// Splits programs into "College" (Bachelor's degrees) and "Senior High School" (ABM, GAS, HUMSS, STEM, TVL ...).

/**
 * The Department set on the Courses page decides: "Senior High School" = Senior High, any other department = College.
 * If a course has no department, fall back to its name: "Bachelor ..." (code BS...) = College, anything else = Senior High.
 */
function course_level(string $code, string $name, ?string $department = ''): string {
    $dept = trim((string)$department);
    if ($dept !== '') return stripos($dept, 'senior high') !== false ? 'Senior High School' : 'College';
    return (stripos($name, 'Bachelor') === 0 || stripos($code, 'BS') === 0) ? 'College' : 'Senior High School';
}

/** Turns ?level=... into one of: all, college, shs */
function level_normalize($v): string {
    $v = strtolower(trim((string)$v));
    return in_array($v, ['college', 'shs'], true) ? $v : 'all';
}

function level_label(string $level): string {
    return ['all' => 'All Levels', 'college' => 'College', 'shs' => 'Senior High School'][$level] ?? 'All Levels';
}

/**
 * SQL fragment limiting a course-id column to one level, e.g. "a.course_id IN (3,4,5)".
 * Returns '' for "all" (no limit). Ids are integers read from our own table, so it is safe to inline.
 */
function level_sql(PDO $pdo, string $level, string $column): string {
    if ($level === 'all') return '';
    $want = ($level === 'college') ? 'College' : 'Senior High School';
    $ids = [];
    foreach ($pdo->query("SELECT id, code, name, department FROM courses")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (course_level((string)$c['code'], (string)$c['name'], $c['department'] ?? '') === $want) $ids[] = (int)$c['id'];
    }
    return $ids ? ($column . ' IN (' . implode(',', $ids) . ')') : '1=0';
}
