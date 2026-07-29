<?php
/**
 * Instructor-defined custom Class Requirement components (e.g. "Behavior",
 * "House Rules Compliance") — a generalized version of participation_management.php's
 * pattern: per-meeting, individually graded, dates auto-generated from the class's
 * meeting schedule (class_meetings), no manual item creation and no grouping.
 *
 * Attendance and Participation themselves stay built-in/permanent (not rows here);
 * this module only covers instructor-added extras layered under "Class Requirements"
 * in Grading Settings.
 */

require_once __DIR__ . '/attendance_management.php';

function ensure_requirement_component_schema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS class_requirement_components (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            class_id INT UNSIGNED NOT NULL,
            slug VARCHAR(60) NOT NULL,
            label VARCHAR(150) NOT NULL,
            weight DECIMAL(5,2) NOT NULL DEFAULT 0,
            max_score DECIMAL(6,2) NOT NULL DEFAULT 100,
            position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_class_requirement_components (class_id, slug),
            CONSTRAINT fk_class_requirement_components_class_id FOREIGN KEY (class_id) REFERENCES classes (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS class_requirement_scores (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            component_id INT UNSIGNED NOT NULL,
            meeting_id INT UNSIGNED NOT NULL,
            student_id INT UNSIGNED NOT NULL,
            score DECIMAL(6,2) NOT NULL DEFAULT 0,
            remarks VARCHAR(255) DEFAULT NULL,
            saved_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_class_requirement_scores (component_id, meeting_id, student_id),
            KEY idx_class_requirement_scores_student_id (student_id),
            CONSTRAINT fk_class_requirement_scores_component_id FOREIGN KEY (component_id) REFERENCES class_requirement_components (id) ON DELETE CASCADE,
            CONSTRAINT fk_class_requirement_scores_meeting_id FOREIGN KEY (meeting_id) REFERENCES class_meetings (id) ON DELETE CASCADE,
            CONSTRAINT fk_class_requirement_scores_student_id FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

/** Lowercase, underscore-safe slug derived from a label, unique within the class. */
function requirement_component_slug(PDO $pdo, int $classId, string $label): string
{
    $base = strtolower(trim($label));
    $base = preg_replace('/[^a-z0-9]+/', '_', $base);
    $base = trim((string) $base, '_');
    if ($base === '') {
        $base = 'requirement';
    }
    $base = mb_substr($base, 0, 50);

    $slug = $base;
    $suffix = 2;
    $chk = $pdo->prepare('SELECT COUNT(*) FROM class_requirement_components WHERE class_id = :c AND slug = :s');
    while (true) {
        $chk->execute([':c' => $classId, ':s' => $slug]);
        if ((int) $chk->fetchColumn() === 0) {
            return $slug;
        }
        $slug = $base . '_' . $suffix;
        $suffix++;
    }
}

/** All custom requirement components for a class, ordered for display. */
function get_class_requirement_components(PDO $pdo, int $classId): array
{
    $stmt = $pdo->prepare(
        'SELECT * FROM class_requirement_components WHERE class_id = :c ORDER BY position ASC, id ASC'
    );
    $stmt->execute([':c' => $classId]);
    return $stmt->fetchAll();
}

/** One custom requirement component, ownership-checked against the class. */
function get_requirement_component(PDO $pdo, int $classId, int $componentId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT * FROM class_requirement_components WHERE id = :id AND class_id = :c LIMIT 1'
    );
    $stmt->execute([':id' => $componentId, ':c' => $classId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Looks up a custom requirement component by its slug within a class. */
function get_requirement_component_by_slug(PDO $pdo, int $classId, string $slug): ?array
{
    $stmt = $pdo->prepare(
        'SELECT * FROM class_requirement_components WHERE class_id = :c AND slug = :s LIMIT 1'
    );
    $stmt->execute([':c' => $classId, ':s' => $slug]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Creates a new custom requirement component at the end of the list. Returns the new id. */
function create_requirement_component(PDO $pdo, int $classId, string $label, float $weight, float $maxScore): int
{
    $slug = requirement_component_slug($pdo, $classId, $label);
    $posStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) FROM class_requirement_components WHERE class_id = :c');
    $posStmt->execute([':c' => $classId]);
    $position = (int) $posStmt->fetchColumn() + 1;

    $ins = $pdo->prepare(
        'INSERT INTO class_requirement_components (class_id, slug, label, weight, max_score, position)
         VALUES (:c, :slug, :label, :weight, :max, :pos)'
    );
    $ins->execute([
        ':c' => $classId,
        ':slug' => $slug,
        ':label' => mb_substr(trim($label), 0, 150),
        ':weight' => $weight,
        ':max' => $maxScore,
        ':pos' => $position,
    ]);

    return (int) $pdo->lastInsertId();
}

/** Number of scores recorded for a component (used for the delete-confirm warning). */
function requirement_component_score_count(PDO $pdo, int $componentId): int
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM class_requirement_scores WHERE component_id = :id');
    $stmt->execute([':id' => $componentId]);
    return (int) $stmt->fetchColumn();
}

/** Deletes a custom requirement component; its scores cascade via the FK. */
function delete_requirement_component(PDO $pdo, int $classId, int $componentId): bool
{
    $stmt = $pdo->prepare('DELETE FROM class_requirement_components WHERE id = :id AND class_id = :c');
    $stmt->execute([':id' => $componentId, ':c' => $classId]);
    return $stmt->rowCount() > 0;
}

/**
 * Roster for a meeting with each student's saved score for this component (if any)
 * and their attendance status for that meeting (mirrors get_students_with_participation).
 */
function get_students_with_requirement_score(PDO $pdo, int $classId, int $componentId, int $meetingId): array
{
    $stmt = $pdo->prepare(
        'SELECT
            s.id,
            s.student_no,
            CONCAT(s.first_name, " ", s.last_name) AS student_name,
            crs.score AS component_score,
            crs.remarks AS component_remarks,
            ar.status AS attendance_status
         FROM class_enrollments ce
         INNER JOIN students s ON s.id = ce.student_id
         LEFT JOIN class_requirement_scores crs ON crs.student_id = s.id AND crs.meeting_id = :meeting_id AND crs.component_id = :component_id
         LEFT JOIN attendance_records ar ON ar.student_id = s.id AND ar.meeting_id = :meeting_id2
         WHERE ce.class_id = :class_id AND ce.status = "active"
         ORDER BY s.last_name ASC, s.first_name ASC'
    );
    $stmt->execute([
        ':meeting_id' => $meetingId,
        ':component_id' => $componentId,
        ':meeting_id2' => $meetingId,
        ':class_id' => $classId,
    ]);

    return $stmt->fetchAll();
}

function save_requirement_scores(PDO $pdo, int $componentId, int $meetingId, array $scores, array $remarks, int $classId, float $maxScore): void
{
    $allowedStudentIds = active_student_ids_for_class($pdo, $classId);
    $allowedMap = array_fill_keys($allowedStudentIds, true);

    $upsert = $pdo->prepare(
        'INSERT INTO class_requirement_scores (component_id, meeting_id, student_id, score, remarks)
         VALUES (:component_id, :meeting_id, :student_id, :score, :remarks)
         ON DUPLICATE KEY UPDATE score = VALUES(score), remarks = VALUES(remarks), updated_at = CURRENT_TIMESTAMP'
    );
    $delete = $pdo->prepare(
        'DELETE FROM class_requirement_scores WHERE component_id = :component_id AND meeting_id = :meeting_id AND student_id = :student_id'
    );

    $studentIds = array_unique(array_map('intval', array_merge(array_keys($scores), array_keys($remarks))));

    foreach ($studentIds as $studentId) {
        if (!isset($allowedMap[$studentId])) {
            continue;
        }

        $rawScore = trim((string) ($scores[$studentId] ?? ''));
        $remark = trim((string) ($remarks[$studentId] ?? ''));

        if ($rawScore === '' && $remark === '') {
            $delete->execute([':component_id' => $componentId, ':meeting_id' => $meetingId, ':student_id' => $studentId]);
            continue;
        }

        $score = $rawScore === '' ? 0.0 : (float) $rawScore;
        $score = max(0.0, min($maxScore, $score));

        $upsert->execute([
            ':component_id' => $componentId,
            ':meeting_id' => $meetingId,
            ':student_id' => $studentId,
            ':score' => $score,
            ':remarks' => $remark !== '' ? $remark : null,
        ]);
    }
}

/** Returns [meeting_id => record_count] for one component. */
function get_requirement_component_counts(PDO $pdo, int $componentId, int $classId): array
{
    $stmt = $pdo->prepare(
        'SELECT crs.meeting_id, COUNT(*) AS c
         FROM class_requirement_scores crs
         INNER JOIN class_meetings cm ON cm.id = crs.meeting_id
         WHERE crs.component_id = :component_id AND cm.class_id = :class_id
         GROUP BY crs.meeting_id'
    );
    $stmt->execute([':component_id' => $componentId, ':class_id' => $classId]);

    $counts = [];
    foreach ($stmt->fetchAll() as $row) {
        $counts[(int) $row['meeting_id']] = (int) $row['c'];
    }

    return $counts;
}

function get_requirement_component_summary(PDO $pdo, int $classId, int $componentId): array
{
    $meetings = get_class_meetings($pdo, $classId);
    $countedMeetings = 0;
    foreach ($meetings as $meeting) {
        if ($meeting['status'] === 'regular') {
            $countedMeetings++;
        }
    }

    $stmt = $pdo->prepare(
        'SELECT
            COUNT(*) AS total_records,
            AVG(crs.score) AS avg_score,
            COUNT(DISTINCT crs.student_id) AS active_participants,
            COUNT(DISTINCT crs.meeting_id) AS sessions_recorded
         FROM class_requirement_scores crs
         INNER JOIN class_meetings cm ON cm.id = crs.meeting_id
         WHERE crs.component_id = :component_id AND cm.class_id = :class_id'
    );
    $stmt->execute([':component_id' => $componentId, ':class_id' => $classId]);
    $row = $stmt->fetch() ?: [];

    $enrolledStmt = $pdo->prepare('SELECT COUNT(*) FROM class_enrollments WHERE class_id = :class_id AND status = "active"');
    $enrolledStmt->execute([':class_id' => $classId]);
    $enrolled = (int) $enrolledStmt->fetchColumn();

    $activeParticipants = (int) ($row['active_participants'] ?? 0);

    return [
        'total_records' => (int) ($row['total_records'] ?? 0),
        'avg_score' => $row['avg_score'] !== null ? round((float) $row['avg_score'], 1) : 0.0,
        'active_participants' => $activeParticipants,
        'enrolled' => $enrolled,
        'coverage' => $enrolled > 0 ? (int) round(($activeParticipants / $enrolled) * 100) : 0,
        'sessions_recorded' => (int) ($row['sessions_recorded'] ?? 0),
        'counted_meetings' => $countedMeetings,
    ];
}

/** matrix[studentId][meetingId] = ['score' => float, 'remarks' => ?string] for one component. */
function get_class_requirement_matrix(PDO $pdo, int $classId, int $componentId): array
{
    $stmt = $pdo->prepare(
        'SELECT crs.student_id, crs.meeting_id, crs.score, crs.remarks
         FROM class_requirement_scores crs
         INNER JOIN class_meetings cm ON cm.id = crs.meeting_id
         WHERE crs.component_id = :component_id AND cm.class_id = :class_id'
    );
    $stmt->execute([':component_id' => $componentId, ':class_id' => $classId]);

    $matrix = [];
    foreach ($stmt->fetchAll() as $row) {
        $matrix[(int) $row['student_id']][(int) $row['meeting_id']] = [
            'score' => (float) $row['score'],
            'remarks' => $row['remarks'] !== null ? (string) $row['remarks'] : null,
        ];
    }

    return $matrix;
}
