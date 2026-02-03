<?php
// local/mai/participacion/export.php

require(__DIR__ . '/../../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/pdflib.php');
require_once($CFG->libdir . '/excellib.class.php');

require_login();

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);

$format    = required_param('format', PARAM_ALPHA); // xlsx | pdf | csv
$courseid  = required_param('courseid', PARAM_INT);

$categoryid  = optional_param('categoryid', 0, PARAM_INT);
$cohortid    = optional_param('cohortid', 0, PARAM_INT);
$groupid     = optional_param('groupid', 0, PARAM_INT);

$usertype    = optional_param('usertype', 'students', PARAM_ALPHA); // students|teachers
$teachermode = optional_param('teachermode', 'all', PARAM_ALPHA);  // all|editing|nonediting

$startdate = optional_param('startdate', '', PARAM_RAW_TRIMMED);
$enddate   = optional_param('enddate', '', PARAM_RAW_TRIMMED);

// Segmento (solo estudiantes). teachers ignora segment.
$segment = optional_param('segment', '', PARAM_ALPHA);
if ($segment === '') {
    $segment = optional_param('segmentfilter', 'all', PARAM_ALPHA);
}
$allowedsegments = ['all', 'activos', 'inactivos', 'nunca'];
if (!in_array($segment, $allowedsegments, true)) {
    $segment = 'all';
}

$col_email      = optional_param('col_email', 1, PARAM_BOOL);
$col_cohort     = optional_param('col_cohort', 1, PARAM_BOOL);
$col_group      = optional_param('col_group', 1, PARAM_BOOL);
$col_lastaccess = optional_param('col_lastaccess', 1, PARAM_BOOL);
$col_enroltime  = optional_param('col_enroltime', 1, PARAM_BOOL);

$col_minutes    = optional_param('col_minutes', 1, PARAM_BOOL);
$col_clicks     = optional_param('col_clicks', 1, PARAM_BOOL);

require_sesskey();

$PAGE->set_context($systemcontext);
$PAGE->set_url(new moodle_url('/local/mai/participacion/export.php'));

/**
 * Logo plataforma para TCPDF.
 */
function local_mai_export_get_platform_logo(): ?array {
    global $CFG;

    $sysctx = context_system::instance();
    $fs = get_file_storage();

    $themename = $CFG->theme ?? '';
    if (!empty($themename)) {
        $component = 'theme_' . $themename;
        $fileareas = ['logo', 'logocompact'];

        foreach ($fileareas as $fa) {
            $files = $fs->get_area_files($sysctx->id, $component, $fa, 0, 'itemid, filepath, filename', false);
            if (empty($files)) { continue; }

            foreach ($files as $f) {
                $filename = $f->get_filename();
                if ($filename === '.' || $filename === '..') { continue; }

                $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) ?: 'png';
                $tmpdir = $CFG->tempdir . '/local_mai';
                if (!is_dir($tmpdir)) { @mkdir($tmpdir, 0775, true); }
                $tmppath = $tmpdir . '/platform_logo_' . $f->get_contenthash() . '.' . $ext;

                if (!file_exists($tmppath)) {
                    file_put_contents($tmppath, $f->get_content());
                }

                return ['path'=>$tmppath,'ext'=>$ext,'issvg'=>($ext==='svg')];
            }
        }
    }

    $logopath = $CFG->dirroot . '/local/mai/img/logo.svg';
    if (file_exists($logopath)) {
        return ['path'=>$logopath,'ext'=>'svg','issvg'=>true];
    }

    $pnglogo = $CFG->dirroot . '/pix/moodlelogo.png';
    if (file_exists($pnglogo)) {
        return ['path'=>$pnglogo,'ext'=>'png','issvg'=>false];
    }

    return null;
}

// =====================
// Datos
// =====================
$filters = [
    'categoryid'   => $categoryid,
    'cohortid'     => $cohortid,
    'groupid'      => $groupid,
    'usertype'     => $usertype,
    'teachermode'  => $teachermode,
    'startdate'    => $startdate,
    'enddate'      => $enddate,
];

