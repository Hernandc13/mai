<?php
// local/mai/estructura/ajax_cuatrimestre.php
//
// AJAX para vista "Vista por cuatrimestre" (en realidad: por categoría efectiva + descendientes).
//

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/enrollib.php');

require_login();

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);
require_sesskey();

global $DB;

header('Content-Type: application/json; charset=utf-8');

$action = required_param('action', PARAM_ALPHA);

// ─────────────────────────────────────
// Helpers
// ─────────────────────────────────────

function mai_term_json(bool $success, array $extra = []) {
    echo json_encode(array_merge(['success' => $success], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * IDs de roles de estudiante.
 */
function local_mai_get_student_roleids(): array {
    global $DB;

    $roles = $DB->get_records('role', ['archetype' => 'student'], '', 'id');
    if ($roles) {
        return array_map('intval', array_keys($roles));
    }

    $record = $DB->get_record('role', ['shortname' => 'student'], 'id', IGNORE_MISSING);
    return $record ? [(int)$record->id] : [];
}

/**
 * Convierte fechas YYYY-MM-DD a timestamps de inicio/fin de día.
 *
 * @return array{0:?int,1:?int}
 */
function local_mai_parse_date_range(string $startdatestr, string $enddatestr): array {
    $rangestart = null;
    $rangeend   = null;

    if ($startdatestr !== '') {
        $parts = explode('-', $startdatestr);
        if (count($parts) === 3) {
            $rangestart = make_timestamp((int)$parts[0], (int)$parts[1], (int)$parts[2], 0, 0, 0);
        }
    }

    if ($enddatestr !== '') {
        $parts = explode('-', $enddatestr);
        if (count($parts) === 3) {
            $rangeend = make_timestamp((int)$parts[0], (int)$parts[1], (int)$parts[2], 23, 59, 59);
        }
    }

    return [$rangestart, $rangeend];
}

/**
 * Obtiene IDs de categoría: la seleccionada + todas sus descendientes (por path).
 */
function local_mai_get_descendant_category_ids(int $categoryid): array {
    global $DB;

    if (!$categoryid) {
        return [];
    }

    $cat = $DB->get_record('course_categories', ['id' => $categoryid, 'visible' => 1], 'id, path', IGNORE_MISSING);
    if (!$cat) {
        return [];
    }

    $pathlike = $cat->path . '/%';

    $sql = "
        SELECT id
          FROM {course_categories}
         WHERE visible = 1
           AND (id = :catid OR path LIKE :pathlike)
    ";
    $recs = $DB->get_records_sql($sql, ['catid' => $categoryid, 'pathlike' => $pathlike]);

    $ids = [];
    foreach ($recs as $r) {
        $ids[] = (int)$r->id;
    }

    if (!in_array($categoryid, $ids, true)) {
        $ids[] = $categoryid;
    }

    return array_values(array_unique($ids));
}

/**
 * Cursos visibles dentro de una categoría y todas sus subcategorías.
 *
 * @return array<int, stdClass> keyed by course id (id, fullname, category)
 */
function local_mai_get_courses_in_category_tree(int $categoryid): array {
    global $DB;

    $catids = local_mai_get_descendant_category_ids($categoryid);
    if (empty($catids)) {
        return [];
    }

    list($catsql, $catparams) = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'cat');

    return $DB->get_records_select(
        'course',
        "category $catsql AND visible = 1 AND id <> :siteid",
        $catparams + ['siteid' => SITEID],
        'fullname ASC',
        'id, fullname, category'
    );
}

/**
 * Stats de un curso (solo estudiantes) con opcional filtro de grupo y rango de fechas.
 */
function mai_term_get_course_stats(
    int $courseid,
    array $studentroleids,
    int $groupid = 0,
    ?int $rangestart = null,
    ?int $rangeend = null
): array {
    global $DB;

    if (empty($studentroleids)) {
        return [
            'enrolled'  => 0,
            'active'    => 0,
            'inactive'  => 0,
            'never'     => 0,
            'retention' => 0.0,
        ];
    }

    list($rolesql, $roleparams) = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'rid');
    $params = [
        'contextlevel' => CONTEXT_COURSE,
        'courseid'     => $courseid
    ] + $roleparams;

    $enrolledsql = "
        SELECT DISTINCT ra.userid
          FROM {role_assignments} ra
          JOIN {context} ctx ON ctx.id = ra.contextid
          JOIN {user} u ON u.id = ra.userid
         WHERE ctx.contextlevel = :contextlevel
           AND ctx.instanceid = :courseid
           AND ra.roleid $rolesql
           AND u.deleted = 0
           AND u.confirmed = 1
    ";

    $enrolled = $DB->get_fieldset_sql($enrolledsql, $params);
    $enrolled = array_values(array_unique(array_map('intval', $enrolled)));

    if ($groupid && $enrolled) {
        list($usersql, $userparams) = $DB->get_in_or_equal($enrolled, SQL_PARAMS_NAMED, 'uid');
        $gmembers = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid
               FROM {groups_members}
              WHERE groupid = :groupid
                AND userid $usersql",
            ['groupid' => $groupid] + $userparams
        );
        $gmembers = array_map('intval', $gmembers);
        $enrolled = array_values(array_intersect($enrolled, $gmembers));
    }

    $totalenrolled = count($enrolled);

    if (!$totalenrolled) {
        return [
            'enrolled'  => 0,
            'active'    => 0,
            'inactive'  => 0,
            'never'     => 0,
            'retention' => 0.0,
        ];
    }

    list($usersql, $userparams) = $DB->get_in_or_equal($enrolled, SQL_PARAMS_NAMED, 'uid');

    // Completions (usuarios con al menos 1 completion en rango si aplica).
    $paramscomp = ['courseid' => $courseid] + $userparams;
    $compsql = "
        SELECT DISTINCT cmc.userid
          FROM {course_modules_completion} cmc
          JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
         WHERE cm.course = :courseid
           AND cmc.completionstate > 0
           AND cmc.userid $usersql
    ";

    if ($rangestart && $rangeend) {
        $compsql .= " AND cmc.timemodified BETWEEN :compstart AND :compend";
        $paramscomp['compstart'] = $rangestart;
        $paramscomp['compend']   = $rangeend;
    } else if ($rangestart) {
        $compsql .= " AND cmc.timemodified >= :compstart";
        $paramscomp['compstart'] = $rangestart;
    } else if ($rangeend) {
        $compsql .= " AND cmc.timemodified <= :compend";
        $paramscomp['compend'] = $rangeend;
    }

    $completed = $DB->get_fieldset_sql($compsql, $paramscomp);
    $completed = array_values(array_unique(array_map('intval', $completed)));

    // Logs (usuarios con al menos 1 log en rango si aplica).
    $accessed = [];
    if ($DB->get_manager()->table_exists('logstore_standard_log')) {
        $paramslog = ['courseid' => $courseid] + $userparams;
        $logsql = "
            SELECT DISTINCT l.userid
              FROM {logstore_standard_log} l
             WHERE l.courseid = :courseid
               AND l.userid $usersql
        ";

        if ($rangestart && $rangeend) {
            $logsql .= " AND l.timecreated BETWEEN :logstart AND :logend";
            $paramslog['logstart'] = $rangestart;
            $paramslog['logend']   = $rangeend;
        } else if ($rangestart) {
            $logsql .= " AND l.timecreated >= :logstart";
            $paramslog['logstart'] = $rangestart;
        } else if ($rangeend) {
            $logsql .= " AND l.timecreated <= :logend";
            $paramslog['logend'] = $rangeend;
        }

        $accessed = $DB->get_fieldset_sql($logsql, $paramslog);
        $accessed = array_values(array_unique(array_map('intval', $accessed)));
    }

    /**
     * FIX CRÍTICO PARA RANGO:
     * withaccess = UNION(accessed, completed)
     * (si completó algo en el rango, no debe caer en "never" aunque no haya logs en el rango).
     */
    $withaccessids = array_values(array_unique(array_merge($accessed, $completed)));

    $active     = count($completed);
    $withaccess = count($withaccessids);
    $inactive   = max($withaccess - $active, 0);
    $never      = max($totalenrolled - $withaccess, 0);

    $retention = $totalenrolled > 0
        ? (float)($active * 100.0 / $totalenrolled)
        : 0.0;

    return [
        'enrolled'  => $totalenrolled,
        'active'    => $active,
        'inactive'  => $inactive,
        'never'     => $never,
        'retention' => $retention,
    ];
}

