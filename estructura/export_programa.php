<?php
// local/mai/estructura/export_programa.php
//
// Exporta la vista por categoría (nivel 1..3) en Excel / CSV / PDF.
// - Usa categoría seleccionada + TODOS sus descendientes (por path) igual que ajax_programa.php
// - Soporta rango de fechas (startdate/enddate) para completions y logs igual que ajax_programa.php
// - Logo del PDF: toma el logo real de la plataforma (tema activo), no un archivo estático.
//
// @package   local_mai

require(__DIR__ . '/../../../config.php');

require_login();
require_sesskey();

global $DB, $CFG, $PAGE, $OUTPUT;

// Seguridad / contexto.
$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);

// Definir página mínima (ayuda a resolver tema/renderer correctamente).
$PAGE->set_context($systemcontext);
$PAGE->set_url(new moodle_url('/local/mai/estructura/export_programa.php'));
$PAGE->set_pagelayout('report');

// Parámetros.
$format     = required_param('format', PARAM_ALPHA); // excel | csv | pdf
$categoryid = required_param('categoryid', PARAM_INT);
$startdatestr = optional_param('startdate', '', PARAM_RAW_TRIMMED);
$enddatestr   = optional_param('enddate',   '', PARAM_RAW_TRIMMED);

$format = strtolower($format);
if (!in_array($format, ['excel', 'csv', 'pdf'], true)) {
    print_error('Formato no soportado');
}

/**
 * Devuelve los IDs de roles con arquetipo 'student'.
 *
 * @return int[]
 */
function local_mai_get_student_roleids_export(): array {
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
function local_mai_parse_date_range_export(string $startdatestr, string $enddatestr): array {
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
function local_mai_get_descendant_category_ids_export(int $categoryid): array {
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
 * Obtiene el logo de la plataforma (tema activo) para PDF.
 * Retorna:
 *  - ['type' => 'svg', 'content' => '<svg...']
 *  - ['type' => 'file', 'path' => '/tmp/logo.png']
 *  - null si no hay.
 *
 * @return array|null
 */
function local_mai_get_platform_logo_for_pdf(): ?array {
    global $CFG, $PAGE;

    $sysctx = context_system::instance();
    $fs = get_file_storage();

    // Tema efectivo (respeta el tema activo del sitio/usuario/página).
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

    // Primero intentamos logo, luego logocompact.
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
            return [
                'type'    => 'svg',
                'content' => $file->get_content()
            ];
        }

        // PNG/JPG/etc: lo guardamos en temp para que TCPDF lo pueda insertar.
        $tmpdir = make_temp_directory('local_mai');
        $safeext = $ext ? $ext : 'png';
        $tmppath = $tmpdir . '/platform_logo_' . $themename . '_' . $filearea . '.' . $safeext;

        @file_put_contents($tmppath, $file->get_content());

        if (is_readable($tmppath)) {
            return [
                'type' => 'file',
                'path' => $tmppath
            ];
        }
    }

    return null;
}

// Obtenemos la categoría (visible, igual que ajax).
$category = $DB->get_record('course_categories', ['id' => $categoryid, 'visible' => 1], '*', IGNORE_MISSING);
if (!$category) {
    print_error('invalidcategoryid', 'error');
}

// Categorías a considerar (seleccionada + descendientes por path).
$catids = local_mai_get_descendant_category_ids_export($categoryid);
list($catsql, $catparams) = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED);

// Cursos visibles en esas categorías (excluyendo sitio).
$courses = $DB->get_records_select(
    'course',
    "category $catsql AND id <> :siteid AND visible = 1",
    $catparams + ['siteid' => SITEID],
    'fullname',
    'id, fullname, shortname'
);

$studentroleids = local_mai_get_student_roleids_export();
list($rangestart, $rangeend) = local_mai_parse_date_range_export($startdatestr, $enddatestr);

$results = [];

if ($courses && $studentroleids) {
    foreach ($courses as $course) {

        list($rolesql, $roleparams) = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'rid');

        $params = [
            'contextlevel' => CONTEXT_COURSE,
            'courseid'     => $course->id
        ] + $roleparams;

        // Inscritos (estudiantes).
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

        // Activos: tiene alguna completion en rango (o sin rango si no viene).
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
        $completed = array_map('intval', $completed);

        // Accesos: logstore en rango (o sin rango si no viene).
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
        $accessed = array_map('intval', $accessed);

        // Clasificación.
        $active     = count(array_intersect($enrolled, $completed));
        $withaccess = count(array_intersect($enrolled, $accessed));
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
}

