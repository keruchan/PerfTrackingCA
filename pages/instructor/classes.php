<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/sidebar_config.php';
require_once __DIR__ . '/../../includes/class_management.php';
require_once __DIR__ . '/../../includes/attendance_management.php';
require_once __DIR__ . '/../../includes/participation_management.php';
require_once __DIR__ . '/../../includes/assessment_management.php';
require_once __DIR__ . '/../../includes/grouping_management.php';
require_once __DIR__ . '/../../includes/requirement_component_management.php';
require_once __DIR__ . '/../../includes/admin_management.php';
require_once __DIR__ . '/../../includes/insights_management.php';
require_once __DIR__ . '/../../includes/insights_render.php';
require_once __DIR__ . '/../../includes/dashboard_layout.php';

/**
 * Raw (non-url_for-wrapped) class-relative path for an assessment type's
 * workspace — for use with redirect_to(), which applies url_for() itself.
 * Built-in types (activity/quiz/midterm/finals) keep their dedicated view slug
 * with no query param; instructor-added custom Major Exam categories all share
 * the generic `major-exam` view, disambiguated by `?category=slug`.
 */
function assessment_type_redirect_path(array $typeMeta, string $type, int $classId, array $extraParams = []): string
{
    $params = $extraParams;
    if (!empty($typeMeta['is_custom'])) {
        $params = ['category' => $type] + $params;
    }
    $path = 'classes/' . $classId . '/' . $typeMeta['view'];
    return $params ? $path . '?' . http_build_query($params) : $path;
}

/**
 * url_for()-wrapped equivalent of assessment_type_redirect_path(), for <a href>
 * and <form action> targets (every one of them, including same-view POSTs, since
 * a custom type's view slug is shared across all its class's custom categories —
 * the `?category=slug` is the only thing telling the next page load which one).
 */
function assessment_type_href(array $typeMeta, string $type, int $classId, array $extraParams = []): string
{
    $params = $extraParams;
    if (!empty($typeMeta['is_custom'])) {
        $params = ['category' => $type] + $params;
    }
    $href = instructor_class_route($classId, $typeMeta['view']);
    return $params ? $href . '?' . http_build_query($params) : $href;
}

require_role('instructor');

$instructorId = current_instructor_id($pdo);
if ($instructorId === null) {
    redirect_to('pages/auth/logout.php');
}

ensure_class_management_schema($pdo);
ensure_attendance_schema($pdo);
ensure_participation_schema($pdo);
ensure_assessment_schema($pdo);
ensure_grouping_schema($pdo);
ensure_insights_schema($pdo);

$errors = [];
$successMessage = '';
$formData = class_form_defaults();
// Prefill the Create Class form's dean/department fields from the admin-level defaults
// (Settings -> dean name, institution name) so the instructor isn't retyping the same
// values every time; still fully editable per class, and required either way.
$adminSettingsForDeanDefault = get_admin_settings($pdo);
$formData['dean_name'] = (string) ($adminSettingsForDeanDefault['general.dean_name']['value'] ?? '');
$formData['department'] = (string) ($adminSettingsForDeanDefault['general.institution_name']['value'] ?? '');
$scheduleData = attendance_schedule_defaults();
$assessmentTotals = array_fill_keys(array_keys(assessment_types()), null);
$assessmentTotalsInput = array_fill_keys(array_keys(assessment_types()), '');
$autoOpenModal = '';
$editTargetClassId = 0;
$editTargetItemId = 0;
$itemFieldErrors = [];
$postedAction = '';

if (!empty($_SESSION['class_success'])) {
    $successMessage = (string) $_SESSION['class_success'];
    unset($_SESSION['class_success']);
}

$csrfToken = csrf_token('csrf_class_manage_token');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedAction = (string) ($_POST['class_action'] ?? 'create');
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');
    $classId = (int) ($_POST['class_id'] ?? 0);
    $meetingId = (int) ($_POST['meeting_id'] ?? 0);
    $meetingData = [];

    if (!csrf_is_valid('csrf_class_manage_token', $submittedToken)) {
        $errors[] = 'Security validation failed. Please refresh the page and try again.';
    }

    if ($postedAction === 'create' || $postedAction === 'edit') {
        $formData = class_form_data_from_array($_POST);
        $errors = array_merge($errors, validate_class_form_data($formData));
        $scheduleData = attendance_schedule_data_from_array($_POST);
        $errors = array_merge($errors, validate_attendance_schedule_data($scheduleData));

        foreach (assessment_setting_columns() as $totalType => $totalField) {
            [$totalValue, $totalProvided, $totalError] = assessment_total_from_input($_POST[$totalField] ?? '');

            if ($totalError !== null) {
                $errors[] = 'Total ' . strtolower(assessment_types()[$totalType]['plural']) . ' ' . $totalError;
            }

            $assessmentTotals[$totalType] = $totalValue;
            $assessmentTotalsInput[$totalType] = trim((string) ($_POST[$totalField] ?? ''));
        }
    }

    if (in_array($postedAction, ['edit', 'archive', 'delete', 'finalize', 'unfinalize', 'meeting_add', 'meeting_save', 'assessment_configure', 'assessment_item_add'], true) && $classId <= 0) {
        $errors[] = 'Class selection is invalid.';
    }

    if ($postedAction === 'assessment_configure') {
        $assessmentType = (string) ($_POST['assessment_type'] ?? '');

        if (!isset(assessment_types()[$assessmentType]) && get_major_exam_category_by_slug($pdo, $classId, $assessmentType) === null) {
            $errors[] = 'Assessment type is invalid.';
        }

        [$configureTotal, , $configureError] = assessment_total_from_input($_POST['assessment_total'] ?? '');

        if ($configureTotal === null) {
            $errors[] = 'Total count ' . ($configureError ?? 'is required.');
        }
    }

    if ($postedAction === 'assessment_item_add') {
        $addType = (string) ($_POST['assessment_type'] ?? '');
        if (!isset(assessment_types()[$addType]) && get_major_exam_category_by_slug($pdo, $classId, $addType) === null) {
            $errors[] = 'Assessment type is invalid.';
        }
    }

    if ($postedAction === 'assessment_item_delete') {
        $deleteItemId = (int) ($_POST['item_id'] ?? 0);
        if ($deleteItemId <= 0) {
            $errors[] = 'Item selection is invalid.';
        }
    }

    if ($postedAction === 'assessment_item_save') {
        $assessmentItemId = (int) ($_POST['item_id'] ?? 0);
        $assessmentItemTitle = trim((string) ($_POST['item_title'] ?? ''));
        $assessmentItemDescription = trim((string) ($_POST['item_description'] ?? ''));
        $assessmentItemMaxRaw = trim((string) ($_POST['item_max_score'] ?? ''));
        $assessmentItemDate = trim((string) ($_POST['item_date'] ?? ''));
        $assessmentItemModeRaw = isset($_POST['item_mode']) ? (string) $_POST['item_mode'] : null;
        $assessmentItemMode = $assessmentItemModeRaw === 'group' ? 'group' : 'individual';
        $assessmentItemGroupingId = (int) ($_POST['item_grouping_id'] ?? 0);

        // Every required field (Title, Date, Maximum Score, and -- further below, once the
        // item's type is known -- Activity Type and Grouping) gets its own message here so
        // the modal can point at exactly what's missing instead of a generic banner. A save
        // never partially succeeds: any one of these failing blocks the whole submission.
        if ($assessmentItemId <= 0) {
            $errors[] = 'Item selection is invalid.';
        }

        if ($assessmentItemTitle === '') {
            $itemFieldErrors['title'] = 'Title is required.';
        } elseif (text_length($assessmentItemTitle) > 150) {
            $itemFieldErrors['title'] = 'Title must not exceed 150 characters.';
        }

        if ($assessmentItemDate === '') {
            $itemFieldErrors['date'] = 'Date is required.';
        } elseif (strtotime($assessmentItemDate) === false) {
            $itemFieldErrors['date'] = 'Enter a valid date.';
        }

        if ($assessmentItemDescription !== '' && text_length($assessmentItemDescription) > 255) {
            $itemFieldErrors['description'] = 'Description must not exceed 255 characters.';
        }

        $assessmentItemMax = is_numeric($assessmentItemMaxRaw) ? (float) $assessmentItemMaxRaw : -1;

        if ($assessmentItemMaxRaw === '') {
            $itemFieldErrors['max_score'] = 'Maximum score is required.';
        } elseif ($assessmentItemMax < 1 || $assessmentItemMax > 1000) {
            $itemFieldErrors['max_score'] = 'Maximum score must be between 1 and 1000.';
        }

        // The outer gate below only looks at $errors, so mirror every field message into it.
        // (Activity Type and Grouping are validated further down, once the item's type is
        // known from the DB, and are merged into $errors there too.)
        $errors = array_merge($errors, array_values($itemFieldErrors));
    }

    if ($postedAction === 'assessment_grade_save') {
        $gradeItemId = (int) ($_POST['item_id'] ?? 0);
        $gradeView = (string) ($_POST['grade_view'] ?? 'activities');

        if ($gradeItemId <= 0) {
            $errors[] = 'Item selection is invalid.';
        }
    }

    if ($postedAction === 'assessment_assign_grouping') {
        $assignItemId = (int) ($_POST['item_id'] ?? 0);
        $assignSource = (string) ($_POST['grouping_source'] ?? 'existing');

        if ($assignItemId <= 0) {
            $errors[] = 'Item selection is invalid.';
        }

        if ($assignSource === 'new') {
            [$assignConfig, $assignConfigErrors] = grouping_config_from_input($_POST);
            $errors = array_merge($errors, $assignConfigErrors);
        } else {
            $assignGroupingId = (int) ($_POST['grouping_id'] ?? 0);
            if ($assignGroupingId <= 0) {
                $errors[] = 'Please choose a grouping to use.';
            }
        }
    }

    if (in_array($postedAction, ['grouping_create', 'grouping_save', 'grouping_delete'], true) && $classId <= 0) {
        $errors[] = 'Class selection is invalid.';
    }

    if ($postedAction === 'grouping_create') {
        [$groupingConfig, $groupingConfigErrors] = grouping_config_from_input($_POST);
        $errors = array_merge($errors, $groupingConfigErrors);
        $groupingCreateContext = (string) ($_POST['grouping_context'] ?? 'class');
        $groupingCreateItemId = (int) ($_POST['grouping_item_id'] ?? 0);
    }

    if (in_array($postedAction, ['grouping_save', 'grouping_delete'], true)) {
        $groupingId = (int) ($_POST['grouping_id'] ?? 0);

        if ($groupingId <= 0) {
            $errors[] = 'Grouping selection is invalid.';
        }
    }

    if (in_array($postedAction, ['meeting_add', 'meeting_save'], true)) {
        $meetingData = [
            'meeting_date' => trim((string) ($_POST['meeting_date'] ?? '')),
            'meeting_type' => trim((string) ($_POST['meeting_type'] ?? '')),
            'status' => (string) ($_POST['meeting_status'] ?? 'regular'),
            'topic' => trim((string) ($_POST['topic'] ?? '')),
        ];

        if ($meetingData['meeting_date'] === '' || strtotime($meetingData['meeting_date']) === false) {
            $errors[] = 'Meeting date is required.';
        }

        if ($meetingData['meeting_type'] === '') {
            $errors[] = 'Meeting type is required.';
        }

        if (!isset(attendance_statuses()[$meetingData['status']])) {
            $errors[] = 'Meeting status is invalid.';
        }
    }

    if ($postedAction === 'meeting_save' && $meetingId <= 0) {
        $errors[] = 'Meeting selection is invalid.';
    }

    if ($postedAction === 'attendance_save' && $meetingId <= 0) {
        $errors[] = 'Meeting selection is invalid.';
    }

    if ($postedAction === 'participation_save' && $meetingId <= 0) {
        $errors[] = 'Meeting selection is invalid.';
    }

    if ($postedAction === 'requirement_save') {
        $requirementSaveComponentId = (int) ($_POST['component_id'] ?? 0);
        if ($meetingId <= 0) {
            $errors[] = 'Meeting selection is invalid.';
        }
        if ($requirementSaveComponentId <= 0) {
            $errors[] = 'Requirement component selection is invalid.';
        }
    }

    if (empty($errors)) {
        try {
            if ($postedAction === 'create') {
                $existingEditableClasses = array_values(array_filter(
                    get_all_instructor_classes($pdo, $instructorId),
                    static fn (array $class): bool => $class['status'] !== 'archived' && $class['finalized_at'] === null
                ));
                $classCode = generate_class_code($pdo);
                $insertStmt = $pdo->prepare(
                    'INSERT INTO classes
                        (instructor_id, class_code, class_name, section, subject_code, subject_name, schedule, description, school_year, term, status, dean_name, department)
                     VALUES
                        (:instructor_id, :class_code, :class_name, :section, :subject_code, :subject_name, :schedule, :description, :school_year, :term, :status, :dean_name, :department)'
                );
                $insertStmt->execute([
                    ':instructor_id' => $instructorId,
                    ':class_code' => $classCode,
                    ':class_name' => $formData['class_name'],
                    ':section' => $formData['section'] !== '' ? $formData['section'] : null,
                    ':subject_code' => $formData['subject_code'] !== '' ? $formData['subject_code'] : null,
                    ':subject_name' => $formData['subject_name'],
                    ':schedule' => $formData['schedule'] !== '' ? $formData['schedule'] : null,
                    ':description' => $formData['description'] !== '' ? $formData['description'] : null,
                    ':school_year' => $formData['school_year'] !== '' ? $formData['school_year'] : null,
                    ':term' => $formData['term'] !== '' ? $formData['term'] : null,
                    ':status' => 'active',
                    ':dean_name' => $formData['dean_name'],
                    ':department' => $formData['department'],
                ]);
                $newClassId = (int) $pdo->lastInsertId();
                save_class_teaching_schedule($pdo, $newClassId, $scheduleData);
                regenerate_class_meetings($pdo, $newClassId);
                seed_new_class_grading_config($pdo, $newClassId, get_instructor_grading_source_class_id($existingEditableClasses));

                foreach ($assessmentTotals as $assessType => $assessTotal) {
                    if ($assessTotal !== null) {
                        save_assessment_total($pdo, $newClassId, $assessType, $assessTotal);
                        sync_assessment_items($pdo, $newClassId, $assessType, $assessTotal);
                    }
                }

                rotate_csrf_token('csrf_class_manage_token');
                $_SESSION['class_success'] = 'Class created successfully. Students can now join using code ' . $classCode . '.';

                redirect_to('pages/instructor/classes.php');
            } elseif ($postedAction === 'edit') {
                $editTargetClassId = $classId;

                if (!instructor_class_editable($pdo, $instructorId, $classId)) {
                    $errors[] = 'Class not found, no longer active, or finalized.';
                } else {
                    $updateStmt = $pdo->prepare(
                        'UPDATE classes
                         SET class_name = :class_name,
                             section = :section,
                             subject_code = :subject_code,
                             subject_name = :subject_name,
                             schedule = :schedule,
                             description = :description,
                             school_year = :school_year,
                             term = :term,
                             dean_name = :dean_name,
                             department = :department
                         WHERE id = :class_id AND instructor_id = :instructor_id AND status = "active"'
                    );
                    $updateStmt->execute([
                        ':class_name' => $formData['class_name'],
                        ':section' => $formData['section'] !== '' ? $formData['section'] : null,
                        ':subject_code' => $formData['subject_code'] !== '' ? $formData['subject_code'] : null,
                        ':subject_name' => $formData['subject_name'],
                        ':schedule' => $formData['schedule'] !== '' ? $formData['schedule'] : null,
                        ':description' => $formData['description'] !== '' ? $formData['description'] : null,
                        ':school_year' => $formData['school_year'] !== '' ? $formData['school_year'] : null,
                        ':term' => $formData['term'] !== '' ? $formData['term'] : null,
                        ':dean_name' => $formData['dean_name'],
                        ':department' => $formData['department'],
                        ':class_id' => $classId,
                        ':instructor_id' => $instructorId,
                    ]);
                    save_class_teaching_schedule($pdo, $classId, $scheduleData);
                    regenerate_class_meetings($pdo, $classId);

                    $keptGradedNote = '';
                    foreach ($assessmentTotals as $assessType => $assessTotal) {
                        // Blank totals leave the existing configuration unchanged.
                        if ($assessTotal !== null) {
                            save_assessment_total($pdo, $classId, $assessType, $assessTotal);
                            $syncResult = sync_assessment_items($pdo, $classId, $assessType, $assessTotal);

                            if ($syncResult['kept_graded'] > 0) {
                                $keptGradedNote .= ' ' . $syncResult['kept_graded'] . ' graded '
                                    . strtolower($syncResult['kept_graded'] === 1 ? assessment_types()[$assessType]['label'] : assessment_types()[$assessType]['plural'])
                                    . ' with recorded scores ' . ($syncResult['kept_graded'] === 1 ? 'was' : 'were') . ' kept beyond the new total.';
                            }
                        }
                    }

                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Class updated successfully.' . $keptGradedNote;

                    redirect_to('pages/instructor/classes.php');
                }
            } elseif ($postedAction === 'archive') {
                if (!instructor_class_exists($pdo, $instructorId, $classId, 'active')) {
                    $errors[] = 'Class not found or no longer active.';
                } else {
                    update_instructor_class_status($pdo, $instructorId, $classId, 'archived');
                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Class archived successfully.';

                    redirect_to('pages/instructor/classes.php');
                }
            } elseif ($postedAction === 'delete') {
                if (!instructor_class_exists($pdo, $instructorId, $classId)) {
                    $errors[] = 'Class not found.';
                } elseif (class_is_finalized($pdo, $instructorId, $classId)) {
                    $errors[] = 'This class is finalized and cannot be deleted. Un-finalize it first if you need to.';
                } else {
                    delete_instructor_class($pdo, $instructorId, $classId);
                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Class deleted successfully.';

                    redirect_to('pages/instructor/classes.php');
                }
            } elseif ($postedAction === 'finalize') {
                if (!instructor_class_exists($pdo, $instructorId, $classId)) {
                    $errors[] = 'Class not found.';
                } elseif (class_is_finalized($pdo, $instructorId, $classId)) {
                    $errors[] = 'This class is already finalized.';
                } else {
                    finalize_instructor_class($pdo, $instructorId, $classId);
                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Class finalized. Grades are now locked — here is the grade sheet.';

                    redirect_to('pages/instructor/grade-sheet.php?class_id=' . $classId);
                }
            } elseif ($postedAction === 'unfinalize') {
                if (!instructor_class_exists($pdo, $instructorId, $classId)) {
                    $errors[] = 'Class not found.';
                } elseif (!class_is_finalized($pdo, $instructorId, $classId)) {
                    $errors[] = 'This class is not finalized.';
                } else {
                    unfinalize_instructor_class($pdo, $instructorId, $classId);
                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Class un-finalized. It can be edited again.';

                    redirect_to('classes/' . $classId);
                }
            } elseif ($postedAction === 'meeting_add') {
                if (!instructor_class_editable($pdo, $instructorId, $classId)) {
                    $errors[] = 'Class not found, no longer active, or finalized.';
                } else {
                    $newMeetingId = save_class_meeting($pdo, $classId, $meetingData);
                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Meeting added successfully.';

                    redirect_to('classes/' . $classId . '/attendance?meeting_id=' . $newMeetingId);
                }
            } elseif ($postedAction === 'meeting_save') {
                $meeting = meeting_belongs_to_instructor($pdo, $meetingId, $instructorId);

                if (!$meeting || (int) $meeting['class_id'] !== $classId) {
                    $errors[] = 'Meeting not found.';
                } elseif (class_is_finalized($pdo, $instructorId, $classId)) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    save_class_meeting($pdo, $classId, $meetingData, $meetingId);
                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Meeting updated successfully.';

                    redirect_to('classes/' . $classId . '/attendance?meeting_id=' . $meetingId);
                }
            } elseif ($postedAction === 'attendance_save') {
                $meeting = meeting_belongs_to_instructor($pdo, $meetingId, $instructorId);

                if (!$meeting) {
                    $errors[] = 'Meeting not found.';
                } elseif (class_is_finalized($pdo, $instructorId, (int) $meeting['class_id'])) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    $attendanceInput = is_array($_POST['attendance'] ?? null) ? $_POST['attendance'] : [];
                    $absenceStudentIds = [];
                    foreach ($attendanceInput as $postedStudentId => $postedStatus) {
                        if ((string) $postedStatus === 'absent') {
                            $absenceStudentIds[] = (int) $postedStudentId;
                        }
                    }
                    $absenceCountsBefore = get_student_unexcused_absence_counts($pdo, (int) $meeting['class_id'], $absenceStudentIds);

                    save_attendance_records($pdo, $meetingId, $attendanceInput, (int) $meeting['class_id']);

                    $absenceCountsAfter = get_student_unexcused_absence_counts($pdo, (int) $meeting['class_id'], $absenceStudentIds);
                    $notifyCounts = [];
                    foreach ($absenceCountsAfter as $studentId => $afterCount) {
                        $beforeCount = $absenceCountsBefore[(int) $studentId] ?? 0;
                        if ($afterCount > $beforeCount && in_array((int) $afterCount, [attendance_warning_absence_threshold(), attendance_drop_absence_threshold()], true)) {
                            $notifyCounts[(int) $studentId] = (int) $afterCount;
                        }
                    }
                    if (!empty($notifyCounts)) {
                        $classNameStmt = $pdo->prepare('SELECT class_name FROM classes WHERE id = :id LIMIT 1');
                        $classNameStmt->execute([':id' => (int) $meeting['class_id']]);
                        $notifyClassName = (string) ($classNameStmt->fetchColumn() ?: 'your class');
                        notify_students_of_attendance_absence_warning(
                            $pdo,
                            $notifyCounts,
                            $notifyClassName,
                            url_for('pages/student/class-insights.php') . '?class_id=' . (int) $meeting['class_id'] . '&tab=attendance'
                        );
                    }

                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Attendance saved successfully.';

                    redirect_to('classes/' . (int) $meeting['class_id'] . '/attendance?meeting_id=' . $meetingId);
                }
            } elseif ($postedAction === 'participation_save') {
                $meeting = meeting_belongs_to_instructor($pdo, $meetingId, $instructorId);

                if (!$meeting) {
                    $errors[] = 'Meeting not found.';
                } elseif (class_is_finalized($pdo, $instructorId, (int) $meeting['class_id'])) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    save_participation_records(
                        $pdo,
                        $meetingId,
                        $_POST['participation'] ?? [],
                        $_POST['participation_remarks'] ?? [],
                        (int) $meeting['class_id']
                    );
                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Participation saved successfully.';

                    redirect_to('classes/' . (int) $meeting['class_id'] . '/participation?meeting_id=' . $meetingId);
                }
            } elseif ($postedAction === 'requirement_save') {
                $meeting = meeting_belongs_to_instructor($pdo, $meetingId, $instructorId);
                $requirementComponentForSave = $meeting ? get_requirement_component($pdo, (int) $meeting['class_id'], $requirementSaveComponentId) : null;

                if (!$meeting) {
                    $errors[] = 'Meeting not found.';
                } elseif (!$requirementComponentForSave) {
                    $errors[] = 'Requirement component not found.';
                } elseif (class_is_finalized($pdo, $instructorId, (int) $meeting['class_id'])) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    save_requirement_scores(
                        $pdo,
                        $requirementSaveComponentId,
                        $meetingId,
                        $_POST['component_score'] ?? [],
                        $_POST['component_remarks'] ?? [],
                        (int) $meeting['class_id'],
                        (float) $requirementComponentForSave['max_score']
                    );
                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = (string) $requirementComponentForSave['label'] . ' saved successfully.';

                    redirect_to('classes/' . (int) $meeting['class_id'] . '/requirement?component=' . $requirementSaveComponentId . '&meeting_id=' . $meetingId);
                }
            } elseif ($postedAction === 'assessment_configure') {
                if (!instructor_class_editable($pdo, $instructorId, $classId)) {
                    $errors[] = 'Class not found, no longer active, or finalized.';
                } else {
                    $typeMeta = resolve_assessment_type_meta($pdo, $classId, $assessmentType);
                    save_assessment_total($pdo, $classId, $assessmentType, $configureTotal);
                    $syncResult = sync_assessment_items($pdo, $classId, $assessmentType, $configureTotal);

                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = $typeMeta['plural'] . ' configured successfully.'
                        . ($syncResult['added'] > 0 ? ' ' . $syncResult['added'] . ' item' . ($syncResult['added'] === 1 ? '' : 's') . ' generated.' : '');

                    redirect_to(assessment_type_redirect_path($typeMeta, $assessmentType, $classId));
                }
            } elseif ($postedAction === 'assessment_item_add') {
                if (!instructor_class_editable($pdo, $instructorId, $classId)) {
                    $errors[] = 'Class not found, no longer active, or finalized.';
                } else {
                    $typeMeta = resolve_assessment_type_meta($pdo, $classId, $addType);
                    add_assessment_item($pdo, $classId, $addType);

                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'New ' . $typeMeta['label'] . ' added. Complete its setup to unlock grading.';

                    redirect_to(assessment_type_redirect_path($typeMeta, $addType, $classId));
                }
            } elseif ($postedAction === 'assessment_item_delete') {
                $deleteItem = assessment_item_belongs_to_instructor($pdo, $deleteItemId, $instructorId);

                if (!$deleteItem) {
                    $errors[] = 'Item not found.';
                } elseif (class_is_finalized($pdo, $instructorId, (int) $deleteItem['class_id'])) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    $itemClassId = (int) $deleteItem['class_id'];
                    $itemType = (string) $deleteItem['type'];
                    $typeMeta = resolve_assessment_type_meta($pdo, $itemClassId, $itemType);

                    // Remove any activity-specific grouping tied only to this item, then delete
                    // the item (scores cascade) and renumber the remaining default labels.
                    delete_orphan_activity_groupings($pdo, $deleteItemId, 0);
                    delete_assessment_item($pdo, $deleteItemId);
                    resequence_assessment_items($pdo, $itemClassId, $itemType);

                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = $typeMeta['label'] . ' deleted. Remaining ' . strtolower($typeMeta['plural']) . ' were renumbered.';

                    redirect_to(assessment_type_redirect_path($typeMeta, $itemType, $itemClassId));
                }
            } elseif ($postedAction === 'assessment_item_save') {
                $assessmentItem = assessment_item_belongs_to_instructor($pdo, $assessmentItemId, $instructorId);

                if (!$assessmentItem) {
                    $errors[] = 'Item not found.';
                } elseif (class_is_finalized($pdo, $instructorId, (int) $assessmentItem['class_id'])) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    $itemClassId = (int) $assessmentItem['class_id'];
                    $itemType = (string) $assessmentItem['type'];
                    $typeMeta = resolve_assessment_type_meta($pdo, $itemClassId, $itemType);
                    $supportsGroupMode = assessment_supports_group_mode($itemType, $pdo, $itemClassId);
                    $groupingRef = null;
                    $createdManualGrouping = false;

                    // Quizzes remain individual. Activities, Midterms, and Finals require
                    // an explicit Individual/Group mode selection before they can be graded.
                    if ($supportsGroupMode && $assessmentItemModeRaw === null) {
                        $msg = 'Select an assessment type.';
                        $errors[] = $msg;
                        $itemFieldErrors['mode'] = $msg;
                    }

                    // Group-capable assessments must reference a grouping: either an existing
                    // class grouping or a newly created item-specific one (which never
                    // overwrites class groupings).
                    if ($supportsGroupMode && $assessmentItemMode === 'group') {
                        $groupingSource = (string) ($_POST['item_grouping_source'] ?? 'existing');

                        if ($groupingSource === 'new') {
                            [$agConfig, $agErrors] = grouping_config_from_input($_POST);
                            if (!empty($agErrors)) {
                                $errors = array_merge($errors, $agErrors);
                                $itemFieldErrors['grouping'] = $agErrors[0];
                            } else {
                                $students = get_class_enrolled_students($pdo, $itemClassId);
                                $students = array_map(static fn ($s) => ['id' => (int) $s['id'], 'name' => (string) $s['student_name']], $students);
                                $perf = get_student_performance_map($pdo, $itemClassId);
                                $generated = generate_grouping($students, $agConfig['method'], $agConfig['size_by'], $agConfig['size_value'], $agConfig['assign_leaders'], $perf);
                                $groupingRef = create_grouping($pdo, $itemClassId, $agConfig['name'], $agConfig['method'], 'activity', $assessmentItemId);
                                save_grouping_structure($pdo, $groupingRef, $itemClassId, $generated);
                                $createdManualGrouping = ($agConfig['method'] === 'manual');
                            }
                        } elseif ($assessmentItemGroupingId > 0) {
                            $chosen = grouping_belongs_to_instructor($pdo, $assessmentItemGroupingId, $instructorId);
                            if ($chosen && (int) $chosen['class_id'] === $itemClassId) {
                                $groupingRef = $assessmentItemGroupingId;
                            } else {
                                $msg = 'The selected grouping is not valid for this class.';
                                $errors[] = $msg;
                                $itemFieldErrors['grouping'] = $msg;
                            }
                        } elseif (!empty($assessmentItem['grouping_id'])) {
                            // No explicit selection was submitted -- e.g. no class groupings
                            // exist to choose from, only the "existing" panel's info message --
                            // but the item already has a grouping attached (possibly item-
                            // specific, which the class-scoped dropdown doesn't list). Keep it
                            // rather than forcing a re-selection on every unrelated edit.
                            $groupingRef = (int) $assessmentItem['grouping_id'];
                        } else {
                            $msg = 'Select a default class grouping, or choose "Create activity-specific grouping".';
                            $errors[] = $msg;
                            $itemFieldErrors['grouping'] = $msg;
                        }
                    }

                    if (empty($errors)) {
                        save_assessment_item($pdo, $assessmentItemId, [
                            'title' => $assessmentItemTitle,
                            'max_score' => $assessmentItemMax,
                            'scheduled_date' => $assessmentItemDate,
                            'description' => $assessmentItemDescription,
                            'activity_mode' => $supportsGroupMode ? $assessmentItemMode : 'individual',
                            'grouping_id' => $groupingRef,
                        ]);
                        delete_orphan_activity_groupings($pdo, $assessmentItemId, (int) $groupingRef);

                        rotate_csrf_token('csrf_class_manage_token');

                        // A new manual grouping starts empty; open the group editor to assign students.
                        if ($createdManualGrouping) {
                            $_SESSION['class_success'] = $typeMeta['label'] . ' saved. Assign students to their groups below.';
                            redirect_to(assessment_type_redirect_path($typeMeta, $itemType, $itemClassId, ['item' => $assessmentItemId, 'manage_groups' => 1]));
                        }

                        $_SESSION['class_success'] = $typeMeta['label'] . ' updated successfully.';
                        redirect_to(assessment_type_redirect_path($typeMeta, $itemType, $itemClassId));
                    }
                }
            } elseif ($postedAction === 'assessment_grade_save') {
                $gradeItem = assessment_item_belongs_to_instructor($pdo, $gradeItemId, $instructorId);

                if (!$gradeItem) {
                    $errors[] = 'Item not found.';
                } elseif (!is_assessment_item_gradeable($gradeItem)) {
                    $errors[] = 'Complete the item setup before grading.';
                } elseif (class_is_finalized($pdo, $instructorId, (int) $gradeItem['class_id'])) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    $itemClassId = (int) $gradeItem['class_id'];
                    $gradeItemType = (string) $gradeItem['type'];
                    $typeMeta = resolve_assessment_type_meta($pdo, $itemClassId, $gradeItemType);
                    $itemMax = (float) $gradeItem['max_score'];

                    // Determine which students are newly graded / changed (before saving),
                    // so we only notify those students — not everyone on every re-save.
                    $existingScores = get_item_scores_map($pdo, $gradeItemId);
                    $changedStudentIds = [];
                    foreach (($_POST['score'] ?? []) as $sid => $raw) {
                        $raw = trim((string) $raw);
                        if ($raw === '' || !is_numeric($raw)) {
                            continue;
                        }
                        $val = (float) $raw;
                        if ($val < 0 || $val > $itemMax) {
                            continue;
                        }
                        $old = $existingScores[(int) $sid] ?? null;
                        if ($old === null || abs((float) $old - $val) > 0.0001) {
                            $changedStudentIds[] = (int) $sid;
                        }
                    }

                    $skipped = save_assessment_scores($pdo, $gradeItemId, $itemClassId, $itemMax, $_POST['score'] ?? []);

                    if (!empty($changedStudentIds)) {
                        $classNameStmt = $pdo->prepare('SELECT class_name FROM classes WHERE id = :id LIMIT 1');
                        $classNameStmt->execute([':id' => $itemClassId]);
                        $itemClassName = (string) ($classNameStmt->fetchColumn() ?: 'your class');
                        notify_students_of_grade(
                            $pdo,
                            $changedStudentIds,
                            (string) $gradeItem['title'],
                            $itemClassName,
                            url_for('pages/student/class-insights.php') . '?class_id=' . $itemClassId . '&tab=grades'
                        );
                    }

                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Grades saved successfully.'
                        . ($skipped > 0 ? ' ' . $skipped . ' entr' . ($skipped === 1 ? 'y was' : 'ies were') . ' skipped for being out of range.' : '');

                    redirect_to(assessment_type_redirect_path($typeMeta, $gradeItemType, $itemClassId, ['item' => $gradeItemId]));
                }
            } elseif ($postedAction === 'assessment_assign_grouping') {
                $assignItem = assessment_item_belongs_to_instructor($pdo, $assignItemId, $instructorId);
                $assignItemClassId = $assignItem ? (int) $assignItem['class_id'] : 0;

                if (!$assignItem) {
                    $errors[] = 'Group assessment not found.';
                } elseif (!assessment_supports_group_mode((string) $assignItem['type'], $pdo, $assignItemClassId) || (string) $assignItem['activity_mode'] !== 'group') {
                    $errors[] = 'Group assessment not found.';
                } elseif (class_is_finalized($pdo, $instructorId, $assignItemClassId)) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    $itemClassId = $assignItemClassId;
                    $assignItemType = (string) $assignItem['type'];
                    $typeMeta = resolve_assessment_type_meta($pdo, $itemClassId, $assignItemType);
                    $assignedGroupingId = 0;

                    if ($assignSource === 'new') {
                        $students = get_class_enrolled_students($pdo, $itemClassId);
                        $students = array_map(static fn ($s) => ['id' => (int) $s['id'], 'name' => (string) $s['student_name']], $students);
                        $perf = get_student_performance_map($pdo, $itemClassId);
                        $generated = generate_grouping($students, $assignConfig['method'], $assignConfig['size_by'], $assignConfig['size_value'], $assignConfig['assign_leaders'], $perf);
                        $assignedGroupingId = create_grouping($pdo, $itemClassId, $assignConfig['name'], $assignConfig['method'], 'activity', $assignItemId);
                        save_grouping_structure($pdo, $assignedGroupingId, $itemClassId, $generated);
                    } else {
                        $chosen = grouping_belongs_to_instructor($pdo, $assignGroupingId, $instructorId);
                        if (!$chosen || (int) $chosen['class_id'] !== $itemClassId) {
                            $errors[] = 'The selected grouping is not valid for this class.';
                        } else {
                            $assignedGroupingId = $assignGroupingId;
                        }
                    }

                    if (empty($errors)) {
                        set_assessment_item_grouping($pdo, $assignItemId, $assignedGroupingId);
                        delete_orphan_activity_groupings($pdo, $assignItemId, $assignedGroupingId);
                        rotate_csrf_token('csrf_class_manage_token');

                        // A freshly-created manual grouping starts empty, so drop the instructor
                        // straight into the group editor to assign students; otherwise go to grading.
                        $newIsManual = $assignSource === 'new' && ($assignConfig['method'] ?? '') === 'manual';
                        if ($newIsManual) {
                            $_SESSION['class_success'] = 'Manual grouping created. Assign students to their groups below.';
                            redirect_to(assessment_type_redirect_path($typeMeta, $assignItemType, $itemClassId, ['item' => $assignItemId, 'manage_groups' => 1]));
                        }

                        $_SESSION['class_success'] = 'Grouping assigned. You can now grade this group assessment.';
                        redirect_to(assessment_type_redirect_path($typeMeta, $assignItemType, $itemClassId, ['item' => $assignItemId]));
                    }
                }
            } elseif ($postedAction === 'grouping_create') {
                if (!instructor_class_editable($pdo, $instructorId, $classId)) {
                    $errors[] = 'Class not found, no longer active, or finalized.';
                } else {
                    $students = get_class_enrolled_students($pdo, $classId);
                    $students = array_map(static fn ($s) => ['id' => (int) $s['id'], 'name' => (string) $s['student_name']], $students);
                    $perf = get_student_performance_map($pdo, $classId);
                    $generated = generate_grouping($students, $groupingConfig['method'], $groupingConfig['size_by'], $groupingConfig['size_value'], $groupingConfig['assign_leaders'], $perf);
                    $newGroupingId = create_grouping($pdo, $classId, $groupingConfig['name'], $groupingConfig['method'], 'class');
                    save_grouping_structure($pdo, $newGroupingId, $classId, $generated);

                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Grouping "' . $groupingConfig['name'] . '" created.';

                    redirect_to('classes/' . $classId . '/groupings?grouping=' . $newGroupingId);
                }
            } elseif ($postedAction === 'grouping_save') {
                $grouping = grouping_belongs_to_instructor($pdo, $groupingId, $instructorId);

                if (!$grouping || (int) $grouping['class_id'] !== $classId) {
                    $errors[] = 'Grouping not found.';
                } elseif (class_is_finalized($pdo, $instructorId, $classId)) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    $groupingName = trim((string) ($_POST['grouping_name'] ?? ''));
                    if ($groupingName !== '') {
                        rename_grouping($pdo, $groupingId, $groupingName);
                    }

                    // Rebuild group structure from posted per-student assignments.
                    $groupNames = (array) ($_POST['group_name'] ?? []);
                    $groupLeaders = (array) ($_POST['group_leader'] ?? []);
                    $assignments = (array) ($_POST['student_group'] ?? []);

                    $structure = [];
                    foreach ($groupNames as $slot => $name) {
                        $structure[(int) $slot] = [
                            'name' => (string) $name,
                            'leader' => (int) ($groupLeaders[$slot] ?? 0),
                            'members' => [],
                        ];
                    }
                    foreach ($assignments as $studentId => $slot) {
                        $slot = (int) $slot;
                        if (isset($structure[$slot])) {
                            $structure[$slot]['members'][] = (int) $studentId;
                        }
                    }

                    save_grouping_structure($pdo, $groupingId, $classId, array_values($structure));

                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Grouping updated successfully.';

                    redirect_to('classes/' . $classId . '/groupings?grouping=' . $groupingId);
                }
            } elseif ($postedAction === 'grouping_delete') {
                $grouping = grouping_belongs_to_instructor($pdo, $groupingId, $instructorId);

                if (!$grouping || (int) $grouping['class_id'] !== $classId) {
                    $errors[] = 'Grouping not found.';
                } elseif (class_is_finalized($pdo, $instructorId, $classId)) {
                    $errors[] = 'This class is finalized and can no longer be edited.';
                } else {
                    delete_grouping($pdo, $groupingId);
                    rotate_csrf_token('csrf_class_manage_token');
                    $_SESSION['class_success'] = 'Grouping deleted.';

                    redirect_to('classes/' . $classId . '/groupings');
                }
            } else {
                $errors[] = 'Class action is invalid.';
            }
        } catch (PDOException $e) {
            error_log('[CLASSAIDE CLASS MANAGEMENT ERROR] ' . $e->getMessage());
            $errors[] = 'Unable to update the class at this time. Please try again later.';
        }
    }

    if (!empty($errors)) {
        if ($postedAction === 'create') {
            $autoOpenModal = '#createClassModal';
        } elseif ($postedAction === 'edit' && $classId > 0 && instructor_class_editable($pdo, $instructorId, $classId)) {
            $editTargetClassId = $classId;
            $autoOpenModal = '#editClassModal-' . $classId;
        } elseif ($postedAction === 'assessment_item_save' && $assessmentItemId > 0) {
            $editTargetItemId = $assessmentItemId;
            $autoOpenModal = '#editAssessmentItemModal-' . $assessmentItemId;
        }
    }

    $csrfToken = csrf_token('csrf_class_manage_token');
}

