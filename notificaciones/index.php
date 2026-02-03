<?php
// local/mai/notificaciones/index.php
/**
 * Configuración de reglas de envío automatizado de reportes y alertas inteligentes MAI
 * por programa y cuatrimestre (local_mai_notif_rules).
 *
 * @package   local_mai
 */

require(__DIR__ . '/../../../config.php');

require_login();

global $CFG, $DB, $PAGE, $OUTPUT, $USER;

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);

require_once($CFG->libdir . '/moodlelib.php');
require_once($CFG->libdir . '/weblib.php');

// ---------------------------------------------------------------------
// Helpers de automatización de destinatarios
// ---------------------------------------------------------------------

function local_mai_notif_get_teacher_roleids(): array {
    global $DB;
    $roles = $DB->get_records_select(
        'role',
        "archetype IN ('teacher','editingteacher')",
        null,
        '',
        'id'
    );
    return array_keys($roles);
}

/**
 * Retorna IDs de categorías visibles dentro del árbol (root incluido) para un rootcatid.
 * (Esto habilita seleccionar categoría en cualquier nivel 1..4 y tomar cursos del nivel + descendientes)
 */
function local_mai_notif_get_visible_descendant_category_ids(int $rootcatid): array {
    global $DB;

    if ($rootcatid <= 0) {
        return [];
    }

    $cats = $DB->get_records_select('course_categories', 'visible = 1', null, '', 'id, parent');
    if (empty($cats) || !isset($cats[$rootcatid])) {
        return [];
    }

    $children = [];
    foreach ($cats as $c) {
        $pid = (int)$c->parent;
        if (!isset($children[$pid])) {
            $children[$pid] = [];
        }
        $children[$pid][] = (int)$c->id;
    }

    $result = [];
    $queue  = [$rootcatid];
    $seen   = [];

    while (!empty($queue)) {
        $cid = array_shift($queue);
        if (isset($seen[$cid])) {
            continue;
        }
        $seen[$cid] = true;
        $result[] = (int)$cid;

        if (!empty($children[$cid])) {
            foreach ($children[$cid] as $childid) {
                if (!isset($seen[$childid])) {
                    $queue[] = (int)$childid;
                }
            }
        }
    }

    return $result;
}

/**
 * Cursos visibles en una categoría y TODAS sus subcategorías visibles (recursivo).
 */
function local_mai_notif_get_visible_courses_for_category_scope(int $categoryid): array {
    global $DB;

    $categoryid = (int)$categoryid;
    if ($categoryid <= 0) {
        return [];
    }

    $catids = local_mai_notif_get_visible_descendant_category_ids($categoryid);
    if (empty($catids)) {
        return [];
    }

    list($csql, $cparams) = $DB->get_in_or_equal($catids, SQL_PARAMS_NAMED, 'cat');

    $sql = "
        SELECT c.id
          FROM {course} c
         WHERE c.id <> 1
           AND c.visible = 1
           AND c.category $csql
    ";

    $ids = $DB->get_fieldset_sql($sql, $cparams);
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

    return $ids;
}

/**
 * Compatibilidad con tu lógica previa (program/term como categorías):
 */
function local_mai_notif_get_visible_courses_for_scope(int $programid, int $termid): array {
    if ($termid > 0) {
        return local_mai_notif_get_visible_courses_for_category_scope($termid);
    }
    if ($programid > 0) {
        return local_mai_notif_get_visible_courses_for_category_scope($programid);
    }
    return [];
}

/**
 * Cursos efectivos para la regla:
 * - Si hay selección explícita: usa esos
 * - Si no: resuelve por scopecategoryid (cualquier nivel), y si no existe, por ámbito (programa/cuatrimestre)
 */
function local_mai_notif_get_effective_courseids(int $programid, int $termid, int $scopecategoryid, array $explicit): array {
    $explicit = array_values(array_unique(array_filter(array_map('intval', $explicit))));
    if (!empty($explicit)) {
        return $explicit;
    }

    if ($scopecategoryid > 0) {
        return local_mai_notif_get_visible_courses_for_category_scope($scopecategoryid);
    }

    return local_mai_notif_get_visible_courses_for_scope($programid, $termid);
}

function local_mai_notif_get_teacher_emails_for_courses(array $courseids): array {
    global $DB;

    $courseids = array_values(array_unique(array_filter(array_map('intval', $courseids))));
    if (empty($courseids)) {
        return [];
    }

    $teacherroleids = local_mai_notif_get_teacher_roleids();
    if (empty($teacherroleids)) {
        return [];
    }

    list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'c');
    list($rsql, $rparams) = $DB->get_in_or_equal($teacherroleids, SQL_PARAMS_NAMED, 'r');

    $params = [
        'courselevel' => CONTEXT_COURSE
    ] + $cparams + $rparams;

    $sql = "
        SELECT DISTINCT LOWER(u.email) AS email
          FROM {role_assignments} ra
          JOIN {context} ctx ON ctx.id = ra.contextid
          JOIN {user} u ON u.id = ra.userid
         WHERE ctx.contextlevel = :courselevel
           AND ctx.instanceid $csql
           AND ra.roleid $rsql
           AND u.deleted = 0
           AND u.suspended = 0
           AND u.email <> ''
    ";

    $emails = $DB->get_fieldset_sql($sql, $params);
    $emails = array_values(array_unique(array_filter($emails)));

    sort($emails);

    return $emails;
}

// ---------------------------------------------------------------------
// Manejo de acciones (guardar / eliminar / seleccionar regla).
// ---------------------------------------------------------------------

$ruleid = optional_param('ruleid', 0, PARAM_INT); // Regla actual (0 = nueva).
$op     = optional_param('op', '', PARAM_ALPHA);  // save | delete
$open   = optional_param('open', 0, PARAM_BOOL);  // 1 = abrir modal

$basepath = '/local/mai/notificaciones/index.php';
$baseurl  = new moodle_url($basepath);

// Borrado de regla.
if ($op === 'delete' && $ruleid > 0 && confirm_sesskey()) {
    $DB->delete_records('local_mai_notif_rules', ['id' => $ruleid]);
    redirect($baseurl, 'Regla eliminada correctamente.', 2);
}

// Guardar regla (crear o actualizar).
if ($op === 'save' && confirm_sesskey()) {
    $data = new stdClass();

    $data->id        = $ruleid > 0 ? $ruleid : null;
    $data->name      = required_param('name', PARAM_TEXT);
    $data->enabled   = optional_param('enabled', 0, PARAM_BOOL) ? 1 : 0;

    $data->programid = optional_param('programid', 0, PARAM_INT);
    $data->termid    = optional_param('termid', 0, PARAM_INT);

    // scopecategoryid (categoría más profunda seleccionada, cualquier nivel).
    $scopecategoryid = optional_param('scopecategoryid', 0, PARAM_INT);

    // Modos explícitos de monitoreo.
    $monitor_all_program = optional_param('monitor_all_program', 0, PARAM_BOOL) ? 1 : 0;
    $monitor_all_term    = optional_param('monitor_all_term', 0, PARAM_BOOL) ? 1 : 0;

    // Cursos visibles seleccionados.
    $monitored_arr = optional_param_array('monitored_courses', [], PARAM_INT);
    $monitored_arr = array_values(array_unique(array_filter(array_map('intval', $monitored_arr))));

    if ($monitor_all_program) {
        $data->termid = 0;
        $monitored_arr = [];
        $data->monitored_courses = '';
    } else if ($monitor_all_term) {
        if ((int)$data->termid <= 0) {
            $monitor_all_term = 0;
        }
        $monitored_arr = [];
        $data->monitored_courses = '';
    } else {
        if (empty($monitored_arr) && (int)$scopecategoryid > 0) {
            $monitored_arr = local_mai_notif_get_visible_courses_for_category_scope((int)$scopecategoryid);
        }
        $data->monitored_courses = implode(',', $monitored_arr);
    }

    // Reportes.
    $data->reportenabled     = optional_param('reportenabled', 0, PARAM_BOOL) ? 1 : 0;
    $data->report_frequency  = optional_param('report_frequency', 'weekly', PARAM_ALPHA);
    $data->report_format     = optional_param('report_format', 'pdf', PARAM_ALPHA);
    $data->report_recipients = optional_param('report_recipients', '', PARAM_RAW_TRIMMED);
    $data->report_template   = optional_param('report_template', '', PARAM_RAW);

    // Alertas.
    $data->alertsenabled          = optional_param('alertsenabled', 0, PARAM_BOOL) ? 1 : 0;
    $data->alert_days_inactive    = optional_param('alert_days_inactive', 7, PARAM_INT);
    $data->alert_group_inactivity = optional_param('alert_group_inactivity', 50, PARAM_INT);

    $data->alert_student_message  = optional_param('alert_student_message', '', PARAM_RAW);
    $data->alert_coord_message    = optional_param('alert_coord_message', '', PARAM_RAW);

    // Canales de alerta.
    $alert_channels_arr = [];
    if (!empty($_POST['alert_channels']) && is_array($_POST['alert_channels'])) {
        foreach ($_POST['alert_channels'] as $ch) {
            $ch = clean_param($ch, PARAM_ALPHA); // email | internal
            if ($ch !== '') {
                $alert_channels_arr[] = $ch;
            }
        }
    }
    $data->alert_channels = implode(',', $alert_channels_arr);

    // Automatización de destinatarios (docentes) por alcance/cursos.
    $effectivecourseids = local_mai_notif_get_effective_courseids(
        (int)$data->programid,
        (int)$data->termid,
        (int)$scopecategoryid,
        $monitored_arr
    );

    $teacheremails = local_mai_notif_get_teacher_emails_for_courses($effectivecourseids);
    $data->alert_recipients = implode(',', $teacheremails);

    // Campos de control de ejecución.
    if (empty($data->id)) {
        $data->last_report_sent    = 0;
        $data->last_alerts_checked = 0;
        $data->timecreated         = time();
        $data->timemodified        = time();
        $data->id                  = $DB->insert_record('local_mai_notif_rules', $data);
    } else {
        $data->timemodified = time();
        $DB->update_record('local_mai_notif_rules', $data);
    }

    // CAMBIO CLAVE: al guardar se cierra el modal (redirigimos al listado sin open=1).
    redirect($baseurl, 'Regla guardada correctamente.', 2);
}

