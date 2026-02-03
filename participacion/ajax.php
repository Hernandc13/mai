<?php
// local/mai/participacion/ajax.php

define('AJAX_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once(__DIR__ . '/lib.php');

require_login();

$systemcontext = context_system::instance();
require_capability('local/mai:viewreport', $systemcontext);

$courseid   = required_param('courseid', PARAM_INT);
$categoryid = optional_param('categoryid', 0, PARAM_INT);
$cohortid   = optional_param('cohortid', 0, PARAM_INT);
$groupid    = optional_param('groupid', 0, PARAM_INT);

$usertype    = optional_param('usertype', 'students', PARAM_ALPHA); // students | teachers
$teachermode = optional_param('teachermode', 'all', PARAM_ALPHA);  // all | editing | nonediting

$startdate  = optional_param('startdate', '', PARAM_RAW_TRIMMED);
$enddate    = optional_param('enddate', '', PARAM_RAW_TRIMMED);

// Debug opcional (?debug=1)
$debug = optional_param('debug', 0, PARAM_INT);

require_sesskey();

$PAGE->set_context($systemcontext);

@header('Content-Type: application/json; charset=utf-8');

try {
    $filters = [
        'categoryid'   => $categoryid,
        'cohortid'     => $cohortid,
        'groupid'      => $groupid,
        'usertype'     => $usertype,
        'teachermode'  => $teachermode,
        'startdate'    => $startdate,
        'enddate'      => $enddate,
        'debug'        => (int)$debug,
    ];

    $data = local_mai_get_participation_data($courseid, $filters);

    $formatdate = function($timestamp) {
        if (empty($timestamp)) { return '-'; }
        return userdate($timestamp, get_string('strftimedatetime', 'langconfig'));
    };

    $activesout = [];
    foreach (($data['activos'] ?? []) as $row) {
        $activesout[] = [
            'fullname'            => $row->fullname ?? '',
            'email'               => $row->email ?? '',
            'group'               => $row->group ?? '-',
            'cohort'              => $row->cohort ?? '-',
            'enroltime'           => $formatdate($row->enroltime ?? 0),
            'completedactivities' => (int)($row->completedactivities ?? 0),
            'submittedungraded'   => (int)($row->submittedungraded ?? 0),
            'progress'            => (int)($row->progress ?? 0),
            'lastaccess'          => $formatdate($row->lastaccess ?? 0),
            'minutes'             => (int)($row->minutes ?? 0),
            'clicks'              => (int)($row->clicks ?? 0),
        ];
    }

    $inactivesout = [];
    foreach (($data['inactivos'] ?? []) as $row) {
        $inactivesout[] = [
            'fullname'            => $row->fullname ?? '',
            'email'               => $row->email ?? '',
            'group'               => $row->group ?? '-',
            'cohort'              => $row->cohort ?? '-',
            'enroltime'           => $formatdate($row->enroltime ?? 0),
            'completedactivities' => (int)($row->completedactivities ?? 0),
            'submittedungraded'   => (int)($row->submittedungraded ?? 0),
            'progress'            => (int)($row->progress ?? 0),
            'lastaccess'          => $formatdate($row->lastaccess ?? 0),
            'minutes'             => (int)($row->minutes ?? 0),
            'clicks'              => (int)($row->clicks ?? 0),
        ];
    }

    $neverout = [];
    foreach (($data['nuncaingresaron'] ?? []) as $row) {
        $neverout[] = [
            'fullname'  => $row->fullname ?? '',
            'email'     => $row->email ?? '',
            'group'     => $row->group ?? '-',
            'cohort'    => $row->cohort ?? '-',
            'enroltime' => $formatdate($row->enroltime ?? 0),
        ];
    }

    $teachersout = [];
    foreach (($data['profesores'] ?? []) as $row) {
        $teachersout[] = [
            'fullname'          => $row->fullname ?? '',
            'email'             => $row->email ?? '',
            'group'             => $row->group ?? '-',
            'lastaccess'        => $formatdate($row->lastaccess ?? 0),
            'enroltime'         => $formatdate($row->enroltime ?? 0),
            'ungraded'          => (int)($row->ungraded ?? 0),
            'messages_received' => (int)($row->messages_received ?? 0),
            'messages_sent'     => (int)($row->messages_sent ?? 0),
        ];
    }

    $response = [
        'usertype'        => $data['usertype'] ?? $usertype,
        'coursefullname'  => format_string(($data['course']->fullname ?? '')),
        'counts'          => $data['counts'] ?? ['active'=>0,'inactive'=>0,'never'=>0],
        'total'           => $data['total'] ?? 0,
        'activos'         => $activesout,
        'inactivos'       => $inactivesout,
        'nuncaingresaron' => $neverout,
        'profesores'      => $teachersout,
    ];

    if (!empty($data['debug'])) {
        $response['debug'] = $data['debug'];
    }

    echo json_encode($response);
    die;

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error'=>true,'message'=>$e->getMessage()]);
    die;
}
