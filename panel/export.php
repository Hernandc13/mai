<?php
// local/mai/panel/export.php
/**
 * Exporta "Resumen por cuatrimestre" (agrupación por subcategoría inmediata del scope)
 * en CSV / Excel / PDF.
 *
 * @package local_mai
 */

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->dirroot . '/course/lib.php');

require_login();
require_sesskey();

global $DB, $CFG, $PAGE, $OUTPUT, $SITE, $USER;

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);

$PAGE->set_context($systemcontext);
$PAGE->set_url(new moodle_url('/local/mai/panel/export.php'));
$PAGE->set_pagelayout('report');

$format     = required_param('format', PARAM_ALPHA); // csv | excel | pdf
$scopeid    = required_param('categoryid', PARAM_INT);

$datefrom   = optional_param('datefrom', '', PARAM_RAW_TRIMMED);
$dateto     = optional_param('dateto',   '', PARAM_RAW_TRIMMED);

$format = strtolower($format);
if (!in_array($format, ['csv', 'excel', 'pdf'], true)) {
    print_error('Formato no soportado');
}

$startts = $datefrom ? strtotime($datefrom . ' 00:00:00') : 0;
$endts   = $dateto   ? strtotime($dateto   . ' 23:59:59') : 0;

$title = 'Reportes en Graficos';

// -----------------------------
// Helpers
// -----------------------------
function mai_get_student_roleids_export(): array {
    global $DB;
    $roles = $DB->get_records('role', ['archetype' => 'student'], '', 'id');
    return $roles ? array_map('intval', array_keys($roles)) : [];
}

function mai_course_total_modules_export(int $courseid): int {
    global $DB;
    $sql = "SELECT COUNT(1)
              FROM {course_modules}
             WHERE course = :courseid
               AND deletioninprogress = 0
               AND completion > 0";
    return (int)$DB->get_field_sql($sql, ['courseid' => $courseid]);
}

function mai_course_users_export(int $courseid, array $studentroleids, int $startts = 0, int $endts = 0): array {
    global $DB;

    if (empty($studentroleids)) {
        return [];
    }

    $context = context_course::instance($courseid);
    list($rolesql, $roleparams) = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'r');

    $params = [
        'ctxid' => $context->id,
        'courseid' => $courseid,
    ] + $roleparams;

    // Matriculados con rol estudiante + último acceso del curso (user_lastaccess).
    $sql = "SELECT u.id, COALESCE(la.timeaccess, 0) AS timeaccess
              FROM {user} u
              JOIN {role_assignments} ra ON ra.userid = u.id
         LEFT JOIN {user_lastaccess} la ON la.userid = u.id AND la.courseid = :courseid
             WHERE ra.contextid = :ctxid
               AND ra.roleid $rolesql
               AND u.deleted = 0";
    $records = $DB->get_records_sql($sql, $params);

    // Usuarios con al menos una actividad completada (en rango opcional).
    $paramscomp = ['courseid' => $courseid];
    $sqlcomp = "SELECT DISTINCT cmc.userid, 1
                  FROM {course_modules_completion} cmc
                  JOIN {course_modules} cm ON cm.id = cmc.coursemoduleid
                 WHERE cm.course = :courseid
                   AND cm.completion > 0
                   AND cmc.completionstate > 0";
    if ($startts > 0) {
        $sqlcomp .= " AND cmc.timemodified >= :startts";
        $paramscomp['startts'] = $startts;
    }
    if ($endts > 0) {
        $sqlcomp .= " AND cmc.timemodified <= :endts";
        $paramscomp['endts'] = $endts;
    }
    $completedusers = $DB->get_records_sql_menu($sqlcomp, $paramscomp);

    $users = [];
    foreach ($records as $r) {
        $userid = (int)$r->id;
        $timeaccess = (int)$r->timeaccess;

        // Si hay rango: consideramos acceso solo si el lastaccess cae en rango.
        if ($startts > 0 || $endts > 0) {
            $inrange = true;
            if ($startts > 0 && $timeaccess > 0 && $timeaccess < $startts) {
                $inrange = false;
            }
            if ($endts > 0 && $timeaccess > 0 && $timeaccess > $endts) {
                $inrange = false;
            }
            $hasaccess = ($timeaccess > 0 && $inrange);
        } else {
            $hasaccess = ($timeaccess > 0);
        }

        $users[$userid] = [
            'hasaccess' => $hasaccess,
            'hascompleted' => isset($completedusers[$userid]),
            'timeaccess' => $timeaccess,
        ];
    }

    return $users;
}

