<?php
// local/mai/panel/ajax.php
/**
 * AJAX para panel por alcance de categoría (nivel 1–4)
 * Toma cursos directos + cursos de todas sus subcategorías (descendientes) vía path.
 *
 * @package local_mai
 */

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->dirroot . '/course/lib.php');

require_login();

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);
require_sesskey();

global $DB;

$action = required_param('action', PARAM_ALPHA);

function mai_json(bool $success, array $extra = []) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge(['success' => $success], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Devuelve roles de estudiante (archetype student) con fallback por shortname.
 */
function mai_get_student_roleids(): array {
    global $DB;

    $roles = $DB->get_records('role', ['archetype' => 'student'], '', 'id');
    if ($roles) {
        return array_map('intval', array_keys($roles));
    }

    $record = $DB->get_record('role', ['shortname' => 'student'], 'id', IGNORE_MISSING);
    return $record ? [(int)$record->id] : [];
}

/**
 * Parsea fechas YYYY-MM-DD a timestamps (inicio/fin de día) usando make_timestamp (TZ Moodle).
 *
 * @return array{0:int,1:int} [$startts, $endts]
 */
function mai_parse_date_range(string $datefrom, string $dateto): array {
    $startts = 0;
    $endts   = 0;

    if ($datefrom !== '') {
        $p = explode('-', $datefrom);
        if (count($p) === 3) {
            $startts = (int)make_timestamp((int)$p[0], (int)$p[1], (int)$p[2], 0, 0, 0);
        }
    }

    if ($dateto !== '') {
        $p = explode('-', $dateto);
        if (count($p) === 3) {
            $endts = (int)make_timestamp((int)$p[0], (int)$p[1], (int)$p[2], 23, 59, 59);
        }
    }

    return [$startts, $endts];
}

/**
 * Actividades del curso con finalización habilitada.
 */
function mai_course_total_modules(int $courseid): int {
    global $DB;
    $sql = "SELECT COUNT(1)
              FROM {course_modules}
             WHERE course = :courseid
               AND deletioninprogress = 0
               AND completion > 0";
    return (int)$DB->get_field_sql($sql, ['courseid' => $courseid]);
}

/**
 * Usuarios estudiante del curso con:
 * - hascompleted: si completaron al menos 1 actividad (en rango si aplica)
 * - hasaccess:   acceso detectado (preferente por logstore en rango); si no hay logstore, fallback.
 * - timeaccess:  user_lastaccess (solo informativo / fallback)
 *
 * FIX de rango:
 * - Con rango: hasaccess = (logs_en_rango) OR (completions_en_rango)
 *   para evitar que un usuario con completion en rango caiga en "never".
 */
function mai_course_users(int $courseid, array $studentroleids, int $startts = 0, int $endts = 0): array {
    global $DB;

    if (empty($studentroleids)) {
        return [];
    }

    $context = context_course::instance($courseid);
    list($rolesql, $roleparams) = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'r');

    $params = [
        'ctxid'    => $context->id,
        'courseid' => $courseid,
    ] + $roleparams;

    // Matriculados con rol estudiante + último acceso (fallback).
    $sql = "SELECT u.id, COALESCE(la.timeaccess, 0) AS timeaccess
              FROM {user} u
              JOIN {role_assignments} ra ON ra.userid = u.id
         LEFT JOIN {user_lastaccess} la ON la.userid = u.id AND la.courseid = :courseid
             WHERE ra.contextid = :ctxid
               AND ra.roleid $rolesql
               AND u.deleted = 0";
    $records = $DB->get_records_sql($sql, $params);

    if (!$records) {
        return [];
    }

    $userids = array_map('intval', array_keys($records));
    list($usersql, $userparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');

    // Usuarios con al menos una actividad completada (en rango si aplica).
    $paramscomp = ['courseid' => $courseid] + $userparams;
    $sqlcomp = "SELECT DISTINCT cmc.userid, 1
                  FROM {course_modules_completion} cmc
                  JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                 WHERE cm.course = :courseid
                   AND cm.completion > 0
                   AND cmc.completionstate > 0
                   AND cmc.userid $usersql";

    if ($startts > 0) {
        $sqlcomp .= " AND cmc.timemodified >= :startts";
        $paramscomp['startts'] = $startts;
    }
    if ($endts > 0) {
        $sqlcomp .= " AND cmc.timemodified <= :endts";
        $paramscomp['endts'] = $endts;
    }

    $completedusers = $DB->get_records_sql_menu($sqlcomp, $paramscomp); // userid => 1

    // Accesos por logstore en rango si existe.
    $accessusers = [];
    $haslogstore = $DB->get_manager()->table_exists('logstore_standard_log');

    $hasrange = ($startts > 0 || $endts > 0);

    if ($haslogstore && $hasrange) {
        $paramslog = ['courseid' => $courseid] + $userparams;
        $sqllog = "SELECT DISTINCT l.userid
                     FROM {logstore_standard_log} l
                    WHERE l.courseid = :courseid
                      AND l.userid $usersql";

        if ($startts > 0) {
            $sqllog .= " AND l.timecreated >= :logstart";
            $paramslog['logstart'] = $startts;
        }
        if ($endts > 0) {
            $sqllog .= " AND l.timecreated <= :logend";
            $paramslog['logend'] = $endts;
        }

        $acc = $DB->get_fieldset_sql($sqllog, $paramslog);
        foreach ($acc as $uid) {
            $accessusers[(int)$uid] = true;
        }
    }

    $users = [];
    foreach ($records as $r) {
        $userid     = (int)$r->id;
        $timeaccess = (int)$r->timeaccess;

        $hascompleted = isset($completedusers[$userid]);

        // hasaccess:
        // - Con rango y logstore: usa logstore_en_rango OR hascompleted (UNION).
        // - Con rango sin logstore: fallback a lastaccess_en_rango OR hascompleted.
        // - Sin rango: lastaccess>0 OR hascompleted.
        if ($hasrange) {
            if ($haslogstore) {
                $hasaccess = !empty($accessusers[$userid]) || $hascompleted;
            } else {
                $inrange = true;
                if ($startts > 0 && $timeaccess > 0 && $timeaccess < $startts) {
                    $inrange = false;
                }
                if ($endts > 0 && $timeaccess > 0 && $timeaccess > $endts) {
                    $inrange = false;
                }
                $hasaccess = (($timeaccess > 0) && $inrange) || $hascompleted;
            }
        } else {
            $hasaccess = ($timeaccess > 0) || $hascompleted;
        }

        $users[$userid] = [
            'hasaccess'    => $hasaccess,
            'hascompleted' => $hascompleted,
            'timeaccess'   => $timeaccess,
        ];
    }

    return $users;
}

/**
 * Conteos (Activos/Inactivos/Nunca) desde userdata.
 *
 * Definición:
 * - Activo: completó algo (aunque no haya logs)
 * - Inactivo: no completó pero sí tuvo acceso (en rango si aplica)
 * - Nunca: sin acceso (en rango si aplica)
 */
function mai_counts_from_userdata(array $userdata): array {
    $enrolled = count($userdata);
    $active = 0;
    $inactive = 0;
    $never = 0;

    foreach ($userdata as $info) {
        $hascompleted = !empty($info['hascompleted']);
        $hasaccess    = !empty($info['hasaccess']);

        if ($hascompleted) {
            $active++;
        } else if ($hasaccess) {
            $inactive++;
        } else {
            $never++;
        }
    }

    return [
        'enrolled' => $enrolled,
        'active'   => $active,
        'inactive' => $inactive,
        'never'    => $never,
    ];
}

/**
 * Stats detallados de un curso.
 */
function mai_course_stats(int $courseid, array $studentroleids, int $startts = 0, int $endts = 0): array {
    global $DB;

    $userdata = mai_course_users($courseid, $studentroleids, $startts, $endts);
    $counts   = mai_counts_from_userdata($userdata);

    // Conteo de completions (en rango si aplica).
    $params = ['courseid' => $courseid];
    $sql = "SELECT COUNT(1)
              FROM {course_modules_completion} cmc
              JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
             WHERE cm.course = :courseid
               AND cm.completion > 0
               AND cmc.completionstate > 0";
    if ($startts > 0) {
        $sql .= " AND cmc.timemodified >= :startts";
        $params['startts'] = $startts;
    }
    if ($endts > 0) {
        $sql .= " AND cmc.timemodified <= :endts";
        $params['endts'] = $endts;
    }
    $completed = (int)$DB->get_field_sql($sql, $params);

    $totalmodules = mai_course_total_modules($courseid);

    $retention = $counts['enrolled'] > 0 ? ($counts['active'] / $counts['enrolled']) * 100.0 : 0.0;

    $participants = $counts['enrolled'] - $counts['never'];
    $participation = $counts['enrolled'] > 0 ? ($participants / $counts['enrolled']) * 100.0 : 0.0;

    // Progreso promedio del curso (en rango si aplica).
    $progress = 0.0;
    if ($totalmodules > 0 && $counts['enrolled'] > 0) {
        $progress = ($completed / ($totalmodules * $counts['enrolled'])) * 100.0;
    }

    $avgcompleted = $counts['enrolled'] > 0 ? ($completed / $counts['enrolled']) : 0.0;

    // Usuarios que completan TODO (en rango si aplica).
    $usersfull = 0;
    $usersnotfull = 0;

    if ($totalmodules > 0 && $counts['enrolled'] > 0) {
        $paramsfull = ['courseid' => $courseid];
        $sqlfull = "SELECT cmc.userid, COUNT(*) AS cnt
                      FROM {course_modules_completion} cmc
                      JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                     WHERE cm.course = :courseid
                       AND cm.completion > 0
                       AND cmc.completionstate > 0";
        if ($startts > 0) {
            $sqlfull .= " AND cmc.timemodified >= :startts";
            $paramsfull['startts'] = $startts;
        }
        if ($endts > 0) {
            $sqlfull .= " AND cmc.timemodified <= :endts";
            $paramsfull['endts'] = $endts;
        }
        $sqlfull .= " GROUP BY cmc.userid";

        $rowsfull = $DB->get_records_sql($sqlfull, $paramsfull);
        foreach ($rowsfull as $row) {
            if ((int)$row->cnt >= $totalmodules) {
                $usersfull++;
            }
        }
        $usersnotfull = max(0, $counts['enrolled'] - $usersfull);
    }

    return [
        'counts'          => $counts,
        'completed'       => $completed,
        'totalmodules'    => $totalmodules,
        'retention'       => $retention,
        'participation'   => $participation,
        'progress'        => $progress,
        'avgcompleted'    => $avgcompleted,
        'usersfull'       => $usersfull,
        'usersnotfull'    => $usersnotfull,
        'userdata'        => $userdata,
    ];
}

/**
 * Score simplificado: 0.6*(100-progress) + 0.4*(100-retention).
 */
function mai_risk_score(float $progress, float $retention): float {
    $p = max(0.0, min(100.0, $progress));
    $r = max(0.0, min(100.0, $retention));
    return (0.6 * (100.0 - $p)) + (0.4 * (100.0 - $r));
}

/**
 * Devuelve ID del primer hijo inmediato del scope al que pertenece una categoría descendiente,
 * usando el path de Moodle.
 */
function mai_get_first_child_under_scope(string $descpath, int $scopeid): int {
    $parts = array_values(array_filter(explode('/', $descpath)));
    $idx = array_search((string)$scopeid, $parts, true);
    if ($idx === false) {
        return 0;
    }
    return isset($parts[$idx + 1]) ? (int)$parts[$idx + 1] : 0;
}

/**
 * Construye datos por alcance (categoría seleccionada):
 * - Cursos directos + descendientes (path)
 * - Agrupa por subcategoría inmediata (hijos del scope)
 * - Si hay cursos directos del scope: grupo "Sin subcategoría"
 */
function mai_build_scope_data(int $scopeid, int $startts, int $endts, array $studentroleids): array {
    global $DB;

    $scope = $DB->get_record('course_categories', ['id' => $scopeid], 'id,name,path,visible', MUST_EXIST);
    if (empty($scope->visible)) {
        return [
            'totals' => [
                'enrolled' => 0,'active' => 0,'inactive' => 0,'never' => 0,
                'retention' => 0.0,'participation' => 0.0,'avgcompleted' => 0.0,'avgprogress' => 0.0,
                'activities_total' => 0,'activities_completed' => 0,'coursescount' => 0,'riskcount' => 0,
            ],
            'charts' => [
                'distribution' => ['active'=>0,'inactive'=>0,'never'=>0],
                'term_status' => ['labels'=>[],'active'=>[],'inactive'=>[],'never'=>[]],
                'term_progress' => ['labels'=>[],'values'=>[]],
                'scatter_terms' => ['points'=>[]],
                'course_risk' => ['items'=>[]],
            ],
            'table' => [],
            'details' => ['courses' => []],
        ];
    }

    $like = $scope->path . '/%';

    // 1) Categorías descendientes (incluye scope) por path.
    $cats = $DB->get_records_sql(
        "SELECT id, name, parent, path, visible
           FROM {course_categories}
          WHERE visible = 1
            AND (id = :id OR path LIKE :like)
          ORDER BY path ASC, name ASC",
        ['id' => $scopeid, 'like' => $like]
    );

    if (empty($cats)) {
        $cats = [];
    }

    // Map de categorías para asignación de grupo.
    $cat_to_group = [];
    foreach ($cats as $c) {
        $cid = (int)$c->id;
        if ($cid === $scopeid) {
            $cat_to_group[$cid] = 0;
        } else {
            $cat_to_group[$cid] = mai_get_first_child_under_scope((string)$c->path, $scopeid);
        }
    }

    $catids = array_map('intval', array_keys($cats));
    if (empty($catids)) {
        $catids = [$scopeid];
    }

    // 2) Cursos visibles dentro del scope (directos + descendientes).
    list($insql, $inparams) = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'cat');
    $courses = $DB->get_records_sql(
        "SELECT id, fullname, category
           FROM {course}
          WHERE visible = 1
            AND category $insql
          ORDER BY fullname ASC",
        $inparams
    );

    // 3) Agrupar cursos por subcategoría inmediata del scope (o 0 si es curso directo del scope).
    $groups = [];
    foreach ($courses as $crs) {
        $coursecat = (int)$crs->category;
        $gid = 0;

        if ($coursecat === $scopeid) {
            $gid = 0;
        } else if (isset($cat_to_group[$coursecat])) {
            $gid = (int)$cat_to_group[$coursecat];
        }

        if (!isset($groups[$gid])) {
            $gname = 'Sin subcategoría';
            if ($gid > 0 && isset($cats[$gid])) {
                $gname = format_string($cats[$gid]->name);
            }
            $groups[$gid] = [
                'termid'   => $gid,
                'termname' => $gname,
                'courses'  => [],
            ];
        }

        $groups[$gid]['courses'][] = (object)[
            'id'       => (int)$crs->id,
            'fullname' => $crs->fullname,
            'category' => $coursecat,
        ];
    }

    if (empty($groups)) {
        return [
            'totals' => [
                'enrolled' => 0,'active' => 0,'inactive' => 0,'never' => 0,
                'retention' => 0.0,'participation' => 0.0,'avgcompleted' => 0.0,'avgprogress' => 0.0,
                'activities_total' => 0,'activities_completed' => 0,'coursescount' => 0,'riskcount' => 0,
            ],
            'charts' => [
                'distribution' => ['active'=>0,'inactive'=>0,'never'=>0],
                'term_status' => ['labels'=>[],'active'=>[],'inactive'=>[],'never'=>[]],
                'term_progress' => ['labels'=>[],'values'=>[]],
                'scatter_terms' => ['points'=>[]],
                'course_risk' => ['items'=>[]],
            ],
            'table' => [],
            'details' => ['courses' => []],
        ];
    }

    // Ordenar grupos por nombre (ponemos "Sin subcategoría" al final si existe).
    uasort($groups, function($a, $b){
        if ($a['termid'] === 0 && $b['termid'] !== 0) return 1;
        if ($b['termid'] === 0 && $a['termid'] !== 0) return -1;
        return strcasecmp($a['termname'], $b['termname']);
    });

    // Acumuladores de totales.
    $scopeUsers = [];
    $scopeCompleted = 0;
    $scopeModules = 0;

    // Series/tabla.
    $labels = [];
    $seriesActive = [];
    $seriesInactive = [];
    $seriesNever = [];
    $seriesProgress = [];

    $termTable = [];
    $courseDetails = [];
    $scopeCoursesCount = 0;

    foreach ($groups as $g) {
        $termid = (int)$g['termid'];
        $termname = $g['termname'];
        $gCourses = $g['courses'];

        $labels[] = $termname;

        $scopeCoursesCount += count($gCourses);

        $termUsers = [];
        $termCompleted = 0;
        $termModules = 0;

        $termCoursesCount = 0;
        $termFullRatioAccumulator = [];

        foreach ($gCourses as $c) {
            $termCoursesCount++;

            $stats = mai_course_stats((int)$c->id, $studentroleids, $startts, $endts);
            $ccounts = $stats['counts'];

            $termCompleted += (int)$stats['completed'];
            $termModules += (int)$stats['totalmodules'];

            // Unión de usuarios por grupo.
            foreach ($stats['userdata'] as $uid => $info) {
                $uid = (int)$uid;
                if (!isset($termUsers[$uid])) {
                    $termUsers[$uid] = ['hasaccess' => false, 'hascompleted' => false, 'timeaccess' => 0];
                }
                if (!empty($info['hasaccess'])) {
                    $termUsers[$uid]['hasaccess'] = true;
                }
                if (!empty($info['hascompleted'])) {
                    $termUsers[$uid]['hascompleted'] = true;
                }
                $termUsers[$uid]['timeaccess'] = max($termUsers[$uid]['timeaccess'], (int)($info['timeaccess'] ?? 0));
            }

            // Métricas curso (ranking y drilldown).
            $cretention = (float)$stats['retention'];
            $cparticipation = (float)$stats['participation'];
            $cprogress = (float)$stats['progress'];
            $crisk = mai_risk_score($cprogress, $cretention);

            $courseDetails[] = [
                'termid' => $termid,
                'termname' => $termname,
                'courseid' => (int)$c->id,
                'coursename' => format_string($c->fullname),
                'enrolled' => (int)$ccounts['enrolled'],
                'active' => (int)$ccounts['active'],
                'inactive' => (int)$ccounts['inactive'],
                'never' => (int)$ccounts['never'],
                'retention' => round($cretention, 1),
                'participation' => round($cparticipation, 1),
                'progress' => round($cprogress, 1),
                'avgcompleted' => round((float)$stats['avgcompleted'], 2),
                'activities_total' => (int)$stats['totalmodules'],
                'activities_completed' => (int)$stats['completed'],
                'usersfull' => (int)$stats['usersfull'],
                'usersnotfull' => (int)$stats['usersnotfull'],
                'risk' => round($crisk, 2),
            ];

            if ((int)$ccounts['enrolled'] > 0) {
                $termFullRatioAccumulator[] = ((int)$stats['usersfull'] / (int)$ccounts['enrolled']) * 100.0;
            }
        }

        // Sumar usuarios al scope.
        foreach ($termUsers as $uid => $info) {
            if (!isset($scopeUsers[$uid])) {
                $scopeUsers[$uid] = ['hasaccess' => false, 'hascompleted' => false, 'timeaccess' => 0];
            }
            if (!empty($info['hasaccess'])) {
                $scopeUsers[$uid]['hasaccess'] = true;
            }
            if (!empty($info['hascompleted'])) {
                $scopeUsers[$uid]['hascompleted'] = true;
            }
            $scopeUsers[$uid]['timeaccess'] = max($scopeUsers[$uid]['timeaccess'], (int)($info['timeaccess'] ?? 0));
        }

        $scopeCompleted += $termCompleted;
        $scopeModules += $termModules;

        // Cálculos agregados del grupo.
        $counts = mai_counts_from_userdata($termUsers);

        $retention = $counts['enrolled'] > 0 ? ($counts['active'] / $counts['enrolled']) * 100.0 : 0.0;
        $participants = $counts['enrolled'] - $counts['never'];
        $participation = $counts['enrolled'] > 0 ? ($participants / $counts['enrolled']) * 100.0 : 0.0;

        $avgprogress = 0.0;
        if ($termModules > 0 && $counts['enrolled'] > 0) {
            $avgprogress = ($termCompleted / ($termModules * $counts['enrolled'])) * 100.0;
        }

        $avgcompleted = $counts['enrolled'] > 0 ? ($termCompleted / $counts['enrolled']) : 0.0;

        $fullratio = 0.0;
        if (!empty($termFullRatioAccumulator)) {
            $fullratio = array_sum($termFullRatioAccumulator) / count($termFullRatioAccumulator);
        }

        $seriesActive[] = (int)$counts['active'];
        $seriesInactive[] = (int)$counts['inactive'];
        $seriesNever[] = (int)$counts['never'];
        $seriesProgress[] = round($avgprogress, 1);

        $termTable[] = [
            'termid' => $termid,
            'termname' => $termname,
            'coursescount' => (int)$termCoursesCount,
            'enrolled' => (int)$counts['enrolled'],
            'active' => (int)$counts['active'],
            'inactive' => (int)$counts['inactive'],
            'never' => (int)$counts['never'],
            'retention' => round($retention, 1),
            'participation' => round($participation, 1),
            'avgcompleted' => round($avgcompleted, 2),
            'avgprogress' => round($avgprogress, 1),
            'fullratio' => round($fullratio, 1),
            'activities_total' => (int)$termModules,
            'activities_completed' => (int)$termCompleted,
        ];
    }

    // Totales del scope.
    $totals = mai_counts_from_userdata($scopeUsers);

    $scopeRetention = $totals['enrolled'] > 0 ? ($totals['active'] / $totals['enrolled']) * 100.0 : 0.0;
    $scopeParticipants = $totals['enrolled'] - $totals['never'];
    $scopeParticipation = $totals['enrolled'] > 0 ? ($scopeParticipants / $totals['enrolled']) * 100.0 : 0.0;

    $scopeAvgProgress = 0.0;
    if ($scopeModules > 0 && $totals['enrolled'] > 0) {
        $scopeAvgProgress = ($scopeCompleted / ($scopeModules * $totals['enrolled'])) * 100.0;
    }
    $scopeAvgCompleted = $totals['enrolled'] > 0 ? ($scopeCompleted / $totals['enrolled']) : 0.0;

    // Ranking de cursos en riesgo.
    $riskSorted = $courseDetails;
    usort($riskSorted, function($a, $b) {
        return ($b['risk'] <=> $a['risk']);
    });
    $topRisk = array_slice($riskSorted, 0, 8);

    // Conteo de cursos críticos.
    $riskCount = 0;
    foreach ($courseDetails as $cd) {
        if ((float)$cd['progress'] < 50.0 || (float)$cd['retention'] < 40.0) {
            $riskCount++;
        }
    }

    // Scatter: participación vs progreso, burbuja = inscritos.
    $scatterPoints = [];
    foreach ($termTable as $tr) {
        $scatterPoints[] = [
            'x' => (float)$tr['participation'],
            'y' => (float)$tr['avgprogress'],
            'z' => (int)$tr['enrolled'],
            'termid' => (int)$tr['termid'],
            'termname' => $tr['termname'],
            'retention' => (float)$tr['retention'],
            'coursescount' => (int)$tr['coursescount'],
        ];
    }

    return [
        'totals' => [
            'enrolled' => (int)$totals['enrolled'],
            'active' => (int)$totals['active'],
            'inactive' => (int)$totals['inactive'],
            'never' => (int)$totals['never'],
            'retention' => round($scopeRetention, 1),
            'participation' => round($scopeParticipation, 1),
            'avgcompleted' => round($scopeAvgCompleted, 2),
            'avgprogress' => round($scopeAvgProgress, 1),
            'activities_total' => (int)$scopeModules,
            'activities_completed' => (int)$scopeCompleted,
            'coursescount' => (int)$scopeCoursesCount,
            'riskcount' => (int)$riskCount,
        ],
        'charts' => [
            'distribution' => [
                'active' => (int)$totals['active'],
                'inactive' => (int)$totals['inactive'],
                'never' => (int)$totals['never'],
            ],
            'term_status' => [
                'labels' => $labels,
                'active' => $seriesActive,
                'inactive' => $seriesInactive,
                'never' => $seriesNever,
            ],
            'term_progress' => [
                'labels' => $labels,
                'values' => $seriesProgress,
            ],
            'scatter_terms' => [
                'points' => $scatterPoints,
            ],
            'course_risk' => [
                'items' => $topRisk,
            ],
        ],
        'table' => $termTable,
        'details' => [
            'courses' => $courseDetails,
        ],
    ];
}

