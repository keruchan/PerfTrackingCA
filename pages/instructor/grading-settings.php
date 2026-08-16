<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/sidebar_config.php';
require_once __DIR__ . '/../../includes/dashboard_layout.php';
require_once __DIR__ . '/../../includes/insights_management.php';

require_role('instructor');

$instructorId = current_instructor_id($pdo);
if ($instructorId === null) {
    redirect_to('pages/auth/logout.php');
}

ensure_class_management_schema($pdo);
ensure_insights_schema($pdo);

// Grading Settings applies to every EDITABLE class this instructor owns — no
// per-class picker. Weights and custom categories are still stored per class
// under the hood (see insights_management.php), but every save/add/remove
// here fans out to all of them, keyed on the "source" (oldest editable) class
// for display. Finalized and archived classes are permanently excluded from
// both the read and write side — a later weight change must never silently
// alter a class that's already locked in.
$allClasses = get_all_instructor_classes($pdo, $instructorId);
$editableClasses = array_values(array_filter(
    $allClasses,
    static fn (array $class): bool => $class['status'] !== 'archived' && $class['finalized_at'] === null
));
$lockedClassCount = count($allClasses) - count($editableClasses);
$classIds = array_map(static fn (array $class): int => (int) $class['id'], $editableClasses);
$sourceClassId = get_instructor_grading_source_class_id($editableClasses);

$errors = [];
$fieldErrors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $gradingAction = (string) ($_POST['grading_action'] ?? '');

    if (!csrf_is_valid('csrf_grading_settings_token', (string) ($_POST['csrf_token'] ?? ''))) {
        $errors[] = 'Your session expired. Please try again.';
    } elseif ($sourceClassId === null) {
        $errors[] = empty($allClasses)
            ? 'Create a class first, then set its grading weights here.'
            : 'All of your classes are finalized or archived — there is nothing editable to apply weights to.';
    } else {
        if ($gradingAction === 'save_weights') {
            $leavesForValidation = get_class_grading_leaves($pdo, $sourceClassId);
            [$clean, $fieldErrors] = validate_grading_weights($_POST, $leavesForValidation);
            if (empty($fieldErrors)) {
                apply_grading_weights_to_all_classes($pdo, $classIds, $clean, $leavesForValidation);
                rotate_csrf_token('csrf_grading_settings_token');
                $_SESSION['grading_success'] = 'Grading weights saved for all classes.';
                redirect_to('settings/grading');
            }
        } elseif ($gradingAction === 'add_requirement_component') {
            $label = trim((string) ($_POST['label'] ?? ''));
            $maxScoreRaw = trim((string) ($_POST['max_score'] ?? ''));

            if ($label === '') {
                $errors[] = 'Enter a name for the new requirement.';
            } elseif (mb_strlen($label) > 150) {
                $errors[] = 'Requirement name must be 150 characters or fewer.';
            } elseif ($maxScoreRaw !== '' && (!is_numeric($maxScoreRaw) || (float) $maxScoreRaw <= 0 || (float) $maxScoreRaw > 1000)) {
                $errors[] = 'Max score must be a positive number.';
            } else {
                $maxScore = $maxScoreRaw === '' ? 100.0 : (float) $maxScoreRaw;
                create_requirement_component_for_all_classes($pdo, $classIds, $label, $maxScore);
                rotate_csrf_token('csrf_grading_settings_token');
                $_SESSION['grading_success'] = '"' . $label . '" added under Class Requirements in all classes. Set its weight below.';
                redirect_to('settings/grading');
            }
        } elseif ($gradingAction === 'remove_requirement_component') {
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $existing = $slug !== '' ? get_requirement_component_by_slug($pdo, $sourceClassId, $slug) : null;

            if ($existing === null) {
                $errors[] = 'That requirement component was not found.';
            } else {
                delete_requirement_component_by_slug_everywhere($pdo, $classIds, $slug);
                rotate_csrf_token('csrf_grading_settings_token');
                $_SESSION['grading_success'] = '"' . (string) $existing['label'] . '" removed from Class Requirements in all classes.';
                redirect_to('settings/grading');
            }
        } elseif ($gradingAction === 'add_major_exam_category') {
            $label = trim((string) ($_POST['label'] ?? ''));

            if ($label === '') {
                $errors[] = 'Enter a name for the new major exam.';
            } elseif (mb_strlen($label) > 150) {
                $errors[] = 'Major exam name must be 150 characters or fewer.';
            } else {
                create_major_exam_category_for_all_classes($pdo, $classIds, $label);
                rotate_csrf_token('csrf_grading_settings_token');
                $_SESSION['grading_success'] = '"' . $label . '" added under Major Exams in all classes. Set its weight below.';
                redirect_to('settings/grading');
            }
        } elseif ($gradingAction === 'remove_major_exam_category') {
            $slug = trim((string) ($_POST['slug'] ?? ''));
            $existing = $slug !== '' ? get_major_exam_category_by_slug($pdo, $sourceClassId, $slug) : null;

            if ($existing === null) {
                $errors[] = 'That major exam category was not found.';
            } else {
                delete_major_exam_category_by_slug_everywhere($pdo, $classIds, $slug);
                rotate_csrf_token('csrf_grading_settings_token');
                $_SESSION['grading_success'] = '"' . (string) $existing['label'] . '" removed from Major Exams in all classes.';
                redirect_to('settings/grading');
            }
        }
    }
}

