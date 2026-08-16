# ClassAide — Demo Guide

> ⚠️ **This is a demo deployment**, not a production system. It runs on seeded/sample data for the purpose of showcasing the platform's design, features, and workflows. Do not enter real personal or academic records into this instance.

**Live demo:** https://classaidedemo.ccsbsis.com/

---

## Testing credentials

| Role | Username | Password |
|---|---|---|
| Administrator | `admin` | `Admin@123` |
| Instructor | `instructor` | `Instructor@123` |
| Student | `aldrin.torres.1a.1002` (or any seeded student account) | `Student@123` |

All seeded student accounts share the password `Student@123` — usernames follow a `firstname.lastname.section.studentnumber` pattern. Log in as the **instructor** account first to see the fullest picture of the platform (it has real classes, students, attendance history, and grades already populated); the admin and student accounts are best explored afterward to see how the same data looks from their side.

---

## What is ClassAide?

**ClassAide** ("Academic Performance Monitoring and Prediction System") is a web application for managing a classroom's day-to-day academic record-keeping — attendance, participation, activities, quizzes, and major exams — and turning that data into live, explainable insight into how each student is doing and where they're headed, without needing a separate spreadsheet or gradebook tool.

It's built around three roles — **Instructor**, **Administrator**, and **Student** — each with their own dashboard and permissions, all reading from the same underlying data so a grade entered by an instructor is instantly visible (in the appropriate form) to that student and to the administrator's institution-wide view.

The name reflects its two halves: **monitoring** (attendance, participation, grades — the record-keeping instructors already have to do) and **prediction** (a transparent, explainable forecasting layer on top of that data — not a black-box AI, but a weighted academic model an instructor or student can actually reason about).

---

## Roles & Features

### 🧑‍🏫 Instructor — the most fully built role

The instructor experience centers on **Classes**: each class is a self-contained workspace covering everything below.

- **Class management** — create/edit classes with a join code students use to enroll themselves, a weekly teaching schedule (days/times), archive/restore, and a hard-delete option for classes that were never used.
- **Attendance** — meeting-based (materialized from the weekly schedule for the whole term), per-student Present/Absent/Late/Excused, with automatic warning/at-risk notifications after repeated unexcused absences.
- **Participation** — a numeric score per student per meeting, mirroring attendance's shape.
- **Custom "Class Requirement" components** — instructors can add their own graded components beyond Attendance/Participation (e.g. "Behavior," "House Rules Compliance") that follow the same per-meeting, auto-dated grading pattern.
- **Activities & Quizzes** — instructor sets a target count, the system generates numbered items automatically; supports individual or **group grading** with reusable, algorithmically-generated (random/balanced/manual) student groupings.
- **Major Exams (Midterm/Finals)** — same grading engine as Activities/Quizzes, plus support for **custom major-exam categories** (e.g. "Prelim") that behave as full peers of Midterm/Finals.
- **Groupings** — a reusable, class-wide grouping tool independent of any one activity, with a live drag-and-drop-style editor that saves instantly (no save button).
- **Grading Settings** — a nested-category weight editor (Class Requirements → Attendance/Participation/custom items, Activities, Quizzes, Major Exams → Midterm/Finals/custom items) that must total exactly 100%; applies uniformly across every class the instructor teaches, so it's set once, not per class.
- **Insights** (per class): a live **Dashboard**, **Analytics** (descriptive/diagnostic breakdowns), **Predictions** (per-student forecasted final grade, risk level, and trend), and **Recommendations** (auto-generated, prescriptive suggestions for at-risk students, underperforming assessments, and struggling groups).
- **Class Finalization & Grade Sheet** — once a class's term is done, the instructor can **finalize** it: this locks every record (attendance, grades, groupings, settings) from further edits, with a readiness check that warns (without blocking) about anything still ungraded. Finalizing unlocks a **printable, official-style grade sheet** (browser print-to-PDF) with per-component breakdowns, a computed 1.00–5.00 grade and verbal rating, and "Prepared by / Checked by" signature lines.
- **Cross-class rollups** — a live **Dashboard** (KPIs across every class), a **Students** page (every student across every class with grade/attendance/risk, filterable), and an **Assessments** page (every gradeable item across every class with grading-progress status).

### 🛠️ Administrator — fully built

Institution-wide oversight, separate from any one class:

- **Dashboard** — live system rollup: users-by-role and classes-by-status charts, recent activity, system-wide at-risk count.
- **User Management** — list/filter/search across all roles; create, edit, approve pending signups, enable/disable, reset password, delete (with guardrails against locking yourself out or deleting the last admin).
- **Classes** — institution-wide class oversight (activate/archive/delete any instructor's class).
- **System Settings** — app name, institution name, default academic term, and the default dean/signatory name used on finalized grade sheets.
- **Announcements** — broadcast a message to every user, or a specific role, via the in-app notification bell.

### 🎓 Student — fully built

- **Dashboard** — a live rollup across every class the student is enrolled in: grades, attendance, a warnings preview, recent grades, upcoming meetings/deadlines.
- **My Classes** — join a class by code; jump to that class's insights.
- **Class Insights** — a per-class, tabbed view mirroring the instructor's own Predictions page but read-only: Grades, Attendance, Progress, Predictions, and a **Goal Analysis** tab where the student can set a target grade and see exactly what average they'd need on remaining work to hit it.
- **Warnings** — a single, severity-ranked list of risk signals across all of a student's classes (at-risk grade, low attendance, missing work, declining trend), each linking straight to the relevant detail.
- **Settings** — editable profile and password change.

---

## The prediction engine — how it actually works

This is deliberately **not** marketed as AI. It's a transparent, explainable **weighted-heuristic model**, computed live on every page load from real, already-entered data — no caching, no hidden training, nothing a teacher or student can't verify by hand:

- **Current grade** = weighted average of every grading component that already has data.
- **Predicted final grade** = each component projected forward at its current standing (or a sensible baseline for components with no data yet), weighted the same way, clamped 0–100.
- **Trend** = a least-squares slope over each student's chronological assessment scores (needs at least 3 data points to call a direction).
- **Risk level** (low/medium/high) = a blended score combining how far below target the grade is, attendance rate, trend direction, missing work, and score volatility.
- **Confidence** = how much of the term's total weight already has real data behind it.

Every number shown anywhere in Insights is one of these, or a direct derivation of it — there's no opaque model in between.

---

## Design

- A warm, terracotta/blue academic palette (see `--blue-950/900/800`, `--indigo-600`, `--emerald-500`, `--amber-500`, `--rose-500` design tokens in `css/dashboard.css`) — reused consistently across every stat tile, button, and status badge rather than ad-hoc colors per page.
- Bootstrap 5 as the structural/component base, with a hand-rolled design layer on top — no default Bootstrap look-and-feel leaking through.
- One shared dashboard "shell" (sidebar, topbar, page header) that every role's every page renders into, so navigation and layout feel identical across Administrator/Instructor/Student despite very different content.
- Mobile-responsive throughout: an off-canvas sidebar, stacked form/metric grids, and touch-sized controls below ~768px.
- Consistent interaction patterns re-used everywhere: confirm-dialogs before destructive actions, inline field validation with auto-reopening modals on error, a shared "student history" modal pattern (used identically for attendance, participation, and every assessment type), and a shared random/criteria-based "Pick a Student" tool for participation.

---

## Tech stack

- **Backend:** vanilla PHP (no framework, no Composer), PDO/MySQL with prepared statements throughout.
- **Database:** MySQL/MariaDB, self-migrating schema (tables/columns are created/altered automatically on load — no separate migration step to run).
- **Frontend:** Bootstrap 5.3.3 + Bootstrap Icons + Chart.js (all via CDN), plain hand-written CSS/JavaScript — no build step, no npm, no bundler.
- **Reporting:** the grade sheet is generated as print-optimized HTML and turned into a PDF via the browser's native print dialog — no PDF library involved.
- **Hosting/Deploy:** GitHub Actions FTP-deploys the repository to Hostinger on every push to `master`.

---

## A few honest notes for anyone evaluating this demo

- **This is a class project / portfolio-style build**, not a commercially hardened product — treat it accordingly.
- The **prediction/recommendation engine is a heuristic**, not machine learning — see "How it actually works" above. It's intentionally explainable rather than maximally accurate.
- There is **no automated test suite** — correctness is verified by exercising the app directly.
- Seeded demo data (classes, students, grades, attendance history) is fictional and exists purely to make every feature explorable without manual setup.