// ---------------------------------------------------------------------
// Carga de datos para la vista.
// ---------------------------------------------------------------------

$pagetitle = 'Programación alertas';

$PAGE->set_url($baseurl);
$PAGE->set_context($systemcontext);
$PAGE->set_pagelayout('report');
$PAGE->set_title($pagetitle);
$PAGE->set_heading($pagetitle);

$PAGE->requires->jquery();

// 1) Cargar todas las reglas.
$rules = $DB->get_records('local_mai_notif_rules', null, 'programid ASC, termid ASC, name ASC');

// 2) Categorías.
$cats = $DB->get_records('course_categories', null, 'parent ASC, name ASC', 'id, name, parent, visible');
$catsbyid = $cats;

// 2.1) Calcular profundidad.
$depthbyid = [];
foreach ($cats as $cat) {
    $depth = 0;
    $parentid = $cat->parent;
    while ($parentid && isset($cats[$parentid]) && $depth < 10) {
        $depth++;
        $parentid = $cats[$parentid]->parent;
    }
    $depthbyid[$cat->id] = $depth;
}

// 2.2) Estructuras para selects jerárquicos (solo visibles).
$level1cats       = [];
$level2bycat1     = [];
$programsbylevel2 = [];
$termsbyprogram   = [];

foreach ($cats as $cat) {
    $depth = $depthbyid[$cat->id] ?? 0;

    if (empty($cat->visible)) {
        continue;
    }

    if ($depth === 0) {
        $level1cats[$cat->id] = $cat;
    } else if ($depth === 1) {
        $parentid = (int)$cat->parent;
        if (!isset($level2bycat1[$parentid])) {
            $level2bycat1[$parentid] = [];
        }
        $level2bycat1[$parentid][] = [
            'id'   => (int)$cat->id,
            'name' => $cat->name
        ];
    } else if ($depth === 2) {
        $parentid = (int)$cat->parent;
        if (!isset($programsbylevel2[$parentid])) {
            $programsbylevel2[$parentid] = [];
        }
        $programsbylevel2[$parentid][] = [
            'id'   => (int)$cat->id,
            'name' => $cat->name
        ];
    } else if ($depth === 3) {
        $parentid = (int)$cat->parent;
        if (!isset($termsbyprogram[$parentid])) {
            $termsbyprogram[$parentid] = [];
        }
        $termsbyprogram[$parentid][] = [
            'id'   => (int)$cat->id,
            'name' => $cat->name
        ];
    }
}

// 3) Cursos visibles.
$courses = $DB->get_records_select(
    'course',
    'id <> 1 AND visible = 1',
    null,
    'fullname ASC',
    'id, fullname, shortname, category'
);

$allcourseslist = [];
$coursemap      = []; // id => fullname
$coursesbyscope = []; // cursos por CUALQUIER categoría (nivel 1..4) incluyendo descendientes.

foreach ($courses as $c) {
    $catid = (int)$c->category;

    if (!isset($catsbyid[$catid]) || empty($catsbyid[$catid]->visible)) {
        continue;
    }

    $coursemap[(int)$c->id] = $c->fullname;

    $allcourseslist[] = [
        'id'       => (int)$c->id,
        'name'     => $c->fullname,
        'category' => $catid
    ];

    $tmpcat = $catid;
    $loopguard = 0;

    while ($tmpcat && isset($catsbyid[$tmpcat]) && $loopguard < 12) {
        if (!empty($catsbyid[$tmpcat]->visible)) {
            if (!isset($coursesbyscope[$tmpcat])) {
                $coursesbyscope[$tmpcat] = [];
            }
            $coursesbyscope[$tmpcat][] = [
                'id'   => (int)$c->id,
                'name' => $c->fullname
            ];
        }
        $tmpcat = (int)$catsbyid[$tmpcat]->parent;
        $loopguard++;
    }
}

// Deduplicar.
foreach ($coursesbyscope as $cid => $list) {
    $seen = [];
    $uniq = [];
    foreach ($list as $it) {
        $iid = (int)$it['id'];
        if (isset($seen[$iid])) continue;
        $seen[$iid] = true;
        $uniq[] = $it;
    }
    $coursesbyscope[$cid] = $uniq;
}

// 5) Config global.
$config = get_config('local_mai');

$default_report_template = $config->report_template ?? '
<div style="font-family:system-ui,Arial,sans-serif;max-width:620px;margin:0 auto;">
  <h2 style="margin:0 0 8px;color:#111827;font-size:18px;">Reporte automático MAI</h2>
  <p style="margin:0 0 10px;color:#4b5563;font-size:13px;">Resumen de participación del periodo.</p>
  <ul style="margin:0 0 12px 18px;padding:0;font-size:13px;color:#111827;">
    <li><strong>Estudiantes activos:</strong> {{active}}</li>
    <li><strong>Estudiantes inactivos:</strong> {{inactive}}</li>
    <li><strong>Cursos monitoreados:</strong> {{courses}}</li>
  </ul>
  <p style="margin:0;font-size:11px;color:#9ca3af;">El detalle por curso se adjunta en el reporte PDF/Excel.</p>
</div>';

$default_student_msg = $config->alert_student_message
    ?? '{{fullname}}, te invitamos a continuar tus actividades en la plataforma. Tu progreso es importante.';

$default_coord_msg = $config->alert_coord_message
    ?? 'Se ha detectado un grupo con alta inactividad. Te sugerimos revisar las actividades y contactar a los estudiantes.';

// 6) Determinar regla actual (solo para apertura server-side con open=1).
$current = new stdClass();

if ($ruleid > 0 && isset($rules[$ruleid])) {
    $current = $rules[$ruleid];
} else {
    $current->id                      = 0;
    $current->name                    = '';
    $current->enabled                 = 1;
    $current->programid               = 0;
    $current->termid                  = 0;
    $current->monitored_courses       = '';
    $current->reportenabled           = 1;
    $current->report_frequency        = 'weekly';
    $current->report_format           = 'pdf';
    $current->report_recipients       = '';
    $current->report_template         = $default_report_template;
    $current->alertsenabled           = 1;
    $current->alert_days_inactive     = 7;
    $current->alert_group_inactivity  = 50;
    $current->alert_recipients        = '';
    $current->alert_student_message   = $default_student_msg;
    $current->alert_coord_message     = $default_coord_msg;
    $current->alert_channels          = 'internal';
}

// Cursos ya guardados.
$current_monitored_courses = [];
if (!empty($current->monitored_courses)) {
    $current_monitored_courses = array_filter(
        array_map('intval', explode(',', $current->monitored_courses))
    );
}

// 6.1) Calcular categoría y nivel preseleccionados.
$current_programid = (int)$current->programid;
$current_termid    = (int)$current->termid;
$current_level2id  = 0;
$current_cat1id    = 0;