/**
 * ¿El curso tiene al docente indicado?
 */
function mai_term_course_has_teacher(int $courseid, int $teacherid): bool {
    global $DB;

    if (!$teacherid) {
        return true;
    }

    $context = context_course::instance($courseid);

    $teacherroles = $DB->get_records_list('role', 'shortname', ['editingteacher', 'teacher'], '', 'id');
    if (!$teacherroles) {
        return false;
    }
    $roleids = array_keys($teacherroles);

    list($rolesql, $roleparams) = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'r');
    $params = [
        'ctxid'   => $context->id,
        'userid'  => $teacherid
    ] + $roleparams;

    $sql = "SELECT 1
              FROM {role_assignments} ra
             WHERE ra.contextid = :ctxid
               AND ra.userid = :userid
               AND ra.roleid $rolesql";

    return $DB->record_exists_sql($sql, $params);
}

// ─────────────────────────────────────
// ACCIONES
// ─────────────────────────────────────

if ($action === 'topcategories') {
    $categories = $DB->get_records_select(
        'course_categories',
        'parent = :parent AND visible = 1',
        ['parent' => 0],
        'name ASC',
        'id, name'
    );
    $result = [];
    foreach ($categories as $c) {
        $result[] = ['id' => (int)$c->id, 'name' => format_string($c->name)];
    }
    mai_term_json(true, ['categories' => $result]);
}