$data = local_mai_get_participation_data($courseid, $filters);

$course = $data['course'];
$today  = userdate(time(), '%Y%m%d');

$formatdate = function($timestamp) {
    if (empty($timestamp)) { return '-'; }
    return userdate((int)$timestamp, '%d/%m/%Y');
};

$filenamebase = 'mai_participacion_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $course->shortname);

// =====================
// Resumen
// =====================
$summarytitle = 'Resumen de participación';

$rangehuman = 'Sin filtro de fechas';
if ($startdate || $enddate) {
    $startts = $startdate ? strtotime($startdate . ' 00:00:00') : 0;
    $endts   = $enddate   ? strtotime($enddate   . ' 23:59:59') : 0;
    if ($startts && $endts) {
        $rangehuman = 'Del ' . userdate($startts, '%d/%m/%Y') . ' al ' . userdate($endts, '%d/%m/%Y');
    } else if ($startts) {
        $rangehuman = 'Desde ' . userdate($startts, '%d/%m/%Y');
    } else if ($endts) {
        $rangehuman = 'Hasta ' . userdate($endts, '%d/%m/%Y');
    }
}

$summarylines = [];
$summarylines[] = 'Tipo de usuario: ' . (($data['usertype'] ?? 'students') === 'teachers' ? 'Profesores' : 'Estudiantes');

if (($data['usertype'] ?? 'students') === 'teachers') {
    $labelmode = [
        'all' => 'Todos',
        'editing' => 'Con edición',
        'nonediting' => 'Sin edición',
    ];
    $summarylines[] = 'Filtro profesor: ' . ($labelmode[$teachermode] ?? 'Todos');
    if (!empty($data['messages_source'])) {
        $summarylines[] = 'Mensajes contabilizados desde: ' . ($data['messages_source'] === 'internal' ? 'Mensajería interna' : 'Foros (fallback)');
    }
} else {
    $segmentlabels = [
        'all'       => 'Todos los estudiantes',
        'activos'   => 'Solo activos',
        'inactivos' => 'Solo inactivos',
        'nunca'     => 'Solo nunca ingresaron',
    ];
    $summarylines[] = 'Segmento exportado: ' . ($segmentlabels[$segment] ?? 'Todos los estudiantes');
}

$summarylines[] = 'Rango de fechas aplicado: ' . $rangehuman;

$counts = $data['counts'] ?? ['active'=>0,'inactive'=>0,'never'=>0];
$total  = $data['total'] ?? 0;
$summarylines[] = 'Total en reporte: ' . (int)$total;
$summarylines[] = 'Activos: ' . (int)($counts['active'] ?? 0);
$summarylines[] = 'Inactivos: ' . (int)($counts['inactive'] ?? 0);
$summarylines[] = 'Nunca ingresaron: ' . (int)($counts['never'] ?? 0);

// =====================
// Columnas y filas
// =====================
$columns = [];
$rows = [];