function mai_counts_from_userdata_export(array $userdata): array {
    $enrolled = count($userdata);
    $active = 0;
    $inactive = 0;
    $never = 0;

    foreach ($userdata as $info) {
        $hasaccess = !empty($info['hasaccess']);
        $hascompleted = !empty($info['hascompleted']);

        if (!$hasaccess) {
            $never++;
        } else if ($hascompleted) {
            $active++;
        } else {
            $inactive++;
        }
    }

    return [
        'enrolled' => $enrolled,
        'active' => $active,
        'inactive' => $inactive,
        'never' => $never,
    ];
}

function mai_course_stats_export(int $courseid, array $studentroleids, int $startts = 0, int $endts = 0): array {
    global $DB;

    $userdata = mai_course_users_export($courseid, $studentroleids, $startts, $endts);
    $counts = mai_counts_from_userdata_export($userdata);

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

    $totalmodules = mai_course_total_modules_export($courseid);

    $retention = $counts['enrolled'] > 0 ? ($counts['active'] / $counts['enrolled']) * 100.0 : 0.0;

    $participants = $counts['enrolled'] - $counts['never'];
    $participation = $counts['enrolled'] > 0 ? ($participants / $counts['enrolled']) * 100.0 : 0.0;

    $progress = 0.0;
    if ($totalmodules > 0 && $counts['enrolled'] > 0) {
        $progress = ($completed / ($totalmodules * $counts['enrolled'])) * 100.0;
    }

    // Usuarios que completan TODO.
    $usersfull = 0;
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
    }

    return [
        'counts' => $counts,
        'completed' => $completed,
        'totalmodules' => $totalmodules,
        'retention' => $retention,
        'participation' => $participation,
        'progress' => $progress,
        'usersfull' => $usersfull,
        'userdata' => $userdata,
    ];
}

function mai_get_first_child_under_scope_export(string $descpath, int $scopeid): int {
    $parts = array_values(array_filter(explode('/', $descpath)));
    $idx = array_search((string)$scopeid, $parts, true);
    if ($idx === false) {
        return 0;
    }
    return isset($parts[$idx + 1]) ? (int)$parts[$idx + 1] : 0;
}

function mai_get_platform_logo_for_pdf_export(): ?array {
    global $CFG, $PAGE;

    $sysctx = context_system::instance();
    $fs = get_file_storage();

    $themename = null;
    if (!empty($PAGE->theme) && !empty($PAGE->theme->name)) {
        $themename = $PAGE->theme->name;
    } else if (!empty($CFG->theme)) {
        $themename = $CFG->theme;
    }
    if (empty($themename)) {
        return null;
    }

    $component = 'theme_' . $themename;

    foreach (['logo', 'logocompact'] as $filearea) {
        $files = $fs->get_area_files($sysctx->id, $component, $filearea, 0, 'itemid, filepath, filename', false);
        if (empty($files)) {
            continue;
        }
        $file = reset($files);
        if (!$file) {
            continue;
        }

        $filename = $file->get_filename();
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if ($ext === 'svg') {
            return ['type' => 'svg', 'content' => $file->get_content()];
        }

        $tmpdir = make_temp_directory('local_mai');
        $safeext = $ext ? $ext : 'png';
        $tmppath = $tmpdir . '/platform_logo_' . $themename . '_' . $filearea . '.' . $safeext;

        @file_put_contents($tmppath, $file->get_content());
        if (is_readable($tmppath)) {
            return ['type' => 'file', 'path' => $tmppath];
        }
    }

    return null;
}