$searchTerm = trim((string) ($_GET['q'] ?? ''));
$baseClassSelect = 'SELECT
        c.id,
        c.class_code,
        c.class_name,
        c.section,
        c.subject_code,
        c.subject_name,
        c.schedule,
        c.school_year,
        c.term,
        c.description,
        c.status,
        c.finalized_at,
        c.dean_name,
        c.department,
        c.created_at,
        (
            SELECT COUNT(*)
            FROM class_enrollments ce
            WHERE ce.class_id = c.id AND ce.status = "active"
        ) AS student_count
     FROM classes c
     WHERE c.instructor_id = :instructor_id AND c.status = "active"';

$allClassesStmt = $pdo->prepare($baseClassSelect . ' ORDER BY c.created_at DESC');
$allClassesStmt->execute([':instructor_id' => $instructorId]);
$allClasses = $allClassesStmt->fetchAll();

$classes = $allClasses;

if ($searchTerm !== '') {
    $classesStmt = $pdo->prepare(
        $baseClassSelect . '
         AND (
            c.class_name LIKE :search
            OR c.section LIKE :search
            OR c.subject_name LIKE :search
            OR c.subject_code LIKE :search
            OR c.class_code LIKE :search
         )
         ORDER BY c.created_at DESC'
    );
    $classesStmt->execute([
        ':instructor_id' => $instructorId,
        ':search' => '%' . $searchTerm . '%',
    ]);
    $classes = $classesStmt->fetchAll();
}

$origin = 'http';
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    $origin = 'https';
}
$host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
$baseJoinUrl = $origin . '://' . $host . url_for('pages/student/classes.php?code=');

$requestedClassId = isset($_GET['class_id']) ? (int) $_GET['class_id'] : 0;
$classView = instructor_normalize_class_view((string) ($_GET['view'] ?? 'overview'));
$selectedClass = null;

if ($requestedClassId > 0) {
    foreach ($allClasses as $class) {
        if ((int) $class['id'] === $requestedClassId) {
            $selectedClass = $class;
            break;
        }
    }

    if ($selectedClass === null) {
        redirect_to('pages/instructor/classes.php');
    }
}

$selectedClassId = $selectedClass !== null ? (int) $selectedClass['id'] : null;
$classViewMeta = instructor_class_view_meta($classView);
$activeRoute = $selectedClass !== null ? (string) $classViewMeta['route'] : 'classes';
$pageTitle = 'Classes';
$pageEyebrow = 'Classroom setup';
$pageDescription = 'Create classroom spaces and share a join code or invite link with students.';

if ($selectedClass !== null) {
    $classLabel = instructor_class_label($selectedClass);
    $pageTitle = $classView === 'overview' ? $classLabel : (string) $classViewMeta['label'] . ' - ' . $classLabel;
    $pageEyebrow = 'Class workspace';
    $pageDescription = (string) $classViewMeta['description'];
}

$sidebarRequirementComponents = [];
$sidebarMajorExamCategories = [];

if ($selectedClassId !== null) {
    $activeSidebarComponentId = $classView === 'requirement' ? (int) ($_GET['component'] ?? 0) : 0;
    $activeSidebarExamSlug = $classView === 'major-exam' ? (string) ($_GET['category'] ?? '') : '';

    foreach (get_class_requirement_components($pdo, $selectedClassId) as $component) {
        $component['is_active'] = $activeSidebarComponentId > 0 && (int) $component['id'] === $activeSidebarComponentId;
        $sidebarRequirementComponents[] = $component;
    }

    foreach (get_class_major_exam_categories($pdo, $selectedClassId) as $category) {
        $category['is_active'] = $activeSidebarExamSlug !== '' && (string) $category['slug'] === $activeSidebarExamSlug;
        $sidebarMajorExamCategories[] = $category;
    }
}

$menu = instructor_sidebar_menu($allClasses, $selectedClassId, $sidebarRequirementComponents, $sidebarMajorExamCategories);

function academic_term_options(): array
{
    return [
        'First Semester' => 'First Sem',
        'Intersem' => 'Intersem',
        'Second Semester' => 'Second Sem',
    ];
}

function render_academic_term_options(string $selectedTerm): void
{
    ?>
    <option value="">Select term</option>
    <?php foreach (academic_term_options() as $termValue => $termLabel): ?>
        <option value="<?php echo e($termValue); ?>" <?php echo $selectedTerm === $termValue ? 'selected' : ''; ?>><?php echo e($termLabel); ?></option>
    <?php endforeach; ?>
    <?php if ($selectedTerm !== '' && !array_key_exists($selectedTerm, academic_term_options())): ?>
        <option value="<?php echo e($selectedTerm); ?>" selected><?php echo e($selectedTerm); ?></option>
    <?php endif; ?>
    <?php
}

function school_year_options(string $selectedSchoolYear): array
{
    $currentYear = (int) date('Y');
    $years = [];

    for ($year = $currentYear - 2; $year <= $currentYear + 5; $year++) {
        $years[] = $year . '-' . ($year + 1);
    }

    if ($selectedSchoolYear !== '' && !in_array($selectedSchoolYear, $years, true)) {
        array_unshift($years, $selectedSchoolYear);
    }

    return array_values(array_unique($years));
}

function render_school_year_options(string $selectedSchoolYear): void
{
    ?>
    <option value="">Select school year</option>
    <?php foreach (school_year_options($selectedSchoolYear) as $schoolYear): ?>
        <option value="<?php echo e($schoolYear); ?>" <?php echo $selectedSchoolYear === $schoolYear ? 'selected' : ''; ?>><?php echo e($schoolYear); ?></option>
    <?php endforeach; ?>
    <?php
}

