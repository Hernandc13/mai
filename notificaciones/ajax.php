<?php
// local/mai/notificaciones/ajax.php
/**
 * AJAX para:
 * - Previsualizar destinatarios automáticos de alertas.
 * - Obtener una regla y precargar el modal de edición.
 * - Obtener logs por regla desde task_log (sin tabla nueva).
 *
 * @package local_mai
 */

require(__DIR__ . '/../../../config.php');
require_login();

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);

require_sesskey();

global $DB;

$action = required_param('action', PARAM_ALPHANUMEXT); // permite _ - y alfanumérico

function mai_notif_json(bool $success, array $extra = []) {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array_merge(['success' => $success], $extra));
    exit;
}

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
    $queue = [$rootcatid];
    $seen = [];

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

function local_mai_notif_get_visible_courses_for_scope(int $programid, int $termid): array {
    if ($termid > 0) {
        return local_mai_notif_get_visible_courses_for_category_scope($termid);
    }
    if ($programid > 0) {
        return local_mai_notif_get_visible_courses_for_category_scope($programid);
    }
    return [];
}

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

    $params = ['courselevel' => CONTEXT_COURSE] + $cparams + $rparams;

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
// Acciones
// ---------------------------------------------------------------------

if ($action === 'alertrecipients_preview') {
    $programid = optional_param('programid', 0, PARAM_INT);
    $termid    = optional_param('termid', 0, PARAM_INT);

    $scopecategoryid = optional_param('scopecategoryid', 0, PARAM_INT);
    $courseids = optional_param_array('courseids', [], PARAM_INT);

    $effective = local_mai_notif_get_effective_courseids(
        (int)$programid,
        (int)$termid,
        (int)$scopecategoryid,
        $courseids
    );

    $emails = local_mai_notif_get_teacher_emails_for_courses($effective);

    mai_notif_json(true, [
        'emails' => $emails,
        'count'  => count($emails),
        'coursescount' => count($effective),
    ]);
}

if ($action === 'get_rule') {
    $ruleid = required_param('ruleid', PARAM_INT);

    $r = $DB->get_record('local_mai_notif_rules', ['id' => $ruleid], '*', IGNORE_MISSING);
    if (!$r) {
        mai_notif_json(false, ['message' => 'Regla no encontrada']);
    }

    $monitored_ids = [];
    $courses = [];

    if (!empty($r->monitored_courses)) {
        $monitored_ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $r->monitored_courses)))));

        if (!empty($monitored_ids)) {
            list($insql, $inparams) = $DB->get_in_or_equal($monitored_ids, SQL_PARAMS_NAMED, 'c');
            $recs = $DB->get_records_select('course', "id $insql AND visible = 1 AND id <> 1", $inparams, '', 'id, fullname');

            foreach ($monitored_ids as $cid) {
                if (!empty($recs[$cid])) {
                    $courses[] = ['id' => (int)$cid, 'name' => (string)$recs[$cid]->fullname];
                }
            }
        }
    }

    $cats = $DB->get_records('course_categories', null, '', 'id, parent, visible');
    $programid = (int)$r->programid;
    $termid    = (int)$r->termid;

    $cat1id = 0;
    $level2id = 0;

    // Inferir jerarquía si fue selección manual
    if ($programid === 0 && $termid === 0 && !empty($monitored_ids)) {
        $firstcourseid = (int)$monitored_ids[0];
        $coursecatid = (int)$DB->get_field('course', 'category', ['id' => $firstcourseid], IGNORE_MISSING);

        if ($coursecatid > 0 && isset($cats[$coursecatid])) {
            $chain = [];
            $tmp = $coursecatid;
            $guard = 0;

            while ($tmp > 0 && isset($cats[$tmp]) && $guard < 10) {
                $chain[] = $tmp;
                $tmp = (int)$cats[$tmp]->parent;
                $guard++;
            }

            $path = array_reverse($chain);
            $depth = count($path) - 1;

            if ($depth >= 0) { $cat1id = (int)$path[0]; }
            if ($depth >= 1) { $level2id = (int)$path[1]; }
            if ($depth >= 2) { $programid = (int)$path[2]; }
            if ($depth >= 3) { $termid = (int)$path[3]; }
        }
    }

    if ($termid > 0 && isset($cats[$termid])) {
        $programid = (int)$cats[$termid]->parent;
    }

    if ($programid > 0 && isset($cats[$programid])) {
        $level2id = (int)$cats[$programid]->parent;
        if ($level2id > 0 && isset($cats[$level2id])) {
            $cat1id = (int)$cats[$level2id]->parent;
        }
    }

    $monitor_all_program = (!empty($programid) && empty($termid) && empty($monitored_ids)) ? 1 : 0;
    $monitor_all_term    = (!empty($termid) && empty($monitored_ids)) ? 1 : 0;

    mai_notif_json(true, [
        'rule' => [
            'id' => (int)$r->id,
            'name' => (string)$r->name,
            'enabled' => (int)$r->enabled,

            'programid' => (int)$r->programid,
            'termid' => (int)$r->termid,
            'monitored_courses' => (string)$r->monitored_courses,

            'reportenabled' => (int)$r->reportenabled,
            'report_frequency' => (string)$r->report_frequency,
            'report_format' => (string)$r->report_format,
            'report_recipients' => (string)($r->report_recipients ?? ''),
            'report_template' => (string)($r->report_template ?? ''),

            'alertsenabled' => (int)$r->alertsenabled,
            'alert_days_inactive' => (int)$r->alert_days_inactive,
            'alert_group_inactivity' => (int)$r->alert_group_inactivity,
            'alert_recipients' => (string)($r->alert_recipients ?? ''),
            'alert_student_message' => (string)($r->alert_student_message ?? ''),
            'alert_coord_message' => (string)($r->alert_coord_message ?? ''),
            'alert_channels' => (string)($r->alert_channels ?? ''),
        ],
        'derived' => [
            'cat1id' => (int)$cat1id,
            'level2id' => (int)$level2id,
            'programid' => (int)$programid,
            'termid' => (int)$termid,
            'monitor_all_program' => (int)$monitor_all_program,
            'monitor_all_term' => (int)$monitor_all_term,
        ],
        'monitored_ids' => $monitored_ids,
        'courses' => $courses
    ]);
}

