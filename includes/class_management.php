<?php
/**
 * Shared class management helpers for instructor pages.
 */

/**
 * classes.finalized_at — set once an instructor locks a class's grades and
 * generates its official grade sheet. NULL = editable (subject to the normal
 * 'active'-status gate); non-NULL = locked, regardless of status.
 *
 * classes.dean_name/department — the signatory who signs off on this specific
 * class's finalized grade sheet ("CHECKED BY") and the department/college name
 * printed at the top of the sheet (e.g. "College of Information Technology").
 * Captured per class (not a single app-wide setting) since different classes
 * can belong to different departments/deans; both required on class creation.
 */
function ensure_class_management_schema(PDO $pdo): void
{
    $pdo->exec('ALTER TABLE classes ADD COLUMN IF NOT EXISTS finalized_at TIMESTAMP NULL DEFAULT NULL AFTER status');
    $pdo->exec('ALTER TABLE classes ADD COLUMN IF NOT EXISTS dean_name VARCHAR(150) NULL DEFAULT NULL AFTER finalized_at');

    // `department` replaces the earlier `dean_title` column (renamed, not dropped, so any
    // value an instructor already entered is preserved) — it's no longer just a title
    // suffix, it's the department/college name printed at the top of the grade sheet.
    $hasOldTitleColumn = (bool) $pdo->query("SHOW COLUMNS FROM classes LIKE 'dean_title'")->fetch();
    $hasDepartmentColumn = (bool) $pdo->query("SHOW COLUMNS FROM classes LIKE 'department'")->fetch();
    if ($hasOldTitleColumn && !$hasDepartmentColumn) {
        $pdo->exec('ALTER TABLE classes CHANGE COLUMN dean_title department VARCHAR(150) NULL DEFAULT NULL');
    } elseif (!$hasDepartmentColumn) {
        $pdo->exec('ALTER TABLE classes ADD COLUMN IF NOT EXISTS department VARCHAR(150) NULL DEFAULT NULL AFTER dean_name');
    }
}

function class_form_defaults(): array
{
    return [
        'class_name' => '',
        'section' => '',
        'subject_name' => '',
        'subject_code' => '',
        'schedule' => '',
        'school_year' => '',
        'term' => '',
        'description' => '',
        'dean_name' => '',
        'department' => '',
    ];
}

function class_form_data_from_array(array $source): array
{
    $data = class_form_defaults();

    foreach ($data as $key => $value) {
        $data[$key] = trim((string) ($source[$key] ?? ''));
    }

    return $data;
}

function validate_class_form_data(array $formData): array
{
    $errors = [];

    if ($formData['class_name'] === '') {
        $errors[] = 'Class name is required.';
    } elseif (text_length($formData['class_name']) > 150) {
        $errors[] = 'Class name must not exceed 150 characters.';
    }

    if ($formData['subject_name'] === '') {
        $errors[] = 'Subject name is required.';
    } elseif (text_length($formData['subject_name']) > 150) {
        $errors[] = 'Subject name must not exceed 150 characters.';
    }

    if ($formData['section'] !== '' && text_length($formData['section']) > 100) {
        $errors[] = 'Section must not exceed 100 characters.';
    }

    if ($formData['subject_code'] !== '' && text_length($formData['subject_code']) > 50) {
        $errors[] = 'Subject code must not exceed 50 characters.';
    }

    if ($formData['schedule'] !== '' && text_length($formData['schedule']) > 150) {
        $errors[] = 'Schedule must not exceed 150 characters.';
    }

    if ($formData['school_year'] !== '' && text_length($formData['school_year']) > 20) {
        $errors[] = 'School year must not exceed 20 characters.';
    }

    if ($formData['term'] !== '' && text_length($formData['term']) > 50) {
        $errors[] = 'Term must not exceed 50 characters.';
    }

    if ($formData['description'] !== '' && text_length($formData['description']) > 1000) {
        $errors[] = 'Description must not exceed 1000 characters.';
    }

    if ($formData['dean_name'] === '') {
        $errors[] = 'Department dean/supervisor name is required.';
    } elseif (text_length($formData['dean_name']) > 150) {
        $errors[] = 'Department dean/supervisor name must not exceed 150 characters.';
    }

    if ($formData['department'] === '') {
        $errors[] = 'Department is required.';
    } elseif (text_length($formData['department']) > 150) {
        $errors[] = 'Department must not exceed 150 characters.';
    }

    return $errors;
}