$leaves = $sourceClassId !== null ? get_class_grading_leaves($pdo, $sourceClassId) : [];

$leafScoreCounts = [];
foreach ($leaves as $key => $leaf) {
    if (empty($leaf['deletable'])) {
        continue;
    }
    if (isset($leaf['component_id'])) {
        $leafScoreCounts[$key] = requirement_component_total_score_count_by_slug($pdo, $classIds, (string) $leaf['slug']);
    } elseif (isset($leaf['category_id'])) {
        $leafScoreCounts[$key] = major_exam_category_total_score_count_by_slug($pdo, $classIds, (string) $leaf['slug']);
    }
}

// Weights to show: repopulate from a failed save_weights POST, else the persisted values.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['grading_action'] ?? '') === 'save_weights' && !empty($fieldErrors)) {
    $displayWeights = [];
    foreach (['requirements', 'activities', 'quizzes', 'major_exams'] as $parentKey) {
        $displayWeights[$parentKey] = (string) ($_POST[$parentKey . '_weight'] ?? '');
    }
    foreach ($leaves as $key => $leaf) {
        $displayWeights[$key] = (string) ($_POST[$key . '_weight'] ?? '');
    }
    $displayWeights['passing_grade'] = (string) ($_POST['passing_grade'] ?? '');
    $displayWeights['grade_base'] = (string) ($_POST['grade_base'] ?? '');
} elseif ($sourceClassId !== null) {
    $row = get_class_grading_weights_row($pdo, $sourceClassId);
    $displayWeights = [
        'requirements' => format_score($row['requirements']),
        'activities' => format_score($row['activities']),
        'quizzes' => format_score($row['quizzes']),
        'major_exams' => format_score($row['major_exams']),
        'passing_grade' => format_score($row['passing_grade']),
        'grade_base' => format_score($row['grade_base']),
    ];
    foreach ($leaves as $key => $leaf) {
        $displayWeights[$key] = format_score($leaf['weight']);
    }
} else {
    $displayWeights = [];
}

$successFlash = $_SESSION['grading_success'] ?? null;
unset($_SESSION['grading_success']);
$csrfToken = csrf_token('csrf_grading_settings_token');
$sidebarClasses = instructor_sidebar_classes($pdo, $instructorId);