/**
 * Desglose por actividad (drill-down final).
 */
function mai_course_activity_breakdown(int $courseid, array $studentroleids, int $startts = 0, int $endts = 0): array {
    global $DB;

    $stats = mai_course_stats($courseid, $studentroleids, $startts, $endts);
    $enrolled = (int)$stats['counts']['enrolled'];

    $course = get_course($courseid);
    $modinfo = get_fast_modinfo($course);

    $activities = [];

    foreach ($modinfo->cms as $cm) {
        if (!$cm->uservisible) continue;
        if (empty($cm->completion) || (int)$cm->completion <= 0) continue;

        $cmid = (int)$cm->id;

        $params = ['cmid' => $cmid];
        $sql = "SELECT COUNT(DISTINCT cmc.userid)
                  FROM {course_modules_completion} cmc
                 WHERE cmc.coursemoduleid = :cmid
                   AND cmc.completionstate > 0";

        if ($startts > 0) {
            $sql .= " AND cmc.timemodified >= :startts";
            $params['startts'] = $startts;
        }
        if ($endts > 0) {
            $sql .= " AND cmc.timemodified <= :endts";
            $params['endts'] = $endts;
        }

        $completedusers = (int)$DB->get_field_sql($sql, $params);
        $pendingusers = max(0, $enrolled - $completedusers);

        $activities[] = [
            'cmid' => $cmid,
            'name' => format_string($cm->name),
            'type' => $cm->modname,
            'completed' => $completedusers,
            'pending' => $pendingusers,
            'completionrate' => $enrolled > 0 ? round(($completedusers / $enrolled) * 100.0, 1) : 0.0,
        ];
    }

    usort($activities, function($a, $b) {
        return ($a['completionrate'] <=> $b['completionrate']);
    });

    return [
        'courseid' => $courseid,
        'coursename' => format_string($course->fullname),
        'enrolled' => $enrolled,
        'activities' => $activities,
    ];
}