// Nombre base.
$filenamebase = 'mai_categoria_' . $categoryid . '_' . preg_replace('/[^a-zA-Z0-9_-]+/', '_', $category->name);

// Etiqueta de rango (para encabezados).
$rangelabel = '';
if (!empty($startdatestr) && !empty($enddatestr)) {
    $rangelabel = 'Del ' . $startdatestr . ' al ' . $enddatestr;
} else if (!empty($startdatestr)) {
    $rangelabel = 'Desde ' . $startdatestr;
} else if (!empty($enddatestr)) {
    $rangelabel = 'Hasta ' . $enddatestr;
} else {
    $rangelabel = 'Sin filtro';
}

// ─────────────────────────────────────────────
//  Exportación CSV
// ─────────────────────────────────────────────
if ($format === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=' . $filenamebase . '.csv');

    $out = fopen('php://output', 'w');

    // Encabezado contextual.
    fputcsv($out, ['Reporte', 'Participación por categoría']);
    fputcsv($out, ['Categoría', format_string($category->name)]);
    fputcsv($out, ['Rango', $rangelabel]);
    fputcsv($out, []); // línea en blanco

    // Encabezados tabla.
    fputcsv($out, [
        'Curso',
        'Inscritos',
        'Activos',
        'Inactivos',
        'Nunca ingresaron',
        'Retención (%)'
    ]);

    foreach ($results as $row) {
        fputcsv($out, [
            $row['fullname'],
            $row['enrolled'],
            $row['active'],
            $row['inactive'],
            $row['never'],
            round($row['retention'], 1)
        ]);
    }

    fclose($out);
    exit;
}

// ─────────────────────────────────────────────
//  Exportación Excel
// ─────────────────────────────────────────────
if ($format === 'excel') {
    require_once($CFG->libdir . '/excellib.class.php');

    $workbook = new \MoodleExcelWorkbook('-');
    $workbook->send($filenamebase . '.xls');

    $sheet = $workbook->add_worksheet('Reporte');

    $row = 0;
    $col = 0;

    $sheet->write_string($row++, 0, 'Participación por categoría');
    $sheet->write_string($row++, 0, 'Categoría: ' . format_string($category->name));
    $sheet->write_string($row++, 0, 'Rango: ' . $rangelabel);
    $row++; // blank

    // Encabezados.
    $headers = ['Curso', 'Inscritos', 'Activos', 'Inactivos', 'Nunca ingresaron', 'Retención (%)'];
    $col = 0;
    foreach ($headers as $h) {
        $sheet->write_string($row, $col++, $h);
    }
    $row++;

    // Datos.
    foreach ($results as $r) {
        $col = 0;
        $sheet->write_string($row, $col++, $r['fullname']);
        $sheet->write_number($row, $col++, $r['enrolled']);
        $sheet->write_number($row, $col++, $r['active']);
        $sheet->write_number($row, $col++, $r['inactive']);
        $sheet->write_number($row, $col++, $r['never']);
        $sheet->write_number($row, $col++, round($r['retention'], 1));
        $row++;
    }

    $workbook->close();
    exit;
}