function render_teaching_schedule_fields(array $scheduleData, string $idPrefix): void
{
    $weekdays = attendance_weekdays();
    $slots = $scheduleData['slots'];

    if (empty($slots)) {
        $slots = attendance_schedule_defaults()['slots'];
    }
    ?>
    <div class="teaching-schedule-block">
        <div class="section-heading compact">
            <h2>Teaching Schedule</h2>
            <span>Auto-generates meetings</span>
        </div>

        <div class="form-grid">
            <div class="field">
                <label for="<?php echo e($idPrefix); ?>course_start_date" class="form-label">Course start date</label>
                <input type="date" class="form-control" id="<?php echo e($idPrefix); ?>course_start_date" name="course_start_date" value="<?php echo e((string) $scheduleData['course_start_date']); ?>" required>
            </div>
            <div class="field">
                <label for="<?php echo e($idPrefix); ?>semester_weeks" class="form-label">Semester length (no. of weeks)</label>
                <input type="number" class="form-control" id="<?php echo e($idPrefix); ?>semester_weeks" name="semester_weeks" value="<?php echo e((string) $scheduleData['semester_weeks']); ?>" min="1" max="30" step="1" required>
            </div>
            <div class="field">
                <label for="<?php echo e($idPrefix); ?>meetings_per_week" class="form-label">Meetings per week</label>
                <select class="form-control" id="<?php echo e($idPrefix); ?>meetings_per_week" name="meetings_per_week" data-meetings-per-week required>
                    <?php for ($meetingCount = 1; $meetingCount <= 7; $meetingCount++): ?>
                        <option value="<?php echo e((string) $meetingCount); ?>" <?php echo (int) $scheduleData['meetings_per_week'] === $meetingCount ? 'selected' : ''; ?>><?php echo e((string) $meetingCount); ?></option>
                    <?php endfor; ?>
                </select>
            </div>
        </div>

        <div class="schedule-slot-list" data-schedule-slot-list>
            <?php foreach ($slots as $slot): ?>
                <div class="schedule-slot-row" data-schedule-slot>
                    <div class="field">
                        <label class="form-label">Day of week</label>
                        <select class="form-control" name="meeting_day[]">
                            <?php foreach ($weekdays as $dayValue => $dayLabel): ?>
                                <option value="<?php echo e((string) $dayValue); ?>" <?php echo (int) $slot['day_of_week'] === $dayValue ? 'selected' : ''; ?>><?php echo e($dayLabel); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field">
                        <label class="form-label">Meeting type</label>
                        <input type="text" class="form-control" name="meeting_type[]" value="<?php echo e((string) $slot['meeting_type']); ?>" maxlength="80" placeholder="Lecture">
                    </div>
                    <button class="btn btn-copy btn-danger-soft" type="button" data-remove-schedule-slot aria-label="Remove meeting"><i class="bi bi-trash"></i></button>
                </div>
            <?php endforeach; ?>
        </div>

        <button class="btn btn-copy" type="button" data-add-schedule-slot><i class="bi bi-plus-circle"></i> Add weekly meeting</button>
    </div>
    <?php
}

function render_assessment_config_fields(array $values, string $idPrefix): void
{
    $columns = assessment_setting_columns();
    ?>
    <div class="teaching-schedule-block">
        <div class="section-heading compact">
            <h2>Assessments</h2>
            <span>Optional - can be set later</span>
        </div>

        <div class="form-grid">
            <?php foreach (assessment_types() as $type => $meta): ?>
                <?php $fieldName = $columns[$type]; ?>
                <div class="field">
                    <label for="<?php echo e($idPrefix . $fieldName); ?>" class="form-label">Total <?php echo e(strtolower($meta['plural'])); ?></label>
                    <input type="number" class="form-control" id="<?php echo e($idPrefix . $fieldName); ?>" name="<?php echo e($fieldName); ?>" value="<?php echo e((string) ($values[$type] ?? '')); ?>" min="1" max="200" step="1" placeholder="Leave blank to set later">
                </div>
            <?php endforeach; ?>
        </div>
        <p class="participation-hint"><i class="bi bi-info-circle"></i> Items are generated automatically, can be renamed later, and graded items are never removed automatically.</p>
    </div>
    <?php
}

function render_meeting_form_fields(array $meeting = []): void
{
    $statuses = attendance_statuses();
    $meetingDate = (string) ($meeting['meeting_date'] ?? date('Y-m-d'));
    $meetingType = (string) ($meeting['meeting_type'] ?? 'Lecture');
    $meetingStatus = (string) ($meeting['status'] ?? 'regular');
    $topic = (string) ($meeting['topic'] ?? '');
    ?>
    <div class="form-grid">
        <div class="field">
            <label class="form-label">Date</label>
            <input type="date" class="form-control" name="meeting_date" value="<?php echo e($meetingDate); ?>" required>
        </div>
        <div class="field">
            <label class="form-label">Meeting type</label>
            <input type="text" class="form-control" name="meeting_type" value="<?php echo e($meetingType); ?>" maxlength="80" required>
        </div>
        <div class="field">
            <label class="form-label">Status</label>
            <select class="form-control" name="meeting_status">
                <?php foreach ($statuses as $statusKey => $statusLabel): ?>
                    <option value="<?php echo e($statusKey); ?>" <?php echo $meetingStatus === $statusKey ? 'selected' : ''; ?>><?php echo e($statusLabel); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field field-wide">
            <label class="form-label">Topic</label>
            <input type="text" class="form-control" name="topic" value="<?php echo e($topic); ?>" maxlength="255" placeholder="Optional topic">
        </div>
    </div>
    <?php
}

function student_search_terms(array $student): string
{
    return trim(mb_strtolower((string) ($student['student_name'] ?? '') . ' ' . (string) ($student['student_no'] ?? '')));
}

function render_student_search_bar(string $placeholder = 'Search by name or ID'): void
{
    ?>
    <div class="student-search-bar">
        <div class="search-input-wrap">
            <i class="bi bi-search"></i>
            <input type="text" class="form-control" data-student-search placeholder="<?php echo e($placeholder); ?>" aria-label="Search students by name or ID" autocomplete="off">
        </div>
    </div>
    <?php
}

function render_student_search_empty(): void
{
    ?>
    <div class="student-search-empty" data-student-search-empty hidden>
        <i class="bi bi-search"></i> No students found.
    </div>
    <?php
}

function render_attendance_workspace(PDO $pdo, int $instructorId, array $class, string $csrfToken, array $errors, string $successMessage): void
{
    $classId = (int) $class['id'];
    $schedule = get_class_teaching_schedule($pdo, $classId);
    $meetings = get_class_meetings($pdo, $classId);

    if (empty($meetings)) {
        regenerate_class_meetings($pdo, $classId);
        $meetings = get_class_meetings($pdo, $classId);
    }

    $summary = get_attendance_summary($pdo, $classId);
    $selectedMeetingId = (int) ($_GET['meeting_id'] ?? 0);
    $selectedMeeting = null;
    $meetingSelectionNotice = '';

    foreach ($meetings as $meeting) {
        if ((int) $meeting['id'] === $selectedMeetingId) {
            $selectedMeeting = $meeting;
            break;
        }
    }

    if ($selectedMeeting === null && $selectedMeetingId > 0 && !empty($meetings)) {
        $selectedMeeting = $meetings[0];
        $meetingSelectionNotice = 'The selected meeting was refreshed. Showing the first available meeting instead.';
    }

    $students = $selectedMeeting ? get_enrolled_students_with_attendance($pdo, $classId, (int) $selectedMeeting['id']) : [];
    $recordStatusMeta = attendance_record_status_meta();
    $visualStateMeta = meeting_visual_state_meta();

    $meetingsByWeek = [];
    foreach ($meetings as $meeting) {
        $meetingsByWeek[(int) $meeting['week_number']][] = $meeting;
    }

    $weekKeys = array_keys($meetingsByWeek);
    $currentWeek = attendance_current_week_number($meetings);
    $currentWeekIndex = array_search($currentWeek, $weekKeys, true);
    $currentWeekIndex = $currentWeekIndex === false ? 0 : $currentWeekIndex;
    $lastWeekIndex = max(0, count($weekKeys) - 1);
    $visibleStart = max(0, $currentWeekIndex - 1);
    $visibleEnd = min($lastWeekIndex, $currentWeekIndex + 1);

    if ($selectedMeeting !== null) {
        $selectedWeekIndex = array_search((int) $selectedMeeting['week_number'], $weekKeys, true);

        if ($selectedWeekIndex !== false) {
            $visibleStart = min($visibleStart, $selectedWeekIndex);
            $visibleEnd = max($visibleEnd, $selectedWeekIndex);
        }
    }

    $attentionMeetings = get_meetings_needing_attention($meetings);

    $allEnrolledStudents = get_class_enrolled_students($pdo, $classId);
    $attendanceMatrix = get_class_attendance_matrix($pdo, $classId);
    $studentOverview = build_student_attendance_overview($allEnrolledStudents, $meetings, $attendanceMatrix);
    ?>
    <section class="attendance-layout mt-4">
        <div class="attendance-main">
            <?php if ($successMessage !== ''): ?>
                <div class="alert alert-success" role="alert"><?php echo e($successMessage); ?></div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo e($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($meetingSelectionNotice !== ''): ?>
                <div class="alert alert-warning" role="alert"><?php echo e($meetingSelectionNotice); ?></div>
            <?php endif; ?>

            <div class="section-heading compact">
                <h2>Attendance Overview</h2>
                <button class="btn btn-copy" type="button" data-bs-toggle="modal" data-bs-target="#studentAttendanceModal" data-reset-student-modal>
                    <i class="bi bi-people"></i> View Student Attendance
                </button>
            </div>

            <?php if (!empty($attentionMeetings)): ?>
                <div class="attention-panel">
                    <div class="attention-panel-header">
                        <i class="bi bi-exclamation-triangle-fill"></i>
                        <span><?php echo count($attentionMeetings); ?> past meeting<?php echo count($attentionMeetings) === 1 ? '' : 's'; ?> still need attendance recorded</span>
                    </div>
                    <div class="attention-list">
                        <?php foreach ($attentionMeetings as $meeting): ?>
                            <a class="attention-item" href="<?php echo e(instructor_class_route($classId, 'attendance') . '?meeting_id=' . (int) $meeting['id']); ?>">
                                <span>
                                    <strong><?php echo e(date('M j, Y', strtotime((string) $meeting['meeting_date']))); ?></strong>
                                    <em>Week <?php echo e((string) $meeting['week_number']); ?> &bull; <?php echo e($meeting['meeting_type']); ?><?php echo !empty($meeting['topic']) ? ' &middot; ' . e($meeting['topic']) : ''; ?></em>
                                </span>
                                <span class="meeting-status-badge is-pending"><i class="bi bi-exclamation-circle-fill"></i> Pending</span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="metric-grid attendance-metrics">
                <article class="metric-card tone-emerald">
                    <div class="metric-icon"><i class="bi bi-percent"></i></div>
                    <div>
                        <div class="metric-label">Attendance rate</div>
                        <div class="metric-value"><?php echo e((string) $summary['attendance_rate']); ?>%</div>
                        <div class="metric-note">Present, late, and excused over saved records.</div>
                    </div>
                </article>
                <article class="metric-card">
                    <div class="metric-icon"><i class="bi bi-calendar2-week"></i></div>
                    <div>
                        <div class="metric-label">Total planned meetings</div>
                        <div class="metric-value"><?php echo e((string) $summary['total_planned']); ?></div>
                        <div class="metric-note"><?php echo e((string) $schedule['semester_weeks']); ?> weeks planned.</div>
                    </div>
                </article>
                <article class="metric-card tone-indigo">
                    <div class="metric-icon"><i class="bi bi-check2-square"></i></div>
                    <div>
                        <div class="metric-label">Counted meetings</div>
                        <div class="metric-value"><?php echo e((string) $summary['counted']); ?></div>
                        <div class="metric-note">Regular meetings only.</div>
                    </div>
                </article>
                <article class="metric-card tone-amber">
                    <div class="metric-icon"><i class="bi bi-check-circle"></i></div>
                    <div>
                        <div class="metric-label">Completed meetings</div>
                        <div class="metric-value"><?php echo e((string) $summary['completed']); ?></div>
                        <div class="metric-note">Regular meetings with saved sheets.</div>
                    </div>
                </article>
                <article class="metric-card">
                    <div class="metric-icon"><i class="bi bi-hourglass-split"></i></div>
                    <div>
                        <div class="metric-label">Remaining meetings</div>
                        <div class="metric-value"><?php echo e((string) $summary['remaining']); ?></div>
                        <div class="metric-note">Counted meetings still unsaved.</div>
                    </div>
                </article>
            </div>

            <section class="class-section mt-4">
                <div class="section-heading">
                    <h2>Generated Meeting Schedule</h2>
                    <button class="btn btn-classaide" type="button" data-bs-toggle="modal" data-bs-target="#addMeetingModal">
                        <i class="bi bi-plus-circle"></i> Add meeting
                    </button>
                </div>

                <?php if (empty($meetingsByWeek)): ?>
                    <div class="empty-state large">
                        <i class="bi bi-calendar2-week"></i>
                        <span>No meetings generated yet. Update the teaching schedule to generate planned meetings.</span>
                    </div>
                <?php else: ?>
                    <div class="meeting-week-nav">
                        <button class="btn btn-copy" type="button" data-load-previous-weeks><i class="bi bi-chevron-up"></i> Load previous weeks</button>
                        <span class="meeting-week-range-label" data-week-range-label></span>
                        <button class="btn btn-copy" type="button" data-load-more-weeks>Load more weeks <i class="bi bi-chevron-down"></i></button>
                    </div>
                    <div class="meeting-week-list" data-meeting-weeks data-visible-start="<?php echo e((string) $visibleStart); ?>" data-visible-end="<?php echo e((string) $visibleEnd); ?>">
                        <?php foreach (array_values($meetingsByWeek) as $weekIndex => $weekMeetings): ?>
                            <?php $weekNumber = (int) $weekMeetings[0]['week_number']; ?>
                            <div class="meeting-week" data-week-index="<?php echo e((string) $weekIndex); ?>" data-week-number="<?php echo e((string) $weekNumber); ?>">
                                <h3>
                                    Week <?php echo e((string) $weekNumber); ?>
                                    <?php if ($weekNumber === $currentWeek): ?><span class="current-week-flag">Current</span><?php endif; ?>
                                </h3>
                                <div class="meeting-list">
                                    <?php foreach ($weekMeetings as $meeting): ?>
                                        <?php
                                        $isSelected = $selectedMeeting && (int) $selectedMeeting['id'] === (int) $meeting['id'];
                                        $dateLabel = date('M j', strtotime((string) $meeting['meeting_date']));
                                        $statusLabel = attendance_statuses()[$meeting['status']] ?? 'Regular';
                                        $visualState = meeting_visual_state($meeting);
                                        $visualMeta = $visualStateMeta[$visualState];
                                        $isInactiveMeeting = in_array($visualState, ['holiday', 'cancelled'], true);
                                        ?>
                                        <article class="meeting-item <?php echo $isSelected ? 'active' : ''; ?> <?php echo $isInactiveMeeting ? 'is-inactive' : ''; ?>">
                                            <div>
                                                <strong><?php echo e($dateLabel); ?> &bull; <?php echo e($meeting['meeting_type']); ?></strong>
                                                <span>
                                                    <?php echo e($statusLabel); ?><?php echo !empty($meeting['topic']) ? ' &middot; ' . e($meeting['topic']) : ''; ?>
                                                </span>
                                                <span class="meeting-status-badge is-<?php echo e($visualState); ?>">
                                                    <i class="bi <?php echo e($visualMeta['icon']); ?>"></i> <?php echo e($visualMeta['label']); ?>
                                                </span>
                                            </div>
                                            <div class="meeting-actions">
                                                <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'attendance') . '?meeting_id=' . (int) $meeting['id']); ?>"><i class="bi bi-card-checklist"></i> Sheet</a>
                                                <button class="btn btn-copy" type="button" data-bs-toggle="modal" data-bs-target="#editMeetingModal-<?php echo e((string) $meeting['id']); ?>"><i class="bi bi-pencil-square"></i> Edit</button>
                                            </div>
                                        </article>

                                        <div class="modal fade" id="editMeetingModal-<?php echo e((string) $meeting['id']); ?>" tabindex="-1" aria-labelledby="editMeetingModalLabel-<?php echo e((string) $meeting['id']); ?>" aria-hidden="true">
                                            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                                                <div class="modal-content">
                                                    <div class="modal-header">
                                                        <div>
                                                            <h2 class="modal-title h5" id="editMeetingModalLabel-<?php echo e((string) $meeting['id']); ?>">Edit Meeting</h2>
                                                            <p class="mb-0 text-secondary small">Changes affect this meeting only and keep existing attendance records attached.</p>
                                                        </div>
                                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                                    </div>
                                                    <form method="post" action="<?php echo e(instructor_class_route($classId, 'attendance') . '?meeting_id=' . (int) $meeting['id']); ?>" novalidate>
                                                        <div class="modal-body">
                                                            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                                                            <input type="hidden" name="class_action" value="meeting_save">
                                                            <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                                                            <input type="hidden" name="meeting_id" value="<?php echo e((string) $meeting['id']); ?>">
                                                            <?php render_meeting_form_fields($meeting); ?>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" class="btn btn-copy" data-bs-dismiss="modal">Cancel</button>
                                                            <button type="submit" class="btn btn-classaide"><i class="bi bi-check2-circle"></i> Save meeting</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <aside class="attendance-sheet-panel">
            <?php if (!$selectedMeeting): ?>
                <div class="section-heading">
                    <h2>Attendance Sheet</h2>
                    <span>Select meeting</span>
                </div>
                <div class="empty-state large">
                    <i class="bi bi-card-checklist"></i>
                    <span>Select a meeting to take attendance.</span>
                </div>
            <?php else: ?>
                <div class="section-heading">
                    <h2><?php echo e(date('M j, Y', strtotime((string) $selectedMeeting['meeting_date']))); ?></h2>
                    <span><?php echo e($selectedMeeting['meeting_type']); ?></span>
                </div>
                <div class="attendance-sheet-meta">
                    <span><i class="bi bi-tag"></i><?php echo e(attendance_statuses()[$selectedMeeting['status']] ?? 'Regular'); ?></span>
                    <span><i class="bi bi-journal-text"></i><?php echo e($selectedMeeting['topic'] ?: 'No topic'); ?></span>
                </div>
                <form method="post" action="<?php echo e(instructor_class_route($classId, 'attendance') . '?meeting_id=' . (int) $selectedMeeting['id']); ?>" data-attendance-sheet>
                    <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                    <input type="hidden" name="class_action" value="attendance_save">
                    <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                    <input type="hidden" name="meeting_id" value="<?php echo e((string) $selectedMeeting['id']); ?>">

                    <button class="btn btn-copy w-100 mb-3" type="button" data-mark-all-present><i class="bi bi-check2-all"></i> Mark all present</button>

                    <?php if (empty($students)): ?>
                        <div class="empty-state large">
                            <i class="bi bi-people"></i>
                            <span>No enrolled students yet.</span>
                        </div>
                    <?php else: ?>
                        <div data-student-search-scope>
                            <?php render_student_search_bar(); ?>
                            <div class="attendance-student-list" data-student-search-list>
                                <?php foreach ($students as $student): ?>
                                    <?php $currentStatus = (string) $student['attendance_status']; ?>
                                    <div class="attendance-student-row" data-search-terms="<?php echo e(student_search_terms($student)); ?>">
                                        <span class="attendance-student-identity">
                                            <strong><?php echo e($student['student_name']); ?></strong>
                                            <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                        </span>
                                        <span class="attendance-status-field">
                                            <select class="form-control attendance-status-select status-<?php echo e($currentStatus); ?>" name="attendance[<?php echo e((string) $student['id']); ?>]" data-attendance-status aria-label="Attendance status for <?php echo e($student['student_name']); ?>">
                                                <?php foreach ($recordStatusMeta as $statusKey => $statusMeta): ?>
                                                    <option value="<?php echo e($statusKey); ?>" <?php echo $currentStatus === $statusKey ? 'selected' : ''; ?>><?php echo e($statusMeta['label']); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php render_student_search_empty(); ?>
                        </div>
                        <button class="btn btn-classaide w-100 mt-3" type="submit"><i class="bi bi-save"></i> Save attendance</button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
        </aside>
    </section>

    <div class="modal fade" id="addMeetingModal" tabindex="-1" aria-labelledby="addMeetingModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5" id="addMeetingModalLabel">Add Meeting</h2>
                        <p class="mb-0 text-secondary small">Extra meetings are added without changing the generated teaching schedule.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" action="<?php echo e(instructor_class_route($classId, 'attendance')); ?>" novalidate>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                        <input type="hidden" name="class_action" value="meeting_add">
                        <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                        <?php render_meeting_form_fields(); ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-copy" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-classaide"><i class="bi bi-plus-circle"></i> Add meeting</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php render_student_attendance_modal($classId, $studentOverview, $meetings, $attendanceMatrix, $recordStatusMeta, $visualStateMeta); ?>
    <?php
}

