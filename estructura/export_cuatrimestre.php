<?php
// local/mai/estructura/export_cuatrimestre.php
//
// Exportación de datos de participación por categoría (csv, excel, pdf).
// - Se toman cursos de la categoría seleccionada + descendientes (por path).
// - Soporta teacherid, groupid, startdate, enddate.
// - PDF usa logo dinámico de la plataforma (tema activo).
//

require(__DIR__ . '/../../../config.php');

require_login();

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);
require_sesskey();

global $DB, $CFG, $USER, $PAGE;

// Contexto de página (para resolver tema/logo).
$PAGE->set_context($systemcontext);
$PAGE->set_url(new moodle_url('/local/mai/estructura/export_cuatrimestre.php'));
$PAGE->set_pagelayout('report');

require_once($CFG->libdir . '/pdflib.php');
require_once($CFG->libdir . '/excellib.class.php');

// ─────────────────────────────────────────────
// Parámetros
// ─────────────────────────────────────────────
// Nota: se mantiene el nombre termcategoryid por compatibilidad, pero ahora puede ser cualquier nivel (1..4).
$termcategoryid = required_param('termcategoryid', PARAM_INT);
$teacherid      = optional_param('teacherid', 0, PARAM_INT);
$groupid        = optional_param('groupid', 0, PARAM_INT);
$startdatestr   = optional_param('startdate', '', PARAM_RAW_TRIMMED);
$enddatestr     = optional_param('enddate',   '', PARAM_RAW_TRIMMED);
$format         = required_param('format', PARAM_ALPHA); // csv | excel | pdf

$format = core_text::strtolower($format);
if (!in_array($format, ['csv', 'excel', 'pdf'], true)) {
    print_error('Formato no soportado');
}

// ─────────────────────────────────────────────
// Helpers
// ─────────────────────────────────────────────

function local_mai_get_student_roleids_export(): array {
    global $DB;

    $roles = $DB->get_records('role', ['archetype' => 'student'], '', 'id');
    if ($roles) {
        return array_map('intval', array_keys($roles));
    }

    $record = $DB->get_record('role', ['shortname' => 'student'], 'id', IGNORE_MISSING);
    return $record ? [(int)$record->id] : [];
}

function local_mai_parse_date_range_export(string $startdatestr, string $enddatestr): array {
    $rangestart = 0;
    $rangeend   = 0;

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

    return [(int)$rangestart, (int)$rangeend];
}