if (($data['usertype'] ?? 'students') === 'teachers') {

    $columns['fullname'] = 'Nombre completo';
    if ($col_email) $columns['email'] = 'Correo';
    if ($col_group) $columns['group'] = 'Grupo';
    if ($col_lastaccess) $columns['lastaccess'] = "Último\nacceso";
    if ($col_enroltime)  $columns['enroltime']  = "Fecha de\nmatrícula";

    $columns['ungraded']          = "Actividades\npendientes\n(su grupo)";
    $columns['messages_received'] = "Mensajes\nrecibidos\n(interno)";
    $columns['messages_sent']     = "Mensajes\nenviados\n(interno)";

    foreach (($data['profesores'] ?? []) as $t) {
        $r = [
            'fullname' => $t->fullname ?? '',
        ];
        if ($col_email)      { $r['email'] = $t->email ?? ''; }
        if ($col_group)      { $r['group'] = $t->group ?? ''; }
        if ($col_lastaccess) { $r['lastaccess'] = $formatdate($t->lastaccess ?? 0); }
        if ($col_enroltime)  { $r['enroltime']  = $formatdate($t->enroltime ?? 0); }

        $r['ungraded']          = (string)($t->ungraded ?? 0);
        $r['messages_received'] = (string)($t->messages_received ?? 0);
        $r['messages_sent']     = (string)($t->messages_sent ?? 0);

        $rows[] = $r;
    }

} else {

    // Segmento: solo si exportas ALL (porque en un archivo combinado es necesario).
    $includeSegment = ($segment === 'all');

    // Orden solicitado:
    // Activos/Inactivos: Nombre, Correo, Grupo, Cohorte, Matrícula, Completadas, Avance, Último acceso, Minutos, Clics
    // Nunca: Nombre, Correo, Grupo, Cohorte, Matrícula
    if ($includeSegment) {
        $columns['segment'] = 'Segmento';
    }

    $columns['fullname'] = 'Nombre completo';
    if ($col_email)  { $columns['email'] = 'Correo'; }
    if ($col_group)  { $columns['group'] = 'Grupo(s)'; }
    if ($col_cohort) { $columns['cohort'] = 'Cohorte'; }
    if ($col_enroltime) { $columns['enroltime'] = "Fecha de\nmatrícula"; }

    $isNeverOnly = ($segment === 'nunca');

    if (!$isNeverOnly) {
        $columns['completed'] = "Actividades\ncompletadas";
        $columns['progress']  = "Avance\n(%)";
        if ($col_lastaccess) { $columns['lastaccess'] = "Último\nacceso"; }
        if ($col_minutes)    { $columns['minutes']    = "Minutos\n(aprox.)"; }
        if ($col_clicks)     { $columns['clicks']     = "Clics\n(registro)"; }
    }

    $addrow = function(string $segmentlabel, stdClass $item) use (
        &$rows, $includeSegment, $col_email, $col_cohort, $col_group, $col_lastaccess, $col_enroltime,
        $col_minutes, $col_clicks, $formatdate, $isNeverOnly
    ) {
        $r = [];

        if ($includeSegment) {
            $r['segment'] = $segmentlabel;
        }

        $r['fullname'] = $item->fullname ?? '';

        if ($col_email)      { $r['email'] = $item->email ?? ''; }
        if ($col_group)      { $r['group'] = $item->group ?? ''; }
        if ($col_cohort)     { $r['cohort'] = $item->cohort ?? ''; }
        if ($col_enroltime)  { $r['enroltime'] = $formatdate($item->enroltime ?? 0); }

        if (!$isNeverOnly) {
            $r['completed'] = (string)($item->completedactivities ?? 0);
            $r['progress']  = (string)($item->progress ?? 0);

            if ($col_lastaccess) { $r['lastaccess'] = $formatdate($item->lastaccess ?? 0); }
            if ($col_minutes)    { $r['minutes']    = (string)($item->minutes ?? 0); }
            if ($col_clicks)     { $r['clicks']     = (string)($item->clicks  ?? 0); }
        }

        $rows[] = $r;
    };

    if ($segment === 'all' || $segment === 'activos') {
        foreach (($data['activos'] ?? []) as $a) { $addrow('Activo', $a); }
    }
    if ($segment === 'all' || $segment === 'inactivos') {
        foreach (($data['inactivos'] ?? []) as $i) { $addrow('Inactivo', $i); }
    }
    if ($segment === 'all' || $segment === 'nunca') {
        // Si exportas all, aquí no es "never only", pero igual se incluyen en el archivo combinado
        // con las columnas extendidas (llenarán 0 / - donde aplique).
        $tmpNeverOnly = ($segment === 'nunca'); // true solo cuando exportas únicamente "nunca"
        foreach (($data['nuncaingresaron'] ?? []) as $n) {
            $addrow('Nunca ingresó', $n);
        }
    }
}

