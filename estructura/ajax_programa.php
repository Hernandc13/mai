<?php
// local/mai/estructura/ajax_programa.php
//
// AJAX específico para "Vista por categoría (hasta nivel 3)".
// programdata: cursos de la categoría seleccionada y TODOS sus descendientes (path).
//
// @package   local_mai

require(__DIR__ . '/../../../config.php');

require_login();

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);
require_sesskey();

global $DB;

$action = required_param('action', PARAM_ALPHA); // topcategories | subcategories | programdata | coursedetail

header('Content-Type: application/json; charset=utf-8');

/**
 * Devuelve los IDs de roles con arquetipo 'student'.
 *
 * @return int[]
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
 * Parsea las fechas YYYY-MM-DD a timestamps (inicio y fin del día).
 *
 * @param string $startdatestr
 * @param string $enddatestr
 * @return array [int $rangestart, int $rangeend]
 */
function local_mai_parse_date_range(string $startdatestr, string $enddatestr): array {
    $rangestart = 0;
    $rangeend   = 0;

    if (!empty($startdatestr)) {
        $parts = explode('-', $startdatestr);
        if (count($parts) === 3) {
            $rangestart = make_timestamp((int)$parts[0], (int)$parts[1], (int)$parts[2], 0, 0, 0);
        }
    }

    if (!empty($enddatestr)) {
        $parts = explode('-', $enddatestr);
        if (count($parts) === 3) {
            $rangeend = make_timestamp((int)$parts[0], (int)$parts[1], (int)$parts[2], 23, 59, 59);
        }
    }

    return [(int)$rangestart, (int)$rangeend];
}

/**
 * IDs de una categoría y todas sus subcategorías descendientes visibles (por path).
 *
 * @param int $categoryid
 * @return int[]
 */