render_dashboard_page([
    'role_label' => 'Instructor',
    'fallback_name' => 'Instructor',
    'title' => 'Grading Settings',
    'eyebrow' => 'Settings',
    'description' => 'Set the grade-component weights that power grading, predictions, and insights — applied across all of your classes.',
    'active_route' => 'settings.grading',
    'menu' => instructor_sidebar_menu($sidebarClasses),
    'content' => function () use ($allClasses, $editableClasses, $lockedClassCount, $leaves, $leafScoreCounts, $displayWeights, $errors, $fieldErrors, $successFlash, $csrfToken) {
        $requirementChildren = array_filter($leaves, static fn (array $leaf): bool => $leaf['parent'] === 'requirements');
        $examChildren = array_filter($leaves, static fn (array $leaf): bool => $leaf['parent'] === 'major_exams');
        ?>
        <section class="content-grid two-columns">
            <article class="form-panel grading-settings-panel">
                <div class="section-heading">
                    <h2>Assessment Weights</h2>
                    <span>All classes</span>
                </div>

                <?php if ($successFlash): ?>
                    <div class="alert alert-success" role="alert"><?php echo e($successFlash); ?></div>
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

                <?php if (empty($editableClasses)): ?>
                    <div class="empty-state">
                        <i class="bi bi-easel2"></i>
                        <h3><?php echo empty($allClasses) ? 'No classes yet' : 'No editable classes'; ?></h3>
                        <p><?php echo empty($allClasses)
                            ? 'Create a class first, then set its grading weights here.'
                            : 'All of your classes are finalized or archived, so there is nothing to apply weights to.'; ?></p>
                        <a class="btn btn-classaide" href="<?php echo e(url_for('classes')); ?>">Go to Classes</a>
                    </div>
                <?php else: ?>
                    <p class="text-secondary mb-3">
                        These weights apply to every editable class you teach (<?php echo (int) count($editableClasses); ?> total). There's no per-class override — saving here updates all of them at once.
                        <?php if ($lockedClassCount > 0): ?>
                            <?php echo (int) $lockedClassCount; ?> finalized/archived class<?php echo $lockedClassCount === 1 ? '' : 'es'; ?> <?php echo $lockedClassCount === 1 ? 'is' : 'are'; ?> excluded and <?php echo $lockedClassCount === 1 ? 'keeps' : 'keep'; ?> its locked-in weights.
                        <?php endif; ?>
                    </p>

                    <form method="post" action="<?php echo e(url_for('settings/grading')); ?>" data-grading-weights-form novalidate>
                        <input type="hidden" name="grading_action" value="save_weights">
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">

                        <div class="grading-status" data-grading-status>
                            <div>
                                <span>Total weight</span>
                                <strong><span data-grading-total>0</span>%</strong>
                            </div>
                            <p data-grading-message>Class Requirements, Activities, Quizzes, and Major Exams must total exactly 100%.</p>
                        </div>
                        <?php if (isset($fieldErrors['total'])): ?>
                            <p class="field-error d-block"><?php echo e($fieldErrors['total']); ?></p>
                        <?php endif; ?>

                        <div class="grading-category-list">
                            <div class="grading-category<?php echo (isset($fieldErrors['requirements']) || isset($fieldErrors['requirements_children'])) ? ' is-invalid' : ''; ?>" data-grading-category="requirements">
                                <div class="grading-category-row">
                                    <label class="form-label" for="weight-requirements">Class Requirements</label>
                                    <div class="grading-weight-field">
                                        <div>
                                            <input type="number" class="form-control<?php echo isset($fieldErrors['requirements']) ? ' is-invalid' : ''; ?>"
                                                   id="weight-requirements" name="requirements_weight"
                                                   value="<?php echo e($displayWeights['requirements'] ?? ''); ?>" min="0" max="100" step="0.5"
                                                   data-grading-weight-input inputmode="decimal">
                                            <span>%</span>
                                        </div>
                                    </div>
                                    <div class="grading-row-actions"></div>
                                </div>
                                <?php if (isset($fieldErrors['requirements'])): ?>
                                    <p class="grading-category-error"><?php echo e($fieldErrors['requirements']); ?></p>
                                <?php endif; ?>
                                <?php if (isset($fieldErrors['requirements_children'])): ?>
                                    <p class="grading-category-error"><?php echo e($fieldErrors['requirements_children']); ?></p>
                                <?php endif; ?>

                                <div class="grading-subcategory-list" data-grading-children="requirements">
                                    <?php foreach ($requirementChildren as $key => $leaf): ?>
                                        <div class="grading-subcategory">
                                            <label class="form-label" for="weight-<?php echo e($key); ?>"><?php echo e($leaf['label']); ?></label>
                                            <div class="grading-weight-field">
                                                <div>
                                                    <input type="number" class="form-control<?php echo isset($fieldErrors[$key]) ? ' is-invalid' : ''; ?>"
                                                           id="weight-<?php echo e($key); ?>" name="<?php echo e($key); ?>_weight"
                                                           value="<?php echo e($displayWeights[$key] ?? '0'); ?>" min="0" max="100" step="0.5"
                                                           data-grading-child-input data-grading-parent="requirements" inputmode="decimal">
                                                    <span>%</span>
                                                </div>
                                            </div>
                                            <?php if (!empty($leaf['deletable'])): ?>
                                                <div class="grading-row-actions">
                                                    <button class="btn btn-copy btn-danger-soft" type="submit" form="remove-req-<?php echo e((string) $leaf['slug']); ?>" aria-label="Remove <?php echo e($leaf['label']); ?>"><i class="bi bi-trash"></i></button>
                                                </div>
                                            <?php else: ?>
                                                <div class="grading-row-actions"></div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <p class="grading-category-live-status" data-grading-child-status="requirements" hidden></p>

                                <div class="grading-add-form" data-grading-add-form>
                                    <input type="text" class="form-control" placeholder="e.g. Behavior" maxlength="150" form="add-req-form" name="label">
                                    <input type="number" class="form-control" placeholder="Max score" value="100" min="1" max="1000" step="1" form="add-req-form" name="max_score">
                                    <button class="btn btn-copy" type="submit" form="add-req-form"><i class="bi bi-plus-circle"></i> Add requirement</button>
                                </div>
                            </div>

                            <div class="grading-category<?php echo isset($fieldErrors['activities']) ? ' is-invalid' : ''; ?>">
                                <div class="grading-category-row">
                                    <label class="form-label" for="weight-activities">Activities</label>
                                    <div class="grading-weight-field">
                                        <div>
                                            <input type="number" class="form-control<?php echo isset($fieldErrors['activities']) ? ' is-invalid' : ''; ?>"
                                                   id="weight-activities" name="activities_weight"
                                                   value="<?php echo e($displayWeights['activities'] ?? ''); ?>" min="0" max="100" step="0.5"
                                                   data-grading-weight-input inputmode="decimal">
                                            <span>%</span>
                                        </div>
                                    </div>
                                    <div class="grading-row-actions"></div>
                                </div>
                                <?php if (isset($fieldErrors['activities'])): ?>
                                    <p class="grading-category-error"><?php echo e($fieldErrors['activities']); ?></p>
                                <?php endif; ?>
                            </div>

                            <div class="grading-category<?php echo isset($fieldErrors['quizzes']) ? ' is-invalid' : ''; ?>">
                                <div class="grading-category-row">
                                    <label class="form-label" for="weight-quizzes">Quizzes</label>
                                    <div class="grading-weight-field">
                                        <div>
                                            <input type="number" class="form-control<?php echo isset($fieldErrors['quizzes']) ? ' is-invalid' : ''; ?>"
                                                   id="weight-quizzes" name="quizzes_weight"
                                                   value="<?php echo e($displayWeights['quizzes'] ?? ''); ?>" min="0" max="100" step="0.5"
                                                   data-grading-weight-input inputmode="decimal">
                                            <span>%</span>
                                        </div>
                                    </div>
                                    <div class="grading-row-actions"></div>
                                </div>
                                <?php if (isset($fieldErrors['quizzes'])): ?>
                                    <p class="grading-category-error"><?php echo e($fieldErrors['quizzes']); ?></p>
                                <?php endif; ?>
                            </div>

                            <div class="grading-category<?php echo (isset($fieldErrors['major_exams']) || isset($fieldErrors['major_exams_children'])) ? ' is-invalid' : ''; ?>" data-grading-category="major_exams">
                                <div class="grading-category-row">
                                    <label class="form-label" for="weight-major_exams">Major Exams</label>
                                    <div class="grading-weight-field">
                                        <div>
                                            <input type="number" class="form-control<?php echo isset($fieldErrors['major_exams']) ? ' is-invalid' : ''; ?>"
                                                   id="weight-major_exams" name="major_exams_weight"
                                                   value="<?php echo e($displayWeights['major_exams'] ?? ''); ?>" min="0" max="100" step="0.5"
                                                   data-grading-weight-input inputmode="decimal">
                                            <span>%</span>
                                        </div>
                                    </div>
                                    <div class="grading-row-actions"></div>
                                </div>
                                <?php if (isset($fieldErrors['major_exams'])): ?>
                                    <p class="grading-category-error"><?php echo e($fieldErrors['major_exams']); ?></p>
                                <?php endif; ?>
                                <?php if (isset($fieldErrors['major_exams_children'])): ?>
                                    <p class="grading-category-error"><?php echo e($fieldErrors['major_exams_children']); ?></p>
                                <?php endif; ?>

                                <div class="grading-subcategory-list" data-grading-children="major_exams">
                                    <?php foreach ($examChildren as $key => $leaf): ?>
                                        <div class="grading-subcategory">
                                            <label class="form-label" for="weight-<?php echo e($key); ?>"><?php echo e($leaf['label']); ?></label>
                                            <div class="grading-weight-field">
                                                <div>
                                                    <input type="number" class="form-control<?php echo isset($fieldErrors[$key]) ? ' is-invalid' : ''; ?>"
                                                           id="weight-<?php echo e($key); ?>" name="<?php echo e($key); ?>_weight"
                                                           value="<?php echo e($displayWeights[$key] ?? '0'); ?>" min="0" max="100" step="0.5"
                                                           data-grading-child-input data-grading-parent="major_exams" inputmode="decimal">
                                                    <span>%</span>
                                                </div>
                                            </div>
                                            <?php if (!empty($leaf['deletable'])): ?>
                                                <div class="grading-row-actions">
                                                    <button class="btn btn-copy btn-danger-soft" type="submit" form="remove-exam-<?php echo e((string) $leaf['slug']); ?>" aria-label="Remove <?php echo e($leaf['label']); ?>"><i class="bi bi-trash"></i></button>
                                                </div>
                                            <?php else: ?>
                                                <div class="grading-row-actions"></div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <p class="grading-category-live-status" data-grading-child-status="major_exams" hidden></p>

                                <div class="grading-add-form" data-grading-add-form>
                                    <input type="text" class="form-control" placeholder="e.g. Prelim" maxlength="150" form="add-exam-form" name="label">
                                    <button class="btn btn-copy" type="submit" form="add-exam-form"><i class="bi bi-plus-circle"></i> Add major exam</button>
                                </div>
                            </div>
                        </div>

                        <div class="grading-grade-options">
                            <div class="field">
                                <label class="form-label" for="passing_grade">Passing grade</label>
                                <div class="input-group">
                                    <input type="number" class="form-control<?php echo isset($fieldErrors['passing_grade']) ? ' is-invalid' : ''; ?>"
                                           id="passing_grade" name="passing_grade"
                                           value="<?php echo e($displayWeights['passing_grade'] ?? ''); ?>" min="1" max="100" step="0.5" inputmode="decimal">
                                    <span class="input-group-text">%</span>
                                </div>
                                <?php if (isset($fieldErrors['passing_grade'])): ?>
                                    <p class="field-error d-block"><?php echo e($fieldErrors['passing_grade']); ?></p>
                                <?php endif; ?>
                                <small class="text-muted">Used as the fail/pass threshold for predictions and at-risk flags.</small>
                            </div>

                            <div class="field">
                                <label class="form-label" for="grade_base">Grade base</label>
                                <div class="input-group">
                                    <input type="number" class="form-control<?php echo isset($fieldErrors['grade_base']) ? ' is-invalid' : ''; ?>"
                                           id="grade_base" name="grade_base"
                                           value="<?php echo e($displayWeights['grade_base'] ?? '50'); ?>" min="0" max="99.99" step="0.5" inputmode="decimal">
                                    <span class="input-group-text">%</span>
                                </div>
                                <?php if (isset($fieldErrors['grade_base'])): ?>
                                    <p class="field-error d-block"><?php echo e($fieldErrors['grade_base']); ?></p>
                                <?php endif; ?>
                                <small class="text-muted">Converts the final raw percentage using base + raw% x (100 - base). A final raw grade of 50 at base 50 becomes 75.</small>
                            </div>
                        </div>

                        <div class="grading-settings-actions">
                            <span class="grading-save-state" data-grading-dirty hidden><i class="bi bi-exclamation-circle-fill"></i> Unsaved changes</span>
                            <span class="grading-save-state is-saved" data-grading-clean hidden><i class="bi bi-check-circle-fill"></i> All changes saved</span>
                            <button class="btn btn-classaide" type="submit" data-grading-save><i class="bi bi-check2-circle"></i> Save weights for all classes</button>
                        </div>
                    </form>

                    <?php foreach ($requirementChildren as $key => $leaf): ?>
                        <?php if (empty($leaf['deletable'])) { continue; } ?>
                        <?php $scoreCount = $leafScoreCounts[$key] ?? 0; ?>
                        <form method="post" action="<?php echo e(url_for('settings/grading')); ?>" id="remove-req-<?php echo e((string) $leaf['slug']); ?>"
                              data-confirm-action="Remove &quot;<?php echo e($leaf['label']); ?>&quot; from all classes?<?php echo $scoreCount > 0 ? ' Its ' . (int) $scoreCount . ' recorded grade(s) across all classes will also be removed.' : ''; ?>">
                            <input type="hidden" name="grading_action" value="remove_requirement_component">
                            <input type="hidden" name="slug" value="<?php echo e((string) $leaf['slug']); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                        </form>
                    <?php endforeach; ?>

                    <?php foreach ($examChildren as $key => $leaf): ?>
                        <?php if (empty($leaf['deletable'])) { continue; } ?>
                        <?php $scoreCount = $leafScoreCounts[$key] ?? 0; ?>
                        <form method="post" action="<?php echo e(url_for('settings/grading')); ?>" id="remove-exam-<?php echo e((string) $leaf['slug']); ?>"
                              data-confirm-action="Remove &quot;<?php echo e($leaf['label']); ?>&quot; from all classes?<?php echo $scoreCount > 0 ? ' Its ' . (int) $scoreCount . ' recorded grade(s) across all classes will also be removed.' : ''; ?>">
                            <input type="hidden" name="grading_action" value="remove_major_exam_category">
                            <input type="hidden" name="slug" value="<?php echo e((string) $leaf['slug']); ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                        </form>
                    <?php endforeach; ?>

                    <form method="post" action="<?php echo e(url_for('settings/grading')); ?>" id="add-req-form" novalidate>
                        <input type="hidden" name="grading_action" value="add_requirement_component">
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                    </form>

                    <form method="post" action="<?php echo e(url_for('settings/grading')); ?>" id="add-exam-form" novalidate>
                        <input type="hidden" name="grading_action" value="add_major_exam_category">
                        <input type="hidden" name="csrf_token" value="<?php echo e($csrfToken); ?>">
                    </form>
                <?php endif; ?>
            </article>

            <aside class="info-panel">
                <div class="section-heading">
                    <h2>How weights are used</h2>
                    <span>Reference</span>
                </div>
                <div class="steps-list">
                    <div><strong>1</strong><span>These weights apply to every class you teach — there's no per-class override.</span></div>
                    <div><strong>2</strong><span>Class Requirements, Activities, Quizzes, and Major Exams must total exactly 100%.</span></div>
                    <div><strong>3</strong><span>Within Class Requirements and Major Exams, each item's weight must not exceed its category's total.</span></div>
                    <div><strong>4</strong><span>Add custom items — e.g. "Behavior" under Requirements or "Prelim" under Major Exams — to track more than the built-ins, in all classes at once.</span></div>
                    <div><strong>5</strong><span>Each student's current grade is the weighted average of completed components.</span></div>
                    <div><strong>6</strong><span>The passing grade sets the at-risk threshold across Insights.</span></div>
                </div>
            </aside>
        </section>
        <?php
    },
]);