// =====================
// XLSX
// =====================
if ($format === 'xlsx') {
    $filename = $filenamebase . '_' . $today;

    $workbook  = new MoodleExcelWorkbook($filename);
    $workbook->send($filename . '.xlsx');
    $worksheet = $workbook->add_worksheet('Participación');

    $row = 0;
    $worksheet->write_string($row++, 1, $summarytitle);
    foreach ($summarylines as $line) {
        $worksheet->write_string($row++, 1, $line);
    }
    $row++;

    $colkeys = array_keys($columns);
    $col = 0;
    foreach ($colkeys as $key) {
        $worksheet->write_string($row, $col++, $columns[$key]);
    }
    $row++;

    foreach ($rows as $r) {
        $col = 0;
        foreach ($colkeys as $key) {
            $value = isset($r[$key]) ? (string)$r[$key] : '';
            $worksheet->write_string($row, $col++, $value);
        }
        $row++;
    }

    $workbook->close();
    die;
}

// =====================
// CSV
// =====================
if ($format === 'csv') {
    $filename = $filenamebase . '_' . $today . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

    fputcsv($output, ['', $summarytitle]);
    foreach ($summarylines as $line) { fputcsv($output, ['', $line]); }
    fputcsv($output, []);

    $colkeys = array_keys($columns);
    $header  = [];
    foreach ($colkeys as $key) { $header[] = str_replace("\n", ' ', $columns[$key]); }
    fputcsv($output, $header);

    foreach ($rows as $r) {
        $line = [];
        foreach ($colkeys as $key) {
            $line[] = $r[$key] ?? '';
        }
        fputcsv($output, $line);
    }

    fclose($output);
    die;
}