function render_student_attendance_modal(int $classId, array $studentOverview, array $meetings, array $attendanceMatrix, array $recordStatusMeta, array $visualStateMeta): void
{
    ?>
    <div class="modal fade" id="studentAttendanceModal" tabindex="-1" aria-labelledby="studentAttendanceModalLabel" aria-hidden="true" data-student-history-modal>
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5" id="studentAttendanceModalLabel">Student Attendance</h2>
                        <p class="mb-0 text-secondary small" data-student-modal-subtitle>Select a student to view their complete attendance history.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="student-attendance-panel is-active" data-student-panel="list">
                        <?php if (empty($studentOverview)): ?>
                            <div class="empty-state large">
                                <i class="bi bi-people"></i>
                                <span>No enrolled students yet.</span>
                            </div>
                        <?php else: ?>
                            <div data-student-search-scope>
                            <?php render_student_search_bar(); ?>
                            <div class="student-overview-list" data-student-search-list>
                                <?php foreach ($studentOverview as $student): ?>
                                    <button type="button" class="student-overview-row" data-student-select="<?php echo e((string) $student['id']); ?>" data-search-terms="<?php echo e(student_search_terms($student)); ?>">
                                        <span class="student-overview-identity">
                                            <strong><?php echo e($student['student_name']); ?></strong>
                                            <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                        </span>
                                        <span class="student-overview-rate">
                                            <?php if ($student['rate'] === null): ?>
                                                <span class="status-pill small tone-slate">No records yet</span>
                                            <?php else: ?>
                                                <span class="status-pill small <?php echo $student['rate'] >= 75 ? 'tone-emerald' : ($student['rate'] >= 50 ? 'tone-amber' : 'tone-rose'); ?>"><?php echo e((string) $student['rate']); ?>% attendance</span>
                                                <small><?php echo e((string) $student['attended']); ?> / <?php echo e((string) $student['total']); ?> meetings</small>
                                            <?php endif; ?>
                                        </span>
                                        <i class="bi bi-chevron-right"></i>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                            <?php render_student_search_empty(); ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php foreach ($studentOverview as $student): ?>
                        <?php $history = build_student_meeting_history($meetings, $attendanceMatrix, (int) $student['id']); ?>
                        <div class="student-attendance-panel" data-student-panel="detail" data-student-id="<?php echo e((string) $student['id']); ?>">
                            <button type="button" class="btn btn-copy mb-3" data-student-back><i class="bi bi-arrow-left"></i> All students</button>

                            <div class="student-detail-header">
                                <div>
                                    <strong><?php echo e($student['student_name']); ?></strong>
                                    <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                </div>
                                <?php if ($student['rate'] === null): ?>
                                    <span class="status-pill tone-slate">No records yet</span>
                                <?php else: ?>
                                    <span class="status-pill <?php echo $student['rate'] >= 75 ? 'tone-emerald' : ($student['rate'] >= 50 ? 'tone-amber' : 'tone-rose'); ?>"><?php echo e((string) $student['rate']); ?>% attendance rate</span>
                                <?php endif; ?>
                            </div>

                            <?php if (empty($history)): ?>
                                <div class="empty-state large">
                                    <i class="bi bi-calendar2-week"></i>
                                    <span>No meetings recorded yet.</span>
                                </div>
                            <?php else: ?>
                                <div class="student-history-list">
                                    <?php foreach ($history as $entry): ?>
                                        <?php
                                        $meeting = $entry['meeting'];
                                        $status = $entry['status'];
                                        $dateLabel = date('M j, Y', strtotime((string) $meeting['meeting_date']));
                                        ?>
                                        <div class="student-history-row">
                                            <span>
                                                <strong><?php echo e($dateLabel); ?></strong>
                                                <small>Week <?php echo e((string) $meeting['week_number']); ?> &bull; <?php echo e($meeting['meeting_type']); ?></small>
                                            </span>
                                            <?php if ($meeting['status'] !== 'regular'): ?>
                                                <span class="meeting-status-badge is-<?php echo e((string) $meeting['status']); ?>">
                                                    <i class="bi <?php echo e($visualStateMeta[$meeting['status']]['icon'] ?? 'bi-info-circle'); ?>"></i> <?php echo e($visualStateMeta[$meeting['status']]['label'] ?? ucfirst((string) $meeting['status'])); ?>
                                                </span>
                                            <?php elseif ($status === null): ?>
                                                <span class="status-pill small tone-slate">Not recorded</span>
                                            <?php else: ?>
                                                <span class="status-pill small status-<?php echo e($status); ?>">
                                                    <i class="bi <?php echo e($recordStatusMeta[$status]['icon'] ?? 'bi-info-circle'); ?>"></i> <?php echo e($recordStatusMeta[$status]['label'] ?? ucfirst($status)); ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function render_participation_workspace(PDO $pdo, int $instructorId, array $class, string $csrfToken, array $errors, string $successMessage): void
{
    $classId = (int) $class['id'];
    $meetings = get_class_meetings($pdo, $classId);

    if (empty($meetings)) {
        regenerate_class_meetings($pdo, $classId);
        $meetings = get_class_meetings($pdo, $classId);
    }

    $participationCounts = get_participation_counts($pdo, $classId);
    foreach ($meetings as $index => $meeting) {
        $meetings[$index]['participation_count'] = $participationCounts[(int) $meeting['id']] ?? 0;
    }

    $summary = get_participation_summary($pdo, $classId);
    $maxScore = participation_max_score();
    $visualStateMeta = meeting_visual_state_meta();

    $selectedMeetingId = (int) ($_GET['meeting_id'] ?? 0);
    $selectedMeeting = null;
    $meetingSelectionNotice = '';

    foreach ($meetings as $meeting) {
        if ((int) $meeting['id'] === $selectedMeetingId) {
            $selectedMeeting = $meeting;
            break;
        }
    }

    if ($selectedMeeting === null && $selectedMeetingId > 0 && !empty($meetings)) {
        $selectedMeeting = $meetings[0];
        $meetingSelectionNotice = 'The selected meeting was refreshed. Showing the first available meeting instead.';
    }

    $students = $selectedMeeting ? get_students_with_participation($pdo, $classId, (int) $selectedMeeting['id']) : [];

    // Build the picker dataset for the selected meeting.
    $pickerStudents = [];
    foreach ($students as $student) {
        $pickerStudents[] = [
            'id' => (int) $student['id'],
            'name' => (string) $student['student_name'],
            'student_no' => (string) ($student['student_no'] ?? ''),
            'absent' => ($student['attendance_status'] ?? null) === 'absent',
            'graded' => $student['participation_score'] !== null,
        ];
    }

    $meetingsByWeek = [];
    foreach ($meetings as $meeting) {
        $meetingsByWeek[(int) $meeting['week_number']][] = $meeting;
    }

    $weekKeys = array_keys($meetingsByWeek);
    $currentWeek = attendance_current_week_number($meetings);
    $currentWeekIndex = array_search($currentWeek, $weekKeys, true);
    $currentWeekIndex = $currentWeekIndex === false ? 0 : $currentWeekIndex;
    $lastWeekIndex = max(0, count($weekKeys) - 1);
    $visibleStart = max(0, $currentWeekIndex - 1);
    $visibleEnd = min($lastWeekIndex, $currentWeekIndex + 1);

    if ($selectedMeeting !== null) {
        $selectedWeekIndex = array_search((int) $selectedMeeting['week_number'], $weekKeys, true);

        if ($selectedWeekIndex !== false) {
            $visibleStart = min($visibleStart, $selectedWeekIndex);
            $visibleEnd = max($visibleEnd, $selectedWeekIndex);
        }
    }

    $allEnrolledStudents = get_class_enrolled_students($pdo, $classId);
    $participationMatrix = get_class_participation_matrix($pdo, $classId);
    $studentOverview = build_student_participation_overview($allEnrolledStudents, $meetings, $participationMatrix);
    ?>
    <section class="attendance-layout mt-4">
        <div class="attendance-main">
            <?php if ($successMessage !== ''): ?>
                <div class="alert alert-success" role="alert"><?php echo e($successMessage); ?></div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo e($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($meetingSelectionNotice !== ''): ?>
                <div class="alert alert-warning" role="alert"><?php echo e($meetingSelectionNotice); ?></div>
            <?php endif; ?>

            <div class="section-heading compact">
                <h2>Participation Overview</h2>
                <button class="btn btn-copy" type="button" data-bs-toggle="modal" data-bs-target="#studentParticipationModal" data-reset-student-modal>
                    <i class="bi bi-people"></i> View Student Participation
                </button>
            </div>

            <div class="metric-grid attendance-metrics">
                <article class="metric-card tone-emerald">
                    <div class="metric-icon"><i class="bi bi-star-half"></i></div>
                    <div>
                        <div class="metric-label">Average score</div>
                        <div class="metric-value"><?php echo e((string) $summary['avg_score']); ?></div>
                        <div class="metric-note">Out of <?php echo e((string) $maxScore); ?> across all records.</div>
                    </div>
                </article>
                <article class="metric-card tone-indigo">
                    <div class="metric-icon"><i class="bi bi-hand-index-thumb"></i></div>
                    <div>
                        <div class="metric-label">Total participations</div>
                        <div class="metric-value"><?php echo e((string) $summary['total_records']); ?></div>
                        <div class="metric-note">Recorded across all meetings.</div>
                    </div>
                </article>
                <article class="metric-card tone-amber">
                    <div class="metric-icon"><i class="bi bi-people"></i></div>
                    <div>
                        <div class="metric-label">Students participating</div>
                        <div class="metric-value"><?php echo e((string) $summary['coverage']); ?>%</div>
                        <div class="metric-note"><?php echo e((string) $summary['active_participants']); ?> of <?php echo e((string) $summary['enrolled']); ?> students.</div>
                    </div>
                </article>
                <article class="metric-card">
                    <div class="metric-icon"><i class="bi bi-calendar2-check"></i></div>
                    <div>
                        <div class="metric-label">Sessions recorded</div>
                        <div class="metric-value"><?php echo e((string) $summary['sessions_recorded']); ?></div>
                        <div class="metric-note">Of <?php echo e((string) $summary['counted_meetings']); ?> regular meetings.</div>
                    </div>
                </article>
                <article class="metric-card">
                    <div class="metric-icon"><i class="bi bi-hourglass-split"></i></div>
                    <div>
                        <div class="metric-label">Pending sessions</div>
                        <div class="metric-value"><?php echo e((string) max(0, (int) $summary['counted_meetings'] - (int) $summary['sessions_recorded'])); ?></div>
                        <div class="metric-note">Regular meetings without participation.</div>
                    </div>
                </article>
            </div>

            <section class="class-section mt-4">
                <div class="section-heading">
                    <h2>Participation Sessions</h2>
                    <span>Grouped by week</span>
                </div>

                <?php if (empty($meetingsByWeek)): ?>
                    <div class="empty-state large">
                        <i class="bi bi-calendar2-week"></i>
                        <span>No meetings generated yet. Update the teaching schedule to generate meetings.</span>
                    </div>
                <?php else: ?>
                    <div class="meeting-week-nav">
                        <button class="btn btn-copy" type="button" data-load-previous-weeks><i class="bi bi-chevron-up"></i> Load previous weeks</button>
                        <span class="meeting-week-range-label" data-week-range-label></span>
                        <button class="btn btn-copy" type="button" data-load-more-weeks>Load more weeks <i class="bi bi-chevron-down"></i></button>
                    </div>
                    <div class="meeting-week-list" data-meeting-weeks data-visible-start="<?php echo e((string) $visibleStart); ?>" data-visible-end="<?php echo e((string) $visibleEnd); ?>">
                        <?php foreach (array_values($meetingsByWeek) as $weekIndex => $weekMeetings): ?>
                            <?php $weekNumber = (int) $weekMeetings[0]['week_number']; ?>
                            <div class="meeting-week" data-week-index="<?php echo e((string) $weekIndex); ?>" data-week-number="<?php echo e((string) $weekNumber); ?>">
                                <h3>
                                    Week <?php echo e((string) $weekNumber); ?>
                                    <?php if ($weekNumber === $currentWeek): ?><span class="current-week-flag">Current</span><?php endif; ?>
                                </h3>
                                <div class="meeting-list">
                                    <?php foreach ($weekMeetings as $meeting): ?>
                                        <?php
                                        $isSelected = $selectedMeeting && (int) $selectedMeeting['id'] === (int) $meeting['id'];
                                        $dateLabel = date('M j', strtotime((string) $meeting['meeting_date']));
                                        $statusLabel = attendance_statuses()[$meeting['status']] ?? 'Regular';
                                        $participationCount = (int) $meeting['participation_count'];
                                        $isInactiveMeeting = in_array($meeting['status'], ['holiday', 'cancelled'], true);
                                        ?>
                                        <article class="meeting-item <?php echo $isSelected ? 'active' : ''; ?> <?php echo $isInactiveMeeting ? 'is-inactive' : ''; ?>">
                                            <div>
                                                <strong><?php echo e($dateLabel); ?> &bull; <?php echo e($meeting['meeting_type']); ?></strong>
                                                <span>
                                                    <?php echo e($statusLabel); ?><?php echo !empty($meeting['topic']) ? ' &middot; ' . e($meeting['topic']) : ''; ?>
                                                </span>
                                                <?php if ($participationCount > 0): ?>
                                                    <span class="meeting-status-badge is-completed"><i class="bi bi-check-circle-fill"></i> <?php echo e((string) $participationCount); ?> recorded</span>
                                                <?php elseif ($isInactiveMeeting): ?>
                                                    <span class="meeting-status-badge is-<?php echo e((string) $meeting['status']); ?>"><i class="bi <?php echo e($visualStateMeta[$meeting['status']]['icon']); ?>"></i> <?php echo e($visualStateMeta[$meeting['status']]['label']); ?></span>
                                                <?php elseif ((string) $meeting['meeting_date'] > date('Y-m-d')): ?>
                                                    <span class="meeting-status-badge is-upcoming"><i class="bi bi-calendar2-week"></i> Upcoming</span>
                                                <?php else: ?>
                                                    <span class="meeting-status-badge is-pending"><i class="bi bi-dash-circle"></i> None yet</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="meeting-actions">
                                                <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'participation') . '?meeting_id=' . (int) $meeting['id']); ?>"><i class="bi bi-chat-square-text"></i> Sheet</a>
                                            </div>
                                        </article>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <aside class="attendance-sheet-panel">
            <?php if (!$selectedMeeting): ?>
                <div class="section-heading">
                    <h2>Participation Sheet</h2>
                    <span>Select meeting</span>
                </div>
                <div class="empty-state large">
                    <i class="bi bi-chat-square-text"></i>
                    <span>Select a meeting to record participation.</span>
                </div>
            <?php else: ?>
                <div class="section-heading">
                    <h2><?php echo e(date('M j, Y', strtotime((string) $selectedMeeting['meeting_date']))); ?></h2>
                    <span><?php echo e($selectedMeeting['meeting_type']); ?></span>
                </div>
                <div class="attendance-sheet-meta">
                    <span><i class="bi bi-tag"></i><?php echo e(attendance_statuses()[$selectedMeeting['status']] ?? 'Regular'); ?></span>
                    <span><i class="bi bi-journal-text"></i><?php echo e($selectedMeeting['topic'] ?: 'No topic'); ?></span>
                </div>

                <?php if (empty($students)): ?>
                    <div class="empty-state large">
                        <i class="bi bi-people"></i>
                        <span>No enrolled students yet.</span>
                    </div>
                <?php else: ?>
                    <button class="btn btn-classaide w-100 mb-3" type="button" data-bs-toggle="modal" data-bs-target="#studentPickerModal">
                        <i class="bi bi-shuffle"></i> Pick Student
                    </button>

                    <form method="post" action="<?php echo e(instructor_class_route($classId, 'participation') . '?meeting_id=' . (int) $selectedMeeting['id']); ?>" data-participation-sheet>
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                        <input type="hidden" name="class_action" value="participation_save">
                        <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                        <input type="hidden" name="meeting_id" value="<?php echo e((string) $selectedMeeting['id']); ?>">

                        <div data-student-search-scope>
                            <?php render_student_search_bar(); ?>
                            <div class="participation-student-list" data-student-search-list>
                                <?php foreach ($students as $student): ?>
                                    <?php
                                    $isAbsent = ($student['attendance_status'] ?? null) === 'absent';
                                    $scoreValue = $student['participation_score'] !== null ? format_score($student['participation_score']) : '';
                                    ?>
                                    <div class="participation-student-row <?php echo $isAbsent ? 'is-absent' : ''; ?>" data-participation-student="<?php echo e((string) $student['id']); ?>" data-search-terms="<?php echo e(student_search_terms($student)); ?>">
                                        <span class="participation-student-identity">
                                            <strong><?php echo e($student['student_name']); ?></strong>
                                            <small>
                                                <?php echo e($student['student_no'] ?: 'No student number'); ?>
                                                <?php if ($isAbsent): ?><span class="status-pill small status-absent">Absent</span><?php endif; ?>
                                            </small>
                                        </span>
                                        <span class="participation-score-field">
                                            <input type="number" class="form-control" name="participation[<?php echo e((string) $student['id']); ?>]" value="<?php echo e($scoreValue); ?>" min="0" max="<?php echo e((string) $maxScore); ?>" step="0.5" placeholder="—" data-participation-score aria-label="Participation score for <?php echo e($student['student_name']); ?>">
                                            <input type="hidden" name="participation_remarks[<?php echo e((string) $student['id']); ?>]" value="<?php echo e((string) ($student['participation_remarks'] ?? '')); ?>" data-participation-remark>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php render_student_search_empty(); ?>
                        </div>
                        <p class="participation-hint"><i class="bi bi-info-circle"></i> Leave a score blank to clear that student's record. Max <?php echo e((string) $maxScore); ?>.</p>
                        <button class="btn btn-classaide w-100 mt-2" type="submit"><i class="bi bi-save"></i> Save participation</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </aside>
    </section>

    <?php if ($selectedMeeting && !empty($students)): ?>
        <?php render_student_picker_modal($selectedMeeting, $pickerStudents, $maxScore); ?>
    <?php endif; ?>

    <?php render_student_participation_modal($classId, $studentOverview, $meetings, $participationMatrix, $visualStateMeta, $maxScore); ?>
    <?php
}

