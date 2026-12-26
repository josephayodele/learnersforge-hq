<?php
// app/Controllers/HqControllers.php — HQ aggregate, registry, manage & audit.
// Every handler requires a valid HQ session (hqGuard). Write actions additionally
// require the 'superadmin' or 'manager' role; destructive deletes require 'superadmin'.

// ─── OverviewController ───────────────────────────────────────────────────────
class OverviewController {

    // Live stats for one school, computed inside its own database.
    public static function statsFor(string $schema): array {
        return SchoolDB::with($schema, static function () {
            $students = (int) (DB::one('SELECT COUNT(*) c FROM students s JOIN users u ON u.id = s.user_id WHERE s.deleted_at IS NULL AND u.deleted_at IS NULL')['c'] ?? 0);
            $staff    = (int) (DB::one('SELECT COUNT(*) c FROM staff s JOIN users u ON u.id = s.user_id WHERE s.deleted_at IS NULL AND u.deleted_at IS NULL')['c'] ?? 0);
            $collected   = (float) (DB::one('SELECT COALESCE(SUM(amount),0) t FROM payments')['t'] ?? 0);
            $outstanding = (float) (DB::one("SELECT COALESCE(SUM(balance),0) t FROM invoices WHERE status <> 'paid'")['t'] ?? 0);
            $att = DB::one("SELECT ROUND(100 * SUM(status='present') / NULLIF(COUNT(*),0)) rate, COUNT(*) marked FROM attendance WHERE date = CURDATE()") ?? [];
            $exams = (int) (DB::one('SELECT COUNT(*) c FROM exams')['c'] ?? 0);
            $g = DB::one('SELECT COUNT(*) entries, COUNT(DISTINCT student_id) graded, ROUND(AVG(score),1) avg FROM grades') ?? [];

            return [
                'students'          => $students,
                'staff'             => $staff,
                'fees_collected'    => $collected,
                'fees_outstanding'  => $outstanding,
                'attendance_today'  => isset($att['rate']) && $att['rate'] !== null ? (int) $att['rate'] : null,
                'attendance_marked' => (int) ($att['marked'] ?? 0),
                'exams'             => $exams,
                'results'           => [
                    'entries'         => (int) ($g['entries'] ?? 0),
                    'graded_students' => (int) ($g['graded'] ?? 0),
                    'avg_score'       => isset($g['avg']) && $g['avg'] !== null ? (float) $g['avg'] : null,
                ],
            ];
        });
    }

    public static function index(): void {
        hqGuard();
        $schools = DB::query('SELECT * FROM schools WHERE is_registered = 1 ORDER BY sort_order, name');

        $totals = [
            'schools'          => 0,
            'active'           => 0,
            'suspended'        => 0,
            'unreachable'      => 0,
            'students'         => 0,
            'staff'            => 0,
            'fees_collected'   => 0.0,
            'fees_outstanding' => 0.0,
            'exams'            => 0,
        ];
        $per = [];

        foreach ($schools as $s) {
            $totals['schools']++;
            ($s['status'] === 'suspended') ? $totals['suspended']++ : $totals['active']++;

            $row = [
                'id'     => (int) $s['id'],
                'slug'   => $s['slug'],
                'name'   => $s['name'],
                'domain' => $s['domain'],
                'status' => $s['status'],
                'color'  => $s['color'],
            ];
            try {
                $st = self::statsFor($s['db_schema']);
                $row = array_merge($row, $st, ['ok' => true]);
                $totals['students']         += $st['students'];
                $totals['staff']            += $st['staff'];
                $totals['fees_collected']   += $st['fees_collected'];
                $totals['fees_outstanding'] += $st['fees_outstanding'];
                $totals['exams']            += $st['exams'];
            } catch (\Throwable $e) {
                $row['ok'] = false;
                $row['error'] = 'unreachable';
                $totals['unreachable']++;
            }
            $per[] = $row;
        }

        respond(['totals' => $totals, 'schools' => $per, 'generated_at' => date('c')]);
    }
}

// ─── SchoolsController ────────────────────────────────────────────────────────
class SchoolsController {

    private static function find(int $id): array {
        $s = DB::one('SELECT * FROM schools WHERE id = ?', [$id]);
        if (!$s) respond(null, 404, 'School not found');
        return $s;
    }

    // Registry list + each school's live on/off status (read from its own DB).
    public static function index(): void {
        hqGuard();
        $rows = DB::query('SELECT * FROM schools ORDER BY sort_order, name');
        $out = [];
        foreach ($rows as $s) {
            $control = null;
            if ((int) $s['is_registered'] === 1) {
                try {
                    $control = SchoolDB::with($s['db_schema'], static fn() =>
                        DB::one('SELECT status, message, updated_by, updated_at FROM platform_control WHERE id = 1'));
                } catch (\Throwable $e) {
                    $control = null;
                }
            }
            $out[] = [
                'id'               => (int) $s['id'],
                'slug'             => $s['slug'],
                'name'             => $s['name'],
                'db_schema'        => $s['db_schema'],
                'domain'           => $s['domain'],
                'api_base_url'     => $s['api_base_url'],
                'color'            => $s['color'],
                'is_registered'    => (int) $s['is_registered'],
                'status'           => $control['status'] ?? $s['status'],
                'suspended_reason' => $s['suspended_reason'],
                'control'          => $control,
            ];
        }
        respond(['schools' => $out]);
    }