// =====================
// PDF
// =====================
if ($format === 'pdf') {

    core_php_time_limit::raise(0);
    raise_memory_limit(MEMORY_EXTRA);

    $filename = $filenamebase . '_' . $today . '.pdf';

    $pdf = new pdf();
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);

    $pdf->SetCreator('Moodle');
    $pdf->SetAuthor(fullname($USER));
    $pdf->SetTitle('Reporte de participación - ' . format_string($course->fullname));
    $pdf->SetMargins(15, 20, 15);
    $pdf->AddPage();

    if (method_exists($pdf, 'setCellPaddings')) {
        $pdf->setCellPaddings(1.0, 1.2, 1.0, 1.2);
    }
    if (method_exists($pdf, 'setCellHeightRatio')) {
        $pdf->setCellHeightRatio(1.18);
    }

    $margins    = $pdf->getMargins();
    $leftmargin = $margins['left'];
    $usablew    = $pdf->getPageWidth() - $margins['left'] - $margins['right'];

    $logo = local_mai_export_get_platform_logo();
    if ($logo) {
        if (!empty($logo['issvg']) && method_exists($pdf, 'ImageSVG')) {
            $pdf->ImageSVG('@' . file_get_contents($logo['path']), $leftmargin, 10, 26);
            $pdf->Ln(22);
        } else {
            $pdf->Image($logo['path'], $leftmargin, 10, 26);
            $pdf->Ln(20);
        }
    }

    $pdf->SetFont('helvetica', 'B', 14);
    $pdf->Cell(0, 10, 'Reporte de participación', 0, 1, 'C');

    $pdf->SetFont('helvetica', '', 11);
    $pdf->Cell(0, 7, 'Curso: ' . format_string($course->fullname), 0, 1, 'C');
    $pdf->Cell(0, 7, 'Fecha de generación: ' . userdate(time(), '%d/%m/%Y %H:%M'), 0, 1, 'C');
    $pdf->Ln(6);

    $pdf->SetFont('helvetica', 'B', 11);
    $pdf->Cell(0, 7, $summarytitle, 0, 1, 'L');

    $pdf->SetFont('helvetica', '', 10);
    foreach ($summarylines as $line) {
        $pdf->Cell(0, 6, $line, 0, 1, 'L');
    }
    $pdf->Ln(4);

    $colkeys = array_keys($columns);

    $ncols = count($colkeys);
    $headerFont = ($ncols >= 10) ? 7 : 8;
    $rowFont    = ($ncols >= 10) ? 8 : 9;

    $weights = [
        'segment'          => 1.7,
        'fullname'         => 3.6,
        'email'            => 3.0,
        'group'            => 2.3,
        'cohort'           => 2.1,
        'enroltime'        => 2.4,
        'completed'        => 2.2,
        'progress'         => 1.5,
        'lastaccess'       => 2.4,
        'minutes'          => 2.1,
        'clicks'           => 1.6,
        'ungraded'         => 2.6,
        'messages_received'=> 2.4,
        'messages_sent'    => 2.4,
    ];

    $sumweights = 0;
    foreach ($colkeys as $key) {
        $sumweights += ($weights[$key] ?? 1);
    }

    $colwidths = [];
    foreach ($colkeys as $key) {
        $w = $weights[$key] ?? 1;
        $colwidths[$key] = $usablew * ($w / max($sumweights, 1));
    }

    $centerkeys = [
        'segment','cohort','enroltime','lastaccess',
        'completed','progress','minutes','clicks','ungraded','messages_received','messages_sent'
    ];

    $print_table_header = function() use ($pdf, $colkeys, $columns, $colwidths, $leftmargin, $headerFont) {

        $pdf->SetFillColor(240, 240, 240);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('helvetica', 'B', $headerFont);

        $headerHeight = 0;
        foreach ($colkeys as $key) {
            $txt = (string)$columns[$key];
            $headerHeight = max($headerHeight, $pdf->getStringHeight($colwidths[$key], $txt));
        }
        $headerHeight += 1.0;

        $startY = $pdf->GetY();
        $x = $leftmargin;

        foreach ($colkeys as $key) {
            $txt = (string)$columns[$key];
            $pdf->MultiCell(
                $colwidths[$key],
                $headerHeight,
                $txt,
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

        $pdf->SetXY($leftmargin, $startY + $headerHeight + 1.6);
    };

    $print_table_header();

    $pdf->SetFont('helvetica', '', $rowFont);
    $pdf->SetTextColor(0, 0, 0);

    $rowIndex = 0;

    foreach ($rows as $r) {
        $rowHeight = 0;
        foreach ($colkeys as $key) {
            $val = (string)($r[$key] ?? '');
            $rowHeight = max($rowHeight, $pdf->getStringHeight($colwidths[$key], $val));
        }
        $rowHeight += 0.6;

        $breakY = $pdf->getPageHeight() - $pdf->getBreakMargin();
        if ($pdf->GetY() + $rowHeight > $breakY) {
            $pdf->AddPage();
            $print_table_header();
            $pdf->SetFont('helvetica', '', $rowFont);
        }

        $fill = ($rowIndex % 2 === 1);
        $pdf->SetFillColor($fill ? 250 : 255, $fill ? 250 : 255, $fill ? 250 : 255);

        $y = $pdf->GetY();
        $x = $leftmargin;

        foreach ($colkeys as $key) {
            $val = (string)($r[$key] ?? '');
            $align = in_array($key, $centerkeys, true) ? 'C' : 'L';

            $pdf->MultiCell(
                $colwidths[$key],
                $rowHeight,
                $val,
                0,
                $align,
                $fill,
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

        $pdf->SetDrawColor(230, 230, 230);
        $pdf->Line($leftmargin, $y + $rowHeight, $leftmargin + $usablew, $y + $rowHeight);

        $pdf->SetXY($leftmargin, $y + $rowHeight + 0.8);

        $rowIndex++;
    }

    $pdf->Output($filename, 'D');
    die;
}

print_error('Formato de exportación no soportado');
