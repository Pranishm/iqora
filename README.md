# iqora Private — AI-based Smart Adaptive Learning Platform

Detects individual, **topic-level** learning gaps and automatically delivers a personalized
learning path for every student.

Built for XAMPP (PHP 8.1 + MariaDB/MySQL). No Composer or Node build step — clone, import, run.

---

## 1. Setup

```bash
# 1. Start Apache and MySQL from the XAMPP control panel.

# 2. Import the schema and seed data
/Applications/XAMPP/xamppfiles/bin/mysql -u root < sql/schema.sql
/Applications/XAMPP/xamppfiles/bin/mysql -u root < sql/seed.sql

# 3. (Optional) Generate realistic demo activity so the dashboards,
#    heatmap and learning paths have data to show
/Applications/XAMPP/xamppfiles/bin/php sql/demo_activity.php
```

Then open **http://localhost/iqora/Private/**.

If your MySQL root account has a password, set it in `config/config.php` (`DB_PASS`).

### Demo accounts

| Role    | Email                    | Password     |
|---------|--------------------------|--------------|
| Student | `pranish@hexmind.local`  | `student123` |
| Teacher | `ravi@hexmind.local`     | `teacher123` |
| Admin   | `admin@hexmind.local`    | `admin123`   |

All fifteen seeded students share `student123` — five in each year:

| Year | Class | Roll numbers | Subjects |
|---|---|---|---|
| 1 | DIT-I | 25IT01–05 | IT101 Fundamentals of Computing, IT102 Programming Fundamentals |
| 2 | DIT-II | 24IT01–05 | IT201 Object-Oriented Programming, IT202 Computer Networks |
| 3 | DIT-III | 23IT01–05 | IT301 DBMS, IT302 Programming in C, IT303 Data Structures |

A student is enrolled only in the subjects taught in their own year, so a first-year
student sees eight quizzes rather than all thirty-one.

---

## 2. How the platform works

The pipeline follows the block diagram exactly:

```
Registration/Login
      -> Topic-wise Quiz Module
      -> Performance Checker      (marks, accuracy, time taken)
      -> AI Analysis Engine       (weak vs strong topics)
      -> Personalized Learning Plan  +  Progress Tracker
            |                                |
            |-> Resource Library             |-> Teacher Dashboard
            |-> AI Chatbot
            |-> Gamification
            |-> Revision Reminder
```

### The AI Analysis Engine — `lib/AnalysisEngine.php`

For every (student, topic) pair it derives four signals from the raw attempt data:

| Signal          | Meaning                                                        |
|-----------------|----------------------------------------------------------------|
| **accuracy**    | correctness rate across every question ever answered on the topic |
| **speed_index** | observed pace against each question's `expected_sec` baseline   |
| **consistency** | stability of per-attempt accuracy (standard deviation based)    |
| **trend**       | recent attempts vs earlier ones — improving / steady / declining |

These blend into a single **mastery score** (0–100):

```
aux     = weighted mean of speed, consistency and trend
mastery = accuracy x (W_ACCURACY + (1 - W_ACCURACY) x aux/100)
```

Accuracy **anchors** the score and the supporting signals can only discount it (by at most
`1 - W_ACCURACY`, i.e. 40% by default). This matters: an additive blend let a fast, consistent
student float a 44% accuracy up into "moderate", hiding the very gap the platform exists to find.
Under the anchored model that student is correctly flagged **weak**.

Classification: `< 50` weak · `50–74` moderate · `>= 75` strong. All thresholds and weights live
in `config/config.php`.

### The Learning Path Generator — `lib/PathGenerator.php`

Takes the weak topics, orders them by **prerequisite chain first** (`topics.sequence`) and severity
second, then for each topic queues the easiest resources first and closes with a re-test quiz.
Every step records *why* it was chosen. Generating a new path supersedes the old one, so history
is preserved. Revision reminders are scheduled on a widening interval per topic.

### The Chatbot — `lib/Chatbot.php`

Resolves questions against the student's own `topic_performance` rows, so answers are specific
("You have 5 weak topics: …") rather than generic. Works fully offline. Setting `AI_API_ENABLED`
in `config/config.php` routes answers through an external LLM with the student's analysis passed
as grounding; the built-in resolver remains the fallback on any failure.

### Learning types — `lib/LearnerProfile.php`

Two students can average the same mark and need opposite help. The profiler reads the four
signals together rather than just the average:

| Type | Reached when | What it means |
|---|---|---|
| **Confident** | accuracy ≥ 75, pace ≥ 75 | Right answers, comfortably in time |
| **Methodical** | accuracy ≥ 75, pace < 75 | Right answers, but slow |
| **Improving** | accuracy 50–74, more topics improving than declining | Middling but climbing |
| **Developing** | accuracy 50–74 otherwise | Middle of the road, no clear direction |
| **Inconsistent** | consistency < 55 with 4+ attempts | Scores swing between attempts |
| **Rushing** | accuracy < 50, pace ≥ 80 | Fast and wrong — likely guessing |
| **Needs Support** | accuracy < 50, pace < 80 | Slow and wrong — missing fundamentals |