// ─────────────────────────────────────────────
//  Exportación PDF
// ─────────────────────────────────────────────
if ($format === 'pdf') {
    global $USER;
    require_once($CFG->libdir . '/pdflib.php');

    core_php_time_limit::raise(0);
    raise_memory_limit(MEMORY_EXTRA);

    $today    = userdate(time(), '%Y%m%d');
    $filename = $filenamebase . '_' . $today . '.pdf';

    $pdf = new pdf();
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    $pdf->SetCreator('Moodle');
    $pdf->SetAuthor(fullname($USER));
    $pdf->SetTitle('Participación por categoría - ' . format_string($category->name));
    $pdf->SetMargins(15, 20, 15);
    $pdf->AddPage();

    $margins    = $pdf->getMargins();
    $leftmargin = $margins['left'];
    $usablew    = $pdf->getPageWidth() - $margins['left'] - $margins['right'];

    // ✅ Logo dinámico de la plataforma (tema activo)
    $logo = local_mai_get_platform_logo_for_pdf();
    if ($logo && method_exists($pdf, 'ImageSVG') && $logo['type'] === 'svg') {
        $pdf->ImageSVG('@' . $logo['content'], $leftmargin, 10, 26);
        $pdf->Ln(22);
    } else if ($logo && $logo['type'] === 'file') {
        $pdf->Image($logo['path'], $leftmargin, 10, 26);
        $pdf->Ln(20);
    } else {
        // Fallback moodle logo
        $pnglogo = $CFG->dirroot . '/pix/moodlelogo.png';
        if (file_exists($pnglogo)) {
            $pdf->Image($pnglogo, $leftmargin, 10, 26);
            $pdf->Ln(20);
        }
    }

    // Títulos
    $pdf->SetFont('helvetica', 'B', 14);
    $pdf->Cell(0, 10, 'Participación por categoría', 0, 1, 'C');

    $pdf->SetFont('helvetica', '', 11);
    $pdf->Cell(0, 7, 'Categoría: ' . format_string($category->name), 0, 1, 'C');
    $pdf->Cell(0, 7, 'Rango: ' . $rangelabel, 0, 1, 'C');
    $pdf->Cell(0, 7, 'Fecha de generación: ' . userdate(time(), '%d/%m/%Y %H:%M'), 0, 1, 'C');

    $pdf->Ln(6);

    // Columnas
    $columns = [
        'course'    => 'Curso',
        'enrolled'  => 'Inscritos',
        'active'    => 'Activos',
        'inactive'  => 'Inactivos',
        'never'     => 'Nunca ingresaron',
        'retention' => 'Retención (%)',
    ];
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

    // Encabezado tabla
    $pdf->SetFillColor(240, 240, 240);
    $pdf->SetFont('helvetica', 'B', 9);

    $headerHeight = 0;
    foreach ($colkeys as $key) {
        $title = $columns[$key];
        $headerHeight = max($headerHeight, $pdf->getStringHeight($colwidths[$key], $title));
    }

    $startY = $pdf->GetY();
    $x      = $leftmargin;

    foreach ($colkeys as $key) {
        $title = $columns[$key];
        $w     = $colwidths[$key];

        $pdf->MultiCell($w, $headerHeight, $title, 0, 'C', true, 0, $x, $startY, true, 0, false, true, $headerHeight, 'M');
        $x += $w;
    }

    $pdf->SetXY($leftmargin, $startY + $headerHeight + 1.5);

    // Filas
    $rows = [];
    foreach ($results as $r) {
        $rows[] = [
            'course'    => (string)$r['fullname'],
            'enrolled'  => (string)$r['enrolled'],
            'active'    => (string)$r['active'],
            'inactive'  => (string)$r['inactive'],
            'never'     => (string)$r['never'],
            'retention' => (string)round($r['retention'], 1),
        ];
    }

    $pdf->SetFont('helvetica', '', 9);
    $pdf->SetFillColor(255, 255, 255);

    $centerkeys = ['enrolled', 'active', 'inactive', 'never', 'retention'];

    foreach ($rows as $row) {

        $rowHeight = 0;
        foreach ($colkeys as $key) {
            $val = isset($row[$key]) ? (string)$row[$key] : '';
            $rowHeight = max($rowHeight, $pdf->getStringHeight($colwidths[$key], $val));
        }

        $pageHeight = $pdf->getPageHeight();
        $breakY     = $pageHeight - $pdf->getBreakMargin();

        if ($pdf->GetY() + $rowHeight > $breakY) {
            $pdf->AddPage();
            $pdf->SetFont('helvetica', '', 9);
        }

        $y = $pdf->GetY();
        $x = $leftmargin;

        foreach ($colkeys as $key) {
            $val = isset($row[$key]) ? (string)$row[$key] : '';
            $w   = $colwidths[$key];
            $align = in_array($key, $centerkeys, true) ? 'C' : 'L';

            $pdf->MultiCell($w, $rowHeight, $val, 0, $align, false, 0, $x, $y, true, 0, false, true, $rowHeight, 'M');
            $x += $w;
        }

        $pdf->SetXY($leftmargin, $y + $rowHeight + 0.5);
    }

    $pdf->Output($filename, 'D');
    exit;
}

// Should never reach.
print_error('Formato no soportado');