    // Candidate school databases on this account + whether each is already registered.
    public static function discover(): void {
        hqGuard(['superadmin', 'manager']);
        $prefix = (string) cfg('db_prefix', '');
        $hq = DB::hqSchema();
        $registered = [];
        foreach (DB::query('SELECT db_schema FROM schools') as $r) $registered[$r['db_schema']] = true;

        $out = [];
        foreach (DB::listSchemas($prefix) as $db) {
            if ($db === $hq) continue;
            $name = SchoolDB::probeName($db);
            $out[] = [
                'db_schema'     => $db,
                'detected_name' => $name,
                'is_school'     => $name !== null,
                'registered'    => isset($registered[$db]),
            ];
        }
        respond(['candidates' => $out, 'prefix' => $prefix]);
    }

    // Schema/migration status for every registered school. Checks each school DB's
    // information_schema for the objects that migrations 019–026 introduce, so HQ
    // can see — in one matrix — which schools still need a migration run. One query
    // per school (one existence subquery per migration); unreachable schools flagged.
    public static function migrations(): void {
        hqGuard();
        // key => human label; the SQL below returns one 0/1 column per key. Ordered
        // 011→026 because later migrations assume earlier tables already exist.
        $checks = [
            '011_transport_fee'     => 'Transport fee tracking',
            '012_staff_attendance'  => 'Staff attendance (HR)',
            '013_assignments'       => 'Online assignments',
            '014_communications'    => 'Communications & events',
            '015_platform_control'  => 'Platform control (HQ suspend)',
            '016_cgpa'              => 'CGPA grading (school)',
            '017_cgpa_class'        => 'CGPA grading (per-class)',
            '018_exam_time'         => 'Timed CBT exams',
            '019_parents'           => 'Parent logins & notifications',
            '020_results_fees'      => 'Results locked until fees paid',
            '021_ca_class'          => 'Per-class CA components',
            '022_report_opts'       => 'Report-card options (signature/position)',
            '023_broadcast'         => 'Broadcast → in-app notifications',
            '024_report_note'       => 'Report note (school-wide)',
            '025_report_note_class' => 'Report note (per-class)',
            '026_lesson_notes'      => 'Lesson notes',
        ];
        $sql =
            "SELECT
              (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='student_transport' AND COLUMN_NAME='fee_paid') AS `011_transport_fee`,
              (SELECT COUNT(*) FROM information_schema.TABLES  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='staff_attendance') AS `012_staff_attendance`,
              (SELECT COUNT(*) FROM information_schema.TABLES  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='assignments') AS `013_assignments`,
              (SELECT COUNT(*) FROM information_schema.TABLES  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='communications') AS `014_communications`,
              (SELECT COUNT(*) FROM information_schema.TABLES  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='platform_control') AS `015_platform_control`,
              (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='schools' AND COLUMN_NAME='cgpa_enabled') AS `016_cgpa`,
              (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='classes' AND COLUMN_NAME='cgpa_enabled') AS `017_cgpa_class`,
              (SELECT COUNT(*) FROM information_schema.TABLES  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='exam_attempts') AS `018_exam_time`,
              (SELECT COUNT(*) FROM information_schema.TABLES  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='parent_students') AS `019_parents`,
              (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='schools' AND COLUMN_NAME='results_require_fees') AS `020_results_fees`,
              (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='ca_types' AND COLUMN_NAME='class_id') AS `021_ca_class`,
              (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='schools' AND COLUMN_NAME='principal_signature_url') AS `022_report_opts`,
              (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='communications' AND COLUMN_NAME='sent_in_app') AS `023_broadcast`,
              (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='schools' AND COLUMN_NAME='report_note_title') AS `024_report_note`,
              (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='classes' AND COLUMN_NAME='report_note_title') AS `025_report_note_class`,
              (SELECT COUNT(*) FROM information_schema.TABLES  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='lesson_notes') AS `026_lesson_notes`";

        $migrationList = [];
        foreach ($checks as $key => $label) $migrationList[] = ['key' => $key, 'label' => $label];

        $schools = DB::query('SELECT * FROM schools WHERE is_registered = 1 ORDER BY sort_order, name');
        $per = []; $pendingTotal = 0; $reachable = 0; $fullyMigrated = 0;
        foreach ($schools as $s) {
            $row = ['id' => (int) $s['id'], 'slug' => $s['slug'], 'name' => $s['name'], 'color' => $s['color']];
            try {
                $res = SchoolDB::with($s['db_schema'], static fn() => DB::one($sql)) ?? [];
                $status = []; $pending = [];
                foreach ($checks as $key => $label) {
                    $applied = (int) ($res[$key] ?? 0) > 0;
                    $status[$key] = $applied;
                    if (!$applied) $pending[] = $key;
                }
                $row['ok'] = true;
                $row['status'] = $status;
                $row['pending'] = $pending;
                $row['pending_count'] = count($pending);
                $row['all_applied'] = count($pending) === 0;
                $pendingTotal += count($pending);
                $reachable++;
                if (!$pending) $fullyMigrated++;
            } catch (\Throwable $e) {
                $row['ok'] = false;
                $row['error'] = 'unreachable';
            }
            $per[] = $row;
        }

        respond([
            'migrations'     => $migrationList,
            'schools'        => $per,
            'pending_total'  => $pendingTotal,
            'reachable'      => $reachable,
            'fully_migrated' => $fullyMigrated,
            'generated_at'   => date('c'),
        ]);
    }