Inconsistency is tested *first* once there is enough data: a student swinging between 20% and
90% is badly served by being called "Developing" on the average of the two.

Each type carries a teaching recommendation, so *Rushing* tells a teacher to slow the student
down while *Needs Support* sends them back to the earliest weak topic.

### Suggestions

`LearnerProfile::suggestions()` (per student) and `ClassAnalytics::recommendations()` (per class)
return prioritised, data-backed actions. Every one quotes the numbers that produced it, so the
reasoning can be checked:

> **Slow down before you answer** — You finish questions faster than expected (pace 100%) but
> only answer 48% correctly. Re-read each question and check the options before choosing.

The rules are deterministic and run offline. Nothing here depends on an external model; the
optional LLM hook exists for the chatbot only.

### Class analysis — `lib/ClassAnalytics.php`

`teacher/analytics.php` reports cohort size, average marks (marks earned over marks available),
**quiz participation**, average mastery, the learning-type mix, a per-student table sorted
lowest-marks-first, and weak topics grouped subject by subject with the names of the students
who are weak on each.

Participation is quizzes attempted out of quizzes available — engagement with the assessments,
not classroom attendance. There is no register in the schema, and the page says so, because a
topic nobody attempts produces no data and would otherwise look like a topic with no gap.

### Who sees which analysis

| View | Student | Teacher | Admin |
|---|:--:|:--:|:--:|
| `student/analysis.php` — own learning type, weak topics by subject, suggestions | ✅ | — | — |
| `teacher/student_detail.php` — one student's learning type, gaps and suggestions | — | ✅ | ✅ |
| `teacher/analytics.php` — class marks, participation, learning-type mix | — | ✅ | ✅ |
| `admin/analytics.php` — platform-wide performance, content coverage, engagement | — | — | ✅ |

Admins already passed the guards on the teacher views; they simply had no navigation
links to them. The admin sidebar now carries an **Insights** group pointing at the class
analysis, heatmap, students and reports, alongside its own platform-wide page.

The admin view answers a different question from the teacher one. A teacher asks *who is
weak*; an admin asks *can we even measure this?* — so `admin/analytics.php` reports content
coverage (topics with no quiz can never surface as a gap, however badly students would do
on them), topics with no study material, students who have never attempted anything, and
accounts inactive for two weeks.

### Year groups and the Faculty Desk — `teacher/faculty.php`

`users.year_level` and `subjects.year_level` carry 1, 2 or 3. Enrolment is derived from
them, so a student only ever sees their own year's subjects and quizzes.

The Faculty Desk is the page a teacher works from:

- **Year tabs** — All / First / Second / Third, each showing its student count.
- **Filters** — search by name or roll number, plus subject, learning type, and a "Show"
  filter for below-50% marks, has weak topics, on track, or never attempted. Active
  filters appear as chips you click to remove.
- **Click-to-sort columns** — student, year, learning type, marks, mastery, participation,
  weak count, last active. Clicking the active column reverses it; an arrow marks it.
- **A "How to use this page" panel**, because a page with this many controls needs one.

Sorting is server-side against a whitelist, so an unknown `?sort=` falls back to the
default rather than reaching the query. Every control is a plain link or GET form, so any
view can be bookmarked or shared as a URL.

**Participation is per student, not per platform.** Enrolment is year-scoped, so the
denominator is the quizzes *that* student can take. Counting every quiz on the platform
made a first-year student who had done six of their eight quizzes read as "6 of 31", and
dropped the reported class participation from 85% to 23%.

---

## 3. Project layout

```
config/     config.php (tunables, thresholds), database.php (PDO)
includes/   auth.php, functions.php, layout.php  — session, guards, chrome
lib/        AnalysisEngine.php   per-topic analysis: accuracy, pace, consistency, trend
            LearnerProfile.php   learning type + per-student suggestions
            ClassAnalytics.php   cohort marks, participation, learning-type mix
            PathGenerator.php    personalized learning plan
            Gamification.php     points, levels, streaks, badges
            Chatbot.php          grounded doubt-clearing assistant
sql/        schema.sql, seed.sql, demo_activity.php
student/    dashboard, AI analysis, quizzes, quiz runner + submit, results,
            learning path, resources, progress, chatbot, achievements, reminders
teacher/    dashboard, faculty desk (year groups + sorting), class analysis,
            weak-topic heatmap, student detail (incl. per-student AI analysis),
            quizzes & questions, resources, reports (CSV export)
admin/      dashboard, AI analytics (platform-wide), accounts,
            subjects & topics, activity logs
api/        chat.php — JSON endpoint for the chatbot
assets/     css/style.css, js/app.js, js/quiz.js
```

---