/**
 * Construye la tabla "Resumen por cuatrimestre" (subcategorías inmediatas).
 */
function mai_build_terms_table_export(int $scopeid, int $startts, int $endts, array $studentroleids): array {
    global $DB;

    $scope = $DB->get_record('course_categories', ['id' => $scopeid], 'id,name,path,visible', MUST_EXIST);
    if (empty($scope->visible)) {
        return [];
    }

    $like = $scope->path . '/%';

    $cats = $DB->get_records_sql(
        "SELECT id, name, parent, path, visible
           FROM {course_categories}
          WHERE visible = 1
            AND (id = :id OR path LIKE :like)
          ORDER BY path ASC, name ASC",
        ['id' => $scopeid, 'like' => $like]
    );

    $cat_to_group = [];
    foreach ($cats as $c) {
        $cid = (int)$c->id;
        if ($cid === $scopeid) {
            $cat_to_group[$cid] = 0;
        } else {
            $cat_to_group[$cid] = mai_get_first_child_under_scope_export((string)$c->path, $scopeid);
        }
    }

    $catids = array_map('intval', array_keys($cats));
    if (empty($catids)) {
        $catids = [$scopeid];
    }

    list($insql, $inparams) = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'cat');
    $courses = $DB->get_records_sql(
        "SELECT id, fullname, category
           FROM {course}
          WHERE visible = 1
            AND id <> :siteid
            AND category $insql
          ORDER BY fullname ASC",
        $inparams + ['siteid' => SITEID]
    );

    // Agrupar por subcategoría inmediata (gid)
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
                'termid' => $gid,
                'termname' => $gname,
                'courses' => [],
            ];
        }

        $groups[$gid]['courses'][] = (object)[
            'id' => (int)$crs->id,
            'fullname' => $crs->fullname,
            'category' => $coursecat,
        ];
    }

    if (empty($groups)) {
        return [];
    }

    // Orden: subcategorías primero, "Sin subcategoría" al final.
    uasort($groups, function($a, $b){
        if ($a['termid'] === 0 && $b['termid'] !== 0) return 1;
        if ($b['termid'] === 0 && $a['termid'] !== 0) return -1;
        return strcasecmp($a['termname'], $b['termname']);
    });

    $termTable = [];

    foreach ($groups as $g) {
        $termid = (int)$g['termid'];
        $termname = $g['termname'];
        $gCourses = $g['courses'];

        $termUsers = [];
        $termCompleted = 0;
        $termModules = 0;
        $termCoursesCount = 0;

        $fullratio_acc = [];

        foreach ($gCourses as $c) {
            $termCoursesCount++;

            $stats = mai_course_stats_export((int)$c->id, $studentroleids, $startts, $endts);
            $ccounts = $stats['counts'];

            $termCompleted += (int)$stats['completed'];
            $termModules += (int)$stats['totalmodules'];

            foreach ($stats['userdata'] as $uid => $info) {
                if (!isset($termUsers[$uid])) {
                    $termUsers[$uid] = ['hasaccess' => false, 'hascompleted' => false, 'timeaccess' => 0];
                }
                if (!empty($info['hasaccess'])) {
                    $termUsers[$uid]['hasaccess'] = true;
                }
                if (!empty($info['hascompleted'])) {
                    $termUsers[$uid]['hascompleted'] = true;
                }
                $termUsers[$uid]['timeaccess'] = max($termUsers[$uid]['timeaccess'], $info['timeaccess'] ?? 0);
            }

            if ((int)$ccounts['enrolled'] > 0) {
                $fullratio_acc[] = ((int)$stats['usersfull'] / (int)$ccounts['enrolled']) * 100.0;
            }
        }

        $counts = mai_counts_from_userdata_export($termUsers);

        $retention = $counts['enrolled'] > 0 ? ($counts['active'] / $counts['enrolled']) * 100.0 : 0.0;

        $participants = $counts['enrolled'] - $counts['never'];
        $participation = $counts['enrolled'] > 0 ? ($participants / $counts['enrolled']) * 100.0 : 0.0;

        $avgprogress = 0.0;
        if ($termModules > 0 && $counts['enrolled'] > 0) {
            $avgprogress = ($termCompleted / ($termModules * $counts['enrolled'])) * 100.0;
        }

        $fullratio = 0.0;
        if (!empty($fullratio_acc)) {
            $fullratio = array_sum($fullratio_acc) / count($fullratio_acc);
        }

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
            'avgprogress' => round($avgprogress, 1),
            'fullratio' => round($fullratio, 1),
            'activities_total' => (int)$termModules,
            'activities_completed' => (int)$termCompleted,
        ];
    }

    return $termTable;
}