// ---------------------------------------------------------------------
// NUEVO: Logs por regla usando task_log (sin tabla nueva)
// ---------------------------------------------------------------------
if ($action === 'get_rule_logs_task') {
    global $DB;

    $ruleid = required_param('ruleid', PARAM_INT);
    $limit  = optional_param('limit', 300, PARAM_INT);
    $limit  = max(50, min(2000, (int)$limit));

    $dbman = $DB->get_manager();
    if (!$dbman->table_exists('task_log')) {
        mai_notif_json(true, [
            'rows' => [],
            'count' => 0,
            'message' => 'task_log no existe en este Moodle.'
        ]);
    }

    // Filtra ejecuciones de tareas del plugin que mencionen la regla en el output
    $like1 = '%(regla ' . $ruleid . ')%';
    $like2 = '%Regla ID ' . $ruleid . '%';

    $params = [
        'comp'  => 'local_mai',
        'like1' => $like1,
        'like2' => $like2,
    ];

    $sql = "
        SELECT id, classname, component, timestart, timeend, result, output
          FROM {task_log}
         WHERE component = :comp
           AND ( " . $DB->sql_like('output', ':like1', false) . "
              OR " . $DB->sql_like('output', ':like2', false) . " )
      ORDER BY timeend DESC, timestart DESC
    ";

    // Tomamos varias ejecuciones y “desglosamos” en filas del UI
    $tasklogs = $DB->get_records_sql($sql, $params, 0, 50);

    if (empty($tasklogs)) {
        mai_notif_json(true, ['rows' => [], 'count' => 0]);
    }

    $events = [];
    $useridsToResolve = [];

    $taskname_from_class = function(string $classname): string {
        $p = explode('\\', $classname);
        return end($p) ?: $classname;
    };

    foreach ($tasklogs as $tl) {
        $timestart = (int)($tl->timestart ?? 0);
        $timeend   = (int)($tl->timeend ?? 0);
        $timebase  = $timeend ?: $timestart ?: time();

        $taskshort = $taskname_from_class((string)$tl->classname);
        $statusbase = ((int)$tl->result === 0 ? 'OK' : 'ERROR');

        $output = (string)($tl->output ?? '');
        if ($output === '') {
            $events[] = [
                'timecreated' => $timebase,
                'task'   => $taskshort,
                'type'   => 'tarea',
                'target' => '',
                'email'  => '',
                'status' => $statusbase,
                'detail' => 'Sin output registrado en task_log.',
            ];
            continue;
        }

        $lines = preg_split("/\r\n|\n|\r/", $output);
    foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '') continue;

    // Normaliza estatus
    $normstatus = function(string $raw): string {
        $st = strtoupper(trim($raw));
        if ($st === 'FALLÓ' || $st === 'FALLO') return 'FAIL';
        if ($st === 'ERROR') return 'FAIL';
        return $st;
    };

    // 1) Notificación interna (mensaje Moodle) a user X
    // Ej: [local_mai] message_send (internal) user 4: OK
    if (preg_match('/^\[local_mai\]\s+message_send\s+\(internal\)\s+user\s+(\d+)\:\s*(OK|FAIL|FALL[ÓO]|FALLO|ERROR)/iu', $line, $m)) {
        $uid = (int)$m[1];
        $useridsToResolve[$uid] = true;

        $events[] = [
            'timecreated' => $timebase,
            'task'   => $taskshort,
            'type'   => 'alerta_estudiante',
            'target' => 'User ID ' . $uid,
            'email'  => '',
            'status' => $normstatus($m[2]),
            'detail' => $line,
        ];
        continue;
    }

    // 2) Email al estudiante (email_to_user) user X (correo)
    // Ej: [local_mai] email_to_user user 4 (hernandez...@gmail.com): OK
    if (preg_match('/^\[local_mai\]\s+email_to_user\s+user\s+(\d+)\s+\(([^)]+)\)\:\s*(OK|FAIL|FALL[ÓO]|FALLO|ERROR)/iu', $line, $m)) {
        $uid = (int)$m[1];
        $useridsToResolve[$uid] = true;

        $email = strtolower(trim($m[2]));

        $events[] = [
            'timecreated' => $timebase,
            'task'   => $taskshort,
            'type'   => 'alerta_estudiante',
            'target' => 'User ID ' . $uid,
            'email'  => $email,
            'status' => $normstatus($m[3]),
            'detail' => $line,
        ];
        continue;
    }

    // IMPORTANTE:
    // "Envío" lleva í acentuada -> hay que matchear Env[ií]o

    // 3) Alerta a coordinador (por grupos / coordinadores)
    // Ej: [local_mai] Envío de alerta (regla 1) a correo@x.com: OK
    if (preg_match(
        '/Env[ií]o\s+de\s+alerta.*\(regla\s+' . preg_quote((string)$ruleid, '/') . '\)\s+a\s+([^\s:]+)\:\s*(OK|FAIL|FALL[ÓO]|FALLO|ERROR)/iu',
        $line,
        $m
    )) {
        $email = strtolower(trim($m[1]));

        $events[] = [
            'timecreated' => $timebase,
            'task'   => $taskshort,
            'type'   => 'alerta_coordinador',
            'target' => 'Coordinador',
            'email'  => $email,
            'status' => $normstatus($m[2]),
            'detail' => $line,
        ];
        continue;
    }

    // 4) Reporte a coordinador (send_scheduled_reports)
    // Ej: [local_mai] Envío de reporte (regla 1) a correo@x.com: OK
    if (preg_match(
        '/Env[ií]o\s+de\s+reporte.*\(regla\s+' . preg_quote((string)$ruleid, '/') . '\)\s+a\s+([^\s:]+)\:\s*(OK|FAIL|FALL[ÓO]|FALLO|ERROR)/iu',
        $line,
        $m
    )) {
        $email = strtolower(trim($m[1]));

        $events[] = [
            'timecreated' => $timebase,
            'task'   => $taskshort,
            'type'   => 'reporte',
            'target' => 'Coordinador',
            'email'  => $email,
            'status' => $normstatus($m[2]),
            'detail' => $line,
        ];
        continue;
    }
}


    }

    // Resolver emails de users detectados
    $userids = array_keys($useridsToResolve);
    $useremailmap = [];
    if (!empty($userids)) {
        list($insql, $inparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'uid');
        $urows = $DB->get_records_select('user', "id $insql", $inparams, '', 'id, email');
        foreach ($urows as $u) {
            $useremailmap[(int)$u->id] = (string)$u->email;
        }
    }

    foreach ($events as &$ev) {
        if ($ev['email'] === '' && preg_match('/User ID\s+(\d+)/', $ev['target'], $m)) {
            $uid = (int)$m[1];
            if (!empty($useremailmap[$uid])) {
                $ev['email'] = $useremailmap[$uid];
            }
        }
    }
    unset($ev);

    usort($events, function($a, $b){
        return ((int)$b['timecreated']) <=> ((int)$a['timecreated']);
    });

    $events = array_slice($events, 0, $limit);

    mai_notif_json(true, [
        'rows'  => $events,
        'count' => count($events),
    ]);
}

mai_notif_json(false, ['message' => 'Acción no reconocida']);