## 4. Design system

`assets/css/style.css` is token-driven — colour, spacing, radius, elevation and type
are all CSS custom properties declared once on `:root`, so the whole UI retramps from
one place.

- **Palette** — navy (`--navy-700 #1E2761`) and gold (`--gold-500 #FFC857`) carried from the
  Review-1 deck, plus a neutral ramp and three semantic pairs (weak / moderate / strong)
  each with a matching background and border tint.
- **Spacing** — a 4px scale (`--s1` … `--s9`). Padding and gaps only ever use these,
  which is what keeps the rhythm consistent across every page.
- **Type** — Cambria for headings (the deck's academic voice), the system sans for UI text.
  One `.eyebrow` / `.small` / `.tiny` ladder rather than ad-hoc font sizes.
- **Elevation** — two-layer low-opacity shadows (`--sh-1` … `--sh-3`) instead of a single
  hard drop shadow.
- **Icons** — `includes/icons.php` renders inline stroke SVGs via `icon('name', size)`.
  Inline rather than a font or sprite so they inherit `currentColor` and cost no request.

Components: `.card`, `.stat`, `.btn` (+`--gold` `--ghost` `--danger` `--sm` `--block`),
`.chip`, `.tag`, `.meter`, `.table`, `.step`, `.lrow`, `.alert`, `.empty`, `.heat`.
Responsive at 1180px and 900px; the sidebar becomes a horizontal nav on small screens,
and a print stylesheet strips chrome for the teacher reports.

Two CSS details worth knowing, because both cost time to find:

- The form rule uses `background-color`, not the `background` shorthand. The shorthand
  resets `background-image` to none, and `.input` (0,1,0) outranks the bare `select`
  rule (0,0,1) that paints the dropdown chevron — so the shorthand silently erased it.
- Heatmap column headers wrap inside a fixed-width inner `div`. `max-width` on a `<th>`
  is ignored under auto table layout, so the labels bled into each other.

---

## 5. Writing UI text

All user-facing text follows the same few rules, because mixing registers is what made
earlier versions hard to read.

**One word per concept.** A topic is *weak*, *moderate* or *strong* — never "needs work",
"skill gap" or "learning gap". The four measured signals are always *Accuracy*, *Pace*,
*Consistency* and *Trend*, spelled out in full. No `Acc.` / `Cons.` / `Att.` abbreviations.

**Never print a database value.** The `trend` column stores `new` / `steady` / `improving` /
`declining`. Dropping those straight into a sentence produced things like *"new across 1
attempt"*. Use the helpers in `includes/functions.php`:

| Helper | Purpose | Example |
|---|---|---|
| `trend_phrase($t)` | a whole sentence | `Your scores are slipping.` |
| `trend_phrase($t, 'label')` | a table cell | `First attempt` |
| `status_label($s)` | matches the chips | `Weak` |
| `attempts_phrase($n)` | pluralises | `2 attempts` |
| `list_phrase([...])` | joins as a person would | `A, B and C` |

**Write sentences, not fragments.** Generated strings state what happened, then what it means:

> You answered 40% correctly on your first attempt. Your mastery of this topic is 36%.

not `Mastery 36% - accuracy 40%, new across 1 attempt`.

Trends get their own sentence rather than a trailing clause — *"over 2 attempts and slipping"*
attaches the trend to the attempt count instead of to the student.

**Say it in the reader's terms.** Students see "quiz", not "diagnostic assessment"; "your
mastery", not "blended mastery score". Table and column names never appear on screen.

**Any question the UI suggests must actually work.** The chatbot's suggestion chips are
matched against the intent resolver in `lib/Chatbot.php`; if you add a chip, add its wording
to the matching intent's keyword list.

---

## 6. Security

- Passwords hashed with `password_hash()` (bcrypt).
- Every query uses PDO prepared statements with emulation disabled.
- CSRF token required on all state-changing POSTs (`csrf_check()`).
- Role guards via `require_login('student')` / `('teacher','admin')` etc.
- Session ID regenerated on login; `httponly` + `SameSite=Lax` cookies.
- All output escaped through `e()`.
- Ownership is enforced in the query, not just the UI — a student cannot complete another
  student's learning-path item even by posting its id directly.

---

## 7. Notes and known limits

- Per-question timing is reported by the browser and is therefore advisory. It is clamped
  server-side (0–3600s per question, total capped at the quiz time limit) so it cannot be used to
  distort the speed signal, but a determined user could still under-report it. Server-side timing
  would need a per-question round trip.
- The deck specifies React / Node / MongoDB; this implementation is PHP / MySQL to run directly
  on XAMPP as requested. The architecture and module boundaries are unchanged.
- The `uploads/` directory is reserved for the cloud-storage integration shown in the architecture
  diagram; resource files are currently referenced by URL.
- Email / SMS / push notification services from the architecture diagram are represented by the
  in-app `notifications` table; no external gateway is wired up.