function mai_range_label_export(string $from, string $to): string {
    $from = trim($from);
    $to = trim($to);

    if ($from !== '' && $to !== '') return "Del $from al $to";
    if ($from !== '' && $to === '') return "Desde $from";
    if ($from === '' && $to !== '') return "Hasta $to";
    return "Sin filtro";
}

// -----------------------------
// Datos base
// -----------------------------
$scope = $DB->get_record('course_categories', ['id' => $scopeid, 'visible' => 1], 'id,name', MUST_EXIST);

$studentroleids = mai_get_student_roleids_export();
$rows = mai_build_terms_table_export($scopeid, $startts, $endts, $studentroleids);

$rangelabel = mai_range_label_export($datefrom, $dateto);

$filenamebase = 'mai_resumen_' . $scopeid . '_' . preg_replace('/[^a-zA-Z0-9_-]+/', '_', $scope->name);

// -----------------------------
// CSV
// -----------------------------
if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . $filenamebase . '.csv');

    $out = fopen('php://output', 'w');

    fputcsv($out, [$title]);
    fputcsv($out, ['Alcance', format_string($scope->name)]);
    fputcsv($out, ['Rango', $rangelabel]);
    fputcsv($out, ['Generado', userdate(time(), '%d/%m/%Y %H:%M')]);
    fputcsv($out, []);

    fputcsv($out, [
        'Subcategoría',
        'Cursos',
        'Inscritos',
        'Activos',
        'Inactivos',
        'Nunca',
        'Retención %',
        'Participación %',
        'Progreso %',
        '% Finalizan todo',
        'Act. total',
        'Act. completadas',
    ]);

    foreach ($rows as $r) {
        fputcsv($out, [
            $r['termname'],
            $r['coursescount'],
            $r['enrolled'],
            $r['active'],
            $r['inactive'],
            $r['never'],
            $r['retention'],
            $r['participation'],
            $r['avgprogress'],
            $r['fullratio'],
            $r['activities_total'],
            $r['activities_completed'],
        ]);
    }

    fclose($out);
    exit;
}

// -----------------------------
// EXCEL
// -----------------------------
if ($format === 'excel') {
    require_once($CFG->libdir . '/excellib.class.php');

    $workbook = new \MoodleExcelWorkbook('-');
    $workbook->send($filenamebase . '.xls');
    $sheet = $workbook->add_worksheet('Resumen');

    $row = 0;

    $sheet->write_string($row++, 0, $title);
    $sheet->write_string($row++, 0, 'Alcance: ' . format_string($scope->name));
    $sheet->write_string($row++, 0, 'Rango: ' . $rangelabel);
    $sheet->write_string($row++, 0, 'Generado: ' . userdate(time(), '%d/%m/%Y %H:%M'));
    $row++;

    $headers = [
        'Subcategoría','Cursos','Inscritos','Activos','Inactivos','Nunca',
        'Retención %','Participación %','Progreso %','% Finalizan todo','Act. total','Act. completadas'
    ];
    foreach ($headers as $c => $h) {
        $sheet->write_string($row, $c, $h);
    }
    $row++;

    foreach ($rows as $r) {
        $col = 0;
        $sheet->write_string($row, $col++, $r['termname']);
        $sheet->write_number($row, $col++, (float)$r['coursescount']);
        $sheet->write_number($row, $col++, (float)$r['enrolled']);
        $sheet->write_number($row, $col++, (float)$r['active']);
        $sheet->write_number($row, $col++, (float)$r['inactive']);
        $sheet->write_number($row, $col++, (float)$r['never']);
        $sheet->write_number($row, $col++, (float)$r['retention']);
        $sheet->write_number($row, $col++, (float)$r['participation']);
        $sheet->write_number($row, $col++, (float)$r['avgprogress']);
        $sheet->write_number($row, $col++, (float)$r['fullratio']);
        $sheet->write_number($row, $col++, (float)$r['activities_total']);
        $sheet->write_number($row, $col++, (float)$r['activities_completed']);
        $row++;
    }

    $workbook->close();
    exit;
}

