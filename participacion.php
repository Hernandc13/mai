<?php
// local/mai/participacion.php

/**
 * Seguimiento de participación (Estudiantes / Profesores).
 *
 * @package   local_mai
 */

require(__DIR__ . '/../../config.php');

global $DB, $PAGE, $OUTPUT, $USER;

require_login();

$courseid   = optional_param('courseid', 0, PARAM_INT);
$categoryid = optional_param('categoryid', 0, PARAM_INT);
$cohortid   = optional_param('cohortid', 0, PARAM_INT);
$groupid    = optional_param('groupid', 0, PARAM_INT);

$usertype    = optional_param('usertype', 'students', PARAM_ALPHA); // students | teachers
$teachermode = optional_param('teachermode', 'all', PARAM_ALPHA);  // all | editing | nonediting

$startdate  = optional_param('startdate', '', PARAM_RAW_TRIMMED);
$enddate    = optional_param('enddate', '', PARAM_RAW_TRIMMED);

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);

$pagetitle = 'Seguimiento de participación';

$params = [];
if ($courseid)   { $params['courseid']   = $courseid; }
if ($categoryid) { $params['categoryid'] = $categoryid; }
if ($cohortid)   { $params['cohortid']   = $cohortid; }
if ($groupid)    { $params['groupid']    = $groupid; }
if ($usertype)   { $params['usertype']   = $usertype; }
if ($teachermode){ $params['teachermode']= $teachermode; }
if ($startdate !== '') { $params['startdate'] = $startdate; }
if ($enddate   !== '') { $params['enddate']   = $enddate; }