function local_mai_get_descendant_category_ids_export(int $categoryid): array {
    global $DB;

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

function local_mai_get_courses_in_category_tree_export(int $categoryid): array {
    global $DB;

    $catids = local_mai_get_descendant_category_ids_export($categoryid);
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

function local_mai_term_course_has_teacher_export(int $courseid, int $teacherid): bool {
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
    $params = ['ctxid' => $context->id, 'userid' => $teacherid] + $roleparams;

    $sql = "SELECT 1
              FROM {role_assignments} ra
             WHERE ra.contextid = :ctxid
               AND ra.userid = :userid
               AND ra.roleid $rolesql";

    return $DB->record_exists_sql($sql, $params);
}

function local_mai_term_get_course_stats_export(
    int $courseid,
    array $studentroleids,
    int $groupid,
    int $rangestart,
    int $rangeend
): array {
    global $DB;

    if (empty($studentroleids)) {
        return ['enrolled' => 0, 'active' => 0, 'inactive' => 0, 'never' => 0, 'retention' => 0.0];
    }

    list($rolesql, $roleparams) = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'rid');
    $params = ['contextlevel' => CONTEXT_COURSE, 'courseid' => $courseid] + $roleparams;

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

    // Grupo (si aplica)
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

    $total = count($enrolled);
    if (!$total) {
        return ['enrolled' => 0, 'active' => 0, 'inactive' => 0, 'never' => 0, 'retention' => 0.0];
    }

    list($usersql, $userparams) = $DB->get_in_or_equal($enrolled, SQL_PARAMS_NAMED, 'uid');

    // Completions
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
    $completed = array_map('intval', $completed);

    // Logstore accesos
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
    $accessed = array_map('intval', $accessed);

    $active     = count(array_intersect($enrolled, $completed));
    $withaccess = count(array_intersect($enrolled, $accessed));
    $inactive   = max($withaccess - $active, 0);
    $never      = max($total - $withaccess, 0);

    $retention = $total > 0 ? (float)($active * 100.0 / $total) : 0.0;

    return [
        'enrolled'  => $total,
        'active'    => $active,
        'inactive'  => $inactive,
        'never'     => $never,
        'retention' => $retention,
    ];
}

/**
 * Logo dinámico de la plataforma (tema activo): logo/logocompact
 * @return array|null ['type'=>'svg','content'=>string] o ['type'=>'file','path'=>string]
 */
function local_mai_get_platform_logo_for_pdf(): ?array {
    global $CFG, $PAGE;

    $sysctx = context_system::instance();
    $fs = get_file_storage();

    $themename = (!empty($PAGE->theme) && !empty($PAGE->theme->name)) ? $PAGE->theme->name : (!empty($CFG->theme) ? $CFG->theme : null);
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

// ─────────────────────────────────────────────
// Datos base
// ─────────────────────────────────────────────
$termcategory = $DB->get_record('course_categories', ['id' => $termcategoryid, 'visible' => 1], '*', MUST_EXIST);

// Info opcional
$teacher = $teacherid ? $DB->get_record('user', ['id' => $teacherid], '*', IGNORE_MISSING) : null;
$group   = $groupid ? $DB->get_record('groups', ['id' => $groupid], '*', IGNORE_MISSING) : null;

$studentroleids = local_mai_get_student_roleids_export();
list($rangestart, $rangeend) = local_mai_parse_date_range_export($startdatestr, $enddatestr);

// ✅ Cursos del árbol de la categoría seleccionada (nivel 1..4)
$courses = local_mai_get_courses_in_category_tree_export($termcategoryid);

$results = [];
$totalenrolled = 0;
$totalactive   = 0;
$totalinactive = 0;
$totalnever    = 0;

$idx = 0;
foreach ($courses as $c) {
    if (!local_mai_term_course_has_teacher_export($c->id, $teacherid)) {
        continue;
    }

    $stats = local_mai_term_get_course_stats_export($c->id, $studentroleids, $groupid, $rangestart, $rangeend);

    $totalenrolled += $stats['enrolled'];
    $totalactive   += $stats['active'];
    $totalinactive += $stats['inactive'];
    $totalnever    += $stats['never'];

    $results[] = [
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

$today = userdate(time(), '%Y%m%d');

$filenamebase = 'mai_categoria_' . $termcategoryid . '_' . preg_replace('/[^a-zA-Z0-9_-]+/', '_', $termcategory->name);

$rangelabel = 'Sin filtro';
if ($startdatestr !== '' && $enddatestr !== '') {
    $rangelabel = 'Del ' . $startdatestr . ' al ' . $enddatestr;
} else if ($startdatestr !== '') {
    $rangelabel = 'Desde ' . $startdatestr;
} else if ($enddatestr !== '') {
    $rangelabel = 'Hasta ' . $enddatestr;
}

$doclabel = $teacher ? fullname($teacher) : 'Sin filtro';
$grplabel = $group ? format_string($group->name) : 'Sin filtro';

$columns = [
    'course'    => 'Curso',
    'enrolled'  => 'Inscritos',
    'active'    => 'Activos',
    'inactive'  => 'Inactivos',
    'never'     => 'Nunca ingresaron',
    'retention' => 'Retención (%)',
];

core_php_time_limit::raise(0);
raise_memory_limit(MEMORY_EXTRA);

// ─────────────────────────────────────────────
// CSV
// ─────────────────────────────────────────────
if ($format === 'csv') {
    $filename = clean_filename($filenamebase . '_' . $today . '.csv');

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, ['Reporte', 'Participación por categoría']);
    fputcsv($out, ['Categoría', format_string($termcategory->name)]);
    fputcsv($out, ['Rango', $rangelabel]);
    fputcsv($out, ['Docente', $doclabel]);
    fputcsv($out, ['Grupo', $grplabel]);
    fputcsv($out, ['Cursos', count($results)]);
    fputcsv($out, ['Inscritos', $totalenrolled]);
    fputcsv($out, ['Activos', $totalactive]);
    fputcsv($out, ['Inactivos', $totalinactive]);
    fputcsv($out, ['Nunca ingresaron', $totalnever]);
    fputcsv($out, []);
    fputcsv($out, array_values($columns));

    foreach ($results as $r) {
        fputcsv($out, [
            $r['fullname'],
            $r['enrolled'],
            $r['active'],
            $r['inactive'],
            $r['never'],
            round($r['retention'], 1),
        ]);
    }

    fclose($out);
    exit;
}

// ─────────────────────────────────────────────
// EXCEL (XLS)
// ─────────────────────────────────────────────
if ($format === 'excel') {
    $filename = clean_filename($filenamebase . '_' . $today . '.xls');

    $workbook = new MoodleExcelWorkbook('-');
    $workbook->send($filename);

    $sheet = $workbook->add_worksheet('Categoria');

    $row = 0;

    $sheet->write_string($row++, 0, 'Participación por categoría');
    $sheet->write_string($row++, 0, 'Categoría: ' . format_string($termcategory->name));
    $sheet->write_string($row++, 0, 'Rango: ' . $rangelabel);
    $sheet->write_string($row++, 0, 'Docente: ' . $doclabel);
    $sheet->write_string($row++, 0, 'Grupo: ' . $grplabel);
    $row++;

    $sheet->write_string($row, 0, 'Cursos');            $sheet->write_number($row++, 1, count($results));
    $sheet->write_string($row, 0, 'Inscritos');         $sheet->write_number($row++, 1, $totalenrolled);
    $sheet->write_string($row, 0, 'Activos');           $sheet->write_number($row++, 1, $totalactive);
    $sheet->write_string($row, 0, 'Inactivos');         $sheet->write_number($row++, 1, $totalinactive);
    $sheet->write_string($row, 0, 'Nunca ingresaron');  $sheet->write_number($row++, 1, $totalnever);
    $row += 2;

    $col = 0;
    foreach ($columns as $header) {
        $sheet->write_string($row, $col++, $header);
    }
    $row++;

    foreach ($results as $r) {
        $col = 0;
        $sheet->write_string($row, $col++, (string)$r['fullname']);
        $sheet->write_number($row, $col++, (int)$r['enrolled']);
        $sheet->write_number($row, $col++, (int)$r['active']);
        $sheet->write_number($row, $col++, (int)$r['inactive']);
        $sheet->write_number($row, $col++, (int)$r['never']);
        $sheet->write_number($row, $col++, (float)round($r['retention'], 1));
        $row++;
    }

    $workbook->close();
    exit;
}

// ─────────────────────────────────────────────
// PDF
// ─────────────────────────────────────────────
if ($format === 'pdf') {
    $filename = $filenamebase . '_' . $today . '.pdf';

    $pdf = new pdf();
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    $pdf->SetCreator('Moodle');
    $pdf->SetAuthor(fullname($USER));
    $pdf->SetTitle('Participación por categoría - ' . format_string($termcategory->name));
    $pdf->SetMargins(15, 20, 15);
    $pdf->AddPage();

    $margins    = $pdf->getMargins();
    $leftmargin = $margins['left'];
    $usablew    = $pdf->getPageWidth() - $margins['left'] - $margins['right'];

    // ✅ Logo dinámico plataforma
    $logo = local_mai_get_platform_logo_for_pdf();
    if ($logo && $logo['type'] === 'svg' && method_exists($pdf, 'ImageSVG')) {
        $pdf->ImageSVG('@' . $logo['content'], $leftmargin, 10, 26);
        $pdf->Ln(22);
    } else if ($logo && $logo['type'] === 'file') {
        $pdf->Image($logo['path'], $leftmargin, 10, 26);
        $pdf->Ln(20);
    } else {
        $pnglogo = $CFG->dirroot . '/pix/moodlelogo.png';
        if (file_exists($pnglogo)) {
            $pdf->Image($pnglogo, $leftmargin, 10, 26);
            $pdf->Ln(20);
        }
    }

    $pdf->SetFont('helvetica', 'B', 14);
    $pdf->Cell(0, 10, 'Participación por categoría', 0, 1, 'C');

    $pdf->SetFont('helvetica', '', 11);
    $pdf->Cell(0, 7, 'Categoría: ' . format_string($termcategory->name), 0, 1, 'C');
    $pdf->Cell(0, 7, 'Rango: ' . $rangelabel, 0, 1, 'C');
    $pdf->Cell(0, 7, 'Docente: ' . $doclabel, 0, 1, 'C');
    $pdf->Cell(0, 7, 'Grupo: ' . $grplabel, 0, 1, 'C');
    $pdf->Cell(0, 7, 'Fecha de generación: ' . userdate(time(), '%d/%m/%Y %H:%M'), 0, 1, 'C');

    $pdf->Ln(6);

    $colkeys = array_keys($columns);

    $weights = [
        'course'    => 3.5,
        'enrolled'  => 1.1,
        'active'    => 1.1,
        'inactive'  => 1.1,
        'never'     => 1.5,
        'retention' => 1.1,
    ];

    $sumweights = 0;
    foreach ($colkeys as $key) {
        $sumweights += $weights[$key] ?? 1;
    }

    $colwidths = [];
    foreach ($colkeys as $key) {
        $w = $weights[$key] ?? 1;
        $colwidths[$key] = $usablew * ($w / max($sumweights, 1));
    }

    $pdf->SetFillColor(240, 240, 240);
    $pdf->SetFont('helvetica', 'B', 9);

    $headerHeight = 0;
    foreach ($colkeys as $key) {
        $headerHeight = max($headerHeight, $pdf->getStringHeight($colwidths[$key], $columns[$key]));
    }

    $startY = $pdf->GetY();
    $x      = $leftmargin;

    foreach ($colkeys as $key) {
        $pdf->MultiCell(
            $colwidths[$key],
            $headerHeight,
            $columns[$key],
            0,
            'C',
            true,
            0,
            $x,
            $startY,
            true,
            0,
            false,
            true,
            $headerHeight,
            'M'
        );
        $x += $colwidths[$key];
    }

    $pdf->SetXY($leftmargin, $startY + $headerHeight + 1.5);

    $pdf->SetFont('helvetica', '', 9);
    $centerkeys = ['enrolled', 'active', 'inactive', 'never', 'retention'];

    foreach ($results as $r) {
        $rowdata = [
            'course'    => (string)$r['fullname'],
            'enrolled'  => (string)$r['enrolled'],
            'active'    => (string)$r['active'],
            'inactive'  => (string)$r['inactive'],
            'never'     => (string)$r['never'],
            'retention' => (string)round($r['retention'], 1),
        ];

        $rowHeight = 0;
        foreach ($colkeys as $key) {
            $rowHeight = max($rowHeight, $pdf->getStringHeight($colwidths[$key], $rowdata[$key] ?? ''));
        }

        $breakY = $pdf->getPageHeight() - $pdf->getBreakMargin();
        if ($pdf->GetY() + $rowHeight > $breakY) {
            $pdf->AddPage();
            $pdf->SetFont('helvetica', '', 9);
        }

        $y = $pdf->GetY();
        $x = $leftmargin;

        foreach ($colkeys as $key) {
            $val = $rowdata[$key] ?? '';
            $align = in_array($key, $centerkeys, true) ? 'C' : 'L';

            $pdf->MultiCell(
                $colwidths[$key],
                $rowHeight,
                $val,
                0,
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

            $x += $colwidths[$key];
        }

        $pdf->SetXY($leftmargin, $y + $rowHeight + 0.5);
    }

    $pdf->Output($filename, 'D');
    exit;
}