if ($action === 'subcategories') {
    $parentid = required_param('parentid', PARAM_INT);

    $categories = $DB->get_records_select(
        'course_categories',
        'parent = :parentid AND visible = 1',
        ['parentid' => $parentid],
        'name ASC',
        'id, name'
    );
    $result = [];
    foreach ($categories as $c) {
        $result[] = ['id' => (int)$c->id, 'name' => format_string($c->name)];
    }
    mai_term_json(true, ['categories' => $result]);
}

if ($action === 'teachers') {
    $categoryid = optional_param('categoryid', 0, PARAM_INT);
    if (!$categoryid) {
        $categoryid = optional_param('termcategoryid', 0, PARAM_INT);
    }
    if (!$categoryid) {
        mai_term_json(true, ['teachers' => []]);
    }

    $courses = local_mai_get_courses_in_category_tree($categoryid);
    if (!$courses) {
        mai_term_json(true, ['teachers' => []]);
    }

    $courseids = array_keys($courses);

    $teacherroles = $DB->get_records_list('role', 'shortname', ['editingteacher', 'teacher'], '', 'id');
    if (!$teacherroles) {
        mai_term_json(true, ['teachers' => []]);
    }
    $roleids = array_keys($teacherroles);

    list($courseinsql, $courseparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'c');
    list($roleinsql, $roleparams)     = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'r');

    $params = ['ctxcourse' => CONTEXT_COURSE] + $courseparams + $roleparams;

    $sql = "SELECT DISTINCT u.id, u.firstname, u.lastname
              FROM {user} u
              JOIN {role_assignments} ra ON ra.userid = u.id
              JOIN {context} ctx ON ctx.id = ra.contextid
             WHERE ctx.contextlevel = :ctxcourse
               AND ctx.instanceid $courseinsql
               AND ra.roleid $roleinsql
               AND u.deleted = 0
          ORDER BY u.lastname, u.firstname";

    $teachers = $DB->get_records_sql($sql, $params);

    $out = [];
    foreach ($teachers as $t) {
        $out[] = ['id' => (int)$t->id, 'fullname' => fullname($t)];
    }

    mai_term_json(true, ['teachers' => $out]);
}

