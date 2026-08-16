<?php
/**
 * Printable / "Save as PDF" grade sheet for one class. Standalone page (does
 * NOT use render_dashboard_page()/dashboard_layout.php) so print styling
 * doesn't have to fight the app shell's sidebar/topbar — this is the only
 * report-style page in the app, matching CLAUDE.md's "no PDF library, no
 * Composer" constraint by relying on the browser's native print-to-PDF.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/admin_management.php';
require_once __DIR__ . '/../../includes/insights_management.php';

require_role('instructor');

$instructorId = current_instructor_id($pdo);
if ($instructorId === null) {
    redirect_to('pages/auth/logout.php');
}

ensure_class_management_schema($pdo);
ensure_insights_schema($pdo);
ensure_dean_settings_seed($pdo);

$classId = (int) ($_GET['class_id'] ?? 0);

if ($classId <= 0 || !instructor_class_exists($pdo, $instructorId, $classId)) {
    http_response_code(404);
    echo '<!doctype html><html><body><p>Class not found.</p></body></html>';
    exit;
}

$classStmt = $pdo->prepare(
    'SELECT c.id, c.class_name, c.section, c.subject_code, c.subject_name, c.school_year, c.term,
            c.status, c.finalized_at, c.dean_name, c.department, CONCAT(i.first_name, " ", i.last_name) AS instructor_name
     FROM classes c
     LEFT JOIN instructors i ON i.id = c.instructor_id
     WHERE c.id = :id
     LIMIT 1'
);
$classStmt->execute([':id' => $classId]);
$class = $classStmt->fetch();

if (!$class) {
    http_response_code(404);
    echo '<!doctype html><html><body><p>Class not found.</p></body></html>';
    exit;
}

$settings = get_admin_settings($pdo);
// Prefer this class's own dean/department (set at creation, required); fall back to the
// admin-level defaults only for classes created before those fields existed.
$deanName = (string) ($class['dean_name'] ?? '');
if ($deanName === '') {
    $deanName = (string) ($settings['general.dean_name']['value'] ?? '');
}
$department = (string) ($class['department'] ?? '');
if ($department === '') {
    $department = (string) ($settings['general.institution_name']['value'] ?? '');
}
$deanTitle = $department !== '' ? 'Dean, ' . $department : 'Dean';

$structure = get_class_grading_structure($pdo, $classId);
$metrics = get_all_student_metrics($pdo, $classId);
usort($metrics, static fn (array $a, array $b): int => strcasecmp((string) $a['student_name'], (string) $b['student_name']));

// Column order matches the sample layout: Requirements, Quizzes, Activities, Major Exam.
// Requirements/Major Exam are expandable groups (one sub-column per leaf, built-in or
// custom); Activities/Quizzes are always single flat columns. Built entirely from the
// class's own live grading structure, so a custom "Behavior" or "Prelim" component
// appears automatically with zero extra code.
$groups = [
    ['key' => 'requirements', 'label' => 'Requirements', 'columns' => $structure['requirements']['children']],
    ['key' => 'quizzes', 'label' => 'Quizzes', 'columns' => ['quizzes' => ['label' => $structure['quizzes']['label'], 'weight' => $structure['quizzes']['weight']]]],
    ['key' => 'activities', 'label' => 'Activities', 'columns' => ['activities' => ['label' => $structure['activities']['label'], 'weight' => $structure['activities']['weight']]]],
    ['key' => 'major_exams', 'label' => 'Major Exam', 'columns' => $structure['major_exams']['children']],
];

$isFinalized = !empty($class['finalized_at']);
$className = trim((string) $class['class_name']);
$sectionLabel = trim((string) ($class['section'] ?? ''));
$subjectLine = trim(((string) ($class['subject_code'] ?? '') !== '' ? $class['subject_code'] . ' - ' : '') . (string) $class['subject_name']);
$headerTitle = $subjectLine . ($sectionLabel !== '' ? ' (' . $sectionLabel . ')' : '');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Grade Sheet - <?php echo e($headerTitle); ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
    :root { color-scheme: light; }
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Arial, sans-serif; color: #1a1a1a; margin: 0; padding: 1.5rem; background: #f2f2f2; }
    .sheet { max-width: 1200px; margin: 0 auto; background: #fff; padding: 1.5rem 2rem 2.5rem; box-shadow: 0 1px 6px rgba(0,0,0,0.15); }
    .toolbar { max-width: 1200px; margin: 0 auto 1rem; display: flex; justify-content: flex-end; gap: 0.5rem; }
    .toolbar button { font: inherit; padding: 0.5rem 1rem; border-radius: 6px; border: 1px solid #93c5fd; background: #172554; color: #fff; cursor: pointer; }
    .toolbar button:hover { background: #1e3a8a; }
    .preview-banner { max-width: 1200px; margin: 0 auto 0.75rem; padding: 0.6rem 1rem; border-radius: 6px; background: #fff3cd; border: 1px solid #ffe08a; color: #7a5a00; font-size: 0.9rem; text-align: center; }
    h1 { font-size: 1.05rem; text-align: center; margin: 0 0 0.15rem; text-transform: uppercase; letter-spacing: 0.03em; }
    .subhead { text-align: center; font-size: 0.85rem; color: #444; margin: 0 0 0.9rem; }
    table { width: 100%; border-collapse: collapse; font-size: 0.78rem; }
    th, td { border: 1px solid #333; padding: 0.3rem 0.4rem; text-align: center; }
    thead th { background: #eee; font-weight: 700; }
    td.name { text-align: left; white-space: nowrap; }
    .totalrow td { font-weight: 700; }
    .footer { display: flex; justify-content: space-between; margin-top: 2.5rem; gap: 2rem; }
    .signee { flex: 1; text-align: center; }
    .signee .line { border-top: 1px solid #333; margin-top: 2.5rem; padding-top: 0.25rem; font-weight: 700; }
    .signee .role { font-style: italic; font-size: 0.85rem; }
    .finalized-note { text-align: right; font-size: 0.75rem; color: #666; margin-top: 0.25rem; }
    @media print {
        body { background: #fff; padding: 0; }
        .toolbar, .preview-banner { display: none; }
        .sheet { box-shadow: none; padding: 0; max-width: none; }
    }
</style>
</head>
<body>
    <div class="toolbar">
        <button type="button" onclick="window.print()">Print / Save as PDF</button>
    </div>

    <?php if (!$isFinalized): ?>
        <div class="preview-banner">Preview only — this class has not been finalized yet. Values may still change.</div>
    <?php endif; ?>

    <div class="sheet">
        <?php if ($department !== ''): ?><h1><?php echo e($department); ?></h1><?php endif; ?>
        <h1><?php echo e($headerTitle); ?></h1>
        <p class="subhead">
            <?php
            $subheadParts = array_filter([(string) $class['school_year'], (string) $class['term']], static fn (string $part): bool => $part !== '');
            echo implode(' &middot; ', array_map('e', $subheadParts));
            ?>
        </p>
        <p class="subhead">Passing: <?php echo e(format_score((float) $structure['passing_grade'])); ?>% | Grade base: <?php echo e(format_score((float) $structure['grade_base'])); ?>%</p>

        <table>
            <thead>
                <tr>
                    <th rowspan="2">No.</th>
                    <th rowspan="2">Student Name</th>
                    <?php foreach ($groups as $group): ?>
                        <th colspan="<?php echo (int) count($group['columns']); ?>"><?php echo e($group['label']); ?></th>
                    <?php endforeach; ?>
                    <th rowspan="2">Total</th>
                    <th rowspan="2">Grade</th>
                    <th rowspan="2">Verbal Rating</th>
                </tr>
                <tr>
                    <?php foreach ($groups as $group): ?>
                        <?php foreach ($group['columns'] as $col): ?>
                            <th><?php echo e($col['label']); ?><br><?php echo e(format_score($col['weight'])); ?>%</th>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($metrics)): ?>
                    <tr><td colspan="<?php echo 5 + array_sum(array_map(static fn ($g) => count($g['columns']), $groups)); ?>">No enrolled students.</td></tr>
                <?php endif; ?>
                <?php foreach ($metrics as $index => $bundle): ?>
                    <?php $total = $bundle['current_grade']; ?>
                    <tr>
                        <td><?php echo (int) ($index + 1); ?></td>
                        <td class="name"><?php echo e((string) $bundle['student_name']); ?></td>
                        <?php foreach ($groups as $group): ?>
                            <?php foreach ($group['columns'] as $key => $col): ?>
                                <?php
                                $pct = $bundle['components'][$key]['pct'] ?? null;
                                $points = $pct !== null ? round($pct / 100 * (float) $col['weight'], 2) : null;
                                ?>
                                <td><?php echo $points !== null ? e(format_score($points)) : '&mdash;'; ?></td>
                            <?php endforeach; ?>
                        <?php endforeach; ?>
                        <td><?php echo $total !== null ? e(format_score($total)) : '&mdash;'; ?></td>
                        <td><?php echo $total !== null ? e(number_format((float) percent_to_gpa($total), 2)) : '&mdash;'; ?></td>
                        <td><?php echo $total !== null ? e(percent_to_verbal_rating($total)) : '&mdash;'; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="footer">
            <div class="signee">
                <div class="line"><?php echo e((string) $class['instructor_name'] ?: 'Instructor'); ?></div>
                <div class="role">Instructor</div>
            </div>
            <div class="signee">
                <div class="line"><?php echo e($deanName !== '' ? $deanName : '____________________'); ?></div>
                <div class="role"><?php echo e($deanTitle); ?></div>
            </div>
        </div>

        <?php if ($isFinalized): ?>
            <p class="finalized-note">Finalized <?php echo e(date('M j, Y g:i A', strtotime((string) $class['finalized_at']))); ?></p>
        <?php endif; ?>
    </div>
</body>
</html>