function local_mai_get_descendant_category_ids(int $categoryid): array {
    global $DB;

    $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id, visible, path', IGNORE_MISSING);
    if (!$category || (int)$category->visible !== 1) {
        return [];
    }

    $pathlike = $category->path . '/%';

    $sql = "
        SELECT id
          FROM {course_categories}
         WHERE visible = 1
           AND (id = :catid OR path LIKE :pathlike)
    ";
    $recs = $DB->get_records_sql($sql, [
        'catid'    => $categoryid,
        'pathlike' => $pathlike,
    ]);

    if (!$recs) {
        return [$categoryid];
    }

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
 * Formatea fecha de matrícula.
 */
function local_mai_fmt_date(?int $ts): string {
    if (empty($ts)) {
        return '';
    }
    return userdate($ts, '%d/%m/%Y');
}

try {

    if ($action === 'topcategories') {
        $cats = $DB->get_records('course_categories', ['parent' => 0, 'visible' => 1],
            'sortorder', 'id, name');

        $out = [];
        foreach ($cats as $c) {
            $out[] = [
                'id'   => (int)$c->id,
                'name' => format_string($c->name)
            ];
        }

        echo json_encode(['success' => true, 'categories' => $out], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'subcategories') {
        $parentid = required_param('parentid', PARAM_INT);

        $cats = $DB->get_records('course_categories',
            ['parent' => $parentid, 'visible' => 1], 'sortorder', 'id, name');

        $out = [];
        foreach ($cats as $c) {
            $out[] = [
                'id'   => (int)$c->id,
                'name' => format_string($c->name)
            ];
        }

        echo json_encode(['success' => true, 'categories' => $out], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'programdata') {

        $categoryid   = required_param('categoryid', PARAM_INT);
        $startdatestr = optional_param('startdate', '', PARAM_RAW_TRIMMED);
        $enddatestr   = optional_param('enddate',   '', PARAM_RAW_TRIMMED);

        $category = $DB->get_record('course_categories',
            ['id' => $categoryid, 'visible' => 1], 'id, path, visible', IGNORE_MISSING);

        if (!$category) {
            echo json_encode(['success' => false, 'error' => 'Categoría no encontrada o no visible.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // Categoría seleccionada + descendientes (sin importar el nivel)
        $catids = local_mai_get_descendant_category_ids($categoryid);
        if (empty($catids)) {
            echo json_encode(['success' => true, 'data' => ['totalcourses' => 0, 'courses' => []]], JSON_UNESCAPED_UNICODE);
            exit;
        }

        list($catsql, $catparams) = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED);

        $courses = $DB->get_records_select(
            'course',
            "category $catsql AND id <> :siteid AND visible = 1",
            $catparams + ['siteid' => SITEID],
            'fullname',
            'id, fullname, shortname'
        );

        if (!$courses) {
            echo json_encode(['success' => true, 'data' => ['totalcourses' => 0, 'courses' => []]], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $studentroleids = local_mai_get_student_roleids();
        if (empty($studentroleids)) {
            echo json_encode(['success' => true, 'data' => ['totalcourses' => 0, 'courses' => []]], JSON_UNESCAPED_UNICODE);
            exit;
        }

        list($rangestart, $rangeend) = local_mai_parse_date_range($startdatestr, $enddatestr);

        $results = [];

        foreach ($courses as $course) {

            // Usuarios inscritos (solo estudiantes)
            list($rolesql, $roleparams) = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'rid');

            $params = [
                'contextlevel' => CONTEXT_COURSE,
                'courseid'     => $course->id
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
            $enrolled = array_map('intval', $enrolled);
            $totalenrolled = count($enrolled);

            if (!$totalenrolled) {
                $results[] = [
                    'id'        => (int)$course->id,
                    'fullname'  => format_string($course->fullname),
                    'shortname' => format_string($course->shortname),
                    'enrolled'  => 0,
                    'active'    => 0,
                    'inactive'  => 0,
                    'never'     => 0,
                    'retention' => 0.0
                ];
                continue;
            }

            list($usersql, $userparams) = $DB->get_in_or_equal($enrolled, SQL_PARAMS_NAMED, 'uid');

            // Activos: alguna actividad completada (en rango si aplica)
            $paramscomp = ['courseid' => $course->id] + $userparams;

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

            // Accesos: logstore (en rango si aplica)
            $paramslog = ['courseid' => $course->id] + $userparams;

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

            /**
             * FIX CRÍTICO PARA RANGO:
             * - Si un usuario completó algo en el rango, NO debe caer en "never" aunque no tenga logs (casos de sync/override/etc.).
             * - Por lo tanto: withaccess = UNION(accessed, completed)
             */
            $withaccessids = array_values(array_unique(array_merge($accessed, $completed)));

            // Clasificación consistente:
            $active     = count($completed);
            $withaccess = count($withaccessids);
            $inactive   = max($withaccess - $active, 0);
            $never      = max($totalenrolled - $withaccess, 0);

            $retention = $totalenrolled > 0 ? (float)($active * 100.0 / $totalenrolled) : 0.0;

            $results[] = [
                'id'        => (int)$course->id,
                'fullname'  => format_string($course->fullname),
                'shortname' => format_string($course->shortname),
                'enrolled'  => $totalenrolled,
                'active'    => $active,
                'inactive'  => $inactive,
                'never'     => $never,
                'retention' => $retention
            ];
        }

        $data = [
            'totalcourses' => count($results),
            'courses'      => array_values($results)
        ];

        echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'coursedetail') {

        $courseid     = required_param('courseid', PARAM_INT);
        $startdatestr = optional_param('startdate', '', PARAM_RAW_TRIMMED);
        $enddatestr   = optional_param('enddate',   '', PARAM_RAW_TRIMMED);

        $course = $DB->get_record('course', ['id' => $courseid, 'visible' => 1],
            'id, fullname', IGNORE_MISSING);
        if (!$course) {
            echo json_encode(['success' => false, 'error' => 'Curso no encontrado o no visible.'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $studentroleids = local_mai_get_student_roleids();
        if (empty($studentroleids)) {
            echo json_encode(['success' => true, 'data' => ['active'=>[], 'inactive'=>[], 'never'=>[]]], JSON_UNESCAPED_UNICODE);
            exit;
        }

        list($rangestart, $rangeend) = local_mai_parse_date_range($startdatestr, $enddatestr);

        // Usuarios inscritos (solo estudiantes)
        list($rolesql, $roleparams) = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'rid');

        $params = [
            'contextlevel' => CONTEXT_COURSE,
            'courseid'     => $course->id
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
        $enrolled = array_map('intval', $enrolled);

        if (!$enrolled) {
            echo json_encode([
                'success' => true,
                'course'  => ['id' => (int)$course->id, 'name' => format_string($course->fullname)],
                'data'    => ['active'=>[], 'inactive'=>[], 'never'=>[]]
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        list($usersql, $userparams) = $DB->get_in_or_equal($enrolled, SQL_PARAMS_NAMED, 'uid');

        // Total de actividades con completion habilitado en el curso (para % avance).
        $totaltrackable = (int)$DB->get_field_sql(
            "SELECT COUNT(1)
               FROM {course_modules}
              WHERE course = :courseid
                AND completion <> 0
                AND visible = 1",
            ['courseid' => $course->id]
        );

        // Completions: conteo por usuario (en rango si aplica).
        $paramscomp = ['courseid' => $course->id] + $userparams;
        $compcountsql = "
            SELECT cmc.userid, COUNT(DISTINCT cmc.coursemoduleid) AS completed
              FROM {course_modules_completion} cmc
              JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
             WHERE cm.course = :courseid
               AND cm.completion <> 0
               AND cmc.completionstate > 0
               AND cmc.userid $usersql
        ";

        if ($rangestart && $rangeend) {
            $compcountsql .= " AND cmc.timemodified BETWEEN :compstart AND :compend";
            $paramscomp['compstart'] = $rangestart;
            $paramscomp['compend']   = $rangeend;
        } else if ($rangestart) {
            $compcountsql .= " AND cmc.timemodified >= :compstart";
            $paramscomp['compstart'] = $rangestart;
        } else if ($rangeend) {
            $compcountsql .= " AND cmc.timemodified <= :compend";
            $paramscomp['compend'] = $rangeend;
        }

        $compcountsql .= " GROUP BY cmc.userid";

        $comprecs = $DB->get_records_sql($compcountsql, $paramscomp);
        $completedcount = [];
        foreach ($comprecs as $r) {
            $completedcount[(int)$r->userid] = (int)$r->completed;
        }

        // Enrolment date (fecha matrícula): MIN(user_enrolments.timecreated) por usuario.
        $paramsen = ['courseid' => $course->id] + $userparams;
        $enrolsql = "
            SELECT ue.userid, MIN(ue.timecreated) AS enroltime
              FROM {user_enrolments} ue
              JOIN {enrol} e ON e.id = ue.enrolid
             WHERE e.courseid = :courseid
               AND ue.userid $usersql
          GROUP BY ue.userid
        ";
        $enrolrecs = $DB->get_records_sql($enrolsql, $paramsen);
        $enrolmap = [];
        foreach ($enrolrecs as $r) {
            $enrolmap[(int)$r->userid] = (int)$r->enroltime;
        }

        // Grupos del curso (pueden ser varios): armamos mapa userid => "g1, g2"
        $paramsg = ['courseid' => $course->id] + $userparams;
        $groupsql = "
            SELECT gm.userid, g.name
              FROM {groups_members} gm
              JOIN {groups} g ON g.id = gm.groupid
             WHERE g.courseid = :courseid
               AND gm.userid $usersql
          ORDER BY g.name
        ";
        $grouprecs = $DB->get_records_sql($groupsql, $paramsg);
        $groupmap = [];
        foreach ($grouprecs as $r) {
            $uid = (int)$r->userid;
            if (!isset($groupmap[$uid])) {
                $groupmap[$uid] = [];
            }
            $groupmap[$uid][] = format_string($r->name);
        }
        $groupstr = [];
        foreach ($groupmap as $uid => $names) {
            $groupstr[$uid] = implode(', ', array_values(array_unique($names)));
        }

        // Cohortes: para TODOS (activos/inactivos/nunca). Se manda SIEMPRE en la key "cohort".
        $cohortsql = "
            SELECT cm.userid, c.name
              FROM {cohort_members} cm
              JOIN {cohort} c ON c.id = cm.cohortid
             WHERE cm.userid $usersql
          ORDER BY c.name
        ";
        $cohortrecs = $DB->get_records_sql($cohortsql, $userparams);
        $cohortmap = [];
        foreach ($cohortrecs as $r) {
            $uid = (int)$r->userid;
            if (!isset($cohortmap[$uid])) {
                $cohortmap[$uid] = [];
            }
            $cohortmap[$uid][] = format_string($r->name);
        }
        $cohortstr = [];
        foreach ($cohortmap as $uid => $names) {
            $cohortstr[$uid] = implode(', ', array_values(array_unique($names)));
        }

        // Logs para: clicks, lastaccess, sessionminutes (estimación).
        // Nota: sessionminutes se estima sumando diferencias consecutivas <= 30 min.
        $paramslog = ['courseid' => $course->id] + $userparams;

        $logsql = "
            SELECT l.userid, l.timecreated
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
        $logsql .= " ORDER BY l.userid, l.timecreated";

        $logrecs = $DB->get_recordset_sql($logsql, $paramslog);

        $clicks = [];
        $lastaccess = [];
        $sessionseconds = [];

        $threshold = 30 * 60; // 30 min

        $prevuid = null;
        $prevts = null;

        foreach ($logrecs as $lr) {
            $uid = (int)$lr->userid;
            $ts  = (int)$lr->timecreated;

            if (!isset($clicks[$uid])) {
                $clicks[$uid] = 0;
                $sessionseconds[$uid] = 0;
                $lastaccess[$uid] = 0;
            }
            $clicks[$uid]++;

            if ($ts > ($lastaccess[$uid] ?? 0)) {
                $lastaccess[$uid] = $ts;
            }

            if ($prevuid === $uid && $prevts !== null) {
                $diff = $ts - $prevts;
                if ($diff > 0 && $diff <= $threshold) {
                    $sessionseconds[$uid] += $diff;
                }
            }

            $prevuid = $uid;
            $prevts  = $ts;
        }
        $logrecs->close();

        $sessionminutes = [];
        foreach ($sessionseconds as $uid => $sec) {
            $sessionminutes[$uid] = (int)round($sec / 60);
        }

        // Datos de usuario
        $users = $DB->get_records_list('user', 'id', $enrolled, '',
            'id, firstname, lastname, email, deleted, confirmed');

        $active = [];
        $inactive = [];
        $never = [];

        foreach ($enrolled as $uid) {
            if (empty($users[$uid])) {
                continue;
            }
            $u = $users[$uid];

            $completed = (int)($completedcount[$uid] ?? 0);
            $hasaccess = !empty($clicks[$uid]); // logs en el rango (o sin rango)

            if ($completed > 0) {
                $status = 'Activo';
            } else if ($hasaccess) {
                $status = 'Inactivo';
            } else {
                $status = 'Nunca ingresó';
            }

            $progress = 0.0;
            if ($totaltrackable > 0) {
                $progress = ($completed * 100.0) / $totaltrackable;
            }

            $rowbase = [
                'userid'              => (int)$uid,
                'fullname'            => fullname($u),
                'email'               => $u->email ?? '',
                'group'               => $groupstr[$uid] ?? '',
                'cohort'              => $cohortstr[$uid] ?? '',
                'enrolment'           => local_mai_fmt_date($enrolmap[$uid] ?? 0),
                'activitiescompleted' => $completed,
                'progress'            => (float)$progress,
                'lastaccess'          => !empty($lastaccess[$uid]) ? userdate((int)$lastaccess[$uid]) : '',
                'sessionminutes'      => (int)($sessionminutes[$uid] ?? 0),
                'clicks'              => (int)($clicks[$uid] ?? 0),
                'status'              => $status,
            ];

            if ($status === 'Activo') {
                $active[] = $rowbase;
            } else if ($status === 'Inactivo') {
                $inactive[] = $rowbase;
            } else {
                $never[] = $rowbase;
            }
        }

        echo json_encode([
            'success' => true,
            'course'  => ['id' => (int)$course->id, 'name' => format_string($course->fullname)],
            'data'    => [
                'active'   => array_values($active),
                'inactive' => array_values($inactive),
                'never'    => array_values($never),
            ]
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    echo json_encode(['success' => false, 'error' => 'Acción no soportada.'], JSON_UNESCAPED_UNICODE);
    exit;

} catch (Throwable $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}