if ($current_termid && isset($catsbyid[$current_termid])) {
    $termcat = $catsbyid[$current_termid];
    $current_programid = (int)$termcat->parent;
}

if ($current_programid && isset($catsbyid[$current_programid])) {
    $progcat = $catsbyid[$current_programid];
    $current_level2id = (int)$progcat->parent;

    if ($current_level2id && isset($catsbyid[$current_level2id])) {
        $level2cat = $catsbyid[$current_level2id];
        $current_cat1id = (int)$level2cat->parent;
    }
}

$initial_monitor_all_program = (!empty($current_programid) && empty($current_termid) && empty($current_monitored_courses)) ? 1 : 0;
$initial_monitor_all_term    = (!empty($current_termid) && empty($current_monitored_courses)) ? 1 : 0;

$initial_scopecategoryid = 0;
if (!empty($current_termid)) {
    $initial_scopecategoryid = (int)$current_termid;
} elseif (!empty($current_programid)) {
    $initial_scopecategoryid = (int)$current_programid;
} elseif (!empty($current_level2id)) {
    $initial_scopecategoryid = (int)$current_level2id;
} elseif (!empty($current_cat1id)) {
    $initial_scopecategoryid = (int)$current_cat1id;
}

function local_mai_notif_cat_name($catsbyid, $id) {
    if (empty($id)) {
        return 'Todos';
    }
    return isset($catsbyid[$id]) ? $catsbyid[$id]->name : ('ID ' . $id);
}

/**
 * Resuelve cursos monitoreados (IDs y nombres) para la tabla.
 */
function local_mai_notif_resolve_rule_courses(stdClass $r, array $coursesbyscope, array $allcourseslist, array $coursemap): array {
    $ids = [];
    $names = [];

    if (!empty($r->monitored_courses)) {
        $raw = array_unique(array_filter(array_map('intval', explode(',', $r->monitored_courses))));
        foreach ($raw as $cid) {
            if (!empty($coursemap[$cid])) {
                $ids[] = (int)$cid;
                $names[] = $coursemap[$cid];
            }
        }
        return ['ids' => $ids, 'names' => $names];
    }

    if (!empty($r->termid) && isset($coursesbyscope[(int)$r->termid])) {
        foreach ($coursesbyscope[(int)$r->termid] as $it) {
            $ids[] = (int)$it['id'];
            $names[] = (string)$it['name'];
        }
        return ['ids' => $ids, 'names' => $names];
    }

    if (!empty($r->programid) && isset($coursesbyscope[(int)$r->programid])) {
        foreach ($coursesbyscope[(int)$r->programid] as $it) {
            $ids[] = (int)$it['id'];
            $names[] = (string)$it['name'];
        }
        return ['ids' => $ids, 'names' => $names];
    }

    foreach ($allcourseslist as $it) {
        $ids[] = (int)$it['id'];
        $names[] = (string)$it['name'];
    }

    return ['ids' => $ids, 'names' => $names];
}

// Para edición sin scope (cuando no hay program/term pero sí hay monitored_courses):
$overrideCourseList = [];
if (!empty($current_monitored_courses)) {
    foreach ($current_monitored_courses as $cid) {
        if (!empty($coursemap[$cid])) {
            $overrideCourseList[] = ['id' => (int)$cid, 'name' => (string)$coursemap[$cid]];
        }
    }
}

echo $OUTPUT->header();

echo '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer" />';

echo '<link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css" />';
echo '<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>';
echo '<link rel="stylesheet" href="../styles/notificaciones.css" />';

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
?>

<div class="local-mai-notif-wrapper">
    <p class="local-mai-notif-intro">
        Administra configuraciones para el envío automático de alertas de actividad.
    </p>

    <div class="local-mai-rules-list">
        <div class="local-mai-rules-header">
            <div>
                <!-- CAMBIO: ahora abre modal por JS (sin recargar). Tiene fallback open=1 -->
                <a href="<?php echo (new moodle_url($basepath, ['open' => 1]))->out(false); ?>"
                   class="btn-secondary js-mai-add-rule">
                    <i class="fa fa-plus"></i> Agregar configuración
                </a>
            </div>
        </div>

        <?php if (!empty($rules)) : ?>
            <table class="local-mai-rules-table" id="local-mai-rules-table">
                <thead>
                <tr>
                    <th>Nombre</th>
                    <th>Programa</th>
                    <th>Cuatrimestre</th>
                    <th>Cursos monitoreados</th>
                    <th>Reportes</th>
                    <th>Alertas</th>
                    <th>Estado</th>
                    <th style="width:160px;">Acciones</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rules as $r): ?>
                    <?php
                    $resolved = local_mai_notif_resolve_rule_courses($r, $coursesbyscope, $allcourseslist, $coursemap);
                    $coursenames_for_rule = $resolved['names'];

                    $maxbadges = 10;
                    $firstbadges = array_slice($coursenames_for_rule, 0, $maxbadges);
                    $restbadges  = array_slice($coursenames_for_rule, $maxbadges);
                    ?>
                    <tr>
                        <td><?php echo format_string($r->name); ?></td>
                        <td><?php echo s(local_mai_notif_cat_name($catsbyid, $r->programid)); ?></td>
                        <td><?php echo s(local_mai_notif_cat_name($catsbyid, $r->termid)); ?></td>

                        <td>
                            <?php if (!empty($coursenames_for_rule)) : ?>
                                <div class="mai-course-badges">
                                    <?php foreach ($firstbadges as $nm): ?>
                                        <span class="mai-course-badge" title="<?php echo s($nm); ?>">
                                            <?php echo s($nm); ?>
                                        </span>
                                    <?php endforeach; ?>
                                </div>

                                <?php if (!empty($restbadges)) : ?>
                                    <details class="mai-course-details">
                                        <summary>Ver más cursos</summary>
                                        <div class="mai-course-morebox">
                                            <div class="mai-course-badges">
                                                <?php foreach ($restbadges as $nm): ?>
                                                    <span class="mai-course-badge" title="<?php echo s($nm); ?>">
                                                        <i class="fa-solid fa-book-open"></i>
                                                        <?php echo s($nm); ?>
                                                    </span>
                                                <?php endforeach; ?>
                                            </div>
                                        </div>
                                    </details>
                                <?php endif; ?>
                            <?php else: ?>
                                <span style="color:#6b7280;font-size:.78rem;">Sin cursos visibles en el alcance</span>
                            <?php endif; ?>
                        </td>

                        <td>
                            <span class="local-mai-badge <?php echo $r->reportenabled ? 'local-mai-badge-on' : 'local-mai-badge-off'; ?>">
                                <?php echo $r->reportenabled ? 'Activa' : 'Inactiva'; ?>
                            </span>
                        </td>
                        <td>
                            <span class="local-mai-badge <?php echo $r->alertsenabled ? 'local-mai-badge-on' : 'local-mai-badge-off'; ?>">
                                <?php echo $r->alertsenabled ? 'Activa' : 'Inactiva'; ?>
                            </span>
                        </td>
                        <td>
                            <span class="local-mai-badge <?php echo $r->enabled ? 'local-mai-badge-on' : 'local-mai-badge-off'; ?>">
                                <?php echo $r->enabled ? 'Activa' : 'Inactiva'; ?>
                            </span>
                        </td>

                                    <td class="local-mai-rule-actions">
    <a href="<?php echo (new moodle_url($basepath, ['open'=>1,'ruleid'=>(int)$r->id]))->out(false); ?>"
       class="js-mai-edit-rule"
       data-ruleid="<?php echo (int)$r->id; ?>">
        <i class="fa-solid fa-pen-to-square"></i> Editar
    </a>

    <a href="#"
       class="js-mai-rule-logs"
       data-ruleid="<?php echo (int)$r->id; ?>">
        <i class="fa-solid fa-clipboard-list"></i> Logs
    </a>

    <a href="<?php echo (new moodle_url($basepath, ['ruleid'=>(int)$r->id,'op'=>'delete','sesskey'=>sesskey()]))->out(false); ?>"
       onclick="return confirm('¿Seguro que deseas eliminar esta regla?');">
        <i class="fa-solid fa-trash"></i> Eliminar
    </a>
</td>


                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="local-mai-rules-note">
                Aún no hay alertas configuradas.
            </p>
        <?php endif; ?>
    </div>
</div>