function render_student_picker_modal(array $meeting, array $pickerStudents, int $maxScore, string $markLabel = 'participation'): void
{
    ?>
    <div class="modal fade" id="studentPickerModal" tabindex="-1" aria-labelledby="studentPickerModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content" data-student-picker data-picker-students='<?php echo e(json_encode($pickerStudents, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP)); ?>' data-picker-max="<?php echo e((string) $maxScore); ?>">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5" id="studentPickerModalLabel">Pick a Student</h2>
                        <p class="mb-0 text-secondary small">Random recitation picker for <?php echo e(date('M j, Y', strtotime((string) $meeting['meeting_date']))); ?>.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="picker-settings">
                        <div class="picker-mode" role="radiogroup" aria-label="Picker mode">
                            <label class="picker-mode-option">
                                <input type="radio" name="picker_mode" value="random" checked data-picker-mode>
                                <span><i class="bi bi-shuffle"></i> Completely Random</span>
                            </label>
                            <label class="picker-mode-option">
                                <input type="radio" name="picker_mode" value="criteria" data-picker-mode>
                                <span><i class="bi bi-funnel"></i> Criteria-based</span>
                            </label>
                        </div>
                        <div class="picker-criteria" data-picker-criteria>
                            <label class="picker-check">
                                <input type="checkbox" data-picker-option="preventDuplicates" checked>
                                <span>Prevent duplicate picks this meeting</span>
                            </label>
                            <label class="picker-check" data-picker-criteria-only>
                                <input type="checkbox" data-picker-option="excludeAbsent">
                                <span>Exclude absent students</span>
                            </label>
                            <label class="picker-check" data-picker-criteria-only>
                                <input type="checkbox" data-picker-option="excludeGraded">
                                <span>Exclude students already graded</span>
                            </label>
                        </div>
                    </div>

                    <div class="picker-spotlight" data-picker-spotlight>
                        <div class="picker-spotlight-empty" data-picker-empty>
                            <i class="bi bi-dice-5"></i>
                            <span>Press <strong>Pick Student</strong> to choose someone.</span>
                        </div>
                        <div class="picker-spotlight-result" data-picker-result hidden>
                            <div class="picker-avatar" data-picker-avatar></div>
                            <div class="picker-selected-name" data-picker-name></div>
                            <div class="picker-selected-no" data-picker-no></div>
                            <div class="picker-mark-row">
                                <input type="number" class="form-control" min="0" max="<?php echo e((string) $maxScore); ?>" step="0.5" placeholder="Score" data-picker-score>
                                <button type="button" class="btn btn-classaide" data-picker-mark><i class="bi bi-check2-circle"></i> Mark <?php echo e($markLabel); ?></button>
                            </div>
                            <div class="picker-mark-note" data-picker-marknote hidden></div>
                        </div>
                    </div>

                    <div class="picker-pool-note" data-picker-poolnote></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-copy" data-bs-dismiss="modal">Done</button>
                    <button type="button" class="btn btn-copy" data-picker-refresh><i class="bi bi-arrow-clockwise"></i> Refresh Picks</button>
                    <button type="button" class="btn btn-classaide" data-picker-pick><i class="bi bi-shuffle"></i> Pick Student</button>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function render_student_participation_modal(int $classId, array $studentOverview, array $meetings, array $participationMatrix, array $visualStateMeta, int $maxScore): void
{
    ?>
    <div class="modal fade" id="studentParticipationModal" tabindex="-1" aria-labelledby="studentParticipationModalLabel" aria-hidden="true" data-student-history-modal>
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5" id="studentParticipationModalLabel">Student Participation</h2>
                        <p class="mb-0 text-secondary small">Select a student to view their full participation history.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="student-attendance-panel is-active" data-student-panel="list">
                        <?php if (empty($studentOverview)): ?>
                            <div class="empty-state large">
                                <i class="bi bi-people"></i>
                                <span>No enrolled students yet.</span>
                            </div>
                        <?php else: ?>
                            <div data-student-search-scope>
                            <?php render_student_search_bar(); ?>
                            <div class="student-overview-list" data-student-search-list>
                                <?php foreach ($studentOverview as $student): ?>
                                    <button type="button" class="student-overview-row" data-student-select="<?php echo e((string) $student['id']); ?>" data-search-terms="<?php echo e(student_search_terms($student)); ?>">
                                        <span class="student-overview-identity">
                                            <strong><?php echo e($student['student_name']); ?></strong>
                                            <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                        </span>
                                        <span class="student-overview-rate">
                                            <?php if ($student['average'] === null): ?>
                                                <span class="status-pill small tone-slate">No records yet</span>
                                            <?php else: ?>
                                                <span class="status-pill small tone-indigo">Avg <?php echo e((string) $student['average']); ?></span>
                                                <small><?php echo e((string) $student['times']); ?> time<?php echo $student['times'] === 1 ? '' : 's'; ?> &middot; total <?php echo e((string) (float) $student['total']); ?></small>
                                            <?php endif; ?>
                                        </span>
                                        <i class="bi bi-chevron-right"></i>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                            <?php render_student_search_empty(); ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php foreach ($studentOverview as $student): ?>
                        <?php $history = build_student_participation_history($meetings, $participationMatrix, (int) $student['id']); ?>
                        <div class="student-attendance-panel" data-student-panel="detail" data-student-id="<?php echo e((string) $student['id']); ?>">
                            <button type="button" class="btn btn-copy mb-3" data-student-back><i class="bi bi-arrow-left"></i> All students</button>

                            <div class="student-detail-header">
                                <div>
                                    <strong><?php echo e($student['student_name']); ?></strong>
                                    <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                </div>
                                <div class="student-detail-stats">
                                    <?php if ($student['average'] === null): ?>
                                        <span class="status-pill tone-slate">No records yet</span>
                                    <?php else: ?>
                                        <span class="status-pill tone-indigo">Avg <?php echo e((string) $student['average']); ?> / <?php echo e((string) $maxScore); ?></span>
                                        <span class="status-pill tone-emerald"><?php echo e((string) $student['times']); ?> participation<?php echo $student['times'] === 1 ? '' : 's'; ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php
                            $recorded = array_values(array_filter($history, static fn ($entry) => $entry['entry'] !== null));
                            ?>
                            <?php if (empty($recorded)): ?>
                                <div class="empty-state large">
                                    <i class="bi bi-chat-square-text"></i>
                                    <span>No participation recorded yet.</span>
                                </div>
                            <?php else: ?>
                                <div class="student-history-list">
                                    <?php foreach ($recorded as $entry): ?>
                                        <?php
                                        $meeting = $entry['meeting'];
                                        $dateLabel = date('M j, Y', strtotime((string) $meeting['meeting_date']));
                                        $scoreText = format_score($entry['entry']['score']);
                                        $scoreText = $scoreText === '' ? '0' : $scoreText;
                                        ?>
                                        <div class="student-history-row">
                                            <span>
                                                <strong><?php echo e($dateLabel); ?></strong>
                                                <small>
                                                    Week <?php echo e((string) $meeting['week_number']); ?> &bull; <?php echo e($meeting['meeting_type']); ?>
                                                    <?php echo !empty($entry['entry']['remarks']) ? ' &middot; ' . e((string) $entry['entry']['remarks']) : ''; ?>
                                                </small>
                                            </span>
                                            <span class="status-pill small tone-indigo"><?php echo e($scoreText); ?> / <?php echo e((string) $maxScore); ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function render_requirement_component_workspace(PDO $pdo, int $instructorId, array $class, string $csrfToken, array $errors, string $successMessage, array $component): void
{
    $classId = (int) $class['id'];
    $componentId = (int) $component['id'];
    $meetings = get_class_meetings($pdo, $classId);

    if (empty($meetings)) {
        regenerate_class_meetings($pdo, $classId);
        $meetings = get_class_meetings($pdo, $classId);
    }

    $componentCounts = get_requirement_component_counts($pdo, $componentId, $classId);
    foreach ($meetings as $index => $meeting) {
        $meetings[$index]['component_count'] = $componentCounts[(int) $meeting['id']] ?? 0;
    }

    $summary = get_requirement_component_summary($pdo, $classId, $componentId);
    $maxScore = (float) $component['max_score'];
    $maxScoreLabel = format_score($maxScore);
    $visualStateMeta = meeting_visual_state_meta();

    $selectedMeetingId = (int) ($_GET['meeting_id'] ?? 0);
    $selectedMeeting = null;
    $meetingSelectionNotice = '';

    foreach ($meetings as $meeting) {
        if ((int) $meeting['id'] === $selectedMeetingId) {
            $selectedMeeting = $meeting;
            break;
        }
    }

    if ($selectedMeeting === null && $selectedMeetingId > 0 && !empty($meetings)) {
        $selectedMeeting = $meetings[0];
        $meetingSelectionNotice = 'The selected meeting was refreshed. Showing the first available meeting instead.';
    }

    $students = $selectedMeeting ? get_students_with_requirement_score($pdo, $classId, $componentId, (int) $selectedMeeting['id']) : [];

    // Build the picker dataset for the selected meeting.
    $pickerStudents = [];
    foreach ($students as $student) {
        $pickerStudents[] = [
            'id' => (int) $student['id'],
            'name' => (string) $student['student_name'],
            'student_no' => (string) ($student['student_no'] ?? ''),
            'absent' => ($student['attendance_status'] ?? null) === 'absent',
            'graded' => $student['component_score'] !== null,
        ];
    }

    $meetingsByWeek = [];
    foreach ($meetings as $meeting) {
        $meetingsByWeek[(int) $meeting['week_number']][] = $meeting;
    }

    $weekKeys = array_keys($meetingsByWeek);
    $currentWeek = attendance_current_week_number($meetings);
    $currentWeekIndex = array_search($currentWeek, $weekKeys, true);
    $currentWeekIndex = $currentWeekIndex === false ? 0 : $currentWeekIndex;
    $lastWeekIndex = max(0, count($weekKeys) - 1);
    $visibleStart = max(0, $currentWeekIndex - 1);
    $visibleEnd = min($lastWeekIndex, $currentWeekIndex + 1);

    if ($selectedMeeting !== null) {
        $selectedWeekIndex = array_search((int) $selectedMeeting['week_number'], $weekKeys, true);

        if ($selectedWeekIndex !== false) {
            $visibleStart = min($visibleStart, $selectedWeekIndex);
            $visibleEnd = max($visibleEnd, $selectedWeekIndex);
        }
    }

    $allEnrolledStudents = get_class_enrolled_students($pdo, $classId);
    $componentMatrix = get_class_requirement_matrix($pdo, $classId, $componentId);
    $studentOverview = build_student_participation_overview($allEnrolledStudents, $meetings, $componentMatrix);
    $componentLabel = (string) $component['label'];
    $sheetRoute = instructor_class_route($classId, 'requirement') . '?component=' . $componentId;
    $modalId = 'studentRequirementModal' . $componentId;
    ?>
    <section class="attendance-layout mt-4">
        <div class="attendance-main">
            <?php if ($successMessage !== ''): ?>
                <div class="alert alert-success" role="alert"><?php echo e($successMessage); ?></div>
            <?php endif; ?>

            <?php if (!empty($errors)): ?>
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo e($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if ($meetingSelectionNotice !== ''): ?>
                <div class="alert alert-warning" role="alert"><?php echo e($meetingSelectionNotice); ?></div>
            <?php endif; ?>

            <div class="section-heading compact">
                <h2><?php echo e($componentLabel); ?> Overview</h2>
                <button class="btn btn-copy" type="button" data-bs-toggle="modal" data-bs-target="#<?php echo e($modalId); ?>" data-reset-student-modal>
                    <i class="bi bi-people"></i> View Student <?php echo e($componentLabel); ?>
                </button>
            </div>

            <div class="metric-grid attendance-metrics">
                <article class="metric-card tone-emerald">
                    <div class="metric-icon"><i class="bi bi-star-half"></i></div>
                    <div>
                        <div class="metric-label">Average score</div>
                        <div class="metric-value"><?php echo e((string) $summary['avg_score']); ?></div>
                        <div class="metric-note">Out of <?php echo e($maxScoreLabel); ?> across all records.</div>
                    </div>
                </article>
                <article class="metric-card tone-indigo">
                    <div class="metric-icon"><i class="bi bi-hand-index-thumb"></i></div>
                    <div>
                        <div class="metric-label">Total records</div>
                        <div class="metric-value"><?php echo e((string) $summary['total_records']); ?></div>
                        <div class="metric-note">Recorded across all meetings.</div>
                    </div>
                </article>
                <article class="metric-card tone-amber">
                    <div class="metric-icon"><i class="bi bi-people"></i></div>
                    <div>
                        <div class="metric-label">Students covered</div>
                        <div class="metric-value"><?php echo e((string) $summary['coverage']); ?>%</div>
                        <div class="metric-note"><?php echo e((string) $summary['active_participants']); ?> of <?php echo e((string) $summary['enrolled']); ?> students.</div>
                    </div>
                </article>
                <article class="metric-card">
                    <div class="metric-icon"><i class="bi bi-calendar2-check"></i></div>
                    <div>
                        <div class="metric-label">Sessions recorded</div>
                        <div class="metric-value"><?php echo e((string) $summary['sessions_recorded']); ?></div>
                        <div class="metric-note">Of <?php echo e((string) $summary['counted_meetings']); ?> regular meetings.</div>
                    </div>
                </article>
                <article class="metric-card">
                    <div class="metric-icon"><i class="bi bi-hourglass-split"></i></div>
                    <div>
                        <div class="metric-label">Pending sessions</div>
                        <div class="metric-value"><?php echo e((string) max(0, (int) $summary['counted_meetings'] - (int) $summary['sessions_recorded'])); ?></div>
                        <div class="metric-note">Regular meetings without a record.</div>
                    </div>
                </article>
            </div>

            <section class="class-section mt-4">
                <div class="section-heading">
                    <h2><?php echo e($componentLabel); ?> Sessions</h2>
                    <span>Grouped by week</span>
                </div>

                <?php if (empty($meetingsByWeek)): ?>
                    <div class="empty-state large">
                        <i class="bi bi-calendar2-week"></i>
                        <span>No meetings generated yet. Update the teaching schedule to generate meetings.</span>
                    </div>
                <?php else: ?>
                    <div class="meeting-week-nav">
                        <button class="btn btn-copy" type="button" data-load-previous-weeks><i class="bi bi-chevron-up"></i> Load previous weeks</button>
                        <span class="meeting-week-range-label" data-week-range-label></span>
                        <button class="btn btn-copy" type="button" data-load-more-weeks>Load more weeks <i class="bi bi-chevron-down"></i></button>
                    </div>
                    <div class="meeting-week-list" data-meeting-weeks data-visible-start="<?php echo e((string) $visibleStart); ?>" data-visible-end="<?php echo e((string) $visibleEnd); ?>">
                        <?php foreach (array_values($meetingsByWeek) as $weekIndex => $weekMeetings): ?>
                            <?php $weekNumber = (int) $weekMeetings[0]['week_number']; ?>
                            <div class="meeting-week" data-week-index="<?php echo e((string) $weekIndex); ?>" data-week-number="<?php echo e((string) $weekNumber); ?>">
                                <h3>
                                    Week <?php echo e((string) $weekNumber); ?>
                                    <?php if ($weekNumber === $currentWeek): ?><span class="current-week-flag">Current</span><?php endif; ?>
                                </h3>
                                <div class="meeting-list">
                                    <?php foreach ($weekMeetings as $meeting): ?>
                                        <?php
                                        $isSelected = $selectedMeeting && (int) $selectedMeeting['id'] === (int) $meeting['id'];
                                        $dateLabel = date('M j', strtotime((string) $meeting['meeting_date']));
                                        $statusLabel = attendance_statuses()[$meeting['status']] ?? 'Regular';
                                        $recordCount = (int) $meeting['component_count'];
                                        $isInactiveMeeting = in_array($meeting['status'], ['holiday', 'cancelled'], true);
                                        ?>
                                        <article class="meeting-item <?php echo $isSelected ? 'active' : ''; ?> <?php echo $isInactiveMeeting ? 'is-inactive' : ''; ?>">
                                            <div>
                                                <strong><?php echo e($dateLabel); ?> &bull; <?php echo e($meeting['meeting_type']); ?></strong>
                                                <span>
                                                    <?php echo e($statusLabel); ?><?php echo !empty($meeting['topic']) ? ' &middot; ' . e($meeting['topic']) : ''; ?>
                                                </span>
                                                <?php if ($recordCount > 0): ?>
                                                    <span class="meeting-status-badge is-completed"><i class="bi bi-check-circle-fill"></i> <?php echo e((string) $recordCount); ?> recorded</span>
                                                <?php elseif ($isInactiveMeeting): ?>
                                                    <span class="meeting-status-badge is-<?php echo e((string) $meeting['status']); ?>"><i class="bi <?php echo e($visualStateMeta[$meeting['status']]['icon']); ?>"></i> <?php echo e($visualStateMeta[$meeting['status']]['label']); ?></span>
                                                <?php elseif ((string) $meeting['meeting_date'] > date('Y-m-d')): ?>
                                                    <span class="meeting-status-badge is-upcoming"><i class="bi bi-calendar2-week"></i> Upcoming</span>
                                                <?php else: ?>
                                                    <span class="meeting-status-badge is-pending"><i class="bi bi-dash-circle"></i> None yet</span>
                                                <?php endif; ?>
                                            </div>
                                            <div class="meeting-actions">
                                                <a class="btn btn-copy" href="<?php echo e($sheetRoute . '&meeting_id=' . (int) $meeting['id']); ?>"><i class="bi bi-chat-square-text"></i> Sheet</a>
                                            </div>
                                        </article>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <aside class="attendance-sheet-panel">
            <?php if (!$selectedMeeting): ?>
                <div class="section-heading">
                    <h2><?php echo e($componentLabel); ?> Sheet</h2>
                    <span>Select meeting</span>
                </div>
                <div class="empty-state large">
                    <i class="bi bi-chat-square-text"></i>
                    <span>Select a meeting to record <?php echo e($componentLabel); ?>.</span>
                </div>
            <?php else: ?>
                <div class="section-heading">
                    <h2><?php echo e(date('M j, Y', strtotime((string) $selectedMeeting['meeting_date']))); ?></h2>
                    <span><?php echo e($selectedMeeting['meeting_type']); ?></span>
                </div>
                <div class="attendance-sheet-meta">
                    <span><i class="bi bi-tag"></i><?php echo e(attendance_statuses()[$selectedMeeting['status']] ?? 'Regular'); ?></span>
                    <span><i class="bi bi-journal-text"></i><?php echo e($selectedMeeting['topic'] ?: 'No topic'); ?></span>
                </div>

                <?php if (empty($students)): ?>
                    <div class="empty-state large">
                        <i class="bi bi-people"></i>
                        <span>No enrolled students yet.</span>
                    </div>
                <?php else: ?>
                    <button class="btn btn-classaide w-100 mb-3" type="button" data-bs-toggle="modal" data-bs-target="#studentPickerModal">
                        <i class="bi bi-shuffle"></i> Pick Student
                    </button>

                    <form method="post" action="<?php echo e($sheetRoute . '&meeting_id=' . (int) $selectedMeeting['id']); ?>" data-participation-sheet>
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                        <input type="hidden" name="class_action" value="requirement_save">
                        <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                        <input type="hidden" name="component_id" value="<?php echo e((string) $componentId); ?>">
                        <input type="hidden" name="meeting_id" value="<?php echo e((string) $selectedMeeting['id']); ?>">

                        <div data-student-search-scope>
                            <?php render_student_search_bar(); ?>
                            <div class="participation-student-list" data-student-search-list>
                                <?php foreach ($students as $student): ?>
                                    <?php
                                    $isAbsent = ($student['attendance_status'] ?? null) === 'absent';
                                    $scoreValue = $student['component_score'] !== null ? format_score($student['component_score']) : '';
                                    ?>
                                    <div class="participation-student-row <?php echo $isAbsent ? 'is-absent' : ''; ?>" data-participation-student="<?php echo e((string) $student['id']); ?>" data-search-terms="<?php echo e(student_search_terms($student)); ?>">
                                        <span class="participation-student-identity">
                                            <strong><?php echo e($student['student_name']); ?></strong>
                                            <small>
                                                <?php echo e($student['student_no'] ?: 'No student number'); ?>
                                                <?php if ($isAbsent): ?><span class="status-pill small status-absent">Absent</span><?php endif; ?>
                                            </small>
                                        </span>
                                        <span class="participation-score-field">
                                            <input type="number" class="form-control" name="component_score[<?php echo e((string) $student['id']); ?>]" value="<?php echo e($scoreValue); ?>" min="0" max="<?php echo e($maxScoreLabel); ?>" step="0.5" placeholder="—" data-participation-score aria-label="<?php echo e($componentLabel); ?> score for <?php echo e($student['student_name']); ?>">
                                            <input type="hidden" name="component_remarks[<?php echo e((string) $student['id']); ?>]" value="<?php echo e((string) ($student['component_remarks'] ?? '')); ?>" data-participation-remark>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <?php render_student_search_empty(); ?>
                        </div>
                        <p class="participation-hint"><i class="bi bi-info-circle"></i> Leave a score blank to clear that student's record. Max <?php echo e($maxScoreLabel); ?>.</p>
                        <button class="btn btn-classaide w-100 mt-2" type="submit"><i class="bi bi-save"></i> Save <?php echo e($componentLabel); ?></button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </aside>
    </section>

    <?php if ($selectedMeeting && !empty($students)): ?>
        <?php render_student_picker_modal($selectedMeeting, $pickerStudents, (int) round($maxScore), $componentLabel); ?>
    <?php endif; ?>

    <?php render_student_requirement_modal($modalId, $componentLabel, $classId, $studentOverview, $meetings, $componentMatrix, $maxScoreLabel); ?>
    <?php
}

function render_student_requirement_modal(string $modalId, string $componentLabel, int $classId, array $studentOverview, array $meetings, array $componentMatrix, string $maxScoreLabel): void
{
    ?>
    <div class="modal fade" id="<?php echo e($modalId); ?>" tabindex="-1" aria-labelledby="<?php echo e($modalId); ?>Label" aria-hidden="true" data-student-history-modal>
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5" id="<?php echo e($modalId); ?>Label">Student <?php echo e($componentLabel); ?></h2>
                        <p class="mb-0 text-secondary small">Select a student to view their full <?php echo e($componentLabel); ?> history.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="student-attendance-panel is-active" data-student-panel="list">
                        <?php if (empty($studentOverview)): ?>
                            <div class="empty-state large">
                                <i class="bi bi-people"></i>
                                <span>No enrolled students yet.</span>
                            </div>
                        <?php else: ?>
                            <div data-student-search-scope>
                            <?php render_student_search_bar(); ?>
                            <div class="student-overview-list" data-student-search-list>
                                <?php foreach ($studentOverview as $student): ?>
                                    <button type="button" class="student-overview-row" data-student-select="<?php echo e((string) $student['id']); ?>" data-search-terms="<?php echo e(student_search_terms($student)); ?>">
                                        <span class="student-overview-identity">
                                            <strong><?php echo e($student['student_name']); ?></strong>
                                            <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                        </span>
                                        <span class="student-overview-rate">
                                            <?php if ($student['average'] === null): ?>
                                                <span class="status-pill small tone-slate">No records yet</span>
                                            <?php else: ?>
                                                <span class="status-pill small tone-indigo">Avg <?php echo e((string) $student['average']); ?></span>
                                                <small><?php echo e((string) $student['times']); ?> time<?php echo $student['times'] === 1 ? '' : 's'; ?> &middot; total <?php echo e((string) (float) $student['total']); ?></small>
                                            <?php endif; ?>
                                        </span>
                                        <i class="bi bi-chevron-right"></i>
                                    </button>
                                <?php endforeach; ?>
                            </div>
                            <?php render_student_search_empty(); ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php foreach ($studentOverview as $student): ?>
                        <?php $history = build_student_participation_history($meetings, $componentMatrix, (int) $student['id']); ?>
                        <div class="student-attendance-panel" data-student-panel="detail" data-student-id="<?php echo e((string) $student['id']); ?>">
                            <button type="button" class="btn btn-copy mb-3" data-student-back><i class="bi bi-arrow-left"></i> All students</button>

                            <div class="student-detail-header">
                                <div>
                                    <strong><?php echo e($student['student_name']); ?></strong>
                                    <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                </div>
                                <div class="student-detail-stats">
                                    <?php if ($student['average'] === null): ?>
                                        <span class="status-pill tone-slate">No records yet</span>
                                    <?php else: ?>
                                        <span class="status-pill tone-indigo">Avg <?php echo e((string) $student['average']); ?> / <?php echo e($maxScoreLabel); ?></span>
                                        <span class="status-pill tone-emerald"><?php echo e((string) $student['times']); ?> time<?php echo $student['times'] === 1 ? '' : 's'; ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>

                            <?php
                            $recorded = array_values(array_filter($history, static fn ($entry) => $entry['entry'] !== null));
                            ?>
                            <?php if (empty($recorded)): ?>
                                <div class="empty-state large">
                                    <i class="bi bi-chat-square-text"></i>
                                    <span>No records yet.</span>
                                </div>
                            <?php else: ?>
                                <div class="student-history-list">
                                    <?php foreach ($recorded as $entry): ?>
                                        <?php
                                        $meeting = $entry['meeting'];
                                        $dateLabel = date('M j, Y', strtotime((string) $meeting['meeting_date']));
                                        $scoreText = format_score($entry['entry']['score']);
                                        $scoreText = $scoreText === '' ? '0' : $scoreText;
                                        ?>
                                        <div class="student-history-row">
                                            <span>
                                                <strong><?php echo e($dateLabel); ?></strong>
                                                <small>
                                                    Week <?php echo e((string) $meeting['week_number']); ?> &bull; <?php echo e($meeting['meeting_type']); ?>
                                                    <?php echo !empty($entry['entry']['remarks']) ? ' &middot; ' . e((string) $entry['entry']['remarks']) : ''; ?>
                                                </small>
                                            </span>
                                            <span class="status-pill small tone-indigo"><?php echo e($scoreText); ?> / <?php echo e($maxScoreLabel); ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function render_edit_class_modal(PDO $pdo, array $class, string $csrfToken, array $errors = [], string $postedAction = '', int $editTargetClassId = 0, array $postedFormData = [], array $postedScheduleData = [], array $postedTotalsInput = []): void
{
    $classId = (int) $class['id'];
    $editFormData = [
        'class_name' => (string) $class['class_name'],
        'section' => (string) ($class['section'] ?? ''),
        'subject_name' => (string) $class['subject_name'],
        'subject_code' => (string) ($class['subject_code'] ?? ''),
        'schedule' => (string) ($class['schedule'] ?? ''),
        'school_year' => (string) ($class['school_year'] ?? ''),
        'term' => (string) ($class['term'] ?? ''),
        'description' => (string) ($class['description'] ?? ''),
        'dean_name' => (string) ($class['dean_name'] ?? ''),
        'department' => (string) ($class['department'] ?? ''),
    ];
    $editScheduleData = get_class_teaching_schedule($pdo, $classId);
    $assessmentSettings = get_assessment_settings($pdo, $classId);
    $assessmentValues = [];
    foreach (assessment_types() as $type => $meta) {
        $assessmentValues[$type] = $assessmentSettings[$type] !== null ? (string) $assessmentSettings[$type] : '';
    }

    $repopulate = $postedAction === 'edit' && $editTargetClassId === $classId && !empty($errors);

    if ($repopulate) {
        $editFormData = !empty($postedFormData) ? $postedFormData : $editFormData;
        $editScheduleData = !empty($postedScheduleData) ? $postedScheduleData : $editScheduleData;
        foreach (assessment_types() as $type => $meta) {
            $assessmentValues[$type] = (string) ($postedTotalsInput[$type] ?? $assessmentValues[$type]);
        }
    }
    ?>
    <div class="modal fade" id="editClassModal-<?php echo e((string) $classId); ?>" tabindex="-1" aria-labelledby="editClassModalLabel-<?php echo e((string) $classId); ?>" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable class-management-modal">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5" id="editClassModalLabel-<?php echo e((string) $classId); ?>">Edit Class</h2>
                        <p class="mb-0 text-secondary small">Update class details without changing the join code. Existing records are kept unless you confirm changes that remove them.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>

                <form method="post" action="<?php echo e(url_for('pages/instructor/classes.php')); ?>" novalidate>
                    <div class="modal-body">
                        <?php if ($repopulate): ?>
                            <div class="alert alert-danger" role="alert">
                                <p class="fw-semibold mb-2">Please fix the following:</p>
                                <ul class="mb-0">
                                    <?php foreach ($errors as $error): ?>
                                        <li><?php echo e($error); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>

                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                        <input type="hidden" name="class_action" value="edit">
                        <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">

                        <div class="form-grid">
                            <div class="field field-wide">
                                <label for="edit_class_name_<?php echo e((string) $classId); ?>" class="form-label">Class name</label>
                                <input type="text" class="form-control" id="edit_class_name_<?php echo e((string) $classId); ?>" name="class_name" value="<?php echo e($editFormData['class_name']); ?>" maxlength="150" placeholder="e.g. BSIT 1-A" required>
                            </div>
                            <div class="field">
                                <label for="edit_subject_name_<?php echo e((string) $classId); ?>" class="form-label">Subject name</label>
                                <input type="text" class="form-control" id="edit_subject_name_<?php echo e((string) $classId); ?>" name="subject_name" value="<?php echo e($editFormData['subject_name']); ?>" maxlength="150" placeholder="Fundamentals of Programming" required>
                            </div>
                            <div class="field">
                                <label for="edit_subject_code_<?php echo e((string) $classId); ?>" class="form-label">Subject code</label>
                                <input type="text" class="form-control" id="edit_subject_code_<?php echo e((string) $classId); ?>" name="subject_code" value="<?php echo e($editFormData['subject_code']); ?>" maxlength="50" placeholder="ITEC 102">
                            </div>
                            <div class="field">
                                <label for="edit_section_<?php echo e((string) $classId); ?>" class="form-label">Section</label>
                                <input type="text" class="form-control" id="edit_section_<?php echo e((string) $classId); ?>" name="section" value="<?php echo e($editFormData['section']); ?>" maxlength="100" placeholder="1-A">
                            </div>
                            <div class="field">
                                <label for="edit_schedule_<?php echo e((string) $classId); ?>" class="form-label">Schedule</label>
                                <input type="text" class="form-control" id="edit_schedule_<?php echo e((string) $classId); ?>" name="schedule" value="<?php echo e($editFormData['schedule']); ?>" maxlength="150" placeholder="TTh 8:30 AM - 10:00 AM">
                            </div>
                            <div class="field">
                                <label for="edit_school_year_<?php echo e((string) $classId); ?>" class="form-label">School year</label>
                                <select class="form-control" id="edit_school_year_<?php echo e((string) $classId); ?>" name="school_year">
                                    <?php render_school_year_options($editFormData['school_year']); ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="edit_term_<?php echo e((string) $classId); ?>" class="form-label">Term</label>
                                <select class="form-control" id="edit_term_<?php echo e((string) $classId); ?>" name="term">
                                    <?php render_academic_term_options($editFormData['term']); ?>
                                </select>
                            </div>
                            <div class="field">
                                <label for="edit_dean_name_<?php echo e((string) $classId); ?>" class="form-label">Department dean / supervisor</label>
                                <input type="text" class="form-control" id="edit_dean_name_<?php echo e((string) $classId); ?>" name="dean_name" value="<?php echo e($editFormData['dean_name']); ?>" maxlength="150" placeholder="e.g. Francis F. Balahadia, DIT" required>
                                <small class="text-muted">Signs off on this class's finalized grade sheet ("Checked by").</small>
                            </div>
                            <div class="field">
                                <label for="edit_department_<?php echo e((string) $classId); ?>" class="form-label">Department</label>
                                <input type="text" class="form-control" id="edit_department_<?php echo e((string) $classId); ?>" name="department" value="<?php echo e($editFormData['department']); ?>" maxlength="150" placeholder="e.g. College of Information Technology" required>
                                <small class="text-muted">Printed at the top of this class's finalized grade sheet.</small>
                            </div>
                            <div class="field field-wide">
                                <label for="edit_description_<?php echo e((string) $classId); ?>" class="form-label">Description</label>
                                <textarea class="form-control" id="edit_description_<?php echo e((string) $classId); ?>" name="description" rows="4" maxlength="1000"><?php echo e($editFormData['description']); ?></textarea>
                            </div>
                        </div>

                        <?php render_teaching_schedule_fields($editScheduleData, 'edit_' . $classId . '_'); ?>
                        <?php render_assessment_config_fields($assessmentValues, 'edit_' . $classId . '_'); ?>
                    </div>

                    <div class="modal-footer">
                        <button type="button" class="btn btn-copy" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-classaide"><i class="bi bi-check2-circle"></i> Save changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php
}

function render_assessment_item_modal(PDO $pdo, int $classId, array $item, array $typeMeta, string $type, string $csrfToken, array $classGroupings, array $itemFieldErrors = []): void
{
    $itemId = (int) $item['id'];
    $supportsGroupMode = assessment_supports_group_mode($type, $pdo, $classId);

    // On a failed save, repopulate the modal from exactly what the instructor submitted
    // (not the unchanged DB row) so their in-progress edits aren't lost, and so the inline
    // errors line up with what's actually showing in each field.
    $isRepost = !empty($itemFieldErrors);
    $titleValue = $isRepost ? (string) ($_POST['item_title'] ?? '') : (string) $item['title'];
    $dateValue = $isRepost ? (string) ($_POST['item_date'] ?? '') : (string) ($item['scheduled_date'] ?? '');
    $maxValue = $isRepost ? (string) ($_POST['item_max_score'] ?? '') : format_score($item['max_score']);
    $descriptionValue = $isRepost ? (string) ($_POST['item_description'] ?? '') : (string) ($item['description'] ?? '');
    $mode = $isRepost
        ? ((($_POST['item_mode'] ?? '') === 'group') ? 'group' : 'individual')
        : (string) ($item['activity_mode'] ?? 'individual');
    $groupingSource = $isRepost ? (string) ($_POST['item_grouping_source'] ?? 'existing') : 'existing';
    $groupingId = $isRepost ? (int) ($_POST['item_grouping_id'] ?? 0) : (int) ($item['grouping_id'] ?? 0);
    ?>
    <div class="modal fade" id="editAssessmentItemModal-<?php echo e((string) $itemId); ?>" tabindex="-1" aria-labelledby="editAssessmentItemModalLabel-<?php echo e((string) $itemId); ?>" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable assessment-item-modal">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5" id="editAssessmentItemModalLabel-<?php echo e((string) $itemId); ?>">Set up <?php echo e($typeMeta['label']); ?></h2>
                        <p class="mb-0 text-secondary small">Title, date, maximum score<?php echo $supportsGroupMode ? ', assessment type, and a grouping (for group assessments)' : ''; ?> are required before grading. Recorded scores stay attached.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" action="<?php echo e(assessment_type_href($typeMeta, $type, $classId)); ?>" novalidate<?php echo $supportsGroupMode ? ' data-assessment-item-form' : ''; ?>>
                    <div class="modal-body">
                        <?php if ($isRepost): ?>
                            <div class="alert alert-danger" role="alert">
                                <p class="fw-semibold mb-2">Please fix the following:</p>
                                <ul class="mb-0">
                                    <?php foreach ($itemFieldErrors as $fieldError): ?>
                                        <li><?php echo e($fieldError); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                        <input type="hidden" name="class_action" value="assessment_item_save">
                        <input type="hidden" name="item_id" value="<?php echo e((string) $itemId); ?>">
                        <div class="form-grid">
                            <div class="field field-wide">
                                <label class="form-label">Title</label>
                                <input type="text" class="form-control<?php echo isset($itemFieldErrors['title']) ? ' is-invalid' : ''; ?>" name="item_title" value="<?php echo e($titleValue); ?>" maxlength="150" required>
                                <?php if (isset($itemFieldErrors['title'])): ?><div class="field-error"><?php echo e($itemFieldErrors['title']); ?></div><?php endif; ?>
                            </div>
                            <div class="field">
                                <label class="form-label">Date</label>
                                <input type="date" class="form-control<?php echo isset($itemFieldErrors['date']) ? ' is-invalid' : ''; ?>" name="item_date" value="<?php echo e($dateValue); ?>" required>
                                <?php if (isset($itemFieldErrors['date'])): ?><div class="field-error"><?php echo e($itemFieldErrors['date']); ?></div><?php endif; ?>
                            </div>
                            <div class="field">
                                <label class="form-label">Max score</label>
                                <input type="number" class="form-control<?php echo isset($itemFieldErrors['max_score']) ? ' is-invalid' : ''; ?>" name="item_max_score" value="<?php echo e($maxValue); ?>" min="1" max="1000" step="0.5" required>
                                <?php if (isset($itemFieldErrors['max_score'])): ?><div class="field-error"><?php echo e($itemFieldErrors['max_score']); ?></div><?php endif; ?>
                            </div>
                            <div class="field field-wide">
                                <label class="form-label">Description</label>
                                <input type="text" class="form-control<?php echo isset($itemFieldErrors['description']) ? ' is-invalid' : ''; ?>" name="item_description" value="<?php echo e($descriptionValue); ?>" maxlength="255" placeholder="Optional notes">
                                <?php if (isset($itemFieldErrors['description'])): ?><div class="field-error"><?php echo e($itemFieldErrors['description']); ?></div><?php endif; ?>
                            </div>
                        </div>

                        <?php if ($supportsGroupMode): ?>
                            <div class="assessment-mode-block">
                                <div class="section-heading compact">
                                    <h2>Assessment type</h2>
                                    <span>Individual or group &mdash; required</span>
                                </div>
                                <div class="picker-mode" role="radiogroup" aria-label="Assessment type">
                                    <label class="picker-mode-option">
                                        <input type="radio" name="item_mode" value="individual" <?php echo $mode !== 'group' ? 'checked' : ''; ?> data-assessment-mode>
                                        <span><i class="bi bi-person"></i> Individual <?php echo e($typeMeta['label']); ?></span>
                                    </label>
                                    <label class="picker-mode-option">
                                        <input type="radio" name="item_mode" value="group" <?php echo $mode === 'group' ? 'checked' : ''; ?> data-assessment-mode>
                                        <span><i class="bi bi-people"></i> Group <?php echo e($typeMeta['label']); ?></span>
                                    </label>
                                </div>
                                <?php if (isset($itemFieldErrors['mode'])): ?><div class="field-error"><?php echo e($itemFieldErrors['mode']); ?></div><?php endif; ?>

                                <div class="activity-grouping-block" data-assessment-grouping <?php echo $mode === 'group' ? '' : 'hidden'; ?>>
                                    <div class="picker-mode" role="radiogroup" aria-label="Grouping source">
                                        <label class="picker-mode-option">
                                            <input type="radio" name="item_grouping_source" value="existing" <?php echo $groupingSource !== 'new' ? 'checked' : ''; ?> data-grouping-source>
                                            <span><i class="bi bi-diagram-3"></i> Use Default Class Grouping</span>
                                        </label>
                                        <label class="picker-mode-option">
                                            <input type="radio" name="item_grouping_source" value="new" <?php echo $groupingSource === 'new' ? 'checked' : ''; ?> data-grouping-source>
                                            <span><i class="bi bi-plus-circle"></i> Create Activity-Specific Grouping</span>
                                        </label>
                                    </div>
                                    <?php if (isset($itemFieldErrors['grouping'])): ?><div class="field-error"><?php echo e($itemFieldErrors['grouping']); ?></div><?php endif; ?>

                                    <div class="field" data-grouping-existing>
                                        <label class="form-label">Class grouping</label>
                                        <?php if (empty($classGroupings)): ?>
                                            <p class="participation-hint"><i class="bi bi-info-circle"></i> No class groupings yet. Create one in the <a href="<?php echo e(instructor_class_route($classId, 'groupings')); ?>">Groupings</a> module, or create an activity-specific grouping below.</p>
                                        <?php else: ?>
                                            <select class="form-control<?php echo isset($itemFieldErrors['grouping']) && $groupingSource !== 'new' ? ' is-invalid' : ''; ?>" name="item_grouping_id">
                                                <?php foreach ($classGroupings as $grouping): ?>
                                                    <option value="<?php echo e((string) $grouping['id']); ?>" <?php echo $groupingId === (int) $grouping['id'] ? 'selected' : ''; ?>><?php echo e($grouping['name']); ?> (<?php echo e((string) $grouping['group_count']); ?> groups)</option>
                                                <?php endforeach; ?>
                                            </select>
                                        <?php endif; ?>
                                    </div>

                                    <div data-grouping-new hidden>
                                        <?php render_grouping_config_fields('act_' . $itemId . '_'); ?>
                                        <p class="participation-hint"><i class="bi bi-info-circle"></i> This grouping is saved only for this assessment item and never overwrites class groupings.</p>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-copy" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-classaide"><i class="bi bi-check2-circle"></i> Save item</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Renders a student's attendance status for the assessment date as a colored pill.
 * $attendance is the array from get_attendance_status_for_date(); pass the student id.
 * Shows nothing meaningful when no meeting exists on the date (keeps grading usable).
 */
function render_grade_attendance_pill(array $attendance, int $studentId): void
{
    if (!$attendance['has_meeting']) {
        echo '<span class="grade-attendance-pill status-pill small tone-slate" title="No class meeting on the assessment date"><i class="bi bi-dash-circle"></i> No meeting</span>';
        return;
    }
    $status = $attendance['statuses'][$studentId] ?? null;
    if ($status === null) {
        echo '<span class="grade-attendance-pill status-pill small tone-slate"><i class="bi bi-question-circle"></i> Not recorded</span>';
        return;
    }
    $meta = attendance_record_status_meta()[$status] ?? ['label' => ucfirst($status), 'icon' => 'bi-info-circle'];
    echo '<span class="grade-attendance-pill status-pill small status-' . e($status) . '"><i class="bi ' . e($meta['icon']) . '"></i> ' . e($meta['label']) . '</span>';
}

function render_assessment_grading(PDO $pdo, array $class, array $item, array $typeMeta, string $csrfToken, array $errors, string $successMessage): void
{
    $classId = (int) $class['id'];
    $itemId = (int) $item['id'];
    $maxScore = (float) $item['max_score'];
    $maxValue = format_score($item['max_score']);
    $isGroup = assessment_item_is_group($item);
    $backUrl = assessment_type_href($typeMeta, (string) $item['type'], $classId);
    $attendance = get_attendance_status_for_date($pdo, $classId, (string) ($item['scheduled_date'] ?? ''));
    ?>
    <section class="class-section mt-4">
        <?php if ($successMessage !== ''): ?>
            <div class="alert alert-success" role="alert"><?php echo e($successMessage); ?></div>
        <?php endif; ?>
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger" role="alert">
                <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <div class="class-context-header">
            <div>
                <div class="eyebrow"><?php echo e($typeMeta['label']); ?> <?php echo e((string) $item['position']); ?> &bull; Grading</div>
                <h2><?php echo e($item['title']); ?></h2>
                <p><?php echo !empty($item['description']) ? e($item['description']) : 'No description'; ?></p>
            </div>
            <a class="btn btn-copy" href="<?php echo e($backUrl); ?>"><i class="bi bi-arrow-left"></i> All <?php echo e(strtolower($typeMeta['plural'])); ?></a>
        </div>

        <div class="class-context-meta">
            <span><i class="bi bi-calendar-event"></i><?php echo e(date('M j, Y', strtotime((string) $item['scheduled_date']))); ?></span>
            <span><i class="bi bi-bullseye"></i>Max score <?php echo e($maxValue); ?></span>
            <span><i class="bi <?php echo $isGroup ? 'bi-people' : 'bi-person'; ?>"></i><?php echo $isGroup ? 'Group ' . e($typeMeta['label']) : 'Individual'; ?></span>
        </div>

        <?php if ($isGroup): ?>
            <?php render_group_grading_form($pdo, $classId, $item, $maxScore, $maxValue, $csrfToken, $typeMeta); ?>
        <?php else: ?>
            <?php $students = get_students_with_scores($pdo, $classId, $itemId); ?>
            <?php if (empty($students)): ?>
                <div class="empty-state large mt-4"><i class="bi bi-people"></i><span>No enrolled students yet.</span></div>
            <?php else: ?>
                <form method="post" action="<?php echo e($backUrl . '?item=' . $itemId); ?>" class="mt-4" data-grading-sheet>
                    <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                    <input type="hidden" name="class_action" value="assessment_grade_save">
                    <input type="hidden" name="item_id" value="<?php echo e((string) $itemId); ?>">
                    <input type="hidden" name="grade_view" value="<?php echo e($typeMeta['view']); ?>">
                    <div data-student-search-scope>
                        <?php render_student_search_bar(); ?>
                        <div class="grading-student-list" data-student-search-list>
                            <?php foreach ($students as $student): ?>
                                <div class="grading-student-row" data-search-terms="<?php echo e(student_search_terms($student)); ?>">
                                    <span class="grading-student-identity">
                                        <strong><?php echo e($student['student_name']); ?></strong>
                                        <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                    </span>
                                    <?php render_grade_attendance_pill($attendance, (int) $student['id']); ?>
                                    <span class="grading-score-field">
                                        <input type="number" class="form-control" name="score[<?php echo e((string) $student['id']); ?>]" value="<?php echo e($student['item_score'] !== null ? format_score($student['item_score']) : ''); ?>" min="0" max="<?php echo e($maxValue); ?>" step="0.25" placeholder="&mdash;" data-grade-input aria-label="Score for <?php echo e($student['student_name']); ?>">
                                        <span class="grading-score-max">/ <?php echo e($maxValue); ?></span>
                                    </span>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <?php render_student_search_empty(); ?>
                    </div>
                    <p class="participation-hint mt-2"><i class="bi bi-info-circle"></i> Scores must be between 0 and <?php echo e($maxValue); ?>. Leave blank to clear a score.</p>
                    <button class="btn btn-classaide mt-2" type="submit"><i class="bi bi-save"></i> Save grades</button>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
    <?php
}

function render_group_grading_form(PDO $pdo, int $classId, array $item, float $maxScore, string $maxValue, string $csrfToken, array $typeMeta): void
{
    $itemId = (int) $item['id'];
    $itemType = (string) $item['type'];
    $groupingId = (int) ($item['grouping_id'] ?? 0);
    $grouping = $groupingId > 0 ? get_grouping_with_groups($pdo, $groupingId) : [];
    $attendance = get_attendance_status_for_date($pdo, $classId, (string) ($item['scheduled_date'] ?? ''));

    // A group assessment cannot be graded until it has a grouping. Require the
    // instructor to select an existing class grouping or create an activity-specific
    // one right here before the group grading sheet appears.
    if ($groupingId <= 0 || empty($grouping)) {
        $classGroupings = get_class_groupings($pdo, $classId, 'class');
        ?>
        <div class="assessment-config-state mt-4">
            <i class="bi bi-diagram-3"></i>
            <h3>This group <?php echo e(strtolower($typeMeta['label'])); ?> needs a grouping before grading.</h3>
            <p>Select an existing class grouping or create an activity-specific grouping (saved only for this assessment item).</p>
        </div>

        <form method="post" action="<?php echo e(assessment_type_href($typeMeta, $itemType, $classId, ['item' => $itemId])); ?>" class="grouping-assign-form mt-3" data-grouping-assign novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
            <input type="hidden" name="class_action" value="assessment_assign_grouping">
            <input type="hidden" name="item_id" value="<?php echo e((string) $itemId); ?>">

            <div class="picker-mode" role="radiogroup" aria-label="Grouping source">
                <label class="picker-mode-option">
                    <input type="radio" name="grouping_source" value="existing" checked data-grouping-source>
                    <span><i class="bi bi-diagram-3"></i> Use Default Class Grouping</span>
                </label>
                <label class="picker-mode-option">
                    <input type="radio" name="grouping_source" value="new" data-grouping-source>
                    <span><i class="bi bi-plus-circle"></i> Create Activity-Specific Grouping</span>
                </label>
            </div>

            <div class="field mt-2" data-grouping-existing>
                <label class="form-label">Class grouping</label>
                <?php if (empty($classGroupings)): ?>
                    <p class="participation-hint"><i class="bi bi-info-circle"></i> No class groupings yet. Create one in the <a href="<?php echo e(instructor_class_route($classId, 'groupings')); ?>">Groupings</a> module, or create an activity-specific grouping instead.</p>
                <?php else: ?>
                    <select class="form-control" name="grouping_id">
                        <?php foreach ($classGroupings as $g): ?>
                            <option value="<?php echo e((string) $g['id']); ?>"><?php echo e($g['name']); ?> (<?php echo e((string) $g['group_count']); ?> groups)</option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>

            <div data-grouping-new hidden>
                <?php render_grouping_config_fields('assign_' . $itemId . '_'); ?>
            </div>

            <button class="btn btn-classaide mt-3" type="submit"><i class="bi bi-check2-circle"></i> Assign grouping &amp; continue</button>
        </form>
        <?php
        return;
    }

    $scores = get_item_scores_map($pdo, $itemId);
    ?>
    <div class="d-flex justify-content-end mt-4 mb-2">
        <a class="btn btn-copy" href="<?php echo e(assessment_type_href($typeMeta, $itemType, $classId, ['item' => $itemId, 'manage_groups' => 1])); ?>"><i class="bi bi-diagram-3"></i> Manage groups</a>
    </div>
    <form method="post" action="<?php echo e(assessment_type_href($typeMeta, $itemType, $classId, ['item' => $itemId])); ?>" data-grading-sheet>
        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
        <input type="hidden" name="class_action" value="assessment_grade_save">
        <input type="hidden" name="item_id" value="<?php echo e((string) $itemId); ?>">
        <input type="hidden" name="grade_view" value="<?php echo e($typeMeta['view']); ?>">

        <div class="group-grade-list">
            <?php foreach ($grouping as $group): ?>
                <?php
                $members = $group['members'];
                $memberScores = [];
                foreach ($members as $member) {
                    $memberScores[] = isset($scores[(int) $member['student_id']]) ? $scores[(int) $member['student_id']] : null;
                }
                $uniqueScores = array_unique(array_filter($memberScores, static fn ($s) => $s !== null));
                $sharedScore = (count($uniqueScores) === 1 && count(array_filter($memberScores, static fn ($s) => $s === null)) === 0) ? reset($uniqueScores) : null;
                $leaderName = '';
                foreach ($members as $member) {
                    if ((int) $group['leader_student_id'] === (int) $member['student_id']) {
                        $leaderName = (string) $member['student_name'];
                        break;
                    }
                }
                ?>
                <article class="group-grade-card" data-group-grade>
                    <div class="group-grade-head">
                        <div>
                            <strong><?php echo e($group['name']); ?></strong>
                            <small>
                                <?php echo count($members); ?> member<?php echo count($members) === 1 ? '' : 's'; ?>
                                <?php if ($leaderName !== ''): ?>&bull; <i class="bi bi-star-fill group-leader-icon"></i> <?php echo e($leaderName); ?><?php endif; ?>
                            </small>
                        </div>
                        <span class="group-grade-score">
                            <input type="number" class="form-control" min="0" max="<?php echo e($maxValue); ?>" step="0.25" value="<?php echo e($sharedScore !== null ? format_score($sharedScore) : ''); ?>" placeholder="Group score" data-group-score aria-label="Group score for <?php echo e($group['name']); ?>">
                            <span class="grading-score-max">/ <?php echo e($maxValue); ?></span>
                        </span>
                    </div>

                    <?php if (empty($members)): ?>
                        <p class="participation-hint"><i class="bi bi-info-circle"></i> No members assigned.</p>
                    <?php else: ?>
                        <div class="group-grade-members">
                            <?php foreach ($members as $member): ?>
                                <?php $existing = $scores[(int) $member['student_id']] ?? null; ?>
                                <div class="group-grade-member">
                                    <span class="group-grade-member-identity">
                                        <strong><?php echo e($member['student_name']); ?></strong>
                                        <?php if ((int) $group['leader_student_id'] === (int) $member['student_id']): ?><span class="status-pill small tone-indigo group-leader-badge"><i class="bi bi-star-fill"></i> Leader</span><?php endif; ?>
                                        <?php render_grade_attendance_pill($attendance, (int) $member['student_id']); ?>
                                    </span>
                                    <input type="number" class="form-control" name="score[<?php echo e((string) $member['student_id']); ?>]" value="<?php echo e($existing !== null ? format_score($existing) : ''); ?>" min="0" max="<?php echo e($maxValue); ?>" step="0.25" placeholder="&mdash;" data-group-member-score aria-label="Score for <?php echo e($member['student_name']); ?>">
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        </div>

        <p class="participation-hint mt-2"><i class="bi bi-info-circle"></i> The group score applies to every member; edit any member below to override. Scores must be between 0 and <?php echo e($maxValue); ?>.</p>
        <button class="btn btn-classaide mt-2" type="submit"><i class="bi bi-save"></i> Save group grades</button>
    </form>
    <?php
}

/**
 * "View Student {Type}" modal — per-student assessment summary (history, average,
 * highest/lowest, overall performance), mirroring the Student Attendance modal.
 * Shares the list/detail panel JS via the data-student-history-modal hook.
 */
function render_student_assessment_modal(int $classId, string $type, array $typeMeta, array $overview): void
{
    $modalId = 'studentAssessmentModal-' . $type;
    $students = $overview['students'];
    ?>
    <div class="modal fade" id="<?php echo e($modalId); ?>" tabindex="-1" aria-labelledby="<?php echo e($modalId); ?>Label" aria-hidden="true" data-student-history-modal>
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5" id="<?php echo e($modalId); ?>Label">Student <?php echo e($typeMeta['plural']); ?></h2>
                        <p class="mb-0 text-secondary small">Select a student to view their <?php echo e(strtolower($typeMeta['label'])); ?> history and performance.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="student-attendance-panel is-active" data-student-panel="list">
                        <?php if (empty($students)): ?>
                            <div class="empty-state large"><i class="bi bi-people"></i><span>No enrolled students yet.</span></div>
                        <?php else: ?>
                            <div data-student-search-scope>
                                <?php render_student_search_bar(); ?>
                                <div class="student-overview-list" data-student-search-list>
                                    <?php foreach ($students as $student): ?>
                                        <button type="button" class="student-overview-row" data-student-select="<?php echo e((string) $student['id']); ?>" data-search-terms="<?php echo e($student['student_name'] . ' ' . $student['student_no']); ?>">
                                            <span class="student-overview-identity">
                                                <strong><?php echo e($student['student_name']); ?></strong>
                                                <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                            </span>
                                            <span class="student-overview-rate">
                                                <?php if ($student['average_pct'] === null): ?>
                                                    <span class="status-pill small tone-slate">No scores yet</span>
                                                <?php else: ?>
                                                    <span class="status-pill small <?php echo e($student['performance']['tone']); ?>"><?php echo e(number_format($student['average_pct'], 1)); ?>% avg</span>
                                                    <small><?php echo (int) $student['graded_count']; ?> / <?php echo (int) $student['total_items']; ?> graded</small>
                                                <?php endif; ?>
                                            </span>
                                            <i class="bi bi-chevron-right"></i>
                                        </button>
                                    <?php endforeach; ?>
                                </div>
                                <?php render_student_search_empty(); ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php foreach ($students as $student): ?>
                        <div class="student-attendance-panel" data-student-panel="detail" data-student-id="<?php echo e((string) $student['id']); ?>">
                            <button type="button" class="btn btn-copy mb-3" data-student-back><i class="bi bi-arrow-left"></i> All students</button>

                            <div class="student-detail-header">
                                <div>
                                    <strong><?php echo e($student['student_name']); ?></strong>
                                    <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                                </div>
                                <span class="status-pill <?php echo e($student['performance']['tone']); ?>"><i class="bi bi-graph-up"></i> <?php echo e($student['performance']['label']); ?></span>
                            </div>

                            <div class="metric-grid student-assessment-stats">
                                <article class="metric-card"><div><div class="metric-label">Average</div><div class="metric-value"><?php echo $student['average_pct'] !== null ? e(number_format($student['average_pct'], 1)) . '%' : '&mdash;'; ?></div></div></article>
                                <article class="metric-card tone-emerald"><div><div class="metric-label">Highest</div><div class="metric-value"><?php echo $student['highest_pct'] !== null ? e(number_format($student['highest_pct'], 1)) . '%' : '&mdash;'; ?></div><?php if ($student['highest']): ?><div class="metric-note"><?php echo e($student['highest']['title']); ?></div><?php endif; ?></div></article>
                                <article class="metric-card tone-rose"><div><div class="metric-label">Lowest</div><div class="metric-value"><?php echo $student['lowest_pct'] !== null ? e(number_format($student['lowest_pct'], 1)) . '%' : '&mdash;'; ?></div><?php if ($student['lowest']): ?><div class="metric-note"><?php echo e($student['lowest']['title']); ?></div><?php endif; ?></div></article>
                                <article class="metric-card"><div><div class="metric-label">Graded</div><div class="metric-value"><?php echo (int) $student['graded_count']; ?><span class="metric-value-sub">/ <?php echo (int) $student['total_items']; ?></span></div></div></article>
                            </div>

                            <?php if (empty($student['history'])): ?>
                                <div class="empty-state large"><i class="bi <?php echo e($typeMeta['icon']); ?>"></i><span>No <?php echo e(strtolower($typeMeta['plural'])); ?> ready to grade yet.</span></div>
                            <?php else: ?>
                                <div class="student-history-list">
                                    <?php foreach ($student['history'] as $entry): $item = $entry['item']; ?>
                                        <div class="student-history-row">
                                            <span>
                                                <strong><?php echo e($item['title']); ?></strong>
                                                <small><?php echo !empty($item['scheduled_date']) ? e(date('M j, Y', strtotime((string) $item['scheduled_date']))) : 'No date'; ?> &bull; Max <?php echo e(format_score($item['max_score'])); ?></small>
                                            </span>
                                            <?php if ($entry['score'] === null): ?>
                                                <span class="status-pill small tone-slate">Not graded</span>
                                            <?php else: ?>
                                                <span class="status-pill small <?php echo $entry['pct'] >= 75 ? 'tone-emerald' : ($entry['pct'] >= 50 ? 'tone-amber' : 'tone-rose'); ?>"><?php echo e(format_score($entry['score'])); ?> / <?php echo e(format_score($entry['max'])); ?> &bull; <?php echo e(number_format($entry['pct'], 0)); ?>%</span>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function render_assessment_workspace(PDO $pdo, int $instructorId, array $class, string $csrfToken, array $errors, string $successMessage, string $type, int $editTargetItemId = 0, array $itemFieldErrors = []): void
{
    $classId = (int) $class['id'];
    $typeMeta = resolve_assessment_type_meta($pdo, $classId, $type);
    $settings = get_assessment_settings($pdo, $classId);
    $total = $settings[$type];
    $items = get_assessment_items($pdo, $classId, $type);
    $isConfigured = $total !== null || !empty($items);
    $classGroupings = get_class_groupings($pdo, $classId, 'class');

    // Grading a specific item (or managing that group assessment's grouping).
    $requestedItemId = (int) ($_GET['item'] ?? 0);
    $manageGroups = !empty($_GET['manage_groups']);
    if ($requestedItemId > 0) {
        $gradeItem = get_assessment_item($pdo, $classId, $requestedItemId, $type);
        if ($gradeItem && is_assessment_item_gradeable($gradeItem)) {
            $itemGroupingId = (int) ($gradeItem['grouping_id'] ?? 0);
            $isGroupItem = assessment_item_is_group($gradeItem);

            // Manage-groups: reuse the class Groupings live editor for this item's grouping.
            if ($manageGroups && $isGroupItem && $itemGroupingId > 0) {
                $itemGrouping = grouping_belongs_to_instructor($pdo, $itemGroupingId, $instructorId);
                if ($itemGrouping && (int) $itemGrouping['class_id'] === $classId) {
                    $backUrl = assessment_type_href($typeMeta, $type, $classId, ['item' => $requestedItemId]);
                    render_grouping_edit($pdo, $classId, $itemGrouping, $csrfToken, $errors, $successMessage, $backUrl, 'Back to grading');
                    return;
                }
            }

            render_assessment_grading($pdo, $class, $gradeItem, $typeMeta, $csrfToken, $errors, $successMessage);
            return;
        }
    }

    $summary = get_assessment_summary($pdo, $classId, $type);
    ?>
    <?php if ($editTargetItemId > 0 && !empty($itemFieldErrors)): ?>
        <span data-auto-open-modal="#editAssessmentItemModal-<?php echo e((string) $editTargetItemId); ?>" hidden></span>
    <?php endif; ?>
    <section class="class-section mt-4">
        <?php if ($successMessage !== ''): ?>
            <div class="alert alert-success" role="alert"><?php echo e($successMessage); ?></div>
        <?php endif; ?>

        <?php if (!empty($errors) && $editTargetItemId === 0): ?>
            <div class="alert alert-danger" role="alert">
                <ul class="mb-0">
                    <?php foreach ($errors as $error): ?>
                        <li><?php echo e($error); ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if (!$isConfigured): ?>
            <div class="assessment-config-state">
                <i class="bi <?php echo e($typeMeta['icon']); ?>"></i>
                <h3><?php echo e($typeMeta['plural']); ?> have not been configured for this class yet.</h3>
                <p>Set the total number of <?php echo e(strtolower($typeMeta['plural'])); ?> to generate <?php echo e($typeMeta['label']); ?> 1&hellip;N automatically. Each item can be renamed, edited, and graded later.</p>

                <form method="post" action="<?php echo e(assessment_type_href($typeMeta, $type, $classId)); ?>" class="assessment-config-form" novalidate>
                    <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                    <input type="hidden" name="class_action" value="assessment_configure">
                    <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                    <input type="hidden" name="assessment_type" value="<?php echo e($type); ?>">
                    <input type="number" class="form-control" name="assessment_total" min="1" max="200" step="1" placeholder="Total <?php echo e(strtolower($typeMeta['plural'])); ?>" required aria-label="Total number of <?php echo e(strtolower($typeMeta['plural'])); ?>">
                    <button class="btn btn-classaide" type="submit"><i class="bi bi-magic"></i> Save &amp; generate</button>
                </form>

                <button class="btn btn-copy" type="button" data-bs-toggle="modal" data-bs-target="#editClassModal-<?php echo e((string) $classId); ?>">
                    <i class="bi bi-pencil-square"></i> Open Edit Class for more settings
                </button>
            </div>
        <?php else: ?>
            <div class="section-heading">
                <h2><?php echo e($typeMeta['plural']); ?></h2>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span><?php echo (int) $summary['configured']; ?> ready &bull; <?php echo (int) $summary['needs_setup']; ?> need setup &bull; <?php echo (int) $summary['graded']; ?> graded</span>
                    <button class="btn btn-copy" type="button" data-bs-toggle="modal" data-bs-target="#studentAssessmentModal-<?php echo e($type); ?>" data-reset-student-modal>
                        <i class="bi bi-people"></i> View Student <?php echo e($typeMeta['plural']); ?>
                    </button>
                    <form method="post" action="<?php echo e(assessment_type_href($typeMeta, $type, $classId)); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                        <input type="hidden" name="class_action" value="assessment_item_add">
                        <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                        <input type="hidden" name="assessment_type" value="<?php echo e($type); ?>">
                        <button class="btn btn-classaide" type="submit"><i class="bi bi-plus-circle"></i> Add <?php echo e($typeMeta['label']); ?></button>
                    </form>
                </div>
            </div>

            <p class="participation-hint mb-3"><i class="bi bi-info-circle"></i> Complete title, date, and max score to unlock grading. Add or delete items anytime; default labels renumber automatically while grades are preserved.</p>

            <?php if (empty($items)): ?>
                <div class="empty-state large">
                    <i class="bi <?php echo e($typeMeta['icon']); ?>"></i>
                    <span>No <?php echo e(strtolower($typeMeta['plural'])); ?> generated yet.</span>
                </div>
            <?php else: ?>
                <div class="meeting-list">
                    <?php foreach ($items as $item): ?>
                        <?php
                        $graded = (int) $item['score_count'] > 0;
                        $gradeable = is_assessment_item_gradeable($item);
                        $isGroup = assessment_item_is_group($item);
                        ?>
                        <article class="meeting-item <?php echo $gradeable ? '' : 'is-inactive'; ?>">
                            <div>
                                <strong><?php echo e($item['title']); ?></strong>
                                <span>
                                    <?php echo e($typeMeta['label']); ?> <?php echo e((string) $item['position']); ?> &bull; Max <?php echo e(format_score($item['max_score'])); ?>
                                    <?php echo !empty($item['scheduled_date']) ? ' &bull; ' . e(date('M j, Y', strtotime((string) $item['scheduled_date']))) : ''; ?>
                                    <?php echo $isGroup ? ' &bull; Group' : ''; ?>
                                </span>
                                <?php if (!$gradeable): ?>
                                    <span class="meeting-status-badge is-pending"><i class="bi bi-exclamation-circle-fill"></i> Needs setup</span>
                                <?php elseif ($graded): ?>
                                    <span class="meeting-status-badge is-completed"><i class="bi bi-check-circle-fill"></i> <?php echo e((string) $item['score_count']); ?> graded</span>
                                <?php else: ?>
                                    <span class="meeting-status-badge is-upcoming"><i class="bi bi-pencil"></i> Ready to grade</span>
                                <?php endif; ?>
                            </div>
                            <div class="meeting-actions">
                                <?php if ($gradeable): ?>
                                    <a class="btn btn-classaide" href="<?php echo e(assessment_type_href($typeMeta, $type, $classId, ['item' => (int) $item['id']])); ?>"><i class="bi bi-card-checklist"></i> Grade</a>
                                <?php endif; ?>
                                <button class="btn btn-copy" type="button" data-bs-toggle="modal" data-bs-target="#editAssessmentItemModal-<?php echo e((string) $item['id']); ?>"><i class="bi bi-pencil-square"></i> Set up</button>
                                <form method="post" action="<?php echo e(assessment_type_href($typeMeta, $type, $classId)); ?>" class="d-inline" data-confirm-action="Delete &quot;<?php echo e($item['title']); ?>&quot;?<?php echo $graded ? ' Its ' . (int) $item['score_count'] . ' recorded grade(s) will also be removed.' : ''; ?> Remaining <?php echo e(strtolower($typeMeta['plural'])); ?> will renumber automatically.">
                                    <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                                    <input type="hidden" name="class_action" value="assessment_item_delete">
                                    <input type="hidden" name="item_id" value="<?php echo e((string) $item['id']); ?>">
                                    <button class="btn btn-copy btn-danger-soft" type="submit" aria-label="Delete <?php echo e($item['title']); ?>"><i class="bi bi-trash"></i></button>
                                </form>
                            </div>
                        </article>

                        <?php render_assessment_item_modal($pdo, $classId, $item, $typeMeta, $type, $csrfToken, $classGroupings, (int) $item['id'] === $editTargetItemId ? $itemFieldErrors : []); ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php render_student_assessment_modal($classId, $type, $typeMeta, build_student_assessment_overview($pdo, $classId, $type)); ?>
        <?php endif; ?>
    </section>
    <?php
}

function render_grouping_config_fields(string $idPrefix, bool $includeName = true): void
{
    $methods = grouping_methods();
    ?>
    <div class="grouping-config">
        <?php if ($includeName): ?>
            <div class="field field-wide">
                <label for="<?php echo e($idPrefix); ?>grouping_name" class="form-label">Grouping name</label>
                <input type="text" class="form-control" id="<?php echo e($idPrefix); ?>grouping_name" name="grouping_name" maxlength="150" placeholder="e.g. Lab Groups">
            </div>
        <?php endif; ?>

        <div class="section-heading compact">
            <h2>Method</h2>
            <span>How students are assigned</span>
        </div>
        <div class="picker-mode" role="radiogroup" aria-label="Grouping method">
            <?php foreach ($methods as $key => $meta): ?>
                <label class="picker-mode-option">
                    <input type="radio" name="grouping_method" value="<?php echo e($key); ?>" <?php echo $key === 'random' ? 'checked' : ''; ?>>
                    <span><i class="bi <?php echo e($meta['icon']); ?>"></i> <?php echo e($meta['label']); ?></span>
                </label>
            <?php endforeach; ?>
        </div>

        <div class="form-grid">
            <div class="field">
                <label for="<?php echo e($idPrefix); ?>grouping_size_by" class="form-label">Divide by</label>
                <select class="form-control" id="<?php echo e($idPrefix); ?>grouping_size_by" name="grouping_size_by">
                    <option value="groups">Number of groups</option>
                    <option value="per_group">Students per group</option>
                </select>
            </div>
            <div class="field">
                <label for="<?php echo e($idPrefix); ?>grouping_size_value" class="form-label">Value</label>
                <input type="number" class="form-control" id="<?php echo e($idPrefix); ?>grouping_size_value" name="grouping_size_value" value="4" min="1" max="100" step="1">
            </div>
        </div>

        <label class="picker-check">
            <input type="checkbox" name="grouping_assign_leaders" value="1">
            <span>Assign group leaders (Suggested/Random pick the strongest member)</span>
        </label>
    </div>
    <?php
}

function render_groupings_workspace(PDO $pdo, int $instructorId, array $class, string $csrfToken, array $errors, string $successMessage): void
{
    $classId = (int) $class['id'];
    $requestedGroupingId = (int) ($_GET['grouping'] ?? 0);

    if ($requestedGroupingId > 0) {
        $grouping = grouping_belongs_to_instructor($pdo, $requestedGroupingId, $instructorId);
        if ($grouping && (int) $grouping['class_id'] === $classId) {
            render_grouping_edit($pdo, $classId, $grouping, $csrfToken, $errors, $successMessage);
            return;
        }
    }

    $groupings = get_class_groupings($pdo, $classId, 'class');
    ?>
    <section class="class-section mt-4">
        <?php if ($successMessage !== ''): ?>
            <div class="alert alert-success" role="alert"><?php echo e($successMessage); ?></div>
        <?php endif; ?>
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger" role="alert">
                <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <div class="section-heading">
            <h2>Class Groupings</h2>
            <button class="btn btn-classaide" type="button" data-bs-toggle="modal" data-bs-target="#createGroupingModal"><i class="bi bi-plus-circle"></i> New grouping</button>
        </div>
        <p class="participation-hint mb-3"><i class="bi bi-info-circle"></i> Reusable groupings for group activities, projects, lab work, and presentations. Create by Random, Suggested (balanced), or Manual assignment.</p>

        <?php if (empty($groupings)): ?>
            <div class="empty-state large">
                <i class="bi bi-diagram-3"></i>
                <span>No groupings yet. Create your first reusable class grouping.</span>
            </div>
        <?php else: ?>
            <div class="meeting-list">
                <?php foreach ($groupings as $grouping): ?>
                    <article class="meeting-item">
                        <div>
                            <strong><?php echo e($grouping['name']); ?></strong>
                            <span>
                                <?php echo e(grouping_methods()[$grouping['method']]['label'] ?? 'Manual'); ?>
                                &bull; <?php echo e((string) $grouping['group_count']); ?> group<?php echo (int) $grouping['group_count'] === 1 ? '' : 's'; ?>
                                &bull; <?php echo e((string) $grouping['member_count']); ?> assigned
                            </span>
                        </div>
                        <div class="meeting-actions">
                            <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'groupings') . '?grouping=' . (int) $grouping['id']); ?>"><i class="bi bi-pencil-square"></i> Edit</a>
                            <form method="post" action="<?php echo e(instructor_class_route($classId, 'groupings')); ?>" data-confirm-action="Delete this grouping? Activities using it will lose their grouping reference.">
                                <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                                <input type="hidden" name="class_action" value="grouping_delete">
                                <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                                <input type="hidden" name="grouping_id" value="<?php echo e((string) $grouping['id']); ?>">
                                <button class="btn btn-copy btn-danger-soft" type="submit"><i class="bi bi-trash"></i> Delete</button>
                            </form>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <div class="modal fade" id="createGroupingModal" tabindex="-1" aria-labelledby="createGroupingModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h2 class="modal-title h5" id="createGroupingModalLabel">New Grouping</h2>
                        <p class="mb-0 text-secondary small">Generate groups automatically, then fine-tune names, leaders, and membership.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form method="post" action="<?php echo e(instructor_class_route($classId, 'groupings')); ?>" novalidate>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                        <input type="hidden" name="class_action" value="grouping_create">
                        <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                        <input type="hidden" name="grouping_context" value="class">
                        <?php render_grouping_config_fields('create_grouping_'); ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-copy" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-classaide"><i class="bi bi-magic"></i> Generate grouping</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php
}

function render_grouping_edit(PDO $pdo, int $classId, array $grouping, string $csrfToken, array $errors, string $successMessage, string $backUrl = '', string $backLabel = ''): void
{
    if ($backUrl === '') {
        $backUrl = instructor_class_route($classId, 'groupings');
    }
    if ($backLabel === '') {
        $backLabel = 'All groupings';
    }

    $groupingId = (int) $grouping['id'];
    $groups = get_grouping_with_groups($pdo, $groupingId);
    $roster = get_class_enrolled_students($pdo, $classId);
    $memberMap = get_grouping_member_map($pdo, $groupingId); // student_id => group_id
    ?>
    <section class="class-section mt-4" data-grouping-editor
        data-grouping-id="<?php echo e((string) $groupingId); ?>"
        data-csrf="<?php echo e($csrfToken); ?>"
        data-ajax-url="<?php echo e(url_for('ajax/grouping.php')); ?>">
        <?php if ($successMessage !== ''): ?>
            <div class="alert alert-success" role="alert"><?php echo e($successMessage); ?></div>
        <?php endif; ?>
        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger" role="alert">
                <ul class="mb-0"><?php foreach ($errors as $error): ?><li><?php echo e($error); ?></li><?php endforeach; ?></ul>
            </div>
        <?php endif; ?>

        <div class="class-context-header">
            <div>
                <div class="eyebrow">Grouping &bull; <?php echo e(grouping_methods()[$grouping['method']]['label'] ?? 'Manual'); ?></div>
                <h2><?php echo e($grouping['name']); ?></h2>
                <p><?php echo count($groups); ?> group<?php echo count($groups) === 1 ? '' : 's'; ?> &bull; <?php echo count($roster); ?> students</p>
            </div>
            <a class="btn btn-copy" href="<?php echo e($backUrl); ?>"><i class="bi bi-arrow-left"></i> <?php echo e($backLabel); ?></a>
        </div>

        <div class="field field-wide mt-3">
            <label class="form-label">Grouping name</label>
            <input type="text" class="form-control" value="<?php echo e($grouping['name']); ?>" maxlength="150" data-grouping-rename aria-label="Grouping name">
        </div>

        <div class="grouping-group-grid mt-3">
            <?php foreach ($groups as $group): ?>
                <?php $gid = (int) $group['id']; ?>
                <article class="grouping-group-card" data-group-card data-group-id="<?php echo e((string) $gid); ?>">
                    <div class="form-grid">
                        <div class="field field-wide">
                            <label class="form-label">Group name</label>
                            <input type="text" class="form-control" value="<?php echo e($group['name']); ?>" maxlength="150" data-group-rename aria-label="Group name">
                        </div>
                        <div class="field field-wide">
                            <label class="form-label">Leader</label>
                            <select class="form-control" data-group-leader aria-label="Group leader">
                                <option value="0">No leader</option>
                                <?php foreach ($group['members'] as $member): ?>
                                    <option value="<?php echo e((string) $member['student_id']); ?>" <?php echo (int) $group['leader_student_id'] === (int) $member['student_id'] ? 'selected' : ''; ?>><?php echo e($member['student_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="grouping-group-members" data-group-members>
                        <?php if (empty($group['members'])): ?>
                            <span class="text-secondary small" data-empty-members>No members yet &mdash; assign below.</span>
                        <?php else: ?>
                            <?php foreach ($group['members'] as $member): ?>
                                <span class="status-pill small tone-slate"><?php echo e($member['student_name']); ?></span>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>

        <div class="section-heading mt-4">
            <h2>Assign students</h2>
            <span>Changes save automatically</span>
        </div>
        <div data-student-search-scope>
            <?php render_student_search_bar(); ?>
            <div class="grouping-assign-list" data-student-search-list>
                <?php foreach ($roster as $student): ?>
                    <?php
                    $studentId = (int) $student['id'];
                    $currentGroupId = (int) ($memberMap[$studentId] ?? 0);
                    ?>
                    <div class="grouping-assign-row" data-search-terms="<?php echo e(student_search_terms($student)); ?>">
                        <span class="grouping-assign-identity">
                            <strong><?php echo e($student['student_name']); ?></strong>
                            <small><?php echo e($student['student_no'] ?: 'No student number'); ?></small>
                        </span>
                        <select class="form-control" data-assign-student="<?php echo e((string) $studentId); ?>" aria-label="Group for <?php echo e($student['student_name']); ?>">
                            <option value="0" <?php echo $currentGroupId === 0 ? 'selected' : ''; ?>>Unassigned</option>
                            <?php foreach ($groups as $group): ?>
                                <option value="<?php echo e((string) $group['id']); ?>" <?php echo $currentGroupId === (int) $group['id'] ? 'selected' : ''; ?>><?php echo e($group['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php render_student_search_empty(); ?>
        </div>

        <p class="participation-hint mt-2"><i class="bi bi-check2-circle"></i> Group names, leaders, and student assignments save automatically &mdash; no submit needed.</p>
    </section>
    <?php
}

function render_instructor_class_workspace(array $class, string $classView, array $viewMeta, string $baseJoinUrl, PDO $pdo, int $instructorId, string $csrfToken, array $errors, string $successMessage, int $editTargetItemId = 0, array $itemFieldErrors = []): void
{
    $classId = (int) $class['id'];
    $joinLink = $baseJoinUrl . urlencode((string) $class['class_code']);
    $classLabel = instructor_class_label($class);
    $createdAt = !empty($class['created_at']) ? date('M j, Y', strtotime((string) $class['created_at'])) : 'Not available';
    ?>
    <section class="class-section">
        <div class="class-context-header">
            <div>
                <div class="eyebrow">Selected class</div>
                <h2><?php echo e($classLabel); ?></h2>
                <p><?php echo e($class['subject_name']); ?><?php echo !empty($class['subject_code']) ? ' (' . e($class['subject_code']) . ')' : ''; ?></p>
            </div>
            <div class="class-context-actions">
                <button class="btn btn-copy" type="button" data-bs-toggle="modal" data-bs-target="#editClassModal-<?php echo e((string) $classId); ?>">
                    <i class="bi bi-pencil-square"></i> Edit class
                </button>
                <a class="btn btn-copy" href="<?php echo e(url_for('classes')); ?>">
                    <i class="bi bi-arrow-left"></i> All classes
                </a>
            </div>
        </div>

        <div class="class-context-meta">
            <span><i class="bi bi-calendar2-week"></i><?php echo e($class['schedule'] ?: 'No schedule set'); ?></span>
            <span><i class="bi bi-calendar3"></i><?php echo e($class['school_year'] ?: 'No school year'); ?></span>
            <span><i class="bi bi-journal-bookmark"></i><?php echo e($class['term'] ?: 'No semester'); ?></span>
            <span><i class="bi bi-people"></i><?php echo e((string) $class['student_count']); ?> students</span>
            <span><i class="bi bi-clock-history"></i>Created <?php echo e($createdAt); ?></span>
            <span><i class="bi bi-circle-fill"></i><?php echo e($class['status']); ?></span>
        </div>

        <?php if ($classView === 'attendance'): ?>
            <?php render_attendance_workspace($pdo, $instructorId, $class, $csrfToken, $errors, $successMessage); ?>
        <?php elseif ($classView === 'participation'): ?>
            <?php render_participation_workspace($pdo, $instructorId, $class, $csrfToken, $errors, $successMessage); ?>
        <?php elseif ($classView === 'activities'): ?>
            <?php render_assessment_workspace($pdo, $instructorId, $class, $csrfToken, $errors, $successMessage, 'activity', $editTargetItemId, $itemFieldErrors); ?>
        <?php elseif ($classView === 'quizzes'): ?>
            <?php render_assessment_workspace($pdo, $instructorId, $class, $csrfToken, $errors, $successMessage, 'quiz', $editTargetItemId, $itemFieldErrors); ?>
        <?php elseif ($classView === 'midterm'): ?>
            <?php render_assessment_workspace($pdo, $instructorId, $class, $csrfToken, $errors, $successMessage, 'midterm', $editTargetItemId, $itemFieldErrors); ?>
        <?php elseif ($classView === 'finals'): ?>
            <?php render_assessment_workspace($pdo, $instructorId, $class, $csrfToken, $errors, $successMessage, 'finals', $editTargetItemId, $itemFieldErrors); ?>
        <?php elseif ($classView === 'groupings'): ?>
            <?php render_groupings_workspace($pdo, $instructorId, $class, $csrfToken, $errors, $successMessage); ?>
        <?php elseif ($classView === 'major-exam'): ?>
            <?php
            $majorExamCategorySlug = (string) ($_GET['category'] ?? '');
            $majorExamCategory = $majorExamCategorySlug !== '' ? get_major_exam_category_by_slug($pdo, (int) $class['id'], $majorExamCategorySlug) : null;
            ?>
            <?php if ($majorExamCategory === null): ?>
                <div class="empty-state large mt-4"><i class="bi bi-mortarboard"></i><span>This major exam category was not found. It may have been deleted.</span></div>
            <?php else: ?>
                <?php render_assessment_workspace($pdo, $instructorId, $class, $csrfToken, $errors, $successMessage, $majorExamCategorySlug, $editTargetItemId, $itemFieldErrors); ?>
            <?php endif; ?>
        <?php elseif ($classView === 'requirement'): ?>
            <?php
            $requirementComponentId = (int) ($_GET['component'] ?? 0);
            $requirementComponent = $requirementComponentId > 0 ? get_requirement_component($pdo, (int) $class['id'], $requirementComponentId) : null;
            ?>
            <?php if ($requirementComponent === null): ?>
                <div class="empty-state large mt-4"><i class="bi bi-list-check"></i><span>This requirement component was not found. It may have been deleted.</span></div>
            <?php else: ?>
                <?php render_requirement_component_workspace($pdo, $instructorId, $class, $csrfToken, $errors, $successMessage, $requirementComponent); ?>
            <?php endif; ?>
        <?php elseif ($classView === 'dashboard'): ?>
            <?php render_insights_dashboard_workspace($pdo, $class); ?>
        <?php elseif ($classView === 'analytics'): ?>
            <?php render_insights_analytics_workspace($pdo, $class); ?>
        <?php elseif ($classView === 'predictions'): ?>
            <?php render_insights_predictions_workspace($pdo, $class); ?>
        <?php elseif ($classView === 'recommendations'): ?>
            <?php render_insights_recommendations_workspace($pdo, $class); ?>
        <?php elseif ($classView === 'overview'): ?>
            <div class="metric-grid class-overview-grid mt-4">
                <article class="metric-card tone-indigo">
                    <div class="metric-icon"><i class="bi bi-door-open"></i></div>
                    <div>
                        <div class="metric-label">Class code</div>
                        <div class="metric-value compact"><?php echo e($class['class_code']); ?></div>
                        <div class="metric-note">Students use this to join.</div>
                    </div>
                </article>
                <article class="metric-card tone-emerald">
                    <div class="metric-icon"><i class="bi bi-people"></i></div>
                    <div>
                        <div class="metric-label">Students</div>
                        <div class="metric-value"><?php echo e((string) $class['student_count']); ?></div>
                        <div class="metric-note">Active enrollments.</div>
                    </div>
                </article>
                <article class="metric-card tone-amber">
                    <div class="metric-icon"><i class="bi bi-calendar-event"></i></div>
                    <div>
                        <div class="metric-label">Term</div>
                        <div class="metric-value compact"><?php echo e($class['term'] ?: 'Not set'); ?></div>
                        <div class="metric-note"><?php echo e($class['school_year'] ?: 'No school year set'); ?></div>
                    </div>
                </article>
                <article class="metric-card">
                    <div class="metric-icon"><i class="bi bi-easel2"></i></div>
                    <div>
                        <div class="metric-label">Section</div>
                        <div class="metric-value compact"><?php echo e($class['section'] ?: 'Not set'); ?></div>
                        <div class="metric-note"><?php echo e($class['subject_name']); ?></div>
                    </div>
                </article>
            </div>

            <section class="content-grid two-columns mt-4">
                <article class="widget-panel">
                    <div class="section-heading">
                        <h2>Quick Actions</h2>
                        <span>Class</span>
                    </div>
                    <div class="class-action-grid">
                        <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'attendance')); ?>"><i class="bi bi-calendar-check"></i> Attendance</a>
                        <a class="btn btn-copy" href="<?php echo e(url_for('pages/instructor/students.php?class=' . $classId)); ?>"><i class="bi bi-people"></i> Students</a>
                        <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'participation')); ?>"><i class="bi bi-chat-square-text"></i> Participation</a>
                        <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'activities')); ?>"><i class="bi bi-journal-check"></i> Activities</a>
                        <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'quizzes')); ?>"><i class="bi bi-patch-question"></i> Quizzes</a>
                        <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'midterm')); ?>"><i class="bi bi-clipboard-data"></i> Midterm</a>
                        <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'finals')); ?>"><i class="bi bi-clipboard2-check"></i> Finals</a>
                        <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'analytics')); ?>"><i class="bi bi-graph-up"></i> Analytics</a>
                        <a class="btn btn-copy" href="<?php echo e(instructor_class_route($classId, 'predictions')); ?>"><i class="bi bi-stars"></i> Predictions</a>
                    </div>
                </article>

                <article class="widget-panel">
                    <div class="section-heading">
                        <h2>Invite Link</h2>
                        <span>Share</span>
                    </div>
                    <p>Share this link with students who need to join the class.</p>
                    <div class="invite-row mt-auto">
                        <input type="text" class="form-control" value="<?php echo e($joinLink); ?>" readonly>
                        <button class="btn btn-copy" type="button" data-copy="<?php echo e($joinLink); ?>">
                            <i class="bi bi-link-45deg"></i> Copy link
                        </button>
                    </div>
                </article>
            </section>

            <?php
            $isFinalized = !empty($class['finalized_at']);
            $finalizationReadiness = $isFinalized ? ['is_ready' => true, 'issues' => []] : get_class_finalization_readiness($pdo, $classId);
            ?>
            <section class="class-section mt-4">
                <div class="section-heading">
                    <h2>Class Finalization</h2>
                    <span><?php echo $isFinalized ? 'Finalized' : 'Not finalized'; ?></span>
                </div>

                <?php if ($isFinalized): ?>
                    <div class="alert alert-success" role="alert">
                        <i class="bi bi-lock-fill"></i> This class was finalized on <?php echo e(date('M j, Y g:i A', strtotime((string) $class['finalized_at']))); ?>. Grades and records are locked — no further edits are allowed.
                    </div>
                    <div class="class-action-grid">
                        <a class="btn btn-classaide" href="<?php echo e(url_for('pages/instructor/grade-sheet.php?class_id=' . $classId)); ?>" target="_blank" rel="noopener">
                            <i class="bi bi-file-earmark-pdf"></i> View Grade Sheet
                        </a>
                        <form method="post" action="<?php echo e(url_for('pages/instructor/classes.php')); ?>" data-confirm-action="Un-finalize this class? It will become editable again and its records will no longer be protected from grading-settings changes.">
                            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                            <input type="hidden" name="class_action" value="unfinalize">
                            <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                            <button class="btn btn-copy" type="submit"><i class="bi bi-unlock"></i> Un-finalize</button>
                        </form>
                    </div>
                <?php else: ?>
                    <?php if (!$finalizationReadiness['is_ready']): ?>
                        <div class="alert alert-warning" role="alert">
                            <strong>Some grading is still incomplete:</strong>
                            <ul class="mb-0">
                                <?php foreach ($finalizationReadiness['issues'] as $issue): ?>
                                    <li><?php echo e($issue['label']); ?>: <?php echo e((string) $issue['incomplete_count']); ?> of <?php echo e((string) $issue['total']); ?> student<?php echo (int) $issue['total'] === 1 ? '' : 's'; ?> incomplete</li>
                                <?php endforeach; ?>
                            </ul>
                            <p class="mb-0 mt-2">You can still finalize — this is a heads-up, not a requirement.</p>
                        </div>
                    <?php endif; ?>
                    <p>Finalizing locks this class from further edits (attendance, grades, groupings, settings) and generates its official grade sheet.</p>
                    <div class="class-action-grid">
                        <a class="btn btn-copy" href="<?php echo e(url_for('pages/instructor/grade-sheet.php?class_id=' . $classId)); ?>" target="_blank" rel="noopener">
                            <i class="bi bi-file-earmark-pdf"></i> Preview Grade Sheet
                        </a>
                        <form method="post" action="<?php echo e(url_for('pages/instructor/classes.php')); ?>" data-confirm-action="<?php echo e('Finalize this class? It cannot be edited afterward except by un-finalizing.' . (!$finalizationReadiness['is_ready'] ? ' ' . count($finalizationReadiness['issues']) . ' grading component(s) are still incomplete — finalize anyway?' : '')); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                            <input type="hidden" name="class_action" value="finalize">
                            <input type="hidden" name="class_id" value="<?php echo e((string) $classId); ?>">
                            <button class="btn btn-classaide" type="submit"><i class="bi bi-lock-fill"></i> Finalize Class</button>
                        </form>
                    </div>
                <?php endif; ?>
            </section>
        <?php else: ?>
            <article class="widget-panel class-workspace-panel mt-4">
                <div class="section-heading">
                    <h2><?php echo e((string) $viewMeta['label']); ?></h2>
                    <span>Class module</span>
                </div>
                <p><?php echo e((string) $viewMeta['description']); ?></p>
                <div class="empty-state large">
                    <i class="bi <?php echo e((string) $viewMeta['icon']); ?>"></i>
                    <span><?php echo e((string) $viewMeta['label']); ?> workspace for <?php echo e($classLabel); ?> is ready for its module content.</span>
                </div>
            </article>
        <?php endif; ?>
    </section>

    <?php render_edit_class_modal($pdo, $class, $csrfToken); ?>
    <?php
}

