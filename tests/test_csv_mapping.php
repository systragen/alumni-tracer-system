<?php
// tests/test_csv_mapping.php   -   run:  php tests/test_csv_mapping.php
// Checks the validation of Gemini's answer using FAKE responses. No database, no internet, no API key needed.
require_once __DIR__ . '/../admin/includes/csv_mapping.php';

$pass = 0; $fail = 0;
function check(string $name, $actual, $expected): void {
    global $pass, $fail;
    if ($actual === $expected) { $pass++; echo "  PASS  $name\n"; }
    else { $fail++; echo "  FAIL  $name\n        expected: " . json_encode($expected) . "\n        got:      " . json_encode($actual) . "\n"; }
}

echo "validation of Gemini's answer\n";
check('valid JSON', csv_validate_mapping('{"0":"student_number","1":"first_name","2":null,"3":"last_name"}', 4),
      [0 => 'student_number', 1 => 'first_name', 3 => 'last_name']);
check('JSON inside ``` fences', csv_validate_mapping("```json\n{\"0\":\"email\"}\n```", 2), [0 => 'email']);
check('{"mapping":{...}} wrapper', csv_validate_mapping('{"mapping":{"1":"batch_year"}}', 3), [1 => 'batch_year']);
check('duplicate target dropped for both columns', csv_validate_mapping('{"0":"first_name","1":"first_name","2":"email"}', 3), [2 => 'email']);
check('unknown field dropped', csv_validate_mapping('{"0":"password","1":"first_name","2":"drop_table"}', 3), [1 => 'first_name']);
check('column number out of range dropped', csv_validate_mapping('{"0":"email","7":"first_name"}', 2), [0 => 'email']);
check('non-string values ignored', csv_validate_mapping('{"0":5,"1":["email"],"2":"email"}', 3), [2 => 'email']);
check('upper-case / spaces tolerated', csv_validate_mapping('{"0":" Email "}', 1), [0 => 'email']);
check('empty response', csv_validate_mapping('', 3), null);
check('whitespace only', csv_validate_mapping("  \n ", 3), null);
check('invalid JSON', csv_validate_mapping('not json at all', 3), null);
check('JSON but not an object', csv_validate_mapping('"hello"', 3), null);
check('empty object = valid, nothing mapped', csv_validate_mapping('{}', 3), []);

echo "masking (no personal data may be sent)\n";
check('id number', csv_mask_value('2020-00123'), '9999-99999');
check('name', csv_mask_value('John'), 'Aaaa');
check('email', csv_mask_value('john.doe@mail.com'), 'aaaa.aaa@aaaa.aaa');
check('long text is cut', mb_strlen(csv_mask_value(str_repeat('x', 100))), 20);

echo "suggestCsvMapping with a fake Gemini\n";
$headers = ['Stud. No.', 'Fname', 'Surname', 'E-mail Address', 'Course', 'Yr Grad', 'Employed?'];
$rows = [['2021-00101', 'Maria', 'Reyes', 'maria.reyes@example.com', 'BSIT', '2021', 'Yes']];
$seen = '';
$good = function ($p) use (&$seen) { $seen = $p; return '{"0":"student_number","1":"first_name","2":"last_name","3":"email","4":"course_code","5":"batch_year","6":"employment_status"}'; };
$r = suggestCsvMapping($headers, $rows, $good);
check('good answer used', $r['mapping'][6] ?? null, 'employment_status');
check('no notice when Gemini works', $r['notice'], '');
check('prompt has NO real name', str_contains($seen, 'Maria'), false);
check('prompt has NO real email', str_contains($seen, 'maria.reyes'), false);
check('prompt has NO real student number', str_contains($seen, '2021-00101'), false);
check('prompt has the headers', str_contains($seen, 'Stud. No.'), true);
check('prompt has masked shape', str_contains($seen, '9999-99999'), true);
$r = suggestCsvMapping($headers, $rows, fn($p) => false);
check('Gemini failed -> null + notice', [$r['mapping'], $r['notice'] !== ''], [null, true]);
$r = suggestCsvMapping($headers, $rows, fn($p) => '');
check('empty answer -> null + notice', [$r['mapping'], $r['notice'] !== ''], [null, true]);
$r = suggestCsvMapping($headers, $rows, fn($p) => 'blah');
check('garbage answer -> null + notice', [$r['mapping'], $r['notice'] !== ''], [null, true]);
$called = false;
$r = suggestCsvMapping(['maria@example.com', 'Maria'], $rows, function ($p) use (&$called) { $called = true; return '{}'; });
check('header row that looks like data is never sent', [$called, $r['mapping']], [false, null]);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
