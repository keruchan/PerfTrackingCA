<?php
/**
 * Assessment configuration helpers.
 *
 * A class optionally configures total item counts for activities, quizzes,
 * midterm exams, and final exams. Once a total is set, numbered items are
 * generated as class_assessment_items rows that instructors can rename, edit,
 * and grade later. Recorded scores protect items from automatic removal when
 * totals are reduced.
 */

function assessment_types(): array
{
    return [
        'activity' => [
            'label' => 'Activity',
            'plural' => 'Activities',
            'view' => 'activities',
            'icon' => 'bi-journal-check',
            'default_max' => 100,
        ],
        'quiz' => [
            'label' => 'Quiz',
            'plural' => 'Quizzes',
            'view' => 'quizzes',
            'icon' => 'bi-patch-question',
            'default_max' => 10,
        ],
        'midterm' => [
            'label' => 'Midterm Exam',
            'plural' => 'Midterm Exams',
            'view' => 'midterm',
            'icon' => 'bi-clipboard-data',
            'default_max' => 100,
        ],
        'finals' => [
            'label' => 'Final Exam',
            'plural' => 'Final Exams',
            'view' => 'finals',
            'icon' => 'bi-clipboard2-check',
            'default_max' => 100,
        ],
    ];
}

function assessment_setting_columns(): array
{
    return [
        'activity' => 'total_activities',
        'quiz' => 'total_quizzes',
        'midterm' => 'total_midterms',
        'finals' => 'total_finals',
    ];
}

function assessment_default_max(string $type): int
{
    return (int) (assessment_types()[$type]['default_max'] ?? 100);
}

/**
 * Group mode is available for Activities and the whole "Major Exams" family
 * (built-in Midterm/Finals plus any instructor-added custom major exam category,
 * since customs are peers of Midterm/Finals sharing the same grading engine).
 */
function assessment_supports_group_mode(string $type, ?PDO $pdo = null, int $classId = 0): bool
{
    if (in_array($type, ['activity', 'midterm', 'finals'], true)) {
        return true;
    }
    if ($pdo === null || $classId <= 0) {
        return false;
    }
    return get_major_exam_category_by_slug($pdo, $classId, $type) !== null;
}

function assessment_item_is_group(array $item): bool
{
    return assessment_supports_group_mode((string) ($item['type'] ?? ''))
        && (string) ($item['activity_mode'] ?? 'individual') === 'group';
}

/**
 * Formats a numeric score without trailing zeros (90.00 -> "90", 8.50 -> "8.5").
 * number_format guarantees a decimal point so trimming is always safe, even for
 * integer-valued floats where a naive rtrim would eat a significant zero.
 */
function format_score($value): string
{
    return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
}

/**
 * An item can be graded only once its required setup is complete: a title, a
 * scheduled date, a positive maximum score, and -- for group-capable assessment
 * items set to Group -- a grouping actually assigned. The mode itself is always
 * set on the row, defaulting to "individual".
 */
function is_assessment_item_gradeable(array $item): bool
{
    return trim((string) ($item['title'] ?? '')) !== ''
        && !empty($item['scheduled_date'])
        && (float) ($item['max_score'] ?? 0) > 0
        && (!assessment_item_is_group($item) || !empty($item['grouping_id']));
}