// -----------------------------
// PDF
// -----------------------------
if ($format === 'pdf') {
    global $USER;

    require_once($CFG->libdir . '/pdflib.php');

    core_php_time_limit::raise(0);
    raise_memory_limit(MEMORY_EXTRA);

    $filename = $filenamebase . '_' . userdate(time(), '%Y%m%d') . '.pdf';

    $pdf = new pdf();
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    $pdf->SetCreator('Moodle');
    $pdf->SetAuthor(fullname($USER));
    $pdf->SetTitle($title . ' - ' . format_string($scope->name));

    $pdf->SetMargins(15, 20, 15);
    $pdf->AddPage('L'); // Landscape para que quepan encabezados completos.

    $pdf->setCellHeightRatio(1.2);
    $pdf->setCellPaddings(1.2, 1.2, 1.2, 1.2);

    $margins = $pdf->getMargins();
    $left    = $margins['left'];
    $usablew = $pdf->getPageWidth() - $margins['left'] - $margins['right'];

    // Logo real del tema (logo/logocompact).
    $logo = mai_get_platform_logo_for_pdf_export();
    if ($logo && method_exists($pdf, 'ImageSVG') && $logo['type'] === 'svg') {
        $pdf->ImageSVG('@' . $logo['content'], $left, 10, 26);
        $pdf->Ln(22);
    } else if ($logo && $logo['type'] === 'file') {
        $pdf->Image($logo['path'], $left, 10, 26);
        $pdf->Ln(20);
    } else {
        $pnglogo = $CFG->dirroot . '/pix/moodlelogo.png';
        if (is_readable($pnglogo)) {
            $pdf->Image($pnglogo, $left, 10, 26);
            $pdf->Ln(20);
        }
    }

    // Encabezado del reporte.
    $pdf->SetFont('helvetica', 'B', 14);
    $pdf->Cell(0, 10, $title, 0, 1, 'C');

    $pdf->SetFont('helvetica', '', 11);
    $pdf->Cell(0, 7, 'Alcance: ' . format_string($scope->name), 0, 1, 'C');
    $pdf->Cell(0, 7, 'Rango: ' . $rangelabel, 0, 1, 'C');
    $pdf->Cell(0, 7, 'Generado: ' . userdate(time(), '%d/%m/%Y %H:%M'), 0, 1, 'C');
    $pdf->Ln(6);

    // Columnas (tabla final).
    $columns = [
        'termname'             => 'Subcategoría',
        'coursescount'         => 'Cursos',
        'enrolled'             => 'Inscritos',
        'active'               => 'Activos',
        'inactive'             => 'Inactivos',
        'never'                => 'Nunca',
        'retention'            => 'Retención %',
        'participation'        => 'Participación %',
        'avgprogress'          => 'Progreso %',
        'fullratio'            => '% Finalizan todo',
        'activities_total'     => 'Act. total',
        'activities_completed' => 'Act. completadas',
    ];
    $keys = array_keys($columns);

    // Pesos (más ancho a textos largos).
    $weights = [
        'termname'             => 3.4,
        'coursescount'         => 1.0,
        'enrolled'             => 1.2,
        'active'               => 1.0,
        'inactive'             => 1.1,
        'never'                => 1.0,
        'retention'            => 1.3,
        'participation'        => 1.5,
        'avgprogress'          => 1.2,
        'fullratio'            => 1.3,
        'activities_total'     => 1.1,
        'activities_completed' => 1.7,
    ];

    $sumw = 0;
    foreach ($keys as $k) {
        $sumw += ($weights[$k] ?? 1);
    }

    $colw = [];
    foreach ($keys as $k) {
        $colw[$k] = $usablew * (($weights[$k] ?? 1) / max($sumw, 1));
    }

    // Encabezado de tabla (gris claro) SIN bordes.
    $draw_table_header = function() use ($pdf, $keys, $columns, $colw, $left) {
        $pdf->SetFillColor(245, 245, 245);
        $pdf->SetTextColor(40, 40, 40);
        $pdf->SetFont('helvetica', 'B', 8);

        $headerHeight = 0;
        foreach ($keys as $k) {
            $headerHeight = max($headerHeight, $pdf->getStringHeight($colw[$k], $columns[$k]));
        }
        $headerHeight = max($headerHeight, 10);

        $y0 = $pdf->GetY();
        $x  = $left;

        foreach ($keys as $k) {
            $pdf->MultiCell(
                $colw[$k],
                $headerHeight,
                $columns[$k],
                0,      // ✅ sin borde
                'C',
                true,   // fill
                0,
                $x,
                $y0,
                true,
                0,
                false,
                true,
                $headerHeight,
                'M'
            );
            $x += $colw[$k];
        }

        $pdf->SetXY($left, $y0 + $headerHeight);
        return $headerHeight;
    };

    // Header inicial.
    $draw_table_header();

    // Body SIN bordes (sin cuadricula).
    $pdf->SetTextColor(20, 20, 20);
    $pdf->SetFont('helvetica', '', 8);

    foreach ($rows as $r) {

        $vals = [
            'termname'             => (string)($r['termname'] ?? ''),
            'coursescount'         => (string)($r['coursescount'] ?? 0),
            'enrolled'             => (string)($r['enrolled'] ?? 0),
            'active'               => (string)($r['active'] ?? 0),
            'inactive'             => (string)($r['inactive'] ?? 0),
            'never'                => (string)($r['never'] ?? 0),
            'retention'            => (string)($r['retention'] ?? 0),
            'participation'        => (string)($r['participation'] ?? 0),
            'avgprogress'          => (string)($r['avgprogress'] ?? 0),
            'fullratio'            => (string)($r['fullratio'] ?? 0),
            'activities_total'     => (string)($r['activities_total'] ?? 0),
            'activities_completed' => (string)($r['activities_completed'] ?? 0),
        ];

        $rowHeight = 0;
        foreach ($keys as $k) {
            $rowHeight = max($rowHeight, $pdf->getStringHeight($colw[$k], $vals[$k]));
        }
        $rowHeight = max($rowHeight, 7);

        // Page break + re-header.
        $breakY = $pdf->getPageHeight() - $pdf->getBreakMargin();
        if ($pdf->GetY() + $rowHeight > $breakY) {
            $pdf->AddPage('L');
            $draw_table_header();
            $pdf->SetTextColor(20, 20, 20);
            $pdf->SetFont('helvetica', '', 8);
        }

        $y = $pdf->GetY();
        $x = $left;

        foreach ($keys as $k) {
            $align = ($k === 'termname') ? 'L' : 'C';

            $pdf->MultiCell(
                $colw[$k],
                $rowHeight,
                $vals[$k],
                0,      // ✅ sin borde (sin cuadricula)
                $align,
                false,
                0,
                $x,
                $y,
                true,
                0,
                false,
                true,
                $rowHeight,
                'M'
            );
            $x += $colw[$k];
        }

        $pdf->SetXY($left, $y + $rowHeight);
    }

    $pdf->Output($filename, 'D');
    exit;
}


print_error('Formato no soportado');