function instructor_class_exists(PDO $pdo, int $instructorId, int $classId, ?string $status = null): bool
{
    $sql = 'SELECT COUNT(*)
            FROM classes
            WHERE id = :class_id AND instructor_id = :instructor_id';
    $params = [
        ':class_id' => $classId,
        ':instructor_id' => $instructorId,
    ];

    if ($status !== null) {
        $sql .= ' AND status = :status';
        $params[':status'] = $status;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    return (int) $stmt->fetchColumn() > 0;
}

function class_is_finalized(PDO $pdo, int $instructorId, int $classId): bool
{
    $stmt = $pdo->prepare(
        'SELECT finalized_at FROM classes WHERE id = :class_id AND instructor_id = :instructor_id LIMIT 1'
    );
    $stmt->execute([':class_id' => $classId, ':instructor_id' => $instructorId]);
    $value = $stmt->fetchColumn();

    return $value !== false && $value !== null;
}

/**
 * The single gate every content-mutating class_action should check: same as
 * instructor_class_exists(..., 'active') (archived/draft classes stay blocked
 * exactly as before) plus a new condition — a finalized class is locked no
 * matter its status.
 */
function instructor_class_editable(PDO $pdo, int $instructorId, int $classId): bool
{
    return instructor_class_exists($pdo, $instructorId, $classId, 'active')
        && !class_is_finalized($pdo, $instructorId, $classId);
}

function finalize_instructor_class(PDO $pdo, int $instructorId, int $classId): bool
{
    $stmt = $pdo->prepare(
        'UPDATE classes
         SET finalized_at = NOW()
         WHERE id = :class_id AND instructor_id = :instructor_id AND finalized_at IS NULL'
    );
    $stmt->execute([':class_id' => $classId, ':instructor_id' => $instructorId]);

    return $stmt->rowCount() > 0;
}

function unfinalize_instructor_class(PDO $pdo, int $instructorId, int $classId): bool
{
    $stmt = $pdo->prepare(
        'UPDATE classes
         SET finalized_at = NULL
         WHERE id = :class_id AND instructor_id = :instructor_id AND finalized_at IS NOT NULL'
    );
    $stmt->execute([':class_id' => $classId, ':instructor_id' => $instructorId]);

    return $stmt->rowCount() > 0;
}

function update_instructor_class_status(PDO $pdo, int $instructorId, int $classId, string $status): bool
{
    $stmt = $pdo->prepare(
        'UPDATE classes
         SET status = :status
         WHERE id = :class_id AND instructor_id = :instructor_id'
    );
    $stmt->execute([
        ':status' => $status,
        ':class_id' => $classId,
        ':instructor_id' => $instructorId,
    ]);

    return $stmt->rowCount() > 0;
}

/**
 * Every class an instructor owns, any status, oldest first. Used where a
 * feature is intentionally scoped to the whole instructor rather than one
 * class (currently: Grading Settings, which applies its weights and custom
 * categories to all of an instructor's classes at once).
 */
function get_all_instructor_classes(PDO $pdo, int $instructorId): array
{
    $stmt = $pdo->prepare(
        'SELECT id, class_name, section, status, finalized_at
         FROM classes
         WHERE instructor_id = :instructor_id
         ORDER BY created_at ASC'
    );
    $stmt->execute([':instructor_id' => $instructorId]);

    return $stmt->fetchAll();
}

/** Hard delete. Rejects a finalized class — un-finalize first if it truly needs to go. */
function delete_instructor_class(PDO $pdo, int $instructorId, int $classId): bool
{
    $stmt = $pdo->prepare(
        'DELETE FROM classes
         WHERE id = :class_id AND instructor_id = :instructor_id AND finalized_at IS NULL'
    );
    $stmt->execute([
        ':class_id' => $classId,
        ':instructor_id' => $instructorId,
    ]);

    return $stmt->rowCount() > 0;
}