    public static function register(): void {
        $user = hqGuard(['superadmin', 'manager']);
        $b = body();
        $schema = trim($b['db_schema'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_]+$/', $schema)) respond(null, 422, 'Invalid schema name');
        if (DB::one('SELECT id FROM schools WHERE db_schema = ?', [$schema])) respond(null, 409, 'That database is already registered');

        $name = trim($b['name'] ?? '');
        if ($name === '') $name = SchoolDB::probeName($schema) ?? $schema;
        $slug = trim($b['slug'] ?? '');
        if ($slug === '') $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-') ?: $schema;
        if (DB::one('SELECT id FROM schools WHERE slug = ?', [$slug])) $slug .= '-' . substr(md5($schema), 0, 4);

        $domain = trim($b['domain'] ?? '');
        $color  = trim($b['color'] ?? '');
        $nid = DB::exec(
            'INSERT INTO schools (slug, name, db_schema, domain, color, is_registered) VALUES (?,?,?,?,?,1)',
            [$slug, $name, $schema, $domain ?: null, $color ?: null]
        );
        Audit::log($user, 'school.register', $schema, 'school', $nid, "Registered $name");
        respond(['id' => $nid], 201, 'School registered');
    }

    public static function update(int $id): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::find($id);
        $b = body();
        $fields = [];
        $params = [];
        foreach (['name', 'slug', 'domain', 'api_base_url', 'color', 'sort_order'] as $f) {
            if (!array_key_exists($f, $b)) continue;
            $val = ($b[$f] === '' ? null : $b[$f]);
            // Store `domain` as a bare host: strip scheme, any path, and trailing slash.
            if ($f === 'domain' && $val !== null) {
                $val = preg_replace('#^https?://#', '', trim((string) $val));
                $val = preg_replace('#[/?].*$#', '', $val);
            }
            if ($f === 'api_base_url' && $val !== null) {
                $val = rtrim(trim((string) $val), '/');
            }
            $fields[] = "`$f` = ?";
            $params[] = $val;
        }
        if (!$fields) respond(null, 422, 'Nothing to update');
        $params[] = $id;
        DB::run('UPDATE schools SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);
        Audit::log($user, 'school.update', $s['db_schema'], 'school', $id, 'Updated school registry');
        respond(['ok' => true]);
    }

    public static function suspend(int $id): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::find($id);
        $b = body();
        $reason = trim($b['reason'] ?? '');
        $message = trim($b['message'] ?? '');
        if ($message === '') $message = 'This school portal is temporarily unavailable. Please contact your administrator.';

        SchoolDB::with($s['db_schema'], static function () use ($message, $user) {
            DB::run(
                'INSERT INTO platform_control (id, status, message, updated_by) VALUES (1, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE status = VALUES(status), message = VALUES(message), updated_by = VALUES(updated_by)',
                ['suspended', $message, $user['email']]
            );
        });
        DB::run(
            'UPDATE schools SET status = ?, suspended_reason = ?, suspended_at = NOW(), suspended_by = ? WHERE id = ?',
            ['suspended', $reason ?: null, $user['email'], $id]
        );
        Audit::log($user, 'school.suspend', $s['db_schema'], 'school', $id, $reason !== '' ? "Suspended: $reason" : 'Suspended');
        respond(['ok' => true, 'status' => 'suspended']);
    }

    public static function resume(int $id): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::find($id);
        SchoolDB::with($s['db_schema'], static function () use ($user) {
            DB::run(
                'INSERT INTO platform_control (id, status, message, updated_by) VALUES (1, ?, NULL, ?)
                 ON DUPLICATE KEY UPDATE status = VALUES(status), message = NULL, updated_by = VALUES(updated_by)',
                ['active', $user['email']]
            );
        });
        DB::run('UPDATE schools SET status = ?, suspended_reason = NULL, suspended_at = NULL, suspended_by = ? WHERE id = ?',
            ['active', $user['email'], $id]);
        Audit::log($user, 'school.resume', $s['db_schema'], 'school', $id, 'Resumed');
        respond(['ok' => true, 'status' => 'active']);
    }
}

// ─── ManageController ─────────────────────────────────────────────────────────
class ManageController {

    private static function school(int $id): array {
        $s = DB::one('SELECT * FROM schools WHERE id = ? AND is_registered = 1', [$id]);
        if (!$s) respond(null, 404, 'School not found');
        return $s;
    }

    // Rich per-school drill-down.
    public static function detail(int $id): void {
        hqGuard();
        $s = self::school($id);
        $detail = SchoolDB::with($s['db_schema'], static function () {
            return [
                'info' => DB::one('SELECT id, name, code, email, phone, address, motto, logo_url, established, term_system, active FROM schools WHERE deleted_at IS NULL ORDER BY id LIMIT 1'),
                'by_class' => DB::query('SELECT c.id, c.name, COUNT(st.id) students FROM classes c LEFT JOIN students st ON st.class_id = c.id AND st.deleted_at IS NULL WHERE c.deleted_at IS NULL GROUP BY c.id, c.name ORDER BY c.name'),
                'genders' => DB::query('SELECT u.gender, COUNT(*) c FROM students s JOIN users u ON u.id = s.user_id WHERE s.deleted_at IS NULL AND u.deleted_at IS NULL GROUP BY u.gender'),
                'recent_payments' => DB::query('SELECT p.amount, p.payment_date, p.method, CONCAT(u.first_name, " ", u.last_name) student FROM payments p JOIN invoices i ON i.id = p.invoice_id JOIN students st ON st.id = i.student_id JOIN users u ON u.id = st.user_id ORDER BY p.id DESC LIMIT 8'),
            ];
        });
        respond([
            'school' => ['id' => (int) $s['id'], 'name' => $s['name'], 'slug' => $s['slug'], 'domain' => $s['domain'], 'status' => $s['status']],
            'stats'  => OverviewController::statsFor($s['db_schema']),
            'detail' => $detail,
        ]);
    }