<?php
$level2json      = json_encode($level2bycat1, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$programsjson    = json_encode($programsbylevel2, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$termsjson       = json_encode($termsbyprogram, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$coursesbyscopejson = json_encode($coursesbyscope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$preselectedjson = json_encode(array_values($current_monitored_courses), JSON_NUMERIC_CHECK);
$overrideCoursesJson = json_encode($overrideCourseList, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$ajaxurl  = (new moodle_url('/local/mai/notificaciones/ajax.php'))->out(false);
?>

<div id="mai-fullscreen-modal" class="mai-modal-overlay<?php echo $open ? ' mai-modal-visible' : ''; ?>">
    <div class="mai-modal-dialog">
        <div class="mai-modal-header">
            <div class="mai-modal-header-left">
                <div class="mai-modal-header-title" id="mai-modal-title">
                    <?php echo $current->id ? 'Editar regla de notificaciones MAI' : 'Nueva configuración'; ?>
                </div>
            </div>
            <div>
                <!-- CAMBIO: cierre por JS (fallback a listado) -->
                <a href="<?php echo $baseurl->out(false); ?>" class="mai-modal-close-link js-mai-modal-close">
                    Cerrar
                </a>
            </div>
        </div>

        <div class="mai-modal-body">
            <form id="mai-notif-form" method="post" action="<?php echo $baseurl->out(false); ?>">
                <input type="hidden" name="sesskey" value="<?php echo sesskey(); ?>">
                <input type="hidden" name="op" value="save">
                <input type="hidden" name="ruleid" id="ruleid" value="<?php echo (int)$current->id; ?>">

                <input type="hidden" name="scopecategoryid" id="scopecategoryid" value="<?php echo (int)$initial_scopecategoryid; ?>">

                <div class="mai-steps">
                    <button type="button" class="mai-step-btn" data-step="1">Configuración general</button>
                    <button type="button" class="mai-step-btn" data-step="2">Reportes personal interno</button>
                    <button type="button" class="mai-step-btn" data-step="3">Alertas</button>
                </div>

                <div class="mai-step" id="mai-step-1">
                    <div class="mai-fields-grid">
                        <div class="mai-field-group mai-field-full">
                            <label class="mai-field-label" for="name">Nombre de la configuración</label>
                            <input type="text"
                                   name="name"
                                   id="name"
                                   value="<?php echo s($current->name); ?>"
                                   placeholder="Ej. Doctorado / Programa / 7mo cuatrimestre">
                            <div class="mai-field-help">Nombre identificador de la regla.</div>
                        </div>

                        <div class="mai-field-group">
                            <label class="mai-field-label" for="catlevel1">Categoría</label>
                            <select id="catlevel1">
                                <option value="0"<?php echo empty($current_cat1id) ? ' selected' : ''; ?>>Selecciona</option>
                                <?php foreach ($level1cats as $cat1): ?>
                                    <option value="<?php echo (int)$cat1->id; ?>" <?php echo ($current_cat1id == $cat1->id) ? ' selected' : ''; ?>>
                                        <?php echo s($cat1->name); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div class="mai-field-help">Primer nivel de la estructura académica.</div>
                        </div>

                        <div class="mai-field-group">
                            <label class="mai-field-label" for="catlevel2">Nivel</label>
                            <select id="catlevel2">
                                <option value="0">Selecciona</option>
                            </select>
                        </div>

                        <div class="mai-field-group">
                            <label class="mai-field-label" for="programid">Programa académico</label>
                            <select name="programid" id="programid">
                                <option value="0">Selecciona</option>
                            </select>
                            <div class="mai-field-help">
                                Puedes bajar de nivel para acotar el alcance (selecciona hasta donde necesites).
                            </div>
                        </div>

                        <div class="mai-field-group">
                            <label class="mai-field-label" for="termid">Cuatrimestre</label>
                            <select name="termid" id="termid">
                                <option value="0">Selecciona</option>
                            </select>
                            <div class="mai-field-help">
                                Si el nivel elegido no tiene cursos directos, se incluyen los de subcategorías (descendientes).
                            </div>
                        </div>

                        <div class="mai-field-group mai-field-full">
                            <label class="mai-field-label" for="monitored_courses">Cursos monitoreados (solo visibles)</label>
                            <select name="monitored_courses[]" id="monitored_courses" multiple size="7">
                                <!-- Se llena por JS según el alcance -->
                            </select>

                            <div class="mai-inline" style="margin-top:10px;">
                                <label class="mai-chip" title="Monitorea todos los cursos del programa, ignorando cuatrimestre y selección manual.">
                                    <input type="checkbox" name="monitor_all_program" id="monitor_all_program" value="1"
                                        <?php echo $initial_monitor_all_program ? 'checked' : ''; ?>>
                                    Monitorear todos los cursos del programa académico
                                </label>

                                <label class="mai-chip" title="Monitorea todos los cursos del cuatrimestre seleccionado, sin seleccionar manualmente.">
                                    <input type="checkbox" name="monitor_all_term" id="monitor_all_term" value="1"
                                        <?php echo $initial_monitor_all_term ? 'checked' : ''; ?>>
                                    Monitorear todos los cursos del cuatrimestre
                                </label>
                            </div>

                            <div class="mai-field-help" style="color:red;">
                                Si no seleccionas cursos, se tomarán automáticamente del alcance (categoría elegida).
                            </div>

                            <div id="mai-scope-summary" class="mai-scope-box" style="margin-top:10px;">
                                <div>
                                    <div class="mai-scope-title" id="mai-scope-title">Alcance actual</div>
                                    <p class="mai-scope-desc" id="mai-scope-desc">Selecciona una categoría en cualquier nivel para ver el alcance.</p>
                                    <div class="mai-scope-warning" id="mai-scope-warn" style="display:none;"></div>
                                </div>
                                <div class="mai-scope-pill" id="mai-scope-pill">0 cursos</div>
                            </div>
                        </div>

                        <div class="mai-field-group">
                            <label class="mai-field-label" for="enabled">Estado de la regla</label>
                            <div>
                                <label>
                                    <input type="checkbox" name="enabled" id="enabled" value="1" <?php echo !empty($current->enabled) ? 'checked' : ''; ?>>
                                    Regla activa
                                </label>
                            </div>
                        </div>
                    </div>

                    <div class="mai-step-nav">
                        <button type="button" class="btn-secondary mai-next-step">Siguiente</button>
                    </div>
                </div>

                <div class="mai-step" id="mai-step-2">
                    <div class="mai-fields-grid">
                        <div class="mai-field-group">
                            <label class="mai-field-label" for="reportenabled">Envío automatizado</label>
                            <div>
                                <label>
                                    <input type="checkbox" name="reportenabled" id="reportenabled" value="1" <?php echo !empty($current->reportenabled) ? 'checked' : ''; ?>>
                                    Habilitar reportes automáticos
                                </label>
                            </div>
                        </div>

                        <div class="mai-field-group">
                            <label class="mai-field-label" for="report_frequency">Frecuencia de envío</label>
                            <select name="report_frequency" id="report_frequency">
                                <option value="daily" <?php echo $current->report_frequency === 'daily' ? 'selected' : ''; ?>>Diaria</option>
                                <option value="weekly" <?php echo $current->report_frequency === 'weekly' ? 'selected' : ''; ?>>Semanal</option>
                                <option value="monthly" <?php echo $current->report_frequency === 'monthly' ? 'selected' : ''; ?>>Mensual</option>
                            </select>
                        </div>

                        <div class="mai-field-group mai-field-full">
                            <label class="mai-field-label" for="report_recipients">Destinatarios del reporte</label>
                            <textarea name="report_recipients" id="report_recipients" rows="3"
                                      placeholder="correo1@dominio.com, correo2@dominio.com"><?php echo s($current->report_recipients ?? ''); ?></textarea>
                            <div class="mai-field-help">Correos separados por coma.</div>
                        </div>

                        <div class="mai-field-group">
                            <label class="mai-field-label">Formato del adjunto</label>
                            <div class="mai-inline">
                                <label class="mai-chip">
                                    <input type="radio" name="report_format" value="xlsx" <?php echo $current->report_format === 'xlsx' ? 'checked' : ''; ?>>
                                    Excel (.xlsx)
                                </label>
                                <label class="mai-chip">
                                    <input type="radio" name="report_format" value="pdf" <?php echo $current->report_format === 'pdf' ? 'checked' : ''; ?>>
                                    PDF (.pdf)
                                </label>
                            </div>
                        </div>

                        <div class="mai-field-group mai-field-full mai-report-template-editor">
                            <label class="mai-field-label" for="report_template">Plantilla de correo al coordinador</label>
                            <textarea name="report_template" id="report_template" rows="8"><?php echo $current->report_template ?: $default_report_template; ?></textarea>
                            <div class="mai-field-help">
                                Placeholders: <code>{{active}}</code>, <code>{{inactive}}</code>, <code>{{courses}}</code>.
                            </div>
                        </div>
                    </div>

                    <div class="mai-step-nav">
                        <button type="button" class="btn-light mai-prev-step">Anterior</button>
                        <button type="button" class="btn-secondary mai-next-step">Siguiente</button>
                    </div>
                </div>

                <div class="mai-step" id="mai-step-3">
                    <div class="mai-fields-grid">
                        <div class="mai-field-group">
                            <label class="mai-field-label" for="alertsenabled">Sistema de alertas</label>
                            <div>
                                <label>
                                    <input type="checkbox" name="alertsenabled" id="alertsenabled" value="1" <?php echo !empty($current->alertsenabled) ? 'checked' : ''; ?>>
                                    Habilitar alertas automáticas
                                </label>
                            </div>
                            <div class="mai-field-help">Aplica a los cursos definidos en la regla.</div>
                        </div>

                        <div class="mai-field-group">
                            <label class="mai-field-label" for="alert_days_inactive">Días sin ingresar (por estudiante)</label>
                            <input type="number" name="alert_days_inactive" id="alert_days_inactive" min="1" value="<?php echo (int)$current->alert_days_inactive; ?>">
                        </div>

                        <div class="mai-field-group">
                            <label class="mai-field-label" for="alert_group_inactivity">% de inactividad por grupo</label>
                            <input type="number" name="alert_group_inactivity" id="alert_group_inactivity" min="0" max="100" value="<?php echo (int)$current->alert_group_inactivity; ?>">
                            <div class="mai-field-help">Porcentaje mínimo de inactivos para alerta de grupo.</div>
                        </div>

                        <div class="mai-field-group mai-field-full">
                            <label class="mai-field-label">Destinatarios automáticos (docentes)</label>

                            <div class="mai-auto-recipients-box">
                                <div style="display:flex;flex-direction:column;gap:2px;">
                                    <div style="font-weight:600;color:#111827;font-size:0.88rem;">
                                        Se calculan con base en el alcance de monitoreo
                                    </div>
                                    <div style="font-size:0.78rem;color:#6b7280;">
                                        Docentes con rol teacher/editingteacher en los cursos monitoreados.
                                    </div>
                                </div>

                                <div class="mai-recipient-pill">
                                    <i class="fa-solid fa-user-group"></i>
                                    <span id="mai-alert-recipients-count">0</span>
                                    destinatarios
                                </div>
                            </div>

                            <input type="hidden" name="alert_recipients" id="alert_recipients" value="<?php echo s($current->alert_recipients ?? ''); ?>">
                        </div>

                        <div class="mai-field-group mai-field-full">
                            <label class="mai-field-label">Canales de notificación al estudiante</label>
                            <div class="mai-inline">
                                <label class="mai-chip">
                                    <input type="checkbox" name="alert_channels[]" id="ch_email" value="email" <?php echo (strpos($current->alert_channels ?? '', 'email') !== false) ? 'checked' : ''; ?>>
                                    Correo electrónico
                                </label>
                                <label class="mai-chip">
                                    <input type="checkbox" name="alert_channels[]" id="ch_internal" value="internal" <?php echo (strpos($current->alert_channels ?? 'internal', 'internal') !== false) ? 'checked' : ''; ?>>
                                    Mensaje interno
                                </label>
                            </div>
                        </div>

                        <div class="mai-field-group mai-field-full">
                            <label class="mai-field-label" for="alert_student_message">Mensaje para el estudiante</label>
                            <textarea name="alert_student_message" id="alert_student_message" rows="4"><?php echo $current->alert_student_message ?: $default_student_msg; ?></textarea>
                            <div class="mai-field-help">Puedes usar <code>{{fullname}}</code>.</div>
                        </div>

                        <div class="mai-field-group mai-field-full">
                            <label class="mai-field-label" for="alert_coord_message">Mensaje para coordinador/tutor</label>
                            <textarea name="alert_coord_message" id="alert_coord_message" rows="4"><?php echo $current->alert_coord_message ?: $default_coord_msg; ?></textarea>
                        </div>
                    </div>

                    <div class="mai-step-nav">
                        <button type="button" class="btn-light mai-prev-step">Anterior</button>
                        <button type="submit" class="btn-primary">
                            <i class="fa fa-save"></i>
                            <span id="mai-submit-label"><?php echo $current->id ? 'Actualizar configuración' : 'Crear configuración'; ?></span>
                        </button>
                    </div>
                </div>

            </form>
        </div>
    </div>
</div>
<div id="mai-logs-modal" class="mai-modal-overlay">
  <div class="mai-modal-dialog" style="max-width:980px;">
    <div class="mai-modal-header">
      <div class="mai-modal-header-left">
        <div class="mai-modal-header-title" id="mai-logs-title">
          Logs de la regla
        </div>
      </div>
      <div>
        <a href="#" class="mai-modal-close-link js-mai-logs-close">Cerrar</a>
      </div>
    </div>

    <div class="mai-modal-body">
      <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:10px;">
        <div class="mai-chip" style="display:flex;gap:8px;align-items:center;">
          <i class="fa-solid fa-filter"></i>
          <select id="mai-logs-filter" style="border:none;background:transparent;outline:none;">
            <option value="all">Todos</option>
            <option value="alerta_estudiante">Alertas a estudiantes</option>
            <option value="reporte">Reportes</option>
          </select>
        </div>

        <div class="mai-chip" style="display:flex;gap:8px;align-items:center;">
          <i class="fa-solid fa-list"></i>
          <select id="mai-logs-limit" style="border:none;background:transparent;outline:none;">
            <option value="100">Últimos 100</option>
            <option value="300" selected>Últimos 300</option>
            <option value="800">Últimos 800</option>
            <option value="1500">Últimos 1500</option>
          </select>
        </div>

        <button type="button" class="btn-secondary" id="mai-logs-refresh">
          <i class="fa-solid fa-rotate"></i> Recargar
        </button>

        <span id="mai-logs-meta" style="color:#6b7280;font-size:.85rem;"></span>
      </div>

      <div style="overflow:auto;">
        <table id="mai-logs-table" class="local-mai-rules-table" style="width:100%;">
          <thead>
            <tr>
              <th>Fecha</th>
              <th>Tarea</th>
              <th>Tipo</th>
              <th>Destinatario</th>
              <th>Email</th>
              <th>Estado</th>
              <th>Detalle</th>
            </tr>
          </thead>
          <tbody></tbody>
        </table>
      </div>

      <div id="mai-logs-empty" style="display:none;margin-top:10px;color:#6b7280;">
        No hay logs para esta regla (o no existen en task_log).
      </div>
    </div>
  </div>
</div>

<script>
(function($) {
    $(function() {
        var $tbl = $('#local-mai-rules-table');
        if ($tbl.length) {
            $tbl.DataTable({
                paging: true,
                searching: true,
                info: true,
                lengthChange: false,
                ordering: true,
                order: [[0, 'asc']],
                autoWidth: false,
                language: {
                    emptyTable: "No hay reglas registradas",
                    info: "Mostrando _START_ a _END_ de _TOTAL_ reglas",
                    infoEmpty: "Mostrando 0 a 0 de 0 reglas",
                    infoFiltered: "(filtrado de _MAX_ reglas en total)",
                    loadingRecords: "Cargando...",
                    processing: "Procesando...",
                    search: "Buscar:",
                    zeroRecords: "No se encontraron resultados",
                    paginate: { next: "Siguiente", previous: "Anterior" }
                }
            });
        }
    });

    var level2ByCat1       = <?php echo $level2json; ?>         || {};
    var programsByLevel2   = <?php echo $programsjson; ?>       || {};
    var termsByProgram     = <?php echo $termsjson; ?>          || {};

    var coursesByScope     = <?php echo $coursesbyscopejson; ?> || {};
    var preselectedCourses = <?php echo $preselectedjson; ?>    || [];

    // Cuando no hay scope seleccionado (cat/program/term=0) pero sí hay cursos guardados, usamos override.
    var overrideCourseList = <?php echo $overrideCoursesJson; ?> || [];

    var initialCat1    = <?php echo (int)$current_cat1id; ?>;
    var initialLevel2  = <?php echo (int)$current_level2id; ?>;
    var initialProgram = <?php echo (int)$current_programid; ?>;
    var initialTerm    = <?php echo (int)$current_termid; ?>;

    var initialMonitorAllProgram = <?php echo (int)$initial_monitor_all_program; ?>;
    var initialMonitorAllTerm    = <?php echo (int)$initial_monitor_all_term; ?>;

    var initialScopeCategoryId   = <?php echo (int)$initial_scopecategoryid; ?>;

    var ajaxUrl = <?php echo json_encode($ajaxurl); ?>;
    var sesskey = <?php echo json_encode(sesskey()); ?>;

    var defaultReportTemplate = <?php echo json_encode($default_report_template); ?>;
    var defaultStudentMsg     = <?php echo json_encode($default_student_msg); ?>;
    var defaultCoordMsg       = <?php echo json_encode($default_coord_msg); ?>;

    function isAllProgram() { return $('#monitor_all_program').is(':checked'); }
    function isAllTerm() { return $('#monitor_all_term').is(':checked'); }

    function openModal() {
        $('#mai-fullscreen-modal').addClass('mai-modal-visible');
        $('body').addClass('mai-modal-open');
        if (window.maiNotifWizard && typeof window.maiNotifWizard.showStep === 'function') {
            window.maiNotifWizard.showStep(1);
        }
    }

    function closeModal() {
        $('#mai-fullscreen-modal').removeClass('mai-modal-visible');
        $('body').removeClass('mai-modal-open');
    }

    function scopeCourseCount(catId) {
        catId = parseInt(catId, 10) || 0;
        if (!catId || !coursesByScope[catId]) return 0;
        return coursesByScope[catId].length;
    }

    function computeScopeCategoryId() {
        var termId    = parseInt($('#termid').val(), 10) || 0;
        var programId = parseInt($('#programid').val(), 10) || 0;
        var lvl2Id    = parseInt($('#catlevel2').val(), 10) || 0;
        var cat1Id    = parseInt($('#catlevel1').val(), 10) || 0;

        if (termId > 0) return termId;
        if (programId > 0) return programId;
        if (lvl2Id > 0) return lvl2Id;
        if (cat1Id > 0) return cat1Id;
        return 0;
    }

    function setScopeHidden() {
        var scopeId = computeScopeCategoryId();
        $('#scopecategoryid').val(scopeId);
        return scopeId;
    }

    function updateScopeSummary() {
        var scopeId = setScopeHidden();
        var selected  = ($('#monitored_courses').val() || []).length;

        var $title = $('#mai-scope-title');
        var $desc  = $('#mai-scope-desc');
        var $pill  = $('#mai-scope-pill');
        var $warn  = $('#mai-scope-warn');

        $warn.hide().text('');

        if (isAllProgram()) {
            var programId = parseInt($('#programid').val(), 10) || 0;
            var c = scopeCourseCount(programId);
            $title.text('Alcance: programa completo');
            if (programId <= 0) {
                $desc.text('Selecciona un programa para monitorear todos sus cursos.');
                $pill.text('0 cursos');
                $warn.show().text('Falta seleccionar el programa académico.');
            } else {
                $desc.text('Se monitorean todos los cursos visibles asociados al programa (incluye descendientes).');
                $pill.text(c + ' cursos');
            }
            return;
        }

        if (isAllTerm()) {
            var termId = parseInt($('#termid').val(), 10) || 0;
            $title.text('Alcance: cuatrimestre completo');
            if (termId <= 0) {
                $desc.text('Selecciona un cuatrimestre para monitorear todos sus cursos.');
                $pill.text('0 cursos');
                $warn.show().text('Falta seleccionar el cuatrimestre.');
            } else {
                var ct = scopeCourseCount(termId);
                $desc.text('Se monitorean todos los cursos visibles del cuatrimestre seleccionado (incluye descendientes).');
                $pill.text(ct + ' cursos');
            }
            return;
        }

        if (selected > 0) {
            $title.text('Alcance: selección manual');
            $desc.text('Se monitorean únicamente los cursos seleccionados.');
            $pill.text(selected + ' cursos');
            return;
        }

        if (scopeId > 0) {
            var cc = scopeCourseCount(scopeId);
            $title.text('Alcance: automático por categoría seleccionada');
            $desc.text('No se eligieron cursos; se tomarán los cursos del nivel seleccionado y sus subcategorías (descendientes).');
            $pill.text(cc + ' cursos');
            return;
        }

        if (overrideCourseList && overrideCourseList.length) {
            $title.text('Alcance: selección manual (sin categoría)');
            $desc.text('Esta regla tiene cursos guardados; puedes ajustar la selección aunque no exista una categoría preseleccionada.');
            $pill.text(overrideCourseList.length + ' cursos');
            return;
        }

        $title.text('Alcance actual');
        $desc.text('Selecciona una categoría en cualquier nivel (1 a 4) para cargar los cursos.');
        $pill.text('0 cursos');
    }

    function rebuildLevel2Options(cat1Id, keepValue) {
        cat1Id = parseInt(cat1Id, 10) || 0;
        var $lvl2  = $('#catlevel2');
        var prev = (typeof keepValue !== 'undefined') ? (parseInt(keepValue, 10) || 0) : (parseInt($lvl2.val(), 10) || 0);

        $lvl2.empty().append($('<option>', { value: 0, text: 'Selecciona' }));

        if (cat1Id > 0 && level2ByCat1[cat1Id]) {
            level2ByCat1[cat1Id].forEach(function(n) {
                $lvl2.append($('<option>', { value: n.id, text: n.name }));
            });
        }

        if (prev > 0 && $lvl2.find('option[value="' + prev + '"]').length) {
            $lvl2.val(String(prev));
        } else {
            $lvl2.val('0');
        }
    }

    function rebuildProgramOptions(level2Id, keepValue) {
        level2Id = parseInt(level2Id, 10) || 0;
        var $prog    = $('#programid');
        var prev = (typeof keepValue !== 'undefined') ? (parseInt(keepValue, 10) || 0) : (parseInt($prog.val(), 10) || 0);

        $prog.empty().append($('<option>', { value: 0, text: 'Selecciona' }));

        if (level2Id > 0 && programsByLevel2[level2Id]) {
            programsByLevel2[level2Id].forEach(function(p) {
                $prog.append($('<option>', { value: p.id, text: p.name }));
            });
        }

        if (prev > 0 && $prog.find('option[value="' + prev + '"]').length) {
            $prog.val(String(prev));
        } else {
            $prog.val('0');
        }
    }

    function rebuildTermOptions(programId, keepValue) {
        programId = parseInt(programId, 10) || 0;
        var $term = $('#termid');
        var prev = (typeof keepValue !== 'undefined') ? (parseInt(keepValue, 10) || 0) : (parseInt($term.val(), 10) || 0);

        $term.empty().append($('<option>', { value: 0, text: 'Selecciona' }));

        if (programId > 0 && termsByProgram[programId]) {
            termsByProgram[programId].forEach(function(t) {
                $term.append($('<option>', { value: t.id, text: t.name }));
            });
        }

        if (prev > 0 && $term.find('option[value="' + prev + '"]').length) {
            $term.val(String(prev));
        } else {
            $term.val('0');
        }

        if (isAllProgram()) {
            $term.val('0');
            $term.prop('disabled', true);
        } else {
            $term.prop('disabled', false);
        }
    }

    function rebuildCourseOptions() {
        var $courses = $('#monitored_courses');

        if (isAllProgram()) {
            $courses.empty().append($('<option>', {
                value: '',
                text: 'Monitoreo por programa: se incluyen automáticamente todos los cursos',
                disabled: true
            })).prop('disabled', true);
            return;
        }

        if (isAllTerm()) {
            var termId = parseInt($('#termid').val(), 10) || 0;
            $courses.empty();
            if (termId <= 0) {
                $courses.append($('<option>', {
                    value: '',
                    text: 'Selecciona un cuatrimestre para aplicar “todos los cursos del cuatrimestre”',
                    disabled: true
                }));
            } else {
                $courses.append($('<option>', {
                    value: '',
                    text: 'Monitoreo por cuatrimestre: se incluyen automáticamente todos los cursos',
                    disabled: true
                }));
            }
            $courses.prop('disabled', true);
            return;
        }

        var scopeId = setScopeHidden();

        // CAMBIO CLAVE: si no hay scope pero sí hay cursos guardados, permitimos edición con overrideCourseList.
        if (scopeId <= 0) {
            if (overrideCourseList && overrideCourseList.length) {
                $courses.prop('disabled', false);
                $courses.empty();

                var selectedMap = {};
                (preselectedCourses || []).forEach(function(id){ selectedMap[parseInt(id,10)] = true; });

                overrideCourseList.forEach(function(c) {
                    var opt = $('<option>', { value: c.id, text: c.name });
                    if (selectedMap[c.id]) opt.prop('selected', true);
                    $courses.append(opt);
                });
                return;
            }

            $courses.empty().append($('<option>', {
                value: '',
                text: 'Selecciona una categoría en cualquier nivel para ver cursos',
                disabled: true
            })).prop('disabled', true);
            return;
        }

        $courses.prop('disabled', false);

        var currentSelected = ($courses.val() || []).map(function(v) { return parseInt(v, 10); });
        var baseSelected = currentSelected.length ? currentSelected : preselectedCourses;

        var selectedMap  = {};
        baseSelected.forEach(function(id) { selectedMap[id] = true; });

        var list = coursesByScope[scopeId] ? coursesByScope[scopeId].slice() : [];

        $courses.empty();

        if (!list.length) {
            $courses.append($('<option>', {
                value: '',
                text: 'No hay cursos visibles en este nivel ni en sus subcategorías',
                disabled: true
            }));
            return;
        }

        list.forEach(function(c) {
            var opt = $('<option>', { value: c.id, text: c.name });
            if (selectedMap[c.id]) { opt.prop('selected', true); }
            $courses.append(opt);
        });
    }

    function updateAlertRecipientsPreview() {
        var programId = parseInt($('#programid').val(), 10) || 0;
        var termId    = parseInt($('#termid').val(), 10) || 0;
        var scopeId   = setScopeHidden();

        var courseIds = ($('#monitored_courses').val() || []).map(function(v) {
            return parseInt(v, 10);
        }).filter(function(v){ return !!v; });

        if (isAllProgram()) {
            termId = 0;
            courseIds = [];
        }

        if (isAllTerm()) {
            courseIds = [];
        }

        var $hidden  = $('#alert_recipients');
        var $count   = $('#mai-alert-recipients-count');

        $count.text('0');
        if ($hidden.length) { $hidden.val(''); }

        if (programId <= 0 && termId <= 0 && scopeId <= 0 && courseIds.length === 0) {
            return;
        }

        $.ajax({
            method: 'POST',
            url: ajaxUrl,
            dataType: 'json',
            data: {
                action: 'alertrecipients_preview',
                sesskey: sesskey,
                programid: programId,
                termid: termId,
                scopecategoryid: scopeId,
                courseids: courseIds
            }
        }).done(function(resp) {
            if (!resp || !resp.success) {
                if ($hidden.length) { $hidden.val(''); }
                $count.text('0');
                return;
            }
            var emails = resp.emails || [];
            if ($hidden.length) { $hidden.val(emails.join(', ')); }
            $count.text(emails.length);
        }).fail(function() {
            if ($hidden.length) { $hidden.val(''); }
            $count.text('0');
        });
    }

    function applyMonitorModeRules() {
        if (isAllProgram()) {
            $('#monitor_all_term').prop('checked', false);
            $('#termid').val('0').prop('disabled', true);
        } else {
            $('#termid').prop('disabled', false);
        }
    }

    function initWizard() {
        var currentStep = 1;

        function showStep(n) {
            $('.mai-step').hide();
            $('#mai-step-' + n).show();
            $('.mai-step-btn').removeClass('active');
            $('.mai-step-btn[data-step="' + n + '"]').addClass('active');
            currentStep = n;
        }

        $('.mai-step-btn').on('click', function () {
            var step = parseInt($(this).data('step'), 10) || 1;
            showStep(step);
        });

        $('.mai-next-step').on('click', function () {
            if (currentStep < 3) { showStep(currentStep + 1); }
        });

        $('.mai-prev-step').on('click', function () {
            if (currentStep > 1) { showStep(currentStep - 1); }
        });

        showStep(1);

        window.maiNotifWizard = { showStep: showStep };
    }

    function initFormState() {
        $('#monitor_all_program').prop('checked', !!initialMonitorAllProgram);
        $('#monitor_all_term').prop('checked', !!initialMonitorAllTerm);

        $('#catlevel1').val(String(initialCat1 || 0));

        rebuildLevel2Options(initialCat1 || 0, initialLevel2 || 0);
        rebuildProgramOptions(initialLevel2 || 0, initialProgram || 0);
        rebuildTermOptions(initialProgram || 0, initialTerm || 0);

        applyMonitorModeRules();

        if (initialScopeCategoryId > 0) {
            $('#scopecategoryid').val(initialScopeCategoryId);
        } else {
            setScopeHidden();
        }

        rebuildCourseOptions();
        updateScopeSummary();
        updateAlertRecipientsPreview();
    }

    // Helpers para set de contenido en editores (TinyMCE / Atto fallback).
    function setEditorContent(id, html) {
        html = html || '';
        try {
            if (window.tinymce && typeof window.tinymce.get === 'function') {
                var ed = window.tinymce.get(id);
                if (ed) {
                    ed.setContent(html);
                    return;
                }
            }
        } catch (e) {}

        // fallback textarea
        $('#' + id).val(html);

        // Atto (best effort)
        try {
            if (window.M && M.editor_atto && M.editor_atto.instances && M.editor_atto.instances[id]) {
                var inst = M.editor_atto.instances[id];
                if (inst && inst.editor && typeof inst.editor.setHTML === 'function') {
                    inst.editor.setHTML(html);
                }
            }
        } catch (e2) {}
    }

    function resetFormToNew() {
        $('#mai-modal-title').text('Nueva configuración');
        $('#mai-submit-label').text('Crear configuración');

        $('#ruleid').val('0');
        $('#name').val('');
        $('#enabled').prop('checked', true);

        $('#monitor_all_program').prop('checked', false);
        $('#monitor_all_term').prop('checked', false);

        $('#catlevel1').val('0');
        rebuildLevel2Options(0, 0);
        rebuildProgramOptions(0, 0);
        rebuildTermOptions(0, 0);

        preselectedCourses = [];
        overrideCourseList = [];
        $('#monitored_courses').val([]);
        rebuildCourseOptions();

        $('#reportenabled').prop('checked', true);
        $('#report_frequency').val('weekly');
        $('input[name="report_format"][value="pdf"]').prop('checked', true);
        $('#report_recipients').val('');
        setEditorContent('report_template', defaultReportTemplate);

        $('#alertsenabled').prop('checked', true);
        $('#alert_days_inactive').val('7');
        $('#alert_group_inactivity').val('50');
        $('#alert_recipients').val('');
        $('#mai-alert-recipients-count').text('0');

        $('#ch_email').prop('checked', false);
        $('#ch_internal').prop('checked', true);

        setEditorContent('alert_student_message', defaultStudentMsg);
        setEditorContent('alert_coord_message', defaultCoordMsg);

        updateScopeSummary();
        updateAlertRecipientsPreview();
    }

    function applyRuleToForm(payload) {
        var r = (payload && payload.rule) ? payload.rule : null;
        var d = (payload && payload.derived) ? payload.derived : null;

        if (!r) return;

        $('#mai-modal-title').text('Editar regla de notificaciones MAI');
        $('#mai-submit-label').text('Actualizar configuración');

        $('#ruleid').val(String(r.id || 0));
        $('#name').val(r.name || '');
        $('#enabled').prop('checked', !!parseInt(r.enabled,10));

        $('#reportenabled').prop('checked', !!parseInt(r.reportenabled,10));
        $('#report_frequency').val(r.report_frequency || 'weekly');
        $('input[name="report_format"][value="pdf"]').prop('checked', (r.report_format === 'pdf'));
        $('input[name="report_format"][value="xlsx"]').prop('checked', (r.report_format === 'xlsx'));
        $('#report_recipients').val(r.report_recipients || '');
        setEditorContent('report_template', r.report_template || defaultReportTemplate);

        $('#alertsenabled').prop('checked', !!parseInt(r.alertsenabled,10));
        $('#alert_days_inactive').val(String(r.alert_days_inactive || 7));
        $('#alert_group_inactivity').val(String(r.alert_group_inactivity || 50));

        var channels = (r.alert_channels || '').toString();
        $('#ch_email').prop('checked', channels.indexOf('email') !== -1);
        $('#ch_internal').prop('checked', channels.indexOf('internal') !== -1 || channels === '');

        setEditorContent('alert_student_message', r.alert_student_message || defaultStudentMsg);
        setEditorContent('alert_coord_message', r.alert_coord_message || defaultCoordMsg);

        // Derivados jerárquicos.
        var cat1 = d ? parseInt(d.cat1id,10)||0 : 0;
        var lvl2 = d ? parseInt(d.level2id,10)||0 : 0;
        var prog = d ? parseInt(d.programid,10)||0 : (parseInt(r.programid,10)||0);
        var term = d ? parseInt(d.termid,10)||0 : (parseInt(r.termid,10)||0);

        $('#monitor_all_program').prop('checked', !!(d && parseInt(d.monitor_all_program,10)));
        $('#monitor_all_term').prop('checked', !!(d && parseInt(d.monitor_all_term,10)));

        $('#catlevel1').val(String(cat1 || 0));
        rebuildLevel2Options(cat1 || 0, lvl2 || 0);
        rebuildProgramOptions(lvl2 || 0, prog || 0);
        rebuildTermOptions(prog || 0, term || 0);

        applyMonitorModeRules();

        // Cursos
        preselectedCourses = (payload.monitored_ids || []).map(function(v){ return parseInt(v,10); }).filter(Boolean);
        overrideCourseList = payload.courses || [];

        $('#monitored_courses').val(preselectedCourses.map(String));
        rebuildCourseOptions();

        // recipients preview (y además el hidden se actualizará)
        updateScopeSummary();
        updateAlertRecipientsPreview();
    }

    $(function () {
        if ($('#mai-fullscreen-modal').length) {
            initFormState();

            // Handlers jerárquicos
            $('#catlevel1').on('change', function () {
                rebuildLevel2Options($(this).val(), 0);
                rebuildProgramOptions(0, 0);
                rebuildTermOptions(0, 0);

                $('#monitored_courses').val([]);
                preselectedCourses = [];
                overrideCourseList = [];
                rebuildCourseOptions();

                updateScopeSummary();
                updateAlertRecipientsPreview();
            });

            $('#catlevel2').on('change', function () {
                rebuildProgramOptions($(this).val(), 0);
                rebuildTermOptions(0, 0);

                $('#monitored_courses').val([]);
                preselectedCourses = [];
                overrideCourseList = [];
                rebuildCourseOptions();

                updateScopeSummary();
                updateAlertRecipientsPreview();
            });

            $('#programid').on('change', function () {
                rebuildTermOptions($(this).val(), 0);

                $('#monitored_courses').val([]);
                preselectedCourses = [];
                overrideCourseList = [];
                rebuildCourseOptions();

                updateScopeSummary();
                updateAlertRecipientsPreview();
            });

            $('#termid').on('change', function () {
                $('#monitored_courses').val([]);
                preselectedCourses = [];
                overrideCourseList = [];
                rebuildCourseOptions();

                updateScopeSummary();
                updateAlertRecipientsPreview();
            });

            $('#monitor_all_program').on('change', function() {
                applyMonitorModeRules();
                if (isAllProgram()) {
                    $('#termid').val('0');
                    $('#monitored_courses').val([]);
                }
                rebuildTermOptions($('#programid').val(), $('#termid').val());
                rebuildCourseOptions();
                updateScopeSummary();
                updateAlertRecipientsPreview();
            });

            $('#monitor_all_term').on('change', function() {
                if (isAllTerm()) {
                    $('#monitor_all_program').prop('checked', false);
                }
                applyMonitorModeRules();
                $('#monitored_courses').val([]);
                rebuildTermOptions($('#programid').val(), $('#termid').val());
                rebuildCourseOptions();
                updateScopeSummary();
                updateAlertRecipientsPreview();
            });

            $('#monitored_courses').on('change', function() {
                updateScopeSummary();
                updateAlertRecipientsPreview();
            });

            $('#mai-notif-form').on('submit', function() {
                setScopeHidden();
            });

            initWizard();
        }

        // Cerrar modal sin recargar (fallback mantiene el href)
        $(document).on('click', '.js-mai-modal-close', function(e){
            e.preventDefault();
            closeModal();
        });

        // Agregar regla: abrir modal limpio sin recargar (fallback open=1)
        $(document).on('click', '.js-mai-add-rule', function(e){
            e.preventDefault();
            resetFormToNew();
            openModal();
        });

        // Editar regla: abrir modal y precargar por AJAX
        $(document).on('click', '.js-mai-edit-rule', function(e){
            e.preventDefault();

            var ruleid = parseInt($(this).data('ruleid'), 10) || 0;
            if (!ruleid) return;

            // Abrimos el modal de inmediato y luego llenamos
            openModal();

            // Indicador mínimo
            $('#mai-modal-title').text('Cargando regla...');
            $('#mai-submit-label').text('Actualizar configuración');

            $.ajax({
                method: 'POST',
                url: ajaxUrl,
                dataType: 'json',
                data: {
                    action: 'get_rule',
                    sesskey: sesskey,
                    ruleid: ruleid
                }
            }).done(function(resp){
                if (!resp || !resp.success) {
                    $('#mai-modal-title').text('No se pudo cargar la regla');
                    return;
                }
                applyRuleToForm(resp);
            }).fail(function(){
                $('#mai-modal-title').text('Error al cargar la regla');
            });
        });

        var logsTable = null;
var currentLogsRuleId = 0;

function openLogsModal() {
  $('#mai-logs-modal').addClass('mai-modal-visible');
  $('body').addClass('mai-modal-open');
}

function closeLogsModal() {
  $('#mai-logs-modal').removeClass('mai-modal-visible');
  $('body').removeClass('mai-modal-open');
}

function typeLabel(t){
  if (t === 'alerta_estudiante') return 'Alerta estudiante';
  if (t === 'alerta_coordinador') return 'Alerta coordinador';
  if (t === 'reporte') return 'Reporte';
  return t || '';
}

function loadRuleLogs(ruleid) {
  currentLogsRuleId = ruleid;

  var limit = parseInt($('#mai-logs-limit').val(), 10) || 300;
  var filter = $('#mai-logs-filter').val() || 'all';

  $('#mai-logs-title').text('Logs de la regla #' + ruleid);
  $('#mai-logs-meta').text('Cargando...');
  $('#mai-logs-empty').hide();

  $.ajax({
    method: 'POST',
    url: ajaxUrl,
    dataType: 'json',
    data: {
      action: 'get_rule_logs_task',
      sesskey: sesskey,
      ruleid: ruleid,
      limit: limit
    }
  }).done(function(resp){
    if (!resp || !resp.success) {
      $('#mai-logs-meta').text('No se pudieron cargar los logs.');
      return;
    }

    var rows = resp.rows || [];

    // filtrar por tipo
    if (filter !== 'all') {
      rows = rows.filter(function(r){ return (r.type === filter); });
    }

    $('#mai-logs-meta').text((resp.count || 0) + ' registros (mostrando ' + rows.length + ')');

    // preparar data para datatable
    var data = rows.map(function(r){
      var dt = r.timecreated ? new Date(r.timecreated * 1000) : null;
      var dtstr = dt ? dt.toLocaleString() : '';
      return [
        dtstr,
        r.task || '',
        typeLabel(r.type),
        r.target || '',
        r.email || '',
        r.status || '',
        (r.detail || '')
      ];
    });

    if (!data.length) {
      $('#mai-logs-empty').show();
    }

    // init / refresh datatable
    if (logsTable) {
      logsTable.clear().rows.add(data).draw();
    } else {
      logsTable = $('#mai-logs-table').DataTable({
        paging: true,
        searching: true,
        info: true,
        lengthChange: false,
        ordering: true,
        order: [[0, 'desc']],
        autoWidth: false,
        language: {
          emptyTable: "No hay logs",
          info: "Mostrando _START_ a _END_ de _TOTAL_ logs",
          infoEmpty: "Mostrando 0 a 0 de 0 logs",
          infoFiltered: "(filtrado de _MAX_ logs en total)",
          search: "Buscar:",
          zeroRecords: "No se encontraron resultados",
          paginate: { next: "Siguiente", previous: "Anterior" }
        }
      });

      // cargar primera vez
      logsTable.clear().rows.add(data).draw();
    }
  }).fail(function(){
    $('#mai-logs-meta').text('Error al cargar logs.');
  });
}

// Abrir modal logs
$(document).on('click', '.js-mai-rule-logs', function(e){
  e.preventDefault();
  var rid = parseInt($(this).data('ruleid'), 10) || 0;
  if (!rid) return;
  openLogsModal();
  loadRuleLogs(rid);
});

// Cerrar modal logs
$(document).on('click', '.js-mai-logs-close', function(e){
  e.preventDefault();
  closeLogsModal();
});

// Recargar / filtros
$(document).on('click', '#mai-logs-refresh', function(){
  if (currentLogsRuleId) loadRuleLogs(currentLogsRuleId);
});
$(document).on('change', '#mai-logs-filter, #mai-logs-limit', function(){
  if (currentLogsRuleId) loadRuleLogs(currentLogsRuleId);
});

    });

})(jQuery);
</script>

<?php
$editor = editors_get_preferred_editor();
$editor->use_editor('report_template', []);
$editor->use_editor('alert_student_message', []);
$editor->use_editor('alert_coord_message', []);

echo $OUTPUT->footer();