$PAGE->set_url(new moodle_url('/local/mai/participacion.php', $params));
$PAGE->set_context($systemcontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title($pagetitle);

// jQuery de Moodle.
$PAGE->requires->jquery();

echo $OUTPUT->header();
echo $OUTPUT->heading($pagetitle);

// Botón volver.
$backurl = new moodle_url('/local/mai/index.php');
echo html_writer::start_div('local-mai-panel-back');
$icon  = html_writer::tag('i', '', [
    'class' => 'fa-solid fa-arrow-left local-mai-btn-back-icon',
    'aria-hidden' => 'true'
]);
$label = html_writer::tag('span', 'Volver al Menú');
echo html_writer::tag('a', $icon . $label, [
    'href'  => $backurl->out(false),
    'class' => 'local-mai-btn-back'
]);
echo html_writer::end_div();

// ApexCharts (sin AMD).
echo '<script>
    window.__apex_define = window.define;
    window.define = undefined;
</script>';
echo '<script src="https://cdn.jsdelivr.net/npm/apexcharts"></script>';
echo '<script>
    window.define = window.__apex_define;
</script>';

// DataTables CDN (sin jQuery externo).
echo html_writer::empty_tag('link', [
    'rel'  => 'stylesheet',
    'href' => 'https://cdn.datatables.net/1.13.6/css/jquery.dataTables.min.css'
]);
echo '<script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>';
echo '<link rel="stylesheet" href="./styles/participacion.css" />';

// Font Awesome.
echo html_writer::empty_tag('link', [
    'rel'  => 'stylesheet',
    'href' => 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css'
]);

// =====================
// Menús
// =====================

// Categorías visibles.
$categoriesmenu = [0 => 'Todas las categorías'];
$allcategorieslist = core_course_category::make_categories_list();
$visiblecatids = $DB->get_fieldset_select('course_categories', 'id', 'visible = 1');
$visiblecatsset = [];
foreach ($visiblecatids as $cid) { $visiblecatsset[(int)$cid] = true; }
foreach ($allcategorieslist as $cid => $cname) {
    if (isset($visiblecatsset[(int)$cid])) {
        $categoriesmenu[$cid] = $cname;
    }
}

// Cursos visibles en categorías visibles.
$coursesmenu = [0 => 'Seleccione una opción'];
$coursesdata = [];
foreach (get_courses() as $c) {
    if ($c->id == SITEID) { continue; }
    if (empty($c->visible)) { continue; }
    if (!isset($visiblecatsset[(int)$c->category])) { continue; }
    $coursesmenu[$c->id] = format_string($c->fullname);
    $coursesdata[] = [
        'id'         => (int)$c->id,
        'name'       => format_string($c->fullname),
        'categoryid' => (int)$c->category
    ];
}

// Cohortes.
$cohortsmenu = [0 => 'Todas las cohortes'];
$cohorts = $DB->get_records('cohort', null, 'name ASC', 'id, name');
foreach ($cohorts as $co) {
    $cohortsmenu[$co->id] = format_string($co->name);
}

// Grupos (por curso seleccionado; para JS: todos).
$groupsmenu = [0 => 'Todos los grupos'];
$groupsdata = [];
if ($courseid) {
    $groups = $DB->get_records('groups', ['courseid' => $courseid], 'name ASC', 'id, name, courseid');
} else {
    $groups = $DB->get_records('groups', null, 'name ASC', 'id, name, courseid');
}
foreach ($groups as $g) {
    $groupsdata[] = [
        'id'       => (int)$g->id,
        'name'     => format_string($g->name),
        'courseid' => (int)$g->courseid
    ];
    if ($courseid && (int)$g->courseid === (int)$courseid) {
        $groupsmenu[$g->id] = format_string($g->name);
    }
}

// Tipo usuario.
$usertypemenu = [
    'students' => 'Estudiantes',
    'teachers' => 'Profesores',
];

// Modo profesor.
$teachermodemenu = [
    'all'       => 'Todos',
    'editing'   => 'Con permiso de edición',
    'nonediting'=> 'Sin permiso de edición',
];

// ============================
// LAYOUT
// ============================
echo html_writer::start_div('local-mai-participation-layout');
echo html_writer::start_div('local-mai-participation-wrapper');

echo html_writer::tag(
    'div',
    'Selecciona un curso y haz clic en "Aplicar filtros" para ver la participación.',
    ['id' => 'local-mai-participation-loading', 'class' => 'alert alert-info']
);

// ---- CARD FILTROS ----
echo html_writer::start_div('local-mai-card local-mai-filters');

echo html_writer::start_div('local-mai-card-header local-mai-card-header--filters');
echo html_writer::start_div('local-mai-card-header-main');
echo html_writer::tag('span', '<i class="fa-solid fa-filter"></i>', ['class' => 'local-mai-card-header-icon']);
echo html_writer::start_div('local-mai-card-header-text');
echo html_writer::tag('h3', 'Filtros de búsqueda', ['class' => 'local-mai-card-title']);
echo html_writer::tag('p', 'Refina el análisis por categoría, curso, usuario y fechas.', ['class' => 'local-mai-card-subtitle']);
echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::start_div('local-mai-card-body');
echo html_writer::tag('p','Selecciona la combinación de filtros para analizar la participación.',['class'=>'local-mai-export-help']);
echo html_writer::start_div('local-mai-filters-body');

echo html_writer::start_tag('form', [
    'method' => 'get',
    'class'  => 'form-inline flex-wrap',
    'id'     => 'local-mai-filters-form'
]);

// Categoría.
echo html_writer::start_div('form-group');
echo html_writer::label('Categoría', 'id_categoryid');
echo html_writer::select($categoriesmenu, 'categoryid', $categoryid, null, ['id'=>'id_categoryid','class'=>'custom-select']);
echo html_writer::end_div();

// Curso.
echo html_writer::start_div('form-group');
echo html_writer::label('Curso', 'id_courseid');
echo html_writer::select($coursesmenu, 'courseid', $courseid, null, ['id'=>'id_courseid','class'=>'custom-select']);
echo html_writer::end_div();

// Tipo usuario.
echo html_writer::start_div('form-group');
echo html_writer::label('Tipo de usuario', 'id_usertype');
echo html_writer::select($usertypemenu, 'usertype', $usertype, null, ['id'=>'id_usertype','class'=>'custom-select']);
echo html_writer::end_div();

// Modo profesor.
echo html_writer::start_div('form-group', ['id' => 'wrap_teachermode']);
echo html_writer::label('Permiso profesor', 'id_teachermode');
echo html_writer::select($teachermodemenu, 'teachermode', $teachermode, null, ['id'=>'id_teachermode','class'=>'custom-select']);
echo html_writer::end_div();

// Cohorte (solo estudiantes).
echo html_writer::start_div('form-group', ['id' => 'wrap_cohortid']);
echo html_writer::label('Cohorte', 'id_cohortid');
echo html_writer::select($cohortsmenu, 'cohortid', $cohortid, null, ['id'=>'id_cohortid','class'=>'custom-select']);
echo html_writer::end_div();

// Grupo.
echo html_writer::start_div('form-group', ['id' => 'wrap_groupid']);
echo html_writer::label('Grupo', 'id_groupid');
echo html_writer::select($groupsmenu, 'groupid', $groupid, null, ['id'=>'id_groupid','class'=>'custom-select']);
echo html_writer::end_div();

// Fecha desde.
echo html_writer::start_div('form-group');
echo html_writer::label('Desde (fecha)', 'id_startdate');
echo html_writer::empty_tag('input', [
    'type'  => 'date',
    'name'  => 'startdate',
    'id'    => 'id_startdate',
    'class' => 'form-control',
    'value' => $startdate
]);
echo html_writer::end_div();

// Fecha hasta.
echo html_writer::start_div('form-group');
echo html_writer::label('Hasta (fecha)', 'id_enddate');
echo html_writer::empty_tag('input', [
    'type'  => 'date',
    'name'  => 'enddate',
    'id'    => 'id_enddate',
    'class' => 'form-control',
    'value' => $enddate
]);
echo html_writer::end_div();

// Botón aplicar.
echo html_writer::start_div('form-group form-group-submit');
echo html_writer::empty_tag('input', [
    'type'  => 'submit',
    'value' => 'Aplicar filtros',
    'class' => 'local-mai-btn-primary'
]);
echo html_writer::end_div();

echo html_writer::end_tag('form');

echo html_writer::end_div(); // filters-body
echo html_writer::end_div(); // card-body
echo html_writer::end_div(); // card filtros

// ---- FILA PRINCIPAL ----
echo html_writer::start_div('local-mai-main-row');

// KPIs
echo html_writer::start_div('local-mai-main-left');
echo html_writer::start_div('local-mai-card local-mai-card-kpis');

echo html_writer::start_div('local-mai-card-header local-mai-card-header--kpis');
echo html_writer::start_div('local-mai-card-header-main');
echo html_writer::tag('span', '<i class="fa-solid fa-chart-pie"></i>', ['class'=>'local-mai-card-header-icon']);
echo html_writer::start_div('local-mai-card-header-text');
echo html_writer::tag('h3', 'Resumen', ['class'=>'local-mai-card-title']);
echo html_writer::tag('p', 'Indicadores globales según filtros.', ['class'=>'local-mai-card-subtitle']);
echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::start_div('local-mai-card-body');
echo html_writer::start_div('local-mai-kpi-row');

echo html_writer::start_div('local-mai-kpi-card local-mai-kpi-card--total');
echo html_writer::tag('div', 'Inscritos', ['class'=>'local-mai-kpi-label']);
echo html_writer::tag('div', '0', ['class'=>'local-mai-kpi-value','id'=>'local-mai-kpi-total-value']);
echo html_writer::tag('div', 'Usuarios', ['class'=>'local-mai-kpi-sub','id'=>'local-mai-kpi-total-sub']);
echo html_writer::tag('div', '', ['class'=>'local-mai-kpi-chart','id'=>'local-mai-kpi-chart-total']);
echo html_writer::end_div();

echo html_writer::start_div('local-mai-kpi-card local-mai-kpi-card--activos');
echo html_writer::tag('div', 'Activos', ['class'=>'local-mai-kpi-label']);
echo html_writer::tag('div', '0', ['class'=>'local-mai-kpi-value','id'=>'local-mai-kpi-active-value']);
echo html_writer::tag('div', '0% del total', ['class'=>'local-mai-kpi-sub','id'=>'local-mai-kpi-active-sub']);
echo html_writer::tag('div', '', ['class'=>'local-mai-kpi-chart','id'=>'local-mai-kpi-chart-active']);
echo html_writer::end_div();

echo html_writer::start_div('local-mai-kpi-card local-mai-kpi-card--inactivos');
echo html_writer::tag('div', 'Inactivos', ['class'=>'local-mai-kpi-label']);
echo html_writer::tag('div', '0', ['class'=>'local-mai-kpi-value','id'=>'local-mai-kpi-inactive-value']);
echo html_writer::tag('div', '0% del total', ['class'=>'local-mai-kpi-sub','id'=>'local-mai-kpi-inactive-sub']);
echo html_writer::tag('div', '', ['class'=>'local-mai-kpi-chart','id'=>'local-mai-kpi-chart-inactive']);
echo html_writer::end_div();

echo html_writer::start_div('local-mai-kpi-card local-mai-kpi-card--nunca');
echo html_writer::tag('div', 'Nunca ingresaron', ['class'=>'local-mai-kpi-label']);
echo html_writer::tag('div', '0', ['class'=>'local-mai-kpi-value','id'=>'local-mai-kpi-never-value']);
echo html_writer::tag('div', '0% del total', ['class'=>'local-mai-kpi-sub','id'=>'local-mai-kpi-never-sub']);
echo html_writer::tag('div', '', ['class'=>'local-mai-kpi-chart','id'=>'local-mai-kpi-chart-never']);
echo html_writer::end_div();

echo html_writer::end_div(); // kpi-row
echo html_writer::end_div(); // card-body
echo html_writer::end_div(); // card-kpis
echo html_writer::end_div(); // main-left

// Detalle + export
echo html_writer::start_div('local-mai-main-right');

// Card Detalle
echo html_writer::start_div('local-mai-card', ['id' => 'local-mai-participation-tables']);
echo html_writer::start_div('local-mai-card-header local-mai-card-header--detalle');
echo html_writer::start_div('local-mai-card-header-main');
echo html_writer::tag('span', '<i class="fa-solid fa-users-viewfinder"></i>', ['class'=>'local-mai-card-header-icon']);
echo html_writer::start_div('local-mai-card-header-text');
echo html_writer::tag('h3', 'Detalle', ['class'=>'local-mai-card-title','id'=>'local-mai-detail-title']);
echo html_writer::tag('p', 'Listado según tipo de usuario.', ['class'=>'local-mai-card-subtitle','id'=>'local-mai-detail-subtitle']);
echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::start_div('local-mai-card-body');

// Tabs
echo '
    <div class="local-mai-tabs" id="local-mai-tabs">
        <button type="button" class="local-mai-tab local-mai-tab--activos active" data-tab="activos" id="tabbtn_activos">Activos</button>
        <button type="button" class="local-mai-tab local-mai-tab--inactivos" data-tab="inactivos" id="tabbtn_inactivos">Inactivos</button>
        <button type="button" class="local-mai-tab local-mai-tab--nunca" data-tab="nunca" id="tabbtn_nunca">Nunca ingresaron</button>
        <button type="button" class="local-mai-tab local-mai-tab--profesores" data-tab="profesores" id="tabbtn_profesores" style="display:none;">Profesores</button>
    </div>
    <div class="local-mai-tab-panels">
        <div id="local-mai-tab-activos" class="local-mai-tab-panel active"></div>
        <div id="local-mai-tab-inactivos" class="local-mai-tab-panel"></div>
        <div id="local-mai-tab-nunca" class="local-mai-tab-panel"></div>
        <div id="local-mai-tab-profesores" class="local-mai-tab-panel"></div>
    </div>
';

echo html_writer::end_div(); // card-body
echo html_writer::end_div(); // card detalle

// Card Export
echo html_writer::start_div('local-mai-card local-mai-export-card', [
    'id'    => 'local-mai-export-card',
    'style' => 'display:none;'
]);

echo html_writer::start_div('local-mai-card-header local-mai-card-header--export');
echo html_writer::start_div('local-mai-card-header-main');
echo html_writer::tag('span', '<i class="fa-solid fa-file-export"></i>', ['class'=>'local-mai-card-header-icon']);
echo html_writer::start_div('local-mai-card-header-text');
echo html_writer::tag('h3', 'Configuración de exportación', ['class'=>'local-mai-card-title']);
echo html_writer::tag('p', 'Exporta el detalle a Excel, PDF o CSV.', ['class'=>'local-mai-card-subtitle']);
echo html_writer::end_div();
echo html_writer::end_div();
echo html_writer::end_div();

echo html_writer::start_div('local-mai-card-body');
echo html_writer::start_div('local-mai-export-row');

echo html_writer::start_div('local-mai-export-segment', ['id' => 'wrap_export_segment']);
echo html_writer::tag('span', 'Segmento a exportar:', ['class' => 'local-mai-export-label']);
echo html_writer::start_div('local-mai-export-segment-options');

echo html_writer::start_tag('label', ['class' => 'local-mai-chip']);
echo html_writer::empty_tag('input', ['type'=>'radio','name'=>'export_segment','id'=>'segment_all','value'=>'all','checked'=>'checked']);
echo html_writer::tag('span', 'Todos', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::start_tag('label', ['class' => 'local-mai-chip']);
echo html_writer::empty_tag('input', ['type'=>'radio','name'=>'export_segment','id'=>'segment_activos','value'=>'activos']);
echo html_writer::tag('span', 'Solo activos', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::start_tag('label', ['class' => 'local-mai-chip']);
echo html_writer::empty_tag('input', ['type'=>'radio','name'=>'export_segment','id'=>'segment_inactivos','value'=>'inactivos']);
echo html_writer::tag('span', 'Solo inactivos', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::start_tag('label', ['class' => 'local-mai-chip']);
echo html_writer::empty_tag('input', ['type'=>'radio','name'=>'export_segment','id'=>'segment_nunca','value'=>'nunca']);
echo html_writer::tag('span', 'Solo nunca ingresaron', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::end_div();
echo html_writer::end_div();

// Columnas
echo html_writer::start_div('local-mai-export-columns');
echo html_writer::tag('span', 'Columnas:', ['class' => 'local-mai-export-label']);

echo html_writer::start_tag('label', ['class'=>'local-mai-chip']);
echo html_writer::empty_tag('input', ['type'=>'checkbox','id'=>'col_email','checked'=>'checked']);
echo html_writer::tag('span', 'Correo', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::start_tag('label', ['class'=>'local-mai-chip','id'=>'wrap_col_cohort']);
echo html_writer::empty_tag('input', ['type'=>'checkbox','id'=>'col_cohort','checked'=>'checked']);
echo html_writer::tag('span', 'Cohorte', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::start_tag('label', ['class'=>'local-mai-chip']);
echo html_writer::empty_tag('input', ['type'=>'checkbox','id'=>'col_group','checked'=>'checked']);
echo html_writer::tag('span', 'Grupo', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::start_tag('label', ['class'=>'local-mai-chip']);
echo html_writer::empty_tag('input', ['type'=>'checkbox','id'=>'col_lastaccess','checked'=>'checked']);
echo html_writer::tag('span', 'Último acceso', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::start_tag('label', ['class'=>'local-mai-chip']);
echo html_writer::empty_tag('input', ['type'=>'checkbox','id'=>'col_enroltime','checked'=>'checked']);
echo html_writer::tag('span', 'Fecha de matrícula', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

// Minutos y Clics (solo estudiantes)
echo html_writer::start_tag('label', ['class'=>'local-mai-chip','id'=>'wrap_col_minutes']);
echo html_writer::empty_tag('input', ['type'=>'checkbox','id'=>'col_minutes','checked'=>'checked']);
echo html_writer::tag('span', 'Minutos', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::start_tag('label', ['class'=>'local-mai-chip','id'=>'wrap_col_clicks']);
echo html_writer::empty_tag('input', ['type'=>'checkbox','id'=>'col_clicks','checked'=>'checked']);
echo html_writer::tag('span', 'Clics', ['class'=>'local-mai-chip-text']);
echo html_writer::end_tag('label');

echo html_writer::end_div();

// Botones export
echo html_writer::start_div('local-mai-export-buttons');
echo '
<button type="button" id="local-mai-export-excel" class="local-mai-btn-export local-mai-btn-excel">
    <span class="local-mai-btn-icon"><i class="fa-solid fa-file-excel"></i></span><span>Excel</span>
</button>
<button type="button" id="local-mai-export-pdf" class="local-mai-btn-export local-mai-btn-pdf">
    <span class="local-mai-btn-icon"><i class="fa-solid fa-file-pdf"></i></span><span>PDF</span>
</button>
<button type="button" id="local-mai-export-csv" class="local-mai-btn-export local-mai-btn-csv">
    <span class="local-mai-btn-icon"><i class="fa-solid fa-file-csv"></i></span><span>CSV</span>
</button>';
echo html_writer::end_div();

echo html_writer::end_div(); // export-row
echo html_writer::end_div(); // card-body export
echo html_writer::end_div(); // card export

echo html_writer::end_div(); // main-right
echo html_writer::end_div(); // main-row

echo html_writer::end_div(); // wrapper
echo html_writer::end_div(); // layout

// Modal loading
echo '
<div id="local-mai-loading-modal" class="local-mai-loading-backdrop">
    <div class="local-mai-loading-modal">
        <div class="local-mai-loading-spinner"></div>
        <div class="local-mai-loading-text">Cargando datos...</div>
    </div>
</div>
';

$ajaxurl    = (new moodle_url('/local/mai/participacion/ajax.php'))->out(false);
$exporturl  = (new moodle_url('/local/mai/participacion/export.php'))->out(false);
$sesskey    = sesskey();
?>
<script>
var MAI_COURSES = <?php echo json_encode($coursesdata); ?> || [];
var MAI_INITIAL_COURSEID = '<?php echo (int)$courseid; ?>';
var MAI_INITIAL_CATEGORYID = '<?php echo (int)$categoryid; ?>';

var MAI_GROUPS = <?php echo json_encode($groupsdata); ?> || [];
var MAI_INITIAL_GROUPID = '<?php echo (int)$groupid; ?>';

document.addEventListener('DOMContentLoaded', function() {
    var $ = window.jQuery || null;
    if (!$) { console.error('jQuery de Moodle no está disponible.'); return; }

    var ajaxUrl        = '<?php echo $ajaxurl; ?>';
    var exportUrlBase  = '<?php echo $exporturl; ?>';
    var sesskey        = '<?php echo $sesskey; ?>';

    var form       = document.getElementById('local-mai-filters-form');
    var loadingEl  = document.getElementById('local-mai-participation-loading');
    var exportCard = document.getElementById('local-mai-export-card');
    var loadingModal = document.getElementById('local-mai-loading-modal');

    var tabActivos     = document.getElementById('local-mai-tab-activos');
    var tabInactivos   = document.getElementById('local-mai-tab-inactivos');
    var tabNunca       = document.getElementById('local-mai-tab-nunca');
    var tabProfesores  = document.getElementById('local-mai-tab-profesores');

    var exportExcelBtn = document.getElementById('local-mai-export-excel');
    var exportPdfBtn   = document.getElementById('local-mai-export-pdf');
    var exportCsvBtn   = document.getElementById('local-mai-export-csv');

    var categorySelect  = document.getElementById('id_categoryid');
    var courseSelect    = document.getElementById('id_courseid');
    var usertypeSelect  = document.getElementById('id_usertype');
    var teachermodeWrap = document.getElementById('wrap_teachermode');

    var wrapCohort = document.getElementById('wrap_cohortid');
    var wrapGroup  = document.getElementById('wrap_groupid');

    var cohortSelect = document.getElementById('id_cohortid');
    var groupSelect  = document.getElementById('id_groupid');

    var tabBtnActivos    = document.getElementById('tabbtn_activos');
    var tabBtnInactivos  = document.getElementById('tabbtn_inactivos');
    var tabBtnNunca      = document.getElementById('tabbtn_nunca');
    var tabBtnProfesores = document.getElementById('tabbtn_profesores');

    var detailTitle    = document.getElementById('local-mai-detail-title');
    var detailSubtitle = document.getElementById('local-mai-detail-subtitle');

    var exportSegmentWrap = document.getElementById('wrap_export_segment');
    var wrapColCohort = document.getElementById('wrap_col_cohort');
    var wrapColMinutes = document.getElementById('wrap_col_minutes');
    var wrapColClicks  = document.getElementById('wrap_col_clicks');

    var requestCounter = 0;

    function populateCourses(categoryId, selectedCourseId) {
        if (!courseSelect) { return; }
        categoryId = categoryId || '0';
        selectedCourseId = (typeof selectedCourseId === 'undefined' || selectedCourseId === null)
            ? courseSelect.value || '0'
            : selectedCourseId;

        while (courseSelect.firstChild) { courseSelect.removeChild(courseSelect.firstChild); }

        var optAll = document.createElement('option');
        optAll.value = '0';
        optAll.textContent = 'Selecciona una opción';
        courseSelect.appendChild(optAll);

        MAI_COURSES.forEach(function(c) {
            if (categoryId === '0' || String(c.categoryid) === String(categoryId)) {
                var o = document.createElement('option');
                o.value = String(c.id);
                o.textContent = c.name;
                if (String(c.id) === String(selectedCourseId)) { o.selected = true; }
                courseSelect.appendChild(o);
            }
        });
    }

    function populateGroups(courseId, selectedGroupId) {
        if (!groupSelect) { return; }
        courseId = courseId || '0';
        selectedGroupId = (typeof selectedGroupId === 'undefined' || selectedGroupId === null)
            ? groupSelect.value || '0'
            : selectedGroupId;

        while (groupSelect.firstChild) { groupSelect.removeChild(groupSelect.firstChild); }

        var optAll = document.createElement('option');
        optAll.value = '0';
        optAll.textContent = 'Todos los grupos';
        groupSelect.appendChild(optAll);

        if (courseId === '0') { return; }

        MAI_GROUPS.forEach(function(g) {
            if (String(g.courseid) === String(courseId)) {
                var o = document.createElement('option');
                o.value = String(g.id);
                o.textContent = g.name;
                if (String(g.id) === String(selectedGroupId)) { o.selected = true; }
                groupSelect.appendChild(o);
            }
        });
    }

    // Inicial dependencias.
    if (categorySelect) {
        var initialCat = MAI_INITIAL_CATEGORYID || categorySelect.value || '0';
        var initialCourse = MAI_INITIAL_COURSEID || (courseSelect ? (courseSelect.value || '0') : '0');
        populateCourses(initialCat, initialCourse);
        populateGroups(initialCourse, MAI_INITIAL_GROUPID || '0');

        categorySelect.addEventListener('change', function() {
            populateCourses(this.value || '0', '0');
            populateGroups('0', '0');
        });
    } else if (courseSelect) {
        var initialCourseOnly = MAI_INITIAL_COURSEID || courseSelect.value || '0';
        populateCourses('0', initialCourseOnly);
        populateGroups(initialCourseOnly, MAI_INITIAL_GROUPID || '0');
    } else {
        populateGroups(MAI_INITIAL_COURSEID || '0', MAI_INITIAL_GROUPID || '0');
    }

    if (courseSelect) {
        courseSelect.addEventListener('change', function() {
            populateGroups(this.value || '0', '0');
        });
    }

    function showLoadingModal() { if (loadingModal) { loadingModal.style.display = 'flex'; } }
    function hideLoadingModal() { if (loadingModal) { loadingModal.style.display = 'none'; } }
    function toggleExportCard(show) { if (exportCard) { exportCard.style.display = show ? 'block' : 'none'; } }

    function renderKpis(counts, total) {
        counts = counts || {};
        var active   = counts.active   || 0;
        var inactive = counts.inactive || 0;
        var never    = counts.never    || 0;

        function pct(n) { return total > 0 ? Math.round((n * 100) / total) : 0; }

        var totalEl = document.getElementById('local-mai-kpi-total-value');
        if (totalEl) { totalEl.textContent = total; }

        var actVal = document.getElementById('local-mai-kpi-active-value');
        var actSub = document.getElementById('local-mai-kpi-active-sub');
        if (actVal) { actVal.textContent = active + ' (' + pct(active) + '%)'; }
        if (actSub) { actSub.textContent = 'Del total'; }

        var inaVal = document.getElementById('local-mai-kpi-inactive-value');
        var inaSub = document.getElementById('local-mai-kpi-inactive-sub');
        if (inaVal) { inaVal.textContent = inactive + ' (' + pct(inactive) + '%)'; }
        if (inaSub) { inaSub.textContent = 'Del total'; }

        var nevVal = document.getElementById('local-mai-kpi-never-value');
        var nevSub = document.getElementById('local-mai-kpi-never-sub');
        if (nevVal) { nevVal.textContent = never + ' (' + pct(never) + '%)'; }
        if (nevSub) { nevSub.textContent = 'Del total'; }
    }

    var kpiChartsIds = {
        total:   'local-mai-kpi-chart-total',
        active:  'local-mai-kpi-chart-active',
        inactive:'local-mai-kpi-chart-inactive',
        never:   'local-mai-kpi-chart-never'
    };
    var kpiCharts = { total:null, active:null, inactive:null, never:null };

    function createOrUpdateGauge(key, percent, color, label) {
        var el = document.getElementById(kpiChartsIds[key]);
        if (!el || typeof ApexCharts === 'undefined') { return; }

        var options = {
            chart: { type:'radialBar', height: 140, sparkline:{ enabled:true } },
            series: [percent],
            labels: [label],
            colors: [color],
            plotOptions: {
                radialBar: {
                    startAngle: -90, endAngle: 90,
                    hollow: { margin: 0, size: '65%' },
                    track: { background:'#f3f4f6', strokeWidth:'100%' },
                    dataLabels: {
                        name: { fontSize:'12px', offsetY: 26 },
                        value:{ fontSize:'16px', formatter:function(v){ return Math.round(v)+'%'; }, offsetY:-10 }
                    }
                }
            }
        };

        if (kpiCharts[key]) {
            kpiCharts[key].updateOptions(options, true, true);
        } else {
            kpiCharts[key] = new ApexCharts(el, options);
            kpiCharts[key].render();
        }
    }

    function renderGauges(counts, total) {
        counts = counts || {};
        var active   = counts.active   || 0;
        var inactive = counts.inactive || 0;
        var never    = counts.never    || 0;
        function pct(n) { return total > 0 ? Math.round((n * 100) / total) : 0; }
        var totalPercent = total > 0 ? 100 : 0;
        createOrUpdateGauge('total',   totalPercent, '#0f766e', 'Total');
        createOrUpdateGauge('active',  pct(active),  '#16a34a', 'Activos');
        createOrUpdateGauge('inactive',pct(inactive),'#f59e0b', 'Inactivos');
        createOrUpdateGauge('never',   pct(never),   '#dc2626', 'Nunca');
    }

    function resetGauges() {
        createOrUpdateGauge('total',0,'#0f766e','Total');
        createOrUpdateGauge('active',0,'#16a34a','Activos');
        createOrUpdateGauge('inactive',0,'#f59e0b','Inactivos');
        createOrUpdateGauge('never',0,'#dc2626','Nunca');
    }

    function adjustTableForTab(tab) {
        if (!$.fn.DataTable) { return; }
        var map = {
            activos:'#local-mai-table-activos',
            inactivos:'#local-mai-table-inactivos',
            nunca:'#local-mai-table-nunca',
            profesores:'#local-mai-table-profesores'
        };
        var sel = map[tab] || '';
        if (sel && $(sel).length && $.fn.DataTable.isDataTable(sel)) {
            $(sel).DataTable().columns.adjust();
        }
    }

    document.querySelectorAll('.local-mai-tab').forEach(function(btn) {
        btn.addEventListener('click', function() {
            var tab = btn.getAttribute('data-tab');
            document.querySelectorAll('.local-mai-tab').forEach(function(b) {
                b.classList.toggle('active', b === btn);
            });
            document.querySelectorAll('.local-mai-tab-panel').forEach(function(panel) {
                panel.classList.remove('active');
            });
            var panel = document.getElementById('local-mai-tab-' + tab);
            if (panel) { panel.classList.add('active'); }
            setTimeout(function() { adjustTableForTab(tab); }, 10);
        });
    });

    function getVal(id) {
        var el = document.getElementById(id);
        return el ? (el.value || '') : '';
    }
    function getDateVal(id) {
        var el = document.getElementById(id);
        return el ? (el.value || '') : '';
    }

    function getFilters() {
        return {
            courseid:     getVal('id_courseid') || '0',
            categoryid:   getVal('id_categoryid') || '0',
            cohortid:     getVal('id_cohortid') || '0',
            groupid:      getVal('id_groupid') || '0',
            usertype:     getVal('id_usertype') || 'students',
            teachermode:  getVal('id_teachermode') || 'all',
            startdate:    getDateVal('id_startdate'),
            enddate:      getDateVal('id_enddate')
        };
    }

    function getExportColumns() {
        function isChecked(id) {
            var el = document.getElementById(id);
            return el ? el.checked : false;
        }
        return {
            email:      isChecked('col_email'),
            cohort:     isChecked('col_cohort'),
            group:      isChecked('col_group'),
            lastaccess: isChecked('col_lastaccess'),
            enroltime:  isChecked('col_enroltime'),
            minutes:    isChecked('col_minutes'),
            clicks:     isChecked('col_clicks')
        };
    }

    function getExportSegment() {
        var radios = document.querySelectorAll('input[name="export_segment"]');
        var selected = 'all';
        radios.forEach(function(r) { if (r.checked) { selected = r.value; } });
        return selected;
    }

    function buildExportUrl(format) {
        var filters = getFilters();
        if (!filters.courseid || filters.courseid === '0') {
            alert('Selecciona un curso antes de exportar.');
            return null;
        }

        var cols    = getExportColumns();
        var segment = getExportSegment();

        var params = new URLSearchParams();
        params.append('format',     format);
        params.append('courseid',   filters.courseid);
        params.append('categoryid', filters.categoryid || '0');
        params.append('cohortid',   filters.cohortid || '0');
        params.append('groupid',    filters.groupid || '0');
        params.append('usertype',   filters.usertype || 'students');
        params.append('teachermode',filters.teachermode || 'all');
        params.append('segment',    segment);
        params.append('sesskey',    sesskey);
        params.append('startdate',  filters.startdate || '');
        params.append('enddate',    filters.enddate   || '');

        Object.keys(cols).forEach(function(key) {
            params.append('col_' + key, cols[key] ? 1 : 0);
        });

        return exportUrlBase + '?' + params.toString();
    }

    function initDataTable(selector) {
        if (!$.fn || !$.fn.DataTable) { return; }
        var $table = $(selector);
        if (!$table.length) { return; }
        if ($.fn.DataTable.isDataTable($table)) { $table.DataTable().destroy(); }

        $table.DataTable({
            pageLength: 5,
            lengthChange: false,
            dom: 'ftip',
            ordering: true,
            searching: true,
            info: true,
            scrollX: true,
            autoWidth: false,
            language: {
                decimal: ',',
                thousands: '.',
                zeroRecords: 'No se encontraron resultados',
                info: 'Mostrando _START_ a _END_ de _TOTAL_ registros',
                infoEmpty: 'Mostrando 0 a 0 de 0 registros',
                infoFiltered: '(filtrado de _MAX_ registros totales)',
                search: 'Buscar:',
                paginate: { first:'Primero', last:'Último', next:'Siguiente', previous:'Anterior' }
            }
        });
    }

    function buildTable(id, headers, rows, rowRenderer) {
        if (!rows.length) { return '<p class="text-muted">No se encontraron registros.</p>'; }
        var html = '<table id="' + id + '" class="display compact" style="width:100%">';
        html += '<thead><tr>';
        headers.forEach(function(h) { html += '<th>' + h + '</th>'; });
        html += '</tr></thead><tbody>';
        rows.forEach(function(r) { html += rowRenderer(r); });
        html += '</tbody></table>';
        return html;
    }

    function setModeUI(usertype) {
        var isTeachers = (usertype === 'teachers');

        if (teachermodeWrap) {
            teachermodeWrap.classList.toggle('local-mai-hidden', !isTeachers);
        }

        if (wrapCohort) wrapCohort.classList.toggle('local-mai-hidden', isTeachers);
        if (wrapGroup)  wrapGroup.classList.toggle('local-mai-hidden', isTeachers);

        if (isTeachers) {
            if (cohortSelect) cohortSelect.value = '0';
            if (groupSelect)  groupSelect.value = '0';
        }

        if (tabBtnProfesores) tabBtnProfesores.style.display = isTeachers ? '' : 'none';
        if (tabBtnActivos)    tabBtnActivos.style.display    = isTeachers ? 'none' : '';
        if (tabBtnInactivos)  tabBtnInactivos.style.display  = isTeachers ? 'none' : '';
        if (tabBtnNunca)      tabBtnNunca.style.display      = isTeachers ? 'none' : '';

        if (exportSegmentWrap) exportSegmentWrap.classList.toggle('local-mai-hidden', isTeachers);
        if (wrapColCohort) wrapColCohort.classList.toggle('local-mai-hidden', isTeachers);
        if (wrapColMinutes) wrapColMinutes.classList.toggle('local-mai-hidden', isTeachers);
        if (wrapColClicks)  wrapColClicks.classList.toggle('local-mai-hidden', isTeachers);

        if (detailTitle) {
            detailTitle.textContent = isTeachers ? 'Detalle de profesores' : 'Detalle por estudiante';
        }
        if (detailSubtitle) {
            detailSubtitle.textContent = isTeachers
                ? 'Listado de profesores con métricas de pendientes por calificar y comunicación.'
                : 'Listado segmentado de estudiantes según su nivel de actividad.';
        }

        if (isTeachers) {
            if (tabBtnProfesores) tabBtnProfesores.click();
        } else {
            if (tabBtnActivos) tabBtnActivos.click();
        }
    }

    if (usertypeSelect) {
        setModeUI(usertypeSelect.value || 'students');
        usertypeSelect.addEventListener('change', function() {
            setModeUI(this.value || 'students');
        });
    }

    // ==========================
    // CAMBIO: Orden + Cohorte en Activos/Inactivos y orden en Nunca
    // ==========================
    function renderTables(data) {
        var mode = data.usertype || 'students';

        if (mode === 'teachers') {
            var profesores = data.profesores || [];

            tabProfesores.innerHTML = buildTable(
                'local-mai-table-profesores',
                ['Nombre completo','Correo','Grupo','Último acceso','Fecha de matrícula','Act. pendientes','Mensajes recibidos (internos)','Mensajes enviados (internos)'],
                profesores,
                function(r) {
                    return '<tr>' +
                        '<td>' + r.fullname + '</td>' +
                        '<td>' + r.email + '</td>' +
                        '<td>' + (r.group || '-') + '</td>' +
                        '<td>' + (r.lastaccess || '-') + '</td>' +
                        '<td>' + (r.enroltime || '-') + '</td>' +
                        '<td>' + (r.ungraded || 0) + '</td>' +
                        '<td>' + (r.messages_received || 0) + '</td>' +
                        '<td>' + (r.messages_sent || 0) + '</td>' +
                    '</tr>';
                }
            );

            tabActivos.innerHTML = '';
            tabInactivos.innerHTML = '';
            tabNunca.innerHTML = '';

            setTimeout(function() {
                initDataTable('#local-mai-table-profesores');
                adjustTableForTab('profesores');
            }, 10);

            return;
        }

        var activos   = data.activos || [];
        var inactivos = data.inactivos || [];
        var nunca     = data.nuncaingresaron || [];

        // Activos: Nombre, Correo, Grupo, Cohorte, Matrícula, Completadas, Avance, Último acceso, Minutos, Clics
        tabActivos.innerHTML = buildTable(
  'local-mai-table-activos',
  [
    'Nombre completo','Correo','Grupo','Cohorte','Fecha de matrícula',
    'Actividades completadas','Entregadas sin calificar','Avance',
    'Último acceso','Minutos (aprox.)','Clics'
  ],
  activos,
function(r) {
  var completed = parseInt(r.completedactivities || 0, 10);
  var pending   = parseInt(r.submittedungraded || 0, 10);

  var completedClass = (completed > 0) ? 'mai-cell mai-cell--ok' : 'mai-cell mai-cell--zero';
  var pendingClass   = (pending > 0)   ? 'mai-cell mai-cell--warn' : 'mai-cell mai-cell--zero';

  return '<tr>' +
    '<td>' + r.fullname + '</td>' +
    '<td>' + r.email + '</td>' +
    '<td>' + (r.group || '-') + '</td>' +
    '<td>' + (r.cohort || '-') + '</td>' +
    '<td>' + (r.enroltime || '-') + '</td>' +

    // ✅ verde si completed > 0
    '<td class="' + completedClass + '">' + completed + '</td>' +

    // ✅ amarillo si pending > 0
    '<td class="' + pendingClass + '">' + pending + '</td>' +

    '<td class="mai-cell">' + (r.progress || 0) + '%</td>' +
    '<td>' + (r.lastaccess || '-') + '</td>' +
    '<td class="mai-cell">' + (r.minutes || 0) + '</td>' +
    '<td class="mai-cell">' + (r.clicks || 0) + '</td>' +
  '</tr>';
}

);


        // Inactivos: mismo acomodo que Activos (completed/progress llegan como 0)
        tabInactivos.innerHTML = buildTable(
            'local-mai-table-inactivos',
            ['Nombre completo','Correo','Grupo','Cohorte','Fecha de matrícula','Actividades completadas','Avance','Último acceso','Minutos (aprox.)','Clics'],
            inactivos,
            function(r) {
                return '<tr>' +
                    '<td>' + r.fullname + '</td>' +
                    '<td>' + r.email + '</td>' +
                    '<td>' + (r.group || '-') + '</td>' +
                    '<td>' + (r.cohort || '-') + '</td>' +
                    '<td>' + (r.enroltime || '-') + '</td>' +
                    '<td>' + (r.completedactivities || 0) + '</td>' +
                    '<td>' + (r.progress || 0) + '%</td>' +
                    '<td>' + (r.lastaccess || '-') + '</td>' +
                    '<td>' + (r.minutes || 0) + '</td>' +
                    '<td>' + (r.clicks || 0) + '</td>' +
                '</tr>';
            }
        );

        // Nunca ingresaron: Nombre, Correo, Grupo, Cohorte, Matrícula
        tabNunca.innerHTML = buildTable(
            'local-mai-table-nunca',
            ['Nombre completo','Correo','Grupo','Cohorte','Fecha de matrícula'],
            nunca,
            function(r) {
                return '<tr>' +
                    '<td>' + r.fullname + '</td>' +
                    '<td>' + r.email + '</td>' +
                    '<td>' + (r.group || '-') + '</td>' +
                    '<td>' + (r.cohort || '-') + '</td>' +
                    '<td>' + (r.enroltime || '-') + '</td>' +
                '</tr>';
            }
        );

        setTimeout(function() {
            initDataTable('#local-mai-table-activos');
            initDataTable('#local-mai-table-inactivos');
            initDataTable('#local-mai-table-nunca');
            adjustTableForTab('activos');
        }, 10);
    }

    function loadParticipation(filters) {
        var myRequestId = ++requestCounter;

        if (!filters.courseid || filters.courseid === '0') {
            hideLoadingModal();
            loadingEl.className = 'alert alert-warning';
            loadingEl.textContent = 'Debes seleccionar un curso antes de aplicar filtros.';
            loadingEl.style.display = 'block';
            tabActivos.innerHTML = '';
            tabInactivos.innerHTML = '';
            tabNunca.innerHTML = '';
            tabProfesores.innerHTML = '';
            toggleExportCard(false);
            renderKpis({active:0,inactive:0,never:0}, 0);
            resetGauges();
            
            return;
        }

        showLoadingModal();
        loadingEl.className = 'alert alert-info';
        loadingEl.textContent = 'Cargando información...';
        loadingEl.style.display = 'block';

        var params = new URLSearchParams();
        params.append('courseid',     filters.courseid);
        params.append('categoryid',   filters.categoryid || '0');
        params.append('cohortid',     filters.cohortid || '0');
        params.append('groupid',      filters.groupid || '0');
        params.append('usertype',     filters.usertype || 'students');
        params.append('teachermode',  filters.teachermode || 'all');
        params.append('startdate',    filters.startdate || '');
        params.append('enddate',      filters.enddate || '');
        params.append('sesskey',      sesskey);
        params.append('debug', '1');
        fetch(ajaxUrl + '?' + params.toString(), { credentials: 'same-origin' })
        .then(function(response) {
            if (!response.ok) { throw new Error('HTTP ' + response.status); }
            return response.json();
        })
        .then(function(data) {
            if (myRequestId !== requestCounter) { return; }

            hideLoadingModal();
            loadingEl.style.display = 'none';

            setModeUI(data.usertype || filters.usertype || 'students');

            renderKpis(data.counts || {}, data.total || 0);
            renderGauges(data.counts || {}, data.total || 0);
            renderTables(data);
            toggleExportCard(true);
        })
        .catch(function(err) {
            console.error(err);
            if (myRequestId !== requestCounter) { return; }

            hideLoadingModal();
            loadingEl.className = 'alert alert-danger';
            loadingEl.textContent = 'Ocurrió un error al cargar la información.';
            loadingEl.style.display = 'block';
            tabActivos.innerHTML = '';
            tabInactivos.innerHTML = '';
            tabNunca.innerHTML = '';
            tabProfesores.innerHTML = '';
            toggleExportCard(false);
            renderKpis({active:0,inactive:0,never:0}, 0);
            resetGauges();
        });
    }

    if (form) {
        form.addEventListener('submit', function(ev) {
            ev.preventDefault();
            loadParticipation(getFilters());
        });
    }

    if (exportExcelBtn) exportExcelBtn.addEventListener('click', function() {
        var url = buildExportUrl('xlsx'); if (url) window.location.href = url;
    });
    if (exportPdfBtn) exportPdfBtn.addEventListener('click', function() {
        var url = buildExportUrl('pdf'); if (url) window.location.href = url;
    });
    if (exportCsvBtn) exportCsvBtn.addEventListener('click', function() {
        var url = buildExportUrl('csv'); if (url) window.location.href = url;
    });

    <?php if ($courseid) : ?>
    loadParticipation({
        courseid:     String(<?php echo (int)$courseid; ?>),
        categoryid:   String(<?php echo (int)$categoryid; ?>),
        cohortid:     String(<?php echo (int)$cohortid; ?>),
        groupid:      String(<?php echo (int)$groupid; ?>),
        usertype:     '<?php echo s($usertype); ?>',
        teachermode:  '<?php echo s($teachermode); ?>',
        startdate:    '<?php echo s($startdate); ?>',
        enddate:      '<?php echo s($enddate); ?>'

    });
    <?php endif; ?>
});
</script>
<style>
    /* Centrado general para celdas numéricas */
.mai-cell {
  text-align: center !important;
  vertical-align: middle !important;
  font-weight: 700;
}

/* Verde: completado */
.mai-cell--ok {
  background-color: #16a34a !important; /* verde */
  color: #ffffff !important;
}

/* Amarillo: pendiente */
.mai-cell--warn {
  background-color: #f59e0b !important; /* amarillo/ámbar */
  color: #111827 !important;
}

/* Cero / neutro */
.mai-cell--zero {
  background-color: transparent !important;
  color: inherit !important;
  font-weight: 600;
}

</style>
<?php
echo $OUTPUT->footer();
