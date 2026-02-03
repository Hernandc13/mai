<?php
// local/mai/estructura/ajax.php

require(__DIR__ . '/../../../config.php');

require_login();

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);
require_sesskey();

global $DB, $CFG;

// ATENCIÓN: usamos PARAM_ALPHANUMEXT para permitir "general_detail"
$mode = optional_param('mode', 'general', PARAM_ALPHANUMEXT); // general | general_detail | otros

// Rango de fechas (se usará para filtrar por lastaccess)
$startdate = optional_param('startdate', '', PARAM_RAW_TRIMMED);
$enddate   = optional_param('enddate', '', PARAM_RAW_TRIMMED);

$startts = $startdate ? strtotime($startdate . ' 00:00:00') : 0;
$endts   = $enddate   ? strtotime($enddate   . ' 23:59:59') : 0;

/**
 * Construye condición SQL para lastaccess según rango.
 *
 * @param string $prefix alias de tabla (ej. "u")
 * @return array [string $sql, array $params]
 */
function mai_build_lastaccess_range_condition(string $prefix, int $startts, int $endts): array {
    $cond = '';
    $params = [];

    $field = $prefix . '.lastaccess';

    if ($startts && $endts) {
        $cond = " AND {$field} BETWEEN :startts AND :endts";
        $params['startts'] = $startts;
        $params['endts']   = $endts;
    } else if ($startts) {
        $cond = " AND {$field} >= :startts";
        $params['startts'] = $startts;
    } else if ($endts) {
        $cond = " AND {$field} <= :endts";
        $params['endts'] = $endts;
    }

    return [$cond, $params];
}

if ($mode === 'general') {
    header('Content-Type: application/json; charset=utf-8');

    $params = ['mnethostid' => $CFG->mnet_localhost_id];

    // Condición de rango de fechas para los usuarios activos
    list($activedatecondition, $dateparams) = mai_build_lastaccess_range_condition('u', $startts, $endts);
    $params = array_merge($params, $dateparams);

    $sql = "SELECT
                SUM(CASE WHEN u.id > 1 THEN 1 ELSE 0 END) AS totalusers,
                SUM(CASE WHEN u.id > 1
                          AND u.suspended = 0
                          AND u.lastaccess > 0 {$activedatecondition}
                         THEN 1 ELSE 0 END) AS activeusers,
                SUM(CASE WHEN u.id > 1
                          AND u.suspended = 1
                         THEN 1 ELSE 0 END) AS suspendedusers,
                SUM(CASE WHEN u.id > 1
                          AND u.suspended = 0
                          AND u.lastaccess = 0
                         THEN 1 ELSE 0 END) AS neverloggedusers
            FROM {user} u
            WHERE u.deleted = 0
              AND u.confirmed = 1
              AND u.mnethostid = :mnethostid";

    $totals = $DB->get_record_sql($sql, $params);

    $data = [
        'totalusers'       => (int)($totals->totalusers ?? 0),
        'activeusers'      => (int)($totals->activeusers ?? 0),
        'suspendedusers'   => (int)($totals->suspendedusers ?? 0),
        'neverloggedusers' => (int)($totals->neverloggedusers ?? 0),
    ];

    echo json_encode(['success' => true, 'data' => $data]);
    exit;
}

if ($mode === 'general_detail') {
    header('Content-Type: application/json; charset=utf-8');

    // Segmento: total | active | suspended | never
    $segment = required_param('segment', PARAM_ALPHA);
    $validsegments = ['total', 'active', 'suspended', 'never'];
    if (!in_array($segment, $validsegments, true)) {
        echo json_encode([
            'success' => false,
            'error'   => 'Segmento no válido'
        ]);
        exit;
    }

    $params = ['mnethostid' => $CFG->mnet_localhost_id];

    $wheresql = "u.deleted = 0
                 AND u.confirmed = 1
                 AND u.mnethostid = :mnethostid
                 AND u.id > 1";

    list($activedatecondition, $dateparams) = mai_build_lastaccess_range_condition('u', $startts, $endts);

    switch ($segment) {
        case 'active':
            // Usuarios activos: no suspendidos, con último acceso > 0, y dentro del rango si aplica.
            $wheresql .= " AND u.suspended = 0
                           AND u.lastaccess > 0" . $activedatecondition;
            $params = array_merge($params, $dateparams);
            break;

        case 'suspended':
            // Usuarios suspendidos.
            $wheresql .= " AND u.suspended = 1";
            if ($activedatecondition !== '') {
                $wheresql .= " AND u.lastaccess > 0" . $activedatecondition;
                $params = array_merge($params, $dateparams);
            }
            break;

        case 'never':
            // Nunca ingresaron (lastaccess = 0, no suspendidos). El rango no aplica aquí.
            $wheresql .= " AND u.suspended = 0
                           AND u.lastaccess = 0";
            break;

        case 'total':
        default:
            // Todos los usuarios (dejamos el total sin aplicar rango para mantener visión global).
            break;
    }

    $sql = "SELECT u.id,
                   u.firstname,
                   u.lastname,
                   u.email,
                   u.lastaccess
              FROM {user} u
             WHERE {$wheresql}
          ORDER BY u.lastname, u.firstname";

    $users = $DB->get_records_sql($sql, $params);

    $formatdate = function($timestamp) {
        if (empty($timestamp)) {
            return '-';
        }
        return userdate($timestamp, get_string('strftimedatetime', 'langconfig'));
    };

    $data = [];
    foreach ($users as $u) {
        $data[] = [
            'fullname'   => fullname($u),
            'email'      => $u->email,
            'lastaccess' => $formatdate($u->lastaccess),
        ];
    }

    echo json_encode([
        'success' => true,
        'segment' => $segment,
        'data'    => $data
    ]);
    exit;
}

// Si llega un mode no soportado:
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['success' => false, 'error' => 'Modo no soportado']);
exit;
