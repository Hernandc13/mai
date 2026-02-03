<?php
// local/mai/estructura.php
//
// Vista de estructura académica con 3 pestañas.
//
// @package   local_mai

require(__DIR__ . '/../../config.php');

require_login();

global $PAGE, $OUTPUT, $CFG;

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);

$pagetitle = 'Participación por programa académico y cuatrimestre';

$PAGE->set_url(new moodle_url('/local/mai/estructura.php'));
$PAGE->set_context($systemcontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title($pagetitle);

// CSS general del plugin.
$PAGE->requires->css(new moodle_url('/local/mai/styles.css'));
// CSS específico de vista por programa y cuatrimestre.
$PAGE->requires->css(new moodle_url('/local/mai/styles_programa.css'));
$PAGE->requires->css(new moodle_url('/local/mai/styles_cuatrimestre.css'));

// jQuery global de Moodle.
$PAGE->requires->jquery();

// ApexCharts global (para vista general y vista por programa).
$PAGE->requires->js(new moodle_url('https://cdn.jsdelivr.net/npm/apexcharts'), true);

// Librería XLSX para generar archivos de Excel en el navegador.
$PAGE->requires->js(new moodle_url(
    'https://cdn.jsdelivr.net/npm/xlsx@0.18.5/dist/xlsx.full.min.js'
), true);

echo $OUTPUT->header();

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

// Contexto para los templates.
$templatecontext = [
    'sesskey'                 => sesskey(),
    'ajaxurl'                 => $CFG->wwwroot . '/local/mai/estructura/ajax.php',              // vista general
    'ajaxurl_programa'        => $CFG->wwwroot . '/local/mai/estructura/ajax_programa.php',     // vista programa
    'exporturl_programa'      => $CFG->wwwroot . '/local/mai/estructura/export_programa.php',
    'ajaxurl_cuatrimestre'    => $CFG->wwwroot . '/local/mai/estructura/ajax_cuatrimestre.php',
    'exporturl_cuatrimestre'  => $CFG->wwwroot . '/local/mai/estructura/export_cuatrimestre.php',
];

echo $OUTPUT->render_from_template('local_mai/estructura', $templatecontext);

echo $OUTPUT->footer();