// ─────────────────────────────
// Jerarquía visible
// ─────────────────────────────
if ($action === 'topcategories') {
    $cats = $DB->get_records('course_categories',
        ['parent' => 0, 'visible' => 1],
        'name ASC',
        'id, name'
    );
    $out = [];
    foreach ($cats as $c) {
        $out[] = ['id' => (int)$c->id, 'name' => format_string($c->name)];
    }
    mai_json(true, ['categories' => $out]);
}

if ($action === 'subcategories') {
    $parentid = required_param('parentid', PARAM_INT);
    $cats = $DB->get_records('course_categories',
        ['parent' => $parentid, 'visible' => 1],
        'name ASC',
        'id, name'
    );
    $out = [];
    foreach ($cats as $c) {
        $out[] = ['id' => (int)$c->id, 'name' => format_string($c->name)];
    }
    mai_json(true, ['categories' => $out]);
}

// ─────────────────────────────
// Datos del alcance (compat: action=programdata)
// ─────────────────────────────
if ($action === 'programdata') {
    // NUEVO: categoryid (scope). Compat: programid.
    $categoryid = optional_param('categoryid', 0, PARAM_INT);
    if (!$categoryid) {
        $categoryid = optional_param('programid', 0, PARAM_INT);
    }

    $datefrom = optional_param('datefrom', '', PARAM_RAW_TRIMMED);
    $dateto   = optional_param('dateto',   '', PARAM_RAW_TRIMMED);

    [$startts, $endts] = mai_parse_date_range($datefrom, $dateto);

    if (!$categoryid) {
        mai_json(false, ['message' => 'Falta seleccionar categoría (scope)']);
    }

    $studentroleids = mai_get_student_roleids();
    $data = mai_build_scope_data($categoryid, $startts, $endts, $studentroleids);

    mai_json(true, ['data' => $data]);
}

// ─────────────────────────────
// Detalle de actividades de un curso
// ─────────────────────────────
if ($action === 'courseactivities') {
    $courseid = required_param('courseid', PARAM_INT);
    $datefrom = optional_param('datefrom', '', PARAM_RAW_TRIMMED);
    $dateto   = optional_param('dateto',   '', PARAM_RAW_TRIMMED);

    [$startts, $endts] = mai_parse_date_range($datefrom, $dateto);

    if (!$courseid) {
        mai_json(false, ['message' => 'Falta courseid']);
    }

    $studentroleids = mai_get_student_roleids();
    $payload = mai_course_activity_breakdown($courseid, $studentroleids, $startts, $endts);

    mai_json(true, ['data' => $payload]);
}

mai_json(false, ['message' => 'Acción no reconocida']);
