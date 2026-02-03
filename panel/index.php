<?php
// local/mai/panel/index.php
/**
 * Panel de control MAI
 *
 * @package local_mai
 */

require(__DIR__ . '/../../../config.php');
require_login();

global $PAGE, $OUTPUT, $SITE;

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);

$pagetitle = 'Reportes en Gráficas';

$PAGE->set_url(new moodle_url('/local/mai/panel/index.php'));
$PAGE->set_context($systemcontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title($pagetitle);

// jQuery (sin AMD)
$PAGE->requires->jquery();

// ApexCharts
$PAGE->requires->js(new moodle_url('https://cdn.jsdelivr.net/npm/apexcharts'), true);

// DataTables core + CSS
$PAGE->requires->css(new moodle_url('https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css'));

// Buttons + Responsive CSS
$PAGE->requires->css(new moodle_url('https://cdn.datatables.net/buttons/2.4.2/css/buttons.dataTables.min.css'));
$PAGE->requires->css(new moodle_url('https://cdn.datatables.net/responsive/2.5.0/css/responsive.dataTables.min.css'));

// DataTables core JS
$PAGE->requires->js(new moodle_url('https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js'), true);

// Responsive JS (después de DataTables)
$PAGE->requires->js(new moodle_url('https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js'), true);

// Buttons core (después de DataTables)
$PAGE->requires->js(new moodle_url('https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js'), true);

// IMPORTANTE: JSZip DEBE IR ANTES de buttons.html5
$PAGE->requires->js(new moodle_url('https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js'), true);

// IMPORTANTE: pdfmake + vfs_fonts para habilitar pdfHtml5
$PAGE->requires->js(new moodle_url('https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/pdfmake.min.js'), true);
$PAGE->requires->js(new moodle_url('https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.2.7/vfs_fonts.js'), true);

// Buttons html5 (Excel/CSV/PDF)
$PAGE->requires->js(new moodle_url('https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js'), true);

// (opcional) imprimir
$PAGE->requires->js(new moodle_url('https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js'), true);

// JS del panel (sin AMD)
$PAGE->requires->js(new moodle_url('/local/mai/js/panel_graficos.js'), true);

echo $OUTPUT->header();

// (Opcional pero recomendado) asegurar FontAwesome si tu tema no lo carga.
echo '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer" />';

// Botón para volver al dashboard principal de MAI.
$backurl = new moodle_url('/local/mai/index.php');

echo html_writer::start_div('local-mai-panel-back', [
    'style' => 'display:flex;justify-content:flex-start;margin:6px 0 10px;'
]);

$icon = html_writer::tag('i', '', [
    'class' => 'fa-solid fa-arrow-left',
    'aria-hidden' => 'true',
    'style' => 'font-size:13px;margin-right:8px;'
]);

// FIX: span($text, $classes, $attributes). El 2do parámetro NO es attributes.
$label = html_writer::span('Volver al Menú', '', [
    'style' => 'line-height:1;'
]);

echo html_writer::link($backurl, $icon . $label, [
    'class' => 'local-mai-back-btn',
    'style' =>
        'display:inline-flex;align-items:center;' .
        'padding:6px 12px;border-radius:999px;' .
        'border:1px solid #E5E7EB;background:#FFFFFF;' .
        'color:#6B7280;font-size:13px;font-weight:500;' .
        'text-decoration:none;cursor:pointer;' .
        'box-shadow:0 1px 2px rgba(0,0,0,.06);' .
        'transition:all .15s ease;',
    // Hover sin CSS (opcional)
    'onmouseover' => "this.style.borderColor='#D1D5DB';this.style.boxShadow='0 6px 16px rgba(0,0,0,.10)';this.style.transform='translateY(-1px)';this.style.color='#374151';",
    'onmouseout'  => "this.style.borderColor='#E5E7EB';this.style.boxShadow='0 1px 2px rgba(0,0,0,.06)';this.style.transform='translateY(0)';this.style.color='#6B7280';",
]);

echo html_writer::end_div();

echo $OUTPUT->heading($pagetitle);

// Logo de plataforma: se inyecta a JS para que el PDF lo use.
$logourl = '';
if (method_exists($OUTPUT, 'get_logo_url')) {
    $lu = $OUTPUT->get_logo_url();
    if ($lu) {
        $logourl = (string)$lu;
    }
}
// Fallback razonable (si no hay logo en configuración/tema).
if (!$logourl && method_exists($OUTPUT, 'image_url')) {
    $logourl = (string)$OUTPUT->image_url('logo', 'theme');
}

$templatecontext = [
    'sesskey'   => sesskey(),
    'ajaxurl'   => (new moodle_url('/local/mai/panel/ajax.php'))->out(false),
    'exporturl' => (new moodle_url('/local/mai/panel/export.php'))->out(false),
    'logourl'   => $logourl,
    'sitename'  => format_string($SITE->fullname),
];

echo $OUTPUT->render_from_template('local_mai/panel', $templatecontext);

echo $OUTPUT->footer();