if ($action === 'groups') {
    $categoryid = optional_param('categoryid', 0, PARAM_INT);
    if (!$categoryid) {
        $categoryid = optional_param('termcategoryid', 0, PARAM_INT);
    }
    if (!$categoryid) {
        mai_term_json(true, ['groups' => []]);
    }

    $courses = local_mai_get_courses_in_category_tree($categoryid);
    if (!$courses) {
        mai_term_json(true, ['groups' => []]);
    }

    $courseids = array_keys($courses);

    list($courseinsql, $courseparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'c');
    $params = $courseparams;

    $sql = "SELECT g.id, g.courseid, g.name, c.fullname
              FROM {groups} g
              JOIN {course} c ON c.id = g.courseid
             WHERE g.courseid $courseinsql
          ORDER BY c.fullname ASC, g.name ASC";

    $groups = $DB->get_records_sql($sql, $params);

    $out = [];
    foreach ($groups as $g) {
        $coursename = format_string($g->fullname);
        $groupname  = format_string($g->name);
        $out[] = ['id' => (int)$g->id, 'name' => $coursename . ' — ' . $groupname];
    }

    mai_term_json(true, ['groups' => $out]);
}

if ($action === 'termdata') {
    $categoryid = optional_param('categoryid', 0, PARAM_INT);
    if (!$categoryid) {
        $categoryid = optional_param('termcategoryid', 0, PARAM_INT);
    }

    $teacherid      = optional_param('teacherid', 0, PARAM_INT);
    $groupid        = optional_param('groupid', 0, PARAM_INT);
    $startdatestr   = optional_param('startdate', '', PARAM_RAW_TRIMMED);
    $enddatestr     = optional_param('enddate',   '', PARAM_RAW_TRIMMED);

    if (!$categoryid) {
        mai_term_json(true, [
            'data' => [
                'totalcourses' => 0,
                'totals' => ['enrolled' => 0, 'active' => 0, 'inactive' => 0, 'never' => 0],
                'courses' => []
            ]
        ]);
    }

    $category = $DB->get_record('course_categories', [
        'id'      => $categoryid,
        'visible' => 1
    ], '*', IGNORE_MISSING);
    if (!$category) {
        mai_term_json(false, ['message' => 'Categoría no encontrada o no visible.']);
    }

    $courses = local_mai_get_courses_in_category_tree($categoryid);

    $studentroleids = local_mai_get_student_roleids();
    if (empty($studentroleids)) {
        $data = [
            'totalcourses' => 0,
            'totals' => ['enrolled' => 0, 'active' => 0, 'inactive' => 0, 'never' => 0],
            'courses' => []
        ];
        mai_term_json(true, ['data' => $data]);
    }

    list($rangestart, $rangeend) = local_mai_parse_date_range($startdatestr, $enddatestr);

    $totalenrolled = 0;
    $totalactive   = 0;
    $totalinactive = 0;
    $totalnever    = 0;

    $outcourses = [];
    $idx = 0;

    if ($courses) {
        foreach ($courses as $c) {
            if (!mai_term_course_has_teacher($c->id, $teacherid)) {
                continue;
            }

            $stats = mai_term_get_course_stats($c->id, $studentroleids, $groupid, $rangestart, $rangeend);

            $totalenrolled += $stats['enrolled'];
            $totalactive   += $stats['active'];
            $totalinactive += $stats['inactive'];
            $totalnever    += $stats['never'];

            $outcourses[] = [
                'index'     => $idx,
                'courseid'  => (int)$c->id,
                'fullname'  => format_string($c->fullname),
                'enrolled'  => $stats['enrolled'],
                'active'    => $stats['active'],
                'inactive'  => $stats['inactive'],
                'never'     => $stats['never'],
                'retention' => $stats['retention'],
            ];
            $idx++;
        }
    }

    $data = [
        'totalcourses' => count($outcourses),
        'totals' => [
            'enrolled' => $totalenrolled,
            'active'   => $totalactive,
            'inactive' => $totalinactive,
            'never'    => $totalnever,
        ],
        'courses' => $outcourses
    ];

    mai_term_json(true, ['data' => $data]);
}

/**
 * Detalle de estudiantes: segmentación + columnas extendidas
 */