render_dashboard_page([
    'role_label' => 'Instructor',
    'fallback_name' => 'Instructor',
    'title' => $pageTitle,
    'eyebrow' => $pageEyebrow,
    'description' => $pageDescription,
    'active_route' => $activeRoute,
    'menu' => $menu,
    'content' => function () use ($pdo, $instructorId, $errors, $successMessage, $formData, $scheduleData, $assessmentTotalsInput, $csrfToken, $classes, $allClasses, $baseJoinUrl, $selectedClass, $classView, $classViewMeta, $searchTerm, $autoOpenModal, $postedAction, $editTargetClassId, $editTargetItemId, $itemFieldErrors) {
        ?>
        <?php if ($selectedClass !== null): ?>
            <?php render_instructor_class_workspace($selectedClass, $classView, $classViewMeta, $baseJoinUrl, $pdo, $instructorId, $csrfToken, $errors, $successMessage, $editTargetItemId, $itemFieldErrors); ?>
            <?php return; ?>
        <?php endif; ?>

        <?php if ($autoOpenModal !== ''): ?>
            <span data-auto-open-modal="<?php echo e($autoOpenModal); ?>" hidden></span>
        <?php endif; ?>

        <section class="class-section">
            <div class="section-heading">
                <h2>My Classes</h2>
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <span><?php echo count($classes); ?> shown</span>
                    <a class="btn btn-copy" href="<?php echo e(url_for('classes/archived')); ?>">
                        <i class="bi bi-archive"></i> Archived
                    </a>
                    <button class="btn btn-classaide" type="button" data-bs-toggle="modal" data-bs-target="#createClassModal">
                        <i class="bi bi-plus-circle"></i> Create class
                    </button>
                </div>
            </div>

            <div class="class-toolbar">
                <form class="class-search-form" method="get" action="<?php echo e(url_for('classes')); ?>">
                    <label class="visually-hidden" for="class_search">Search classes</label>
                    <div class="search-input-wrap">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <input type="search" class="form-control" id="class_search" name="q" value="<?php echo e($searchTerm); ?>" placeholder="Search by class, section, subject, or code">
                    </div>
                    <button class="btn btn-copy" type="submit"><i class="bi bi-search"></i> Search</button>
                    <?php if ($searchTerm !== ''): ?>
                        <a class="btn btn-copy" href="<?php echo e(url_for('classes')); ?>"><i class="bi bi-x-circle"></i> Clear</a>
                    <?php endif; ?>
                </form>
                <span><?php echo count($allClasses); ?> active total</span>
            </div>

            <?php if ($successMessage !== ''): ?>
                <div class="alert alert-success" role="alert"><?php echo e($successMessage); ?></div>
            <?php endif; ?>

            <?php if (!empty($errors) && $autoOpenModal === ''): ?>
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">
                        <?php foreach ($errors as $error): ?>
                            <li><?php echo e($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if (empty($classes)): ?>
                <div class="empty-state large">
                    <i class="bi bi-easel2"></i>
                    <span><?php echo $searchTerm !== '' ? 'No active classes match your search.' : 'No classes yet. Use Create class to generate your first join code.'; ?></span>
                </div>
            <?php else: ?>
                <div class="class-grid">
                    <?php foreach ($classes as $class): ?>
                        <?php $joinLink = $baseJoinUrl . urlencode((string) $class['class_code']); ?>
                        <article class="class-card">
                            <div class="class-card-top">
                                <div>
                                    <h3><?php echo e($class['class_name']); ?></h3>
                                    <p><?php echo e($class['subject_name']); ?><?php echo !empty($class['section']) ? ' &middot; ' . e($class['section']) : ''; ?></p>
                                </div>
                                <div class="d-flex gap-1 align-items-start">
                                    <span class="status-pill small"><?php echo e($class['status']); ?></span>
                                    <?php if (!empty($class['finalized_at'])): ?>
                                        <span class="status-pill small tone-slate"><i class="bi bi-lock-fill"></i> Finalized</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="class-meta">
                                <span><i class="bi bi-calendar2-week"></i><?php echo e($class['schedule'] ?: 'No schedule set'); ?></span>
                                <span><i class="bi bi-calendar3"></i><?php echo e($class['school_year'] ?: 'No school year'); ?></span>
                                <span><i class="bi bi-journal-bookmark"></i><?php echo e($class['term'] ?: 'No semester'); ?></span>
                                <span><i class="bi bi-people"></i><?php echo e((string) $class['student_count']); ?> students</span>
                            </div>
                            <div class="join-box">
                                <div>
                                    <span class="join-label">Class code</span>
                                    <strong><?php echo e($class['class_code']); ?></strong>
                                </div>
                                <button class="btn btn-copy" type="button" data-copy="<?php echo e($class['class_code']); ?>">
                                    <i class="bi bi-copy"></i> Copy code
                                </button>
                            </div>
                            <div class="invite-row">
                                <input type="text" class="form-control" value="<?php echo e($joinLink); ?>" readonly>
                                <button class="btn btn-copy" type="button" data-copy="<?php echo e($joinLink); ?>">
                                    <i class="bi bi-link-45deg"></i> Copy link
                                </button>
                            </div>
                            <div class="class-card-actions">
                                <a class="btn btn-copy" href="<?php echo e(url_for('pages/instructor/students.php?class=' . (int) $class['id'])); ?>">
                                    <i class="bi bi-people"></i> Students
                                </a>
                                <a class="btn btn-copy" href="<?php echo e(instructor_class_route((int) $class['id'])); ?>">
                                    <i class="bi bi-box-arrow-up-right"></i> Open class
                                </a>
                                <button class="btn btn-copy" type="button" data-bs-toggle="modal" data-bs-target="#editClassModal-<?php echo e((string) $class['id']); ?>">
                                    <i class="bi bi-pencil-square"></i> Edit
                                </button>
                                <form method="post" action="<?php echo e(url_for('pages/instructor/classes.php')); ?>" data-confirm-action="Archive this class? You can restore it from Archived Classes.">
                                    <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                                    <input type="hidden" name="class_action" value="archive">
                                    <input type="hidden" name="class_id" value="<?php echo e((string) $class['id']); ?>">
                                    <button class="btn btn-copy" type="submit"><i class="bi bi-archive"></i> Archive</button>
                                </form>
                                <form method="post" action="<?php echo e(url_for('pages/instructor/classes.php')); ?>" data-confirm-action="Delete this class permanently? This cannot be undone.">
                                    <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                                    <input type="hidden" name="class_action" value="delete">
                                    <input type="hidden" name="class_id" value="<?php echo e((string) $class['id']); ?>">
                                    <button class="btn btn-copy btn-danger-soft" type="submit"><i class="bi bi-trash"></i> Delete</button>
                                </form>
                            </div>
                        </article>

                        <?php render_edit_class_modal($pdo, $class, $csrfToken, $errors, $postedAction, $editTargetClassId, $formData, $scheduleData, $assessmentTotalsInput); ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <div class="modal fade" id="createClassModal" tabindex="-1" aria-labelledby="createClassModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-xl modal-dialog-scrollable class-management-modal">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h2 class="modal-title h5" id="createClassModalLabel">Create Class</h2>
                            <p class="mb-0 text-secondary small">Set up the class details students will use when joining.</p>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>

                    <form method="post" action="<?php echo e(url_for('pages/instructor/classes.php')); ?>" novalidate>
                        <div class="modal-body">
                            <?php if ($postedAction === 'create' && !empty($errors)): ?>
                                <div class="alert alert-danger" role="alert">
                                    <p class="fw-semibold mb-2">Please fix the following:</p>
                                    <ul class="mb-0">
                                        <?php foreach ($errors as $error): ?>
                                            <li><?php echo e($error); ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                            <?php endif; ?>

                            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                            <input type="hidden" name="class_action" value="create">

                            <div class="form-grid">
                                <div class="field field-wide">
                                    <label for="class_name" class="form-label">Class name</label>
                                    <input type="text" class="form-control" id="class_name" name="class_name" value="<?php echo e($formData['class_name']); ?>" maxlength="150" placeholder="e.g. BSIT 1-A" required>
                                </div>
                                <div class="field">
                                    <label for="subject_name" class="form-label">Subject name</label>
                                    <input type="text" class="form-control" id="subject_name" name="subject_name" value="<?php echo e($formData['subject_name']); ?>" maxlength="150" placeholder="Fundamentals of Programming" required>
                                </div>
                                <div class="field">
                                    <label for="subject_code" class="form-label">Subject code</label>
                                    <input type="text" class="form-control" id="subject_code" name="subject_code" value="<?php echo e($formData['subject_code']); ?>" maxlength="50" placeholder="ITEC 102">
                                </div>
                                <div class="field">
                                    <label for="section" class="form-label">Section</label>
                                    <input type="text" class="form-control" id="section" name="section" value="<?php echo e($formData['section']); ?>" maxlength="100" placeholder="1-A">
                                </div>
                                <div class="field">
                                    <label for="schedule" class="form-label">Schedule</label>
                                    <input type="text" class="form-control" id="schedule" name="schedule" value="<?php echo e($formData['schedule']); ?>" maxlength="150" placeholder="TTh 8:30 AM - 10:00 AM">
                                </div>
                                <div class="field">
                                    <label for="school_year" class="form-label">School year</label>
                                    <select class="form-control" id="school_year" name="school_year">
                                        <?php render_school_year_options($formData['school_year']); ?>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="term" class="form-label">Term</label>
                                    <select class="form-control" id="term" name="term">
                                        <?php render_academic_term_options($formData['term']); ?>
                                    </select>
                                </div>
                                <div class="field">
                                    <label for="dean_name" class="form-label">Department dean / supervisor</label>
                                    <input type="text" class="form-control" id="dean_name" name="dean_name" value="<?php echo e($formData['dean_name']); ?>" maxlength="150" placeholder="e.g. Francis F. Balahadia, DIT" required>
                                    <small class="text-muted">Signs off on this class's finalized grade sheet ("Checked by").</small>
                                </div>
                                <div class="field">
                                    <label for="department" class="form-label">Department</label>
                                    <input type="text" class="form-control" id="department" name="department" value="<?php echo e($formData['department']); ?>" maxlength="150" placeholder="e.g. College of Information Technology" required>
                                    <small class="text-muted">Printed at the top of this class's finalized grade sheet.</small>
                                </div>
                                <div class="field field-wide">
                                    <label for="description" class="form-label">Description</label>
                                    <textarea class="form-control" id="description" name="description" rows="4" maxlength="1000" placeholder="Optional class notes for students"><?php echo e($formData['description']); ?></textarea>
                                </div>
                            </div>

                            <?php render_teaching_schedule_fields($scheduleData, 'create_'); ?>
                            <?php render_assessment_config_fields($assessmentTotalsInput, 'create_'); ?>
                        </div>

                        <div class="modal-footer">
                            <button type="button" class="btn btn-copy" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-classaide"><i class="bi bi-plus-circle"></i> Create class</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <?php
    },
]);