function ensure_assessment_schema(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS class_assessment_settings (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            class_id INT UNSIGNED NOT NULL,
            total_activities SMALLINT UNSIGNED DEFAULT NULL,
            total_quizzes SMALLINT UNSIGNED DEFAULT NULL,
            total_midterms SMALLINT UNSIGNED DEFAULT NULL,
            total_finals SMALLINT UNSIGNED DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_class_assessment_settings_class_id (class_id),
            CONSTRAINT fk_class_assessment_settings_class_id FOREIGN KEY (class_id) REFERENCES classes (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS class_assessment_items (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            class_id INT UNSIGNED NOT NULL,
            type ENUM("activity","quiz","midterm","finals") NOT NULL,
            position SMALLINT UNSIGNED NOT NULL,
            title VARCHAR(150) NOT NULL,
            max_score DECIMAL(6,2) NOT NULL DEFAULT 100,
            scheduled_date DATE DEFAULT NULL,
            activity_mode ENUM("individual","group") NOT NULL DEFAULT "individual",
            grouping_id INT UNSIGNED DEFAULT NULL,
            description VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_class_assessment_items_position (class_id, type, position),
            KEY idx_class_assessment_items_class_type (class_id, type),
            CONSTRAINT fk_class_assessment_items_class_id FOREIGN KEY (class_id) REFERENCES classes (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Migrations for databases created before these columns existed (MariaDB supports IF NOT EXISTS).
    $pdo->exec('ALTER TABLE class_assessment_settings ADD COLUMN IF NOT EXISTS total_midterms SMALLINT UNSIGNED DEFAULT NULL AFTER total_quizzes');
    $pdo->exec('ALTER TABLE class_assessment_settings ADD COLUMN IF NOT EXISTS total_finals SMALLINT UNSIGNED DEFAULT NULL AFTER total_midterms');
    $typeColumn = $pdo->query("SHOW COLUMNS FROM class_assessment_items LIKE 'type'")->fetch();
    $typeSqlType = strtolower((string) ($typeColumn['Type'] ?? ''));
    if ($typeColumn && strpos($typeSqlType, 'enum') !== false && strpos($typeSqlType, "'midterm'") === false) {
        $pdo->exec('ALTER TABLE class_assessment_items MODIFY COLUMN type ENUM("activity","quiz","midterm","finals") NOT NULL');
        $typeSqlType = 'enum';
    }
    // Instructor-defined custom major exam categories (e.g. "Prelim") need arbitrary
    // type strings, incompatible with a fixed ENUM — widen to VARCHAR once, idempotent.
    if ($typeColumn && strpos($typeSqlType, 'enum') !== false) {
        $pdo->exec('ALTER TABLE class_assessment_items MODIFY COLUMN type VARCHAR(40) NOT NULL');
    }
    $pdo->exec('ALTER TABLE class_assessment_items ADD COLUMN IF NOT EXISTS scheduled_date DATE DEFAULT NULL AFTER max_score');
    $pdo->exec('ALTER TABLE class_assessment_items ADD COLUMN IF NOT EXISTS activity_mode ENUM("individual","group") NOT NULL DEFAULT "individual" AFTER scheduled_date');
    $pdo->exec('ALTER TABLE class_assessment_items ADD COLUMN IF NOT EXISTS grouping_id INT UNSIGNED DEFAULT NULL AFTER activity_mode');
    $pdo->exec('ALTER TABLE class_assessment_items ADD COLUMN IF NOT EXISTS category_id INT UNSIGNED DEFAULT NULL AFTER grouping_id');

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS class_assessment_scores (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            item_id INT UNSIGNED NOT NULL,
            student_id INT UNSIGNED NOT NULL,
            score DECIMAL(6,2) NOT NULL DEFAULT 0,
            saved_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_class_assessment_scores_item_student (item_id, student_id),
            KEY idx_class_assessment_scores_student_id (student_id),
            CONSTRAINT fk_class_assessment_scores_item_id FOREIGN KEY (item_id) REFERENCES class_assessment_items (id) ON DELETE CASCADE,
            CONSTRAINT fk_class_assessment_scores_student_id FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Catalog of instructor-added custom Major Exam categories (e.g. "Prelim") — a
    // peer of the built-in Midterm/Finals, sharing the same items/scores engine.
    // `slug` is the literal value stored in class_assessment_items.type.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS class_major_exam_categories (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            class_id INT UNSIGNED NOT NULL,
            slug VARCHAR(40) NOT NULL,
            label VARCHAR(150) NOT NULL,
            weight DECIMAL(5,2) NOT NULL DEFAULT 0,
            position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_class_major_exam_categories (class_id, slug),
            CONSTRAINT fk_class_major_exam_categories_class_id FOREIGN KEY (class_id) REFERENCES classes (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Now that class_major_exam_categories exists, class_assessment_items.category_id
    // can reference it — deleting a custom category cascades its items (and, via the
    // item FK above, its scores) automatically, matching the existing delete-item UX.
    $catFk = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'class_assessment_items'
           AND CONSTRAINT_NAME = 'fk_class_assessment_items_category_id'"
    )->fetchColumn();
    if ((int) $catFk === 0) {
        $pdo->exec(
            'ALTER TABLE class_assessment_items
             ADD CONSTRAINT fk_class_assessment_items_category_id
             FOREIGN KEY (category_id) REFERENCES class_major_exam_categories (id) ON DELETE CASCADE'
        );
    }

    // Generalized "total item count" store for custom types only — built-in
    // activity/quiz/midterm/finals keep using the fixed columns above.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS class_assessment_type_totals (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            class_id INT UNSIGNED NOT NULL,
            type VARCHAR(40) NOT NULL,
            total_items SMALLINT UNSIGNED DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_class_assessment_type_totals (class_id, type),
            CONSTRAINT fk_class_assessment_type_totals_class_id FOREIGN KEY (class_id) REFERENCES classes (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

/* ------------------------------------------------------------------ *
 * Custom Major Exam categories (instructor-added peers of Midterm/Finals)
 * ------------------------------------------------------------------ */

/** Lowercase, safe slug derived from a label, unique within the class; also stored as class_assessment_items.type. */
function major_exam_category_slug(PDO $pdo, int $classId, string $label): string
{
    $base = strtolower(trim($label));
    $base = preg_replace('/[^a-z0-9]+/', '_', $base);
    $base = trim((string) $base, '_');
    if ($base === '' || isset(assessment_types()[$base])) {
        $base = 'exam_' . ($base !== '' ? $base : 'category');
    }
    $base = mb_substr($base, 0, 34); // leave room for a numeric suffix within VARCHAR(40)

    $slug = $base;
    $suffix = 2;
    $chk = $pdo->prepare('SELECT COUNT(*) FROM class_major_exam_categories WHERE class_id = :c AND slug = :s');
    while (true) {
        $chk->execute([':c' => $classId, ':s' => $slug]);
        if ((int) $chk->fetchColumn() === 0) {
            return $slug;
        }
        $slug = $base . '_' . $suffix;
        $suffix++;
    }
}

/** All custom major exam categories for a class, ordered for display. */
function get_class_major_exam_categories(PDO $pdo, int $classId): array
{
    $stmt = $pdo->prepare('SELECT * FROM class_major_exam_categories WHERE class_id = :c ORDER BY position ASC, id ASC');
    $stmt->execute([':c' => $classId]);
    return $stmt->fetchAll();
}

/** One custom major exam category, ownership-checked against the class. */
function get_major_exam_category(PDO $pdo, int $classId, int $categoryId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM class_major_exam_categories WHERE id = :id AND class_id = :c LIMIT 1');
    $stmt->execute([':id' => $categoryId, ':c' => $classId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Looks up a custom major exam category by its slug (= class_assessment_items.type value). */
function get_major_exam_category_by_slug(PDO $pdo, int $classId, string $slug): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM class_major_exam_categories WHERE class_id = :c AND slug = :s LIMIT 1');
    $stmt->execute([':c' => $classId, ':s' => $slug]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Creates a new custom major exam category at the end of the list. Returns the new id. */
function create_major_exam_category(PDO $pdo, int $classId, string $label, float $weight): int
{
    $slug = major_exam_category_slug($pdo, $classId, $label);
    $posStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) FROM class_major_exam_categories WHERE class_id = :c');
    $posStmt->execute([':c' => $classId]);
    $position = (int) $posStmt->fetchColumn() + 1;

    $ins = $pdo->prepare(
        'INSERT INTO class_major_exam_categories (class_id, slug, label, weight, position)
         VALUES (:c, :slug, :label, :weight, :pos)'
    );
    $ins->execute([
        ':c' => $classId,
        ':slug' => $slug,
        ':label' => mb_substr(trim($label), 0, 150),
        ':weight' => $weight,
        ':pos' => $position,
    ]);

    return (int) $pdo->lastInsertId();
}

/** Number of scores recorded across a custom category's items (for the delete-confirm warning). */
function major_exam_category_score_count(PDO $pdo, int $categoryId): int
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM class_assessment_scores cas
         INNER JOIN class_assessment_items cai ON cai.id = cas.item_id
         WHERE cai.category_id = :id'
    );
    $stmt->execute([':id' => $categoryId]);
    return (int) $stmt->fetchColumn();
}

/** Deletes a custom major exam category; its items/scores cascade via FKs. */
function delete_major_exam_category(PDO $pdo, int $classId, int $categoryId): bool
{
    $stmt = $pdo->prepare('DELETE FROM class_major_exam_categories WHERE id = :id AND class_id = :c');
    $stmt->execute([':id' => $categoryId, ':c' => $classId]);
    return $stmt->rowCount() > 0;
}

/**
 * Resolves display metadata for any assessment type, built-in or custom, in the
 * same shape as assessment_types()'s entries — the single place render code should
 * look up label/plural/view/icon/default_max instead of indexing assessment_types()
 * directly (which only knows the 4 built-ins).
 */
function resolve_assessment_type_meta(PDO $pdo, int $classId, string $type): array
{
    $builtIn = assessment_types();
    if (isset($builtIn[$type])) {
        return $builtIn[$type] + ['is_custom' => false, 'category_id' => 0];
    }

    $category = get_major_exam_category_by_slug($pdo, $classId, $type);
    $label = $category ? (string) $category['label'] : ucfirst(str_replace('_', ' ', $type));

    return [
        'label' => $label,
        'plural' => $label,
        'view' => 'major-exam',
        'icon' => 'bi-mortarboard',
        'default_max' => 100,
        'is_custom' => true,
        'category_id' => $category ? (int) $category['id'] : 0,
    ];
}

/**
 * Configured item totals per type, keyed by type string. Built-in types read the
 * fixed `class_assessment_settings` columns; any other key present (custom major
 * exam categories) is overlaid from the generic `class_assessment_type_totals` table.
 */
function get_assessment_settings(PDO $pdo, int $classId): array
{
    $columns = assessment_setting_columns();
    $stmt = $pdo->prepare(
        'SELECT ' . implode(', ', array_values($columns)) . '
         FROM class_assessment_settings
         WHERE class_id = :class_id
         LIMIT 1'
    );
    $stmt->execute([':class_id' => $classId]);
    $row = $stmt->fetch();

    $settings = [];
    foreach ($columns as $type => $column) {
        $settings[$type] = ($row && $row[$column] !== null) ? (int) $row[$column] : null;
    }

    $customStmt = $pdo->prepare('SELECT type, total_items FROM class_assessment_type_totals WHERE class_id = :c');
    $customStmt->execute([':c' => $classId]);
    foreach ($customStmt->fetchAll() as $customRow) {
        $settings[(string) $customRow['type']] = $customRow['total_items'] !== null ? (int) $customRow['total_items'] : null;
    }

    return $settings;
}

function save_assessment_total(PDO $pdo, int $classId, string $type, int $total): void
{
    $columns = assessment_setting_columns();

    if (isset($columns[$type])) {
        $column = $columns[$type];
        $stmt = $pdo->prepare(
            'INSERT INTO class_assessment_settings (class_id, ' . $column . ')
             VALUES (:class_id, :total)
             ON DUPLICATE KEY UPDATE ' . $column . ' = VALUES(' . $column . ')'
        );
        $stmt->execute([
            ':class_id' => $classId,
            ':total' => $total,
        ]);
        return;
    }

    // Custom major exam category -> the generic per-class-per-type totals table.
    $stmt = $pdo->prepare(
        'INSERT INTO class_assessment_type_totals (class_id, type, total_items)
         VALUES (:class_id, :type, :total)
         ON DUPLICATE KEY UPDATE total_items = VALUES(total_items)'
    );
    $stmt->execute([':class_id' => $classId, ':type' => $type, ':total' => $total]);
}

/**
 * Parses an optional total from form input.
 * Returns [?int value, bool provided, ?string error].
 */
function assessment_total_from_input($raw): array
{
    $raw = trim((string) $raw);

    if ($raw === '') {
        return [null, false, null];
    }

    if (!ctype_digit($raw)) {
        return [null, true, 'must be a whole number.'];
    }

    $value = (int) $raw;

    if ($value < 1 || $value > 200) {
        return [null, true, 'must be between 1 and 200.'];
    }

    return [$value, true, null];
}

/**
 * Aligns generated items with the configured total.
 * Appends "Activity N"/"Quiz N" items when the total grows; when it shrinks,
 * removes only trailing items that have no recorded scores so graded work is
 * never deleted automatically. Returns a summary of what happened.
 */
function sync_assessment_items(PDO $pdo, int $classId, string $type, int $total): array
{
    $meta = resolve_assessment_type_meta($pdo, $classId, $type);
    $label = $meta['label'];
    $categoryId = $meta['is_custom'] && $meta['category_id'] > 0 ? $meta['category_id'] : null;

    $itemsStmt = $pdo->prepare(
        'SELECT cai.id, cai.position,
            (SELECT COUNT(*) FROM class_assessment_scores cas WHERE cas.item_id = cai.id) AS score_count
         FROM class_assessment_items cai
         WHERE cai.class_id = :class_id AND cai.type = :type
         ORDER BY cai.position ASC'
    );
    $itemsStmt->execute([':class_id' => $classId, ':type' => $type]);
    $items = $itemsStmt->fetchAll();

    $added = 0;
    $removed = 0;
    $keptGraded = 0;

    if (count($items) < $total) {
        $insertStmt = $pdo->prepare(
            'INSERT INTO class_assessment_items (class_id, type, category_id, position, title, max_score)
             VALUES (:class_id, :type, :category_id, :position, :title, :max_score)'
        );
        $maxPosition = !empty($items) ? (int) end($items)['position'] : 0;
        $defaultMax = (int) $meta['default_max'];

        for ($position = $maxPosition + 1; count($items) + $added < $total; $position++) {
            $insertStmt->execute([
                ':class_id' => $classId,
                ':type' => $type,
                ':category_id' => $categoryId,
                ':position' => $position,
                ':title' => $label . ' ' . $position,
                ':max_score' => $defaultMax,
            ]);
            $added++;
        }
    } elseif (count($items) > $total) {
        $deleteStmt = $pdo->prepare('DELETE FROM class_assessment_items WHERE id = :id');

        for ($i = count($items) - 1; $i >= $total; $i--) {
            if ((int) $items[$i]['score_count'] > 0) {
                $keptGraded++;
                continue;
            }

            $deleteStmt->execute([':id' => (int) $items[$i]['id']]);
            $removed++;
        }
    }

    return ['added' => $added, 'removed' => $removed, 'kept_graded' => $keptGraded];
}

/**
 * Appends a new item after the last position with default title/max score, and
 * keeps the configured total in sync. Returns the new item id.
 */
function add_assessment_item(PDO $pdo, int $classId, string $type): int
{
    $meta = resolve_assessment_type_meta($pdo, $classId, $type);
    $categoryId = $meta['is_custom'] && $meta['category_id'] > 0 ? $meta['category_id'] : null;

    $posStmt = $pdo->prepare('SELECT COALESCE(MAX(position), 0) FROM class_assessment_items WHERE class_id = :c AND type = :t');
    $posStmt->execute([':c' => $classId, ':t' => $type]);
    $position = (int) $posStmt->fetchColumn() + 1;

    $ins = $pdo->prepare(
        'INSERT INTO class_assessment_items (class_id, type, category_id, position, title, max_score)
         VALUES (:c, :t, :cat, :p, :title, :max)'
    );
    $ins->execute([
        ':c' => $classId,
        ':t' => $type,
        ':cat' => $categoryId,
        ':p' => $position,
        ':title' => $meta['label'] . ' ' . $position,
        ':max' => (int) $meta['default_max'],
    ]);
    $newId = (int) $pdo->lastInsertId();

    $count = (int) $pdo->query('SELECT COUNT(*) FROM class_assessment_items WHERE class_id = ' . (int) $classId . ' AND type = ' . $pdo->quote($type))->fetchColumn();
    save_assessment_total($pdo, $classId, $type, $count);

    return $newId;
}

function delete_assessment_item(PDO $pdo, int $itemId): void
{
    // Scores cascade via the class_assessment_scores foreign key.
    $pdo->prepare('DELETE FROM class_assessment_items WHERE id = :id')->execute([':id' => $itemId]);
}

/**
 * Compacts item positions to a contiguous 1..N and renumbers only items that
 * still carry the auto-generated default label ("Activity 3" -> "Activity 2"),
 * leaving instructor-renamed items untouched. Positions and titles change only;
 * item ids (and therefore recorded scores) are preserved. Keeps the configured
 * total in sync with the actual item count.
 */
function resequence_assessment_items(PDO $pdo, int $classId, string $type): void
{
    $items = get_assessment_items($pdo, $classId, $type); // ordered by position
    $label = resolve_assessment_type_meta($pdo, $classId, $type)['label'];
    $upd = $pdo->prepare('UPDATE class_assessment_items SET position = :p, title = :title WHERE id = :id');

    $newPos = 1;
    foreach ($items as $item) {
        $oldPos = (int) $item['position'];
        $title = (string) $item['title'];

        // Only rewrite the label if it's still the default one for the old position.
        if ($title === $label . ' ' . $oldPos) {
            $title = $label . ' ' . $newPos;
        }

        $upd->execute([':p' => $newPos, ':title' => $title, ':id' => (int) $item['id']]);
        $newPos++;
    }

    save_assessment_total($pdo, $classId, $type, count($items));
}

function get_assessment_items(PDO $pdo, int $classId, string $type): array
{
    $stmt = $pdo->prepare(
        'SELECT cai.*,
            (SELECT COUNT(*) FROM class_assessment_scores cas WHERE cas.item_id = cai.id) AS score_count
         FROM class_assessment_items cai
         WHERE cai.class_id = :class_id AND cai.type = :type
         ORDER BY cai.position ASC, cai.id ASC'
    );
    $stmt->execute([':class_id' => $classId, ':type' => $type]);

    return $stmt->fetchAll();
}

function assessment_item_belongs_to_instructor(PDO $pdo, int $itemId, int $instructorId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT cai.*
         FROM class_assessment_items cai
         INNER JOIN classes c ON c.id = cai.class_id
         WHERE cai.id = :item_id AND c.instructor_id = :instructor_id
         LIMIT 1'
    );
    $stmt->execute([
        ':item_id' => $itemId,
        ':instructor_id' => $instructorId,
    ]);
    $item = $stmt->fetch();

    return $item ?: null;
}

function save_assessment_item(PDO $pdo, int $itemId, array $data): void
{
    $stmt = $pdo->prepare(
        'UPDATE class_assessment_items
         SET title = :title,
             max_score = :max_score,
             scheduled_date = :scheduled_date,
             description = :description,
             activity_mode = :activity_mode,
             grouping_id = :grouping_id
         WHERE id = :item_id'
    );
    $stmt->execute([
        ':title' => (string) $data['title'],
        ':max_score' => (float) $data['max_score'],
        ':scheduled_date' => !empty($data['scheduled_date']) ? (string) $data['scheduled_date'] : null,
        ':description' => trim((string) ($data['description'] ?? '')) !== '' ? (string) $data['description'] : null,
        ':activity_mode' => ($data['activity_mode'] ?? 'individual') === 'group' ? 'group' : 'individual',
        ':grouping_id' => !empty($data['grouping_id']) ? (int) $data['grouping_id'] : null,
        ':item_id' => $itemId,
    ]);
}

function set_assessment_item_grouping(PDO $pdo, int $itemId, ?int $groupingId): void
{
    $stmt = $pdo->prepare('UPDATE class_assessment_items SET grouping_id = :grouping_id WHERE id = :item_id');
    $stmt->execute([
        ':grouping_id' => $groupingId && $groupingId > 0 ? $groupingId : null,
        ':item_id' => $itemId,
    ]);
}

function get_assessment_item(PDO $pdo, int $classId, int $itemId, string $type): ?array
{
    $stmt = $pdo->prepare(
        'SELECT cai.*,
            (SELECT COUNT(*) FROM class_assessment_scores cas WHERE cas.item_id = cai.id) AS score_count
         FROM class_assessment_items cai
         WHERE cai.id = :item_id AND cai.class_id = :class_id AND cai.type = :type
         LIMIT 1'
    );
    $stmt->execute([':item_id' => $itemId, ':class_id' => $classId, ':type' => $type]);
    $item = $stmt->fetch();

    return $item ?: null;
}

/**
 * Roster for grading an item: each active student with their saved score (or null).
 */
function get_students_with_scores(PDO $pdo, int $classId, int $itemId): array
{
    $stmt = $pdo->prepare(
        'SELECT s.id, s.student_no,
            CONCAT(s.first_name, " ", s.last_name) AS student_name,
            cas.score AS item_score
         FROM class_enrollments ce
         INNER JOIN students s ON s.id = ce.student_id
         LEFT JOIN class_assessment_scores cas ON cas.student_id = s.id AND cas.item_id = :item_id
         WHERE ce.class_id = :class_id AND ce.status = "active"
         ORDER BY s.last_name ASC, s.first_name ASC'
    );
    $stmt->execute([':item_id' => $itemId, ':class_id' => $classId]);

    return $stmt->fetchAll();
}

function get_item_scores_map(PDO $pdo, int $itemId): array
{
    $stmt = $pdo->prepare('SELECT student_id, score FROM class_assessment_scores WHERE item_id = :item_id');
    $stmt->execute([':item_id' => $itemId]);

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['student_id']] = (float) $row['score'];
    }

    return $map;
}

/**
 * All scores for one assessment type in a single query, as [item_id][student_id] = score.
 * Avoids N+1 when building a per-student summary across every item of a type.
 */
function get_class_type_scores(PDO $pdo, int $classId, string $type): array
{
    $stmt = $pdo->prepare(
        'SELECT cas.item_id, cas.student_id, cas.score
         FROM class_assessment_scores cas
         INNER JOIN class_assessment_items cai ON cai.id = cas.item_id
         WHERE cai.class_id = :class_id AND cai.type = :type'
    );
    $stmt->execute([':class_id' => $classId, ':type' => $type]);

    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int) $row['item_id']][(int) $row['student_id']] = (float) $row['score'];
    }

    return $map;
}

/** Human performance label for an average percentage (or null when ungraded). */
function assessment_performance_label(?float $avgPct): array
{
    if ($avgPct === null) {
        return ['label' => 'No scores yet', 'tone' => 'tone-slate'];
    }
    if ($avgPct >= 90) {
        return ['label' => 'Excellent', 'tone' => 'tone-emerald'];
    }
    if ($avgPct >= 80) {
        return ['label' => 'Very good', 'tone' => 'tone-emerald'];
    }
    if ($avgPct >= 70) {
        return ['label' => 'Good', 'tone' => 'tone-amber'];
    }
    if ($avgPct >= 60) {
        return ['label' => 'Fair', 'tone' => 'tone-amber'];
    }
    return ['label' => 'Needs improvement', 'tone' => 'tone-rose'];
}

/**
 * Per-student summary of a class's assessments of one type, mirroring the shape
 * of the attendance overview. Returns ['items' => [gradeable items], 'students' => [
 *   id, student_no, student_name, history[{item,score,pct,max}], graded_count,
 *   average_pct, highest, lowest (raw+pct), performance ]].
 * Only gradeable items are included (title+date+max present).
 */
function build_student_assessment_overview(PDO $pdo, int $classId, string $type): array
{
    $allItems = get_assessment_items($pdo, $classId, $type);
    $items = array_values(array_filter($allItems, 'is_assessment_item_gradeable'));
    $scores = get_class_type_scores($pdo, $classId, $type);
    $students = get_class_enrolled_students($pdo, $classId);

    $out = [];
    foreach ($students as $student) {
        $sid = (int) $student['id'];
        $history = [];
        $pcts = [];
        $bestPct = null;
        $worstPct = null;
        $best = null;
        $worst = null;

        foreach ($items as $item) {
            $max = (float) $item['max_score'];
            $score = $scores[(int) $item['id']][$sid] ?? null;
            $pct = ($score !== null && $max > 0) ? max(0.0, min(100.0, ($score / $max) * 100)) : null;
            if ($pct !== null) {
                $pcts[] = $pct;
                if ($bestPct === null || $pct > $bestPct) {
                    $bestPct = $pct;
                    $best = ['title' => $item['title'], 'score' => $score, 'max' => $max];
                }
                if ($worstPct === null || $pct < $worstPct) {
                    $worstPct = $pct;
                    $worst = ['title' => $item['title'], 'score' => $score, 'max' => $max];
                }
            }
            $history[] = ['item' => $item, 'score' => $score, 'pct' => $pct, 'max' => $max];
        }

        $avgPct = $pcts ? array_sum($pcts) / count($pcts) : null;

        $out[] = [
            'id' => $sid,
            'student_no' => (string) $student['student_no'],
            'student_name' => (string) $student['student_name'],
            'history' => $history,
            'graded_count' => count($pcts),
            'total_items' => count($items),
            'average_pct' => $avgPct,
            'highest' => $best,
            'highest_pct' => $bestPct,
            'lowest' => $worst,
            'lowest_pct' => $worstPct,
            'performance' => assessment_performance_label($avgPct),
        ];
    }

    return ['items' => $items, 'students' => $out];
}

/**
 * Upsert per-student scores for an item. A blank value clears that student's
 * score; out-of-range values (outside 0..max) are skipped. Restricted to
 * actively-enrolled students. Returns the number of validation errors skipped.
 */
function save_assessment_scores(PDO $pdo, int $itemId, int $classId, float $maxScore, array $scores): int
{
    $allowed = array_fill_keys(active_student_ids_for_class($pdo, $classId), true);
    $upsert = $pdo->prepare(
        'INSERT INTO class_assessment_scores (item_id, student_id, score)
         VALUES (:item_id, :student_id, :score)
         ON DUPLICATE KEY UPDATE score = VALUES(score), updated_at = CURRENT_TIMESTAMP'
    );
    $delete = $pdo->prepare('DELETE FROM class_assessment_scores WHERE item_id = :item_id AND student_id = :student_id');
    $skipped = 0;

    foreach ($scores as $studentId => $raw) {
        $studentId = (int) $studentId;
        if (!isset($allowed[$studentId])) {
            continue;
        }

        $raw = trim((string) $raw);

        if ($raw === '') {
            $delete->execute([':item_id' => $itemId, ':student_id' => $studentId]);
            continue;
        }

        if (!is_numeric($raw)) {
            $skipped++;
            continue;
        }

        $value = (float) $raw;
        if ($value < 0 || $value > $maxScore) {
            $skipped++;
            continue;
        }

        $upsert->execute([
            ':item_id' => $itemId,
            ':student_id' => $studentId,
            ':score' => $value,
        ]);
    }

    return $skipped;
}

function get_assessment_summary(PDO $pdo, int $classId, string $type): array
{
    $items = get_assessment_items($pdo, $classId, $type);
    $configured = 0;
    $graded = 0;

    foreach ($items as $item) {
        if (is_assessment_item_gradeable($item)) {
            $configured++;
        }
        if ((int) $item['score_count'] > 0) {
            $graded++;
        }
    }

    return [
        'total' => count($items),
        'configured' => $configured,
        'needs_setup' => count($items) - $configured,
        'graded' => $graded,
    ];
}