    // ── Settings / branding ──
    public static function settings(int $id): void {
        hqGuard();
        $s = self::school($id);
        $info = SchoolDB::with($s['db_schema'], static fn() =>
            DB::one('SELECT id, name, code, email, phone, address, motto, logo_url, established, term_system, active FROM schools WHERE deleted_at IS NULL ORDER BY id LIMIT 1'));
        respond(['settings' => $info]);
    }

    public static function updateSettings(int $id): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::school($id);
        $b = body();
        SchoolDB::with($s['db_schema'], static function () use ($b) {
            $sc = DB::one('SELECT id FROM schools WHERE deleted_at IS NULL ORDER BY id LIMIT 1');
            if (!$sc) respond(null, 404, 'School record missing');
            $fields = [];
            $params = [];
            foreach (['name', 'email', 'phone', 'address', 'motto', 'logo_url', 'term_system', 'active'] as $k) {
                if (array_key_exists($k, $b)) { $fields[] = "`$k` = ?"; $params[] = ($b[$k] === '' ? null : $b[$k]); }
            }
            if (!$fields) respond(null, 422, 'Nothing to update');
            $params[] = $sc['id'];
            DB::run('UPDATE schools SET ' . implode(', ', $fields) . ' WHERE id = ?', $params);
        });
        Audit::log($user, 'settings.update', $s['db_schema'], 'school_settings', $id, 'Updated school settings');
        respond(['ok' => true]);
    }

    // ── Students ──
    public static function students(int $id): void {
        hqGuard();
        $s = self::school($id);
        $search = trim($_GET['search'] ?? '');
        $page   = max(1, (int) ($_GET['page'] ?? 1));
        $limit  = min(100, max(1, (int) ($_GET['per_page'] ?? 25)));
        $offset = ($page - 1) * $limit;

        $res = SchoolDB::with($s['db_schema'], static function () use ($search, $limit, $offset) {
            $where = 'u.deleted_at IS NULL AND s.deleted_at IS NULL';
            $p = [];
            if ($search !== '') {
                $where .= ' AND (u.first_name LIKE ? OR u.last_name LIKE ? OR s.student_id LIKE ?)';
                $w = "%$search%"; $p = [$w, $w, $w];
            }
            $total = (int) (DB::one("SELECT COUNT(*) c FROM students s JOIN users u ON u.id = s.user_id WHERE $where", $p)['c'] ?? 0);
            $pp = $p; $pp[] = $limit; $pp[] = $offset;
            $rows = DB::query(
                "SELECT s.id, s.student_id, s.class_id, s.guardian_name, s.guardian_phone, s.guardian_email, s.admission_date,
                        u.first_name, u.last_name, u.email, u.phone, u.gender, u.date_of_birth, u.is_active, c.name class_name
                 FROM students s JOIN users u ON u.id = s.user_id JOIN classes c ON c.id = s.class_id
                 WHERE $where ORDER BY u.last_name, u.first_name LIMIT ? OFFSET ?",
                $pp
            );
            return ['rows' => $rows, 'total' => $total];
        });
        respond([
            'students' => $res['rows'],
            'meta' => ['total' => $res['total'], 'page' => $page, 'per_page' => $limit, 'pages' => max(1, (int) ceil($res['total'] / $limit))],
        ]);
    }

    public static function updateStudent(int $id, int $sid): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::school($id);
        $b = body();
        SchoolDB::with($s['db_schema'], static function () use ($sid, $b) {
            $row = DB::one('SELECT id, user_id FROM students WHERE id = ?', [$sid]);
            if (!$row) respond(null, 404, 'Student not found');
            $uf = []; $up = [];
            foreach (['first_name', 'last_name', 'phone', 'gender', 'date_of_birth', 'address', 'is_active'] as $f) {
                if (array_key_exists($f, $b)) { $uf[] = "`$f` = ?"; $up[] = ($b[$f] === '' ? null : $b[$f]); }
            }
            if ($uf) { $up[] = $row['user_id']; DB::run('UPDATE users SET ' . implode(', ', $uf) . ' WHERE id = ?', $up); }
            $sf = []; $sp = [];
            foreach (['class_id', 'guardian_name', 'guardian_phone', 'guardian_email', 'admission_date'] as $f) {
                if (array_key_exists($f, $b)) { $sf[] = "`$f` = ?"; $sp[] = ($b[$f] === '' ? null : $b[$f]); }
            }
            if ($sf) { $sp[] = $sid; DB::run('UPDATE students SET ' . implode(', ', $sf) . ' WHERE id = ?', $sp); }
        });
        Audit::log($user, 'student.update', $s['db_schema'], 'student', $sid, 'Updated student');
        respond(['ok' => true]);
    }

    public static function deleteStudent(int $id, int $sid): void {
        $user = hqGuard(['superadmin']);
        $s = self::school($id);
        SchoolDB::with($s['db_schema'], static function () use ($sid) {
            $row = DB::one('SELECT user_id FROM students WHERE id = ?', [$sid]);
            if (!$row) respond(null, 404, 'Student not found');
            DB::run('UPDATE students SET deleted_at = NOW() WHERE id = ?', [$sid]);
            DB::run('UPDATE users SET deleted_at = NOW(), is_active = 0 WHERE id = ?', [$row['user_id']]);
        });
        Audit::log($user, 'student.delete', $s['db_schema'], 'student', $sid, 'Soft-deleted student');
        respond(['ok' => true]);
    }

    // ── Staff ──
    public static function staff(int $id): void {
        hqGuard();
        $s = self::school($id);
        $rows = SchoolDB::with($s['db_schema'], static fn() => DB::query(
            'SELECT st.id, st.staff_id, st.department, st.designation, st.qualification, st.hire_date, st.salary_grade,
                    u.first_name, u.last_name, u.email, u.phone, u.gender, u.is_active, u.role
             FROM staff st JOIN users u ON u.id = st.user_id
             WHERE st.deleted_at IS NULL AND u.deleted_at IS NULL ORDER BY u.last_name, u.first_name'));
        respond(['staff' => $rows]);
    }

    public static function updateStaff(int $id, int $sid): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::school($id);
        $b = body();
        SchoolDB::with($s['db_schema'], static function () use ($sid, $b) {
            $row = DB::one('SELECT user_id FROM staff WHERE id = ?', [$sid]);
            if (!$row) respond(null, 404, 'Staff not found');
            $uf = []; $up = [];
            foreach (['first_name', 'last_name', 'phone', 'gender', 'is_active'] as $f) {
                if (array_key_exists($f, $b)) { $uf[] = "`$f` = ?"; $up[] = ($b[$f] === '' ? null : $b[$f]); }
            }
            if ($uf) { $up[] = $row['user_id']; DB::run('UPDATE users SET ' . implode(', ', $uf) . ' WHERE id = ?', $up); }
            $sf = []; $sp = [];
            foreach (['department', 'designation', 'qualification', 'hire_date', 'salary_grade', 'bank_name', 'account_number'] as $f) {
                if (array_key_exists($f, $b)) { $sf[] = "`$f` = ?"; $sp[] = ($b[$f] === '' ? null : $b[$f]); }
            }
            if ($sf) { $sp[] = $sid; DB::run('UPDATE staff SET ' . implode(', ', $sf) . ' WHERE id = ?', $sp); }
        });
        Audit::log($user, 'staff.update', $s['db_schema'], 'staff', $sid, 'Updated staff');
        respond(['ok' => true]);
    }

    public static function deleteStaff(int $id, int $sid): void {
        $user = hqGuard(['superadmin']);
        $s = self::school($id);
        SchoolDB::with($s['db_schema'], static function () use ($sid) {
            $row = DB::one('SELECT user_id FROM staff WHERE id = ?', [$sid]);
            if (!$row) respond(null, 404, 'Staff not found');
            DB::run('UPDATE staff SET deleted_at = NOW() WHERE id = ?', [$sid]);
            DB::run('UPDATE users SET deleted_at = NOW(), is_active = 0 WHERE id = ?', [$row['user_id']]);
        });
        Audit::log($user, 'staff.delete', $s['db_schema'], 'staff', $sid, 'Soft-deleted staff');
        respond(['ok' => true]);
    }

    // ── Classes ──
    public static function classes(int $id): void {
        hqGuard();
        $s = self::school($id);
        $rows = SchoolDB::with($s['db_schema'], static fn() => DB::query(
            'SELECT c.id, c.name, c.level, c.form, c.arm, c.capacity, COUNT(st.id) students
             FROM classes c LEFT JOIN students st ON st.class_id = c.id AND st.deleted_at IS NULL
             WHERE c.deleted_at IS NULL GROUP BY c.id ORDER BY c.name'));
        respond(['classes' => $rows]);
    }

    public static function createClass(int $id): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::school($id);
        $b = body();
        $name = trim($b['name'] ?? '');
        if ($name === '') respond(null, 422, 'Class name is required');
        $nid = SchoolDB::with($s['db_schema'], static function () use ($b, $name) {
            $sc = DB::one('SELECT id FROM schools ORDER BY id LIMIT 1');
            $ay = DB::one('SELECT id FROM academic_years WHERE is_current = 1 ORDER BY id DESC LIMIT 1')
                ?? DB::one('SELECT id FROM academic_years ORDER BY id DESC LIMIT 1');
            if (!$sc || !$ay) respond(null, 409, 'This school has no academic year set up yet');
            return DB::exec(
                'INSERT INTO classes (school_id, academic_year_id, name, level, form, arm, capacity) VALUES (?,?,?,?,?,?,?)',
                [$sc['id'], $ay['id'], $name, $b['level'] ?? null, $b['form'] ?? null, $b['arm'] ?? null, (int) ($b['capacity'] ?? 40)]
            );
        });
        Audit::log($user, 'class.create', $s['db_schema'], 'class', $nid, "Created class $name");
        respond(['id' => $nid], 201);
    }

    public static function updateClass(int $id, int $cid): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::school($id);
        $b = body();
        SchoolDB::with($s['db_schema'], static function () use ($cid, $b) {
            if (!DB::one('SELECT id FROM classes WHERE id = ?', [$cid])) respond(null, 404, 'Class not found');
            $f = []; $p = [];
            foreach (['name', 'level', 'form', 'arm', 'capacity'] as $k) {
                if (array_key_exists($k, $b)) { $f[] = "`$k` = ?"; $p[] = ($b[$k] === '' ? null : $b[$k]); }
            }
            if (!$f) respond(null, 422, 'Nothing to update');
            $p[] = $cid;
            DB::run('UPDATE classes SET ' . implode(', ', $f) . ' WHERE id = ?', $p);
        });
        Audit::log($user, 'class.update', $s['db_schema'], 'class', $cid, 'Updated class');
        respond(['ok' => true]);
    }

    public static function deleteClass(int $id, int $cid): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::school($id);
        SchoolDB::with($s['db_schema'], static function () use ($cid) {
            if (!DB::one('SELECT id FROM classes WHERE id = ? AND deleted_at IS NULL', [$cid])) respond(null, 404, 'Class not found');
            $n = (int) (DB::one('SELECT COUNT(*) c FROM students WHERE class_id = ? AND deleted_at IS NULL', [$cid])['c'] ?? 0);
            if ($n > 0) respond(null, 409, "Cannot delete: $n student(s) are still in this class");
            DB::run('UPDATE classes SET deleted_at = NOW() WHERE id = ?', [$cid]);
        });
        Audit::log($user, 'class.delete', $s['db_schema'], 'class', $cid, 'Deleted class');
        respond(['ok' => true]);
    }

    // ── Fee structures ──
    public static function fees(int $id): void {
        hqGuard();
        $s = self::school($id);
        $rows = SchoolDB::with($s['db_schema'], static fn() => DB::query(
            'SELECT f.id, f.name, f.amount, f.fee_type, f.term_id, f.class_id, c.name class_name, t.name term_name
             FROM fee_structures f LEFT JOIN classes c ON c.id = f.class_id LEFT JOIN terms t ON t.id = f.term_id
             ORDER BY f.id DESC'));
        respond(['fee_structures' => $rows]);
    }

    public static function createFee(int $id): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::school($id);
        $b = body();
        $name = trim($b['name'] ?? '');
        if ($name === '') respond(null, 422, 'Fee name is required');
        $amount = (float) ($b['amount'] ?? 0);
        $nid = SchoolDB::with($s['db_schema'], static function () use ($b, $name, $amount) {
            $sc = DB::one('SELECT id FROM schools ORDER BY id LIMIT 1');
            $term = (isset($b['term_id']) && $b['term_id']) ? (int) $b['term_id']
                : (int) (DB::one('SELECT id FROM terms WHERE is_current = 1 ORDER BY id DESC LIMIT 1')['id']
                    ?? (DB::one('SELECT id FROM terms ORDER BY id DESC LIMIT 1')['id'] ?? 0));
            if (!$sc || !$term) respond(null, 409, 'This school has no term set up yet');
            return DB::exec(
                'INSERT INTO fee_structures (school_id, term_id, class_id, name, amount, fee_type) VALUES (?,?,?,?,?,?)',
                [$sc['id'], $term, ($b['class_id'] ?? null) ?: null, $name, $amount, $b['fee_type'] ?? 'tuition']
            );
        });
        Audit::log($user, 'fee.create', $s['db_schema'], 'fee_structure', $nid, "Created fee $name");
        respond(['id' => $nid], 201);
    }

    public static function updateFee(int $id, int $fid): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::school($id);
        $b = body();
        SchoolDB::with($s['db_schema'], static function () use ($fid, $b) {
            if (!DB::one('SELECT id FROM fee_structures WHERE id = ?', [$fid])) respond(null, 404, 'Fee not found');
            $f = []; $p = [];
            foreach (['name', 'amount', 'fee_type', 'class_id', 'term_id'] as $k) {
                if (array_key_exists($k, $b)) { $f[] = "`$k` = ?"; $p[] = ($b[$k] === '' ? null : $b[$k]); }
            }
            if (!$f) respond(null, 422, 'Nothing to update');
            $p[] = $fid;
            DB::run('UPDATE fee_structures SET ' . implode(', ', $f) . ' WHERE id = ?', $p);
        });
        Audit::log($user, 'fee.update', $s['db_schema'], 'fee_structure', $fid, 'Updated fee');
        respond(['ok' => true]);
    }

    public static function deleteFee(int $id, int $fid): void {
        $user = hqGuard(['superadmin', 'manager']);
        $s = self::school($id);
        SchoolDB::with($s['db_schema'], static function () use ($fid) {
            if (!DB::one('SELECT id FROM fee_structures WHERE id = ?', [$fid])) respond(null, 404, 'Fee not found');
            DB::run('DELETE FROM fee_structures WHERE id = ?', [$fid]);
        });
        Audit::log($user, 'fee.delete', $s['db_schema'], 'fee_structure', $fid, 'Deleted fee');
        respond(['ok' => true]);
    }

    // ── Results (read) ──
    public static function results(int $id): void {
        hqGuard();
        $s = self::school($id);
        $data = SchoolDB::with($s['db_schema'], static function () {
            $term = DB::one('SELECT id, name FROM terms WHERE is_current = 1 ORDER BY id DESC LIMIT 1')
                ?? DB::one('SELECT id, name FROM terms ORDER BY id DESC LIMIT 1');
            $tid = (int) ($term['id'] ?? 0);
            return [
                'term'    => $term,
                'overall' => DB::one('SELECT COUNT(*) entries, COUNT(DISTINCT student_id) graded, ROUND(AVG(score),1) avg_score FROM grades WHERE term_id = ?', [$tid]),
                'by_class' => DB::query(
                    'SELECT c.name class, COUNT(DISTINCT g.student_id) graded, ROUND(AVG(g.score),1) avg_score
                     FROM grades g JOIN students st ON st.id = g.student_id JOIN classes c ON c.id = st.class_id
                     WHERE g.term_id = ? GROUP BY c.id, c.name ORDER BY c.name', [$tid]),
                'by_subject' => DB::query(
                    'SELECT sub.name subject, COUNT(*) entries, ROUND(AVG(g.score),1) avg_score
                     FROM grades g JOIN subjects sub ON sub.id = g.subject_id
                     WHERE g.term_id = ? GROUP BY sub.id, sub.name ORDER BY avg_score DESC', [$tid]),
            ];
        });
        respond($data);
    }
}

// ─── AuditController ──────────────────────────────────────────────────────────
class AuditController {
    public static function index(): void {
        hqGuard();
        $limit = min(200, max(1, (int) ($_GET['per_page'] ?? 50)));
        $rows = DB::query(
            'SELECT id, hq_user_email, action, target_schema, target_type, target_id, summary, ip, created_at
             FROM hq_audit_log ORDER BY id DESC LIMIT ?', [$limit]
        );
        respond(['audit' => $rows]);
    }
}

// ─── MobileController ─────────────────────────────────────────────────────────
// PUBLIC school directory for the student mobile app. No auth: the app calls this
// before login to let a student pick their school and learn its API base URL.
// Each school's `domain` in the registry should be its portal host (e.g.
// "portal.sjacedu.ng"); the student API then lives at https://<domain>/api/v1.
class MobileController {
    // web = https://<domain>; api_base = the explicit api_base_url if set, else
    // https://<domain>/api/v1 (same-origin). Either can be null when unset.
    private static function urls(?string $domain, ?string $apiBase = null): array {
        $host = rtrim(preg_replace('#^https?://#', '', trim((string) $domain)), '/');
        $web  = $host !== '' ? "https://$host" : null;
        $api  = trim((string) $apiBase);
        if ($api !== '') {
            if (!preg_match('#^https?://#', $api)) $api = "https://$api";
            $api = rtrim($api, '/');
        } else {
            $api = $host !== '' ? "https://$host/api/v1" : null;
        }
        return ['domain' => $host ?: null, 'web' => $web, 'api_base' => $api];
    }

    // Active schools only — a suspended school is hidden from the app.
    public static function schools(): void {
        $rows = DB::query("SELECT slug, name, domain, api_base_url, color FROM schools WHERE is_registered = 1 AND status = 'active' ORDER BY sort_order, name");
        $out = [];
        foreach ($rows as $s) {
            $out[] = ['slug' => $s['slug'], 'name' => $s['name'], 'color' => $s['color']] + self::urls($s['domain'], $s['api_base_url']);
        }
        respond(['schools' => $out]);
    }

    public static function school(string $slug): void {
        $s = DB::one('SELECT slug, name, domain, api_base_url, color, status FROM schools WHERE slug = ? AND is_registered = 1', [$slug]);
        if (!$s) respond(null, 404, 'School not found');
        respond(['slug' => $s['slug'], 'name' => $s['name'], 'color' => $s['color'], 'status' => $s['status']] + self::urls($s['domain'], $s['api_base_url']));
    }

    // ── Central login ────────────────────────────────────────────────────────
    // POST /mobile/auth/login  { email, password }
    // The app does not need to know which school a user belongs to. HQ resolves
    // the tenant and authenticates INSIDE that school's own database (the same
    // email-or-Student-ID SQL the instances use, via SchoolDB::with), then returns
    // a token replayed directly against the school's own API — base64 of the
    // school user id — plus the school's api_base so the app knows where to call.
    //
    // Resolution order:
    //  1) Fast path — an email on a school's own domain is that school's user.
    //  2) Fallback — an email on a personal domain (gmail, etc.), as staff and
    //     parents often have, matches no school domain, so HQ searches EVERY
    //     registered school's database for that email + password.
    public static function login(): void {
        $b     = body();
        $ident = trim($b['email'] ?? $b['identifier'] ?? '');
        $pass  = (string) ($b['password'] ?? '');
        if ($ident === '' || $pass === '') respond(null, 422, 'Email and password are required');

        $domain = self::emailDomain($ident);
        if ($domain === null) {
            // A bare Student ID / username has no domain to resolve a school from.
            respond(null, 422, 'Enter your full school email (e.g. you@yourschool.ng).');
        }

        // 1) Fast path: the email is on a school's own domain → that is their school.
        $school = self::schoolForDomain($domain);
        if ($school) {
            if (($school['status'] ?? '') !== 'active') {
                respond(['suspended' => true], 503, "Your school's access is currently suspended. Please contact your administrator.");
            }
            $user = self::authInSchema($school['db_schema'], $ident, $pass);
            if (!$user) respond(null, 401, 'Invalid credentials');
            self::respondLogin($school, $user);
        }

        // 2) Personal-domain email (staff/parents): search every registered school.
        $active = [];
        $suspendedMatch = false;
        foreach (self::registeredSchools() as $s) {
            try {
                $user = self::authInSchema($s['db_schema'], $ident, $pass);
            } catch (\Throwable $e) {
                continue; // one school's DB hiccup must not block a login elsewhere
            }
            if (!$user) continue;
            if (($s['status'] ?? '') === 'active') $active[] = ['school' => $s, 'user' => $user];
            else $suspendedMatch = true;
        }
        if (count($active) === 1) {
            self::respondLogin($active[0]['school'], $active[0]['user']);
        }
        if (count($active) > 1) {
            // The same email + password exists at more than one school (very rare).
            $opts = array_map(fn($m) => ['slug' => $m['school']['slug'], 'name' => $m['school']['name']], $active);
            respond(['schools' => $opts], 409, 'This email is registered at more than one school. Please contact your administrator.');
        }
        if ($suspendedMatch) {
            respond(['suspended' => true], 503, "Your school's access is currently suspended. Please contact your administrator.");
        }
        respond(null, 401, 'Invalid credentials');
    }

    // Authenticate a user inside one school's schema — email first, then a Student
    // ID fallback (same logic as the per-school AuthController). Returns the user
    // row (password stripped) on success, or null. No side effects.
    private static function authInSchema(string $schema, string $ident, string $pass): ?array {
        return SchoolDB::with($schema, function () use ($ident, $pass) {
            $u = DB::one(
                'SELECT u.*, s.name AS school_name FROM users u
                 JOIN schools s ON s.id = u.school_id
                 WHERE u.email = ? AND u.is_active = 1 AND u.deleted_at IS NULL',
                [$ident]
            );
            if (!$u) {
                $u = DB::one(
                    'SELECT u.*, s.name AS school_name FROM users u
                     JOIN schools s ON s.id = u.school_id
                     JOIN students st ON st.user_id = u.id AND st.deleted_at IS NULL
                     WHERE st.student_id = ? AND u.is_active = 1 AND u.deleted_at IS NULL',
                    [$ident]
                );
            }
            if (!$u || !password_verify($pass, $u['password'])) return null;
            unset($u['password']);
            return $u;
        });
    }

    // Record the login against the chosen school and return token + user + school.
    private static function respondLogin(array $school, array $user): void {
        SchoolDB::with($school['db_schema'], function () use ($user) {
            DB::run('UPDATE users SET last_login = NOW() WHERE id = ?', [(int) $user['id']]);
        });
        $urls = self::urls($school['domain'], $school['api_base_url']);
        respond([
            'token'  => base64_encode((string) $user['id']),
            'user'   => $user,
            'school' => [
                'slug'     => $school['slug'],
                'name'     => $school['name'],
                'color'    => $school['color'],
                'domain'   => $urls['domain'],
                'web'      => $urls['web'],
                'api_base' => $urls['api_base'],
            ],
        ]);
    }

    private static function registeredSchools(): array {
        return DB::query('SELECT slug, name, db_schema, domain, api_base_url, color, status FROM schools WHERE is_registered = 1');
    }

    // The domain part of an email, lower-cased, or null if it isn't an email.
    private static function emailDomain(string $email): ?string {
        $e  = strtolower(trim($email));
        $at = strrpos($e, '@');
        if ($at === false || $at === 0 || $at === strlen($e) - 1) return null;
        $d = trim(substr($e, $at + 1));
        return strpos($d, '.') !== false ? $d : null;
    }

    // Find the registered school whose portal/api host matches an email domain,
    // tolerating the portal./api./www./app. service prefixes on either side.
    private static function schoolForDomain(string $emailDomain): ?array {
        foreach (self::registeredSchools() as $s) {
            foreach (self::hostCandidates($s) as $host) {
                if ($host === $emailDomain) return $s;
                if (self::endsWith($host, '.' . $emailDomain)) return $s;
                if (self::endsWith($emailDomain, '.' . $host)) return $s;
            }
        }
        return null;
    }

    private static function hostCandidates(array $s): array {
        $c = [];
        if (!empty($s['domain'])) {
            $c[] = strtolower(trim($s['domain']));
            $c[] = self::baseHost($s['domain']);
        }
        if (!empty($s['api_base_url'])) {
            $h = self::hostOf($s['api_base_url']);
            $c[] = $h;
            $c[] = self::baseHost($h);
        }
        return array_values(array_unique(array_filter($c)));
    }

    private static function baseHost(string $host): string {
        $h = strtolower(trim($host));
        foreach (['portal.', 'api.', 'www.', 'app.'] as $p) {
            if (strncmp($h, $p, strlen($p)) === 0) { $h = substr($h, strlen($p)); break; }
        }
        return $h;
    }

    private static function hostOf(string $url): string {
        $u = strtolower(trim($url));
        $u = preg_replace('#^https?://#', '', $u);
        $slash = strpos($u, '/');
        return $slash === false ? $u : substr($u, 0, $slash);
    }

    private static function endsWith(string $haystack, string $needle): bool {
        $ln = strlen($needle);
        return $ln > 0 && $ln <= strlen($haystack) && substr($haystack, -$ln) === $needle;
    }
}