if ($action === 'coursedetail') {
    $courseid     = required_param('courseid', PARAM_INT);
    $groupid      = optional_param('groupid', 0, PARAM_INT);
    $startdatestr = optional_param('startdate', '', PARAM_RAW_TRIMMED);
    $enddatestr   = optional_param('enddate',   '', PARAM_RAW_TRIMMED);

    $course = $DB->get_record('course', ['id' => $courseid, 'visible' => 1], 'id, fullname', IGNORE_MISSING);
    if (!$course) {
        mai_term_json(false, ['error' => 'Curso no encontrado o no visible.']);
    }

    $studentroleids = local_mai_get_student_roleids();
    if (empty($studentroleids)) {
        mai_term_json(true, [
            'course' => ['id' => (int)$course->id, 'name' => format_string($course->fullname)],
            'data' => []
        ]);
    }

    list($rangestart, $rangeend) = local_mai_parse_date_range($startdatestr, $enddatestr);

    // Estudiantes inscritos en el curso.
    list($rolesql, $roleparams) = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'rid');
    $params = ['contextlevel' => CONTEXT_COURSE, 'courseid' => $course->id] + $roleparams;

    $enrolledsql = "
        SELECT DISTINCT ra.userid
          FROM {role_assignments} ra
          JOIN {context} ctx ON ctx.id = ra.contextid
          JOIN {user} u ON u.id = ra.userid
         WHERE ctx.contextlevel = :contextlevel
           AND ctx.instanceid = :courseid
           AND ra.roleid $rolesql
           AND u.deleted = 0
           AND u.confirmed = 1
    ";

    $enrolled = $DB->get_fieldset_sql($enrolledsql, $params);
    $enrolled = array_values(array_unique(array_map('intval', $enrolled)));

    // Filtrar por grupo (si aplica).
    $selectedgroupname = '';
    if ($groupid && $enrolled) {
        $g = $DB->get_record('groups', ['id' => $groupid], 'id,name,courseid', IGNORE_MISSING);
        if ($g && (int)$g->courseid === (int)$course->id) {
            $selectedgroupname = format_string($g->name);
        }

        list($usersql, $userparams) = $DB->get_in_or_equal($enrolled, SQL_PARAMS_NAMED, 'uid');
        $gmembers = $DB->get_fieldset_sql(
            "SELECT DISTINCT userid
               FROM {groups_members}
              WHERE groupid = :groupid
                AND userid $usersql",
            ['groupid' => $groupid] + $userparams
        );
        $gmembers = array_map('intval', $gmembers);
        $enrolled = array_values(array_intersect($enrolled, $gmembers));
    }

    if (!$enrolled) {
        mai_term_json(true, [
            'course' => ['id' => (int)$course->id, 'name' => format_string($course->fullname)],
            'data' => []
        ]);
    }

    // Base IN de usuarios
    list($usersql, $userparams) = $DB->get_in_or_equal($enrolled, SQL_PARAMS_NAMED, 'u');

    // Total actividades "trackeables" (completion habilitado)
    $totaltrackable = (int)$DB->count_records_select(
        'course_modules',
        'course = :courseid AND completion > 0 AND visible = 1 AND deletioninprogress = 0',
        ['courseid' => $course->id]
    );

    // 1) Conteo de completions por usuario
    $paramscomp = ['courseid' => $course->id] + $userparams;
    $compsql = "
        SELECT cmc.userid, COUNT(1) AS completedcount
          FROM {course_modules_completion} cmc
          JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
         WHERE cm.course = :courseid
           AND cmc.completionstate > 0
           AND cmc.userid $usersql
    ";

    if ($rangestart && $rangeend) {
        $compsql .= " AND cmc.timemodified BETWEEN :compstart AND :compend";
        $paramscomp['compstart'] = $rangestart;
        $paramscomp['compend']   = $rangeend;
    } else if ($rangestart) {
        $compsql .= " AND cmc.timemodified >= :compstart";
        $paramscomp['compstart'] = $rangestart;
    } else if ($rangeend) {
        $compsql .= " AND cmc.timemodified <= :compend";
        $paramscomp['compend'] = $rangeend;
    }

    $compsql .= " GROUP BY cmc.userid";
    $comprec = $DB->get_records_sql($compsql, $paramscomp);

    $completedcountmap = [];
    foreach ($comprec as $r) {
        $completedcountmap[(int)$r->userid] = (int)$r->completedcount;
    }

    // 2) Clicks + último acceso (logstore)
    $clicksmap = [];
    $lastaccessmap = [];
    $minutesmap = [];

    $haslogstore = $DB->get_manager()->table_exists('logstore_standard_log');

    if ($haslogstore) {
        $paramslog = ['courseid' => $course->id] + $userparams;
        $logaggsql = "
            SELECT l.userid,
                   COUNT(1) AS clicks,
                   MAX(l.timecreated) AS lastaccess
              FROM {logstore_standard_log} l
             WHERE l.courseid = :courseid
               AND l.userid $usersql
        ";

        if ($rangestart && $rangeend) {
            $logaggsql .= " AND l.timecreated BETWEEN :logstart AND :logend";
            $paramslog['logstart'] = $rangestart;
            $paramslog['logend']   = $rangeend;
        } else if ($rangestart) {
            $logaggsql .= " AND l.timecreated >= :logstart";
            $paramslog['logstart'] = $rangestart;
        } else if ($rangeend) {
            $logaggsql .= " AND l.timecreated <= :logend";
            $paramslog['logend'] = $rangeend;
        }

        $logaggsql .= " GROUP BY l.userid";
        $logagg = $DB->get_records_sql($logaggsql, $paramslog);

        foreach ($logagg as $r) {
            $uid = (int)$r->userid;
            $clicksmap[$uid] = (int)$r->clicks;
            $lastaccessmap[$uid] = (int)$r->lastaccess;
        }

        // 3) Minutos en sesión (aprox): suma diffs consecutivos SOLO si diff<=30min
        $logtimesql = "
            SELECT l.userid, l.timecreated
              FROM {logstore_standard_log} l
             WHERE l.courseid = :courseid
               AND l.userid $usersql
        ";
        $paramslogtime = ['courseid' => $course->id] + $userparams;

        if ($rangestart && $rangeend) {
            $logtimesql .= " AND l.timecreated BETWEEN :logstart AND :logend";
            $paramslogtime['logstart'] = $rangestart;
            $paramslogtime['logend']   = $rangeend;
        } else if ($rangestart) {
            $logtimesql .= " AND l.timecreated >= :logstart";
            $paramslogtime['logstart'] = $rangestart;
        } else if ($rangeend) {
            $logtimesql .= " AND l.timecreated <= :logend";
            $paramslogtime['logend'] = $rangeend;
        }

        $logtimesql .= " ORDER BY l.userid ASC, l.timecreated ASC";
        $logtimes = $DB->get_recordset_sql($logtimesql, $paramslogtime);

        $sessionseconds = [];
        $prevuid = null;
        $prevt = null;
        $cap = 1800; // 30 min

        foreach ($logtimes as $row) {
            $uid = (int)$row->userid;
            $t   = (int)$row->timecreated;

            if (!isset($sessionseconds[$uid])) {
                $sessionseconds[$uid] = 0;
            }

            if ($prevuid === null || $uid !== $prevuid) {
                $prevuid = $uid;
                $prevt = $t;
                continue;
            }

            $diff = $t - (int)$prevt;
            if ($diff > 0 && $diff <= $cap) {
                $sessionseconds[$uid] += $diff;
            }

            $prevt = $t;
        }
        $logtimes->close();

        foreach ($enrolled as $uid) {
            $sec = (int)($sessionseconds[$uid] ?? 0);
            $minutesmap[$uid] = (int)round($sec / 60);
        }
    } else {
        // Sin logstore: clicks/lastaccess/minutos se quedan en 0/vacío
        foreach ($enrolled as $uid) {
            $minutesmap[(int)$uid] = 0;
        }
    }

    // 4) Fecha de matrícula (min timecreated de user_enrolments)
    $enrolsql = "
        SELECT ue.userid, MIN(ue.timecreated) AS enrolledtime
          FROM {user_enrolments} ue
          JOIN {enrol} e ON e.id = ue.enrolid
         WHERE e.courseid = :courseid
           AND ue.userid $usersql
      GROUP BY ue.userid
    ";
    $enrolrecs = $DB->get_records_sql($enrolsql, ['courseid' => $course->id] + $userparams);

    $enroltimemap = [];
    foreach ($enrolrecs as $r) {
        $enroltimemap[(int)$r->userid] = (int)$r->enrolledtime;
    }

    // 5) Grupos (si se filtró por groupid, el grupo es ese; si no, concatenamos grupos del curso)
    $groupsmap = [];
    if ($groupid && $selectedgroupname !== '') {
        foreach ($enrolled as $uid) {
            $groupsmap[(int)$uid] = $selectedgroupname;
        }
    } else {
        $groupconcat = $DB->sql_group_concat('g.name', ', ');
        $groupsql = "
            SELECT gm.userid, $groupconcat AS groups
              FROM {groups_members} gm
              JOIN {groups} g ON g.id = gm.groupid
             WHERE g.courseid = :courseid
               AND gm.userid $usersql
          GROUP BY gm.userid
        ";
        $grouprecs = $DB->get_records_sql($groupsql, ['courseid' => $course->id] + $userparams);
        foreach ($grouprecs as $r) {
            $groupsmap[(int)$r->userid] = format_string($r->groups);
        }
    }

    // 6) Cohortes
    $cohortconcat = $DB->sql_group_concat('c.name', ', ');
    $cohortsql = "
        SELECT cm.userid, $cohortconcat AS cohorts
          FROM {cohort_members} cm
          JOIN {cohort} c ON c.id = cm.cohortid
         WHERE cm.userid $usersql
      GROUP BY cm.userid
    ";
    $cohortrecs = $DB->get_records_sql($cohortsql, $userparams);
    $cohortsmap = [];
    foreach ($cohortrecs as $r) {
        $cohortsmap[(int)$r->userid] = format_string($r->cohorts);
    }

    // Datos base de usuario
    $users = $DB->get_records_list('user', 'id', $enrolled, '', 'id, firstname, lastname, email, deleted, confirmed');

    $rows = [];

    foreach ($enrolled as $uid) {
        $uid = (int)$uid;

        if (empty($users[$uid])) {
            continue;
        }
        $u = $users[$uid];

        $completedcount = (int)($completedcountmap[$uid] ?? 0);
        $clicks         = (int)($clicksmap[$uid] ?? 0);

        // FIX: si completó algo, cuenta como "acceso" para evitar caer en "never" sin logs.
        $hascompleted = ($completedcount > 0);
        $hasaccess    = ($clicks > 0) || $hascompleted;

        if ($hascompleted) {
            $statuscode  = 'active';
            $statuslabel = 'Activo';
        } else if ($hasaccess) {
            $statuscode  = 'inactive';
            $statuslabel = 'Inactivo';
        } else {
            $statuscode  = 'never';
            $statuslabel = 'Nunca ingresó';
        }

        $lastaccessstr = '';
        if (!empty($lastaccessmap[$uid])) {
            $lastaccessstr = userdate((int)$lastaccessmap[$uid]);
        }

        $enrolstr = '';
        if (!empty($enroltimemap[$uid])) {
            $enrolstr = userdate((int)$enroltimemap[$uid], '%d/%m/%Y');
        }

        $groups  = $groupsmap[$uid] ?? '';
        $cohorts = $cohortsmap[$uid] ?? '';

        $progress = null;
        if ($totaltrackable > 0) {
            $progress = (float)(($completedcount * 100.0) / $totaltrackable);
            if ($progress > 100.0) {
                $progress = 100.0;
            }
        } else {
            $progress = null;
        }

        $rows[] = [
            'userid'         => $uid,
            'fullname'       => fullname($u),
            'email'          => $u->email ?? '',

            'statuscode'     => $statuscode,   // active|inactive|never
            'status'         => $statuslabel,

            'completedcount' => $completedcount,
            'lastaccess'     => $lastaccessstr,
            'progress'       => $progress,     // float|null

            'groups'         => $groups,
            'cohorts'        => $cohorts,

            'enrolmentdate'  => $enrolstr,

            'totalminutes'   => (int)($minutesmap[$uid] ?? 0),
            'clicks'         => $clicks,
        ];
    }

    mai_term_json(true, [
        'course' => ['id' => (int)$course->id, 'name' => format_string($course->fullname)],
        'data'   => $rows
    ]);
}

mai_term_json(false, ['message' => 'Acción no reconocida.']);
