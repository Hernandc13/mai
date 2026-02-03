<?php
// local/mai/participacion/lib.php

defined('MOODLE_INTERNAL') || die();

/* =========================================================
 * Helpers base (roles, enrol, maps)
 * ========================================================= */

function local_mai_participation_get_roleids_by_archetype(array $archetypes): array {
    global $DB;

    $archetypes = array_values(array_filter($archetypes));
    if (empty($archetypes)) { return []; }

    list($insql1, $p1) = $DB->get_in_or_equal($archetypes, SQL_PARAMS_NAMED, 'a1');
    list($insql2, $p2) = $DB->get_in_or_equal($archetypes, SQL_PARAMS_NAMED, 'a2');

    $sql = "SELECT id
              FROM {role}
             WHERE archetype $insql1
                OR shortname $insql2";

    return array_map('intval', $DB->get_fieldset_sql($sql, $p1 + $p2));
}

function local_mai_participation_get_userids_with_roleids(int $contextid, array $roleids): array {
    global $DB;

    $roleids = array_values(array_unique(array_map('intval', $roleids)));
    if (empty($roleids)) { return []; }

    list($insql, $params) = $DB->get_in_or_equal($roleids, SQL_PARAMS_NAMED, 'rid');
    $params['ctxid'] = $contextid;

    $sql = "SELECT DISTINCT ra.userid
              FROM {role_assignments} ra
             WHERE ra.contextid = :ctxid
               AND ra.roleid $insql";

    return array_map('intval', $DB->get_fieldset_sql($sql, $params));
}

function local_mai_participation_get_enroltimes(int $courseid, array $userids): array {
    global $DB;

    $userids = array_values(array_unique(array_map('intval', $userids)));
    if (empty($userids)) { return []; }

    list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
    $params['courseid'] = $courseid;

    $sql = "SELECT ue.userid, MIN(ue.timecreated) AS enroltime
              FROM {user_enrolments} ue
              JOIN {enrol} e ON e.id = ue.enrolid
             WHERE e.courseid = :courseid
               AND ue.userid $insql
          GROUP BY ue.userid";

    $recs = $DB->get_records_sql($sql, $params);

    $out = [];
    foreach ($recs as $r) {
        $out[(int)$r->userid] = (int)$r->enroltime;
    }
    return $out;
}

function local_mai_participation_get_groups_map(int $courseid, array $userids): array {
    global $DB;

    $userids = array_values(array_unique(array_map('intval', $userids)));
    if (empty($userids)) { return []; }

    $mgr = $DB->get_manager();
    if (!$mgr->table_exists('groups_members') || !$mgr->table_exists('groups')) { return []; }

    list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
    $params['courseid'] = $courseid;

    $sql = "SELECT gm.userid, g.name
              FROM {groups_members} gm
              JOIN {groups} g ON g.id = gm.groupid
             WHERE g.courseid = :courseid
               AND gm.userid $insql
          ORDER BY g.name ASC";

    $tmp = [];
    $rs = $DB->get_recordset_sql($sql, $params);
    foreach ($rs as $r) {
        $uid = (int)$r->userid;
        if (!isset($tmp[$uid])) { $tmp[$uid] = []; }
        $tmp[$uid][] = (string)$r->name;
    }
    $rs->close();

    $out = [];
    foreach ($tmp as $uid => $names) {
        $out[$uid] = implode(', ', array_values(array_unique($names)));
    }
    return $out;
}

function local_mai_participation_get_cohorts_map(array $userids): array {
    global $DB;

    $userids = array_values(array_unique(array_map('intval', $userids)));
    if (empty($userids)) { return []; }

    list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');

    $sql = "SELECT cm.userid, MIN(c.name) AS cohortname
              FROM {cohort_members} cm
              JOIN {cohort} c ON c.id = cm.cohortid
             WHERE cm.userid $insql
          GROUP BY cm.userid";

    $recs = $DB->get_records_sql($sql, $params);

    $out = [];
    foreach ($recs as $r) {
        $out[(int)$r->userid] = (string)$r->cohortname;
    }
    return $out;
}

function local_mai_participation_get_log_stats(int $courseid, array $userids, int $starttime = 0, int $endtime = 0): array {
    global $DB;

    $out = [];
    $userids = array_values(array_unique(array_map('intval', $userids)));
    if (empty($userids)) { return $out; }

    if (!$DB->get_manager()->table_exists('logstore_standard_log')) { return $out; }

    list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
    $params['courseid'] = $courseid;

    $where = "courseid = :courseid AND userid $insql";
    if ($starttime) { $where .= " AND timecreated >= :starttime"; $params['starttime'] = $starttime; }
    if ($endtime)   { $where .= " AND timecreated <= :endtime";   $params['endtime'] = $endtime; }

    $sql = "SELECT userid,
                   COUNT(1) AS clicks,
                   MIN(timecreated) AS firstlog,
                   MAX(timecreated) AS lastlog
              FROM {logstore_standard_log}
             WHERE $where
          GROUP BY userid";

    $recs = $DB->get_records_sql($sql, $params);

    foreach ($recs as $r) {
        $clicks = (int)($r->clicks ?? 0);
        $first  = (int)($r->firstlog ?? 0);
        $last   = (int)($r->lastlog ?? 0);
        $minutes = ($first > 0 && $last > $first) ? (int)round(($last - $first) / 60) : 0;

        $out[(int)$r->userid] = [
            'clicks' => $clicks,
            'minutes' => $minutes,
            'firstlog' => $first,
            'lastlog' => $last,
        ];
    }
    return $out;
}

function local_mai_participation_get_message_counts(array $userids, int $starttime = 0, int $endtime = 0, array &$dbg = null): array {
    global $DB;

    $out = [];
    $userids = array_values(array_unique(array_map('intval', $userids)));
    if (empty($userids)) { return $out; }

    foreach ($userids as $uid) {
        $out[$uid] = [
            'received' => 0,
            'sent'     => 0,
            'received_messages' => 0,
            'sent_messages'     => 0,
            'received_notifications' => 0,
            'sent_notifications'     => 0,
        ];
    }

    $mgr = $DB->get_manager();

    // Helpers
    $add_time_where = function(string $alias, array &$params) use ($starttime, $endtime): string {
        $w = '';
        if ($starttime) { $w .= " AND {$alias}.timecreated >= :mstart"; $params['mstart'] = $starttime; }
        if ($endtime)   { $w .= " AND {$alias}.timecreated <= :mend";   $params['mend']   = $endtime; }
        return $w;
    };

    // ==========================================================
    // 1) MENSAJES: Moodle 4/5 (tablas nuevas)
    // ==========================================================
    $has_new_messages =
        $mgr->table_exists('message_messages') &&
        $mgr->table_exists('message_conversation_members');

    if ($has_new_messages) {
        list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $timewhere = $add_time_where('mm', $params);

        // Recibidos: soy miembro de conversación y el remitente no soy yo
        $sqlrecv = "SELECT mcm.userid AS uid, COUNT(DISTINCT mm.id) AS cnt
                      FROM {message_conversation_members} mcm
                      JOIN {message_messages} mm
                        ON mm.conversationid = mcm.conversationid
                     WHERE mcm.userid $insql
                       AND mm.useridfrom <> mcm.userid
                       $timewhere
                  GROUP BY mcm.userid";

        foreach ($DB->get_records_sql($sqlrecv, $params) as $r) {
            $uid = (int)$r->uid;
            if (isset($out[$uid])) {
                $out[$uid]['received_messages'] = (int)$r->cnt;
            }
        }

        // Enviados: yo soy el remitente
        $sqlsent = "SELECT mm.useridfrom AS uid, COUNT(DISTINCT mm.id) AS cnt
                      FROM {message_messages} mm
                      JOIN {message_conversation_members} mcm
                        ON mcm.conversationid = mm.conversationid
                     WHERE mm.useridfrom $insql
                       AND mcm.userid <> mm.useridfrom
                       $timewhere
                  GROUP BY mm.useridfrom";

        foreach ($DB->get_records_sql($sqlsent, $params) as $r) {
            $uid = (int)$r->uid;
            if (isset($out[$uid])) {
                $out[$uid]['sent_messages'] = (int)$r->cnt;
            }
        }

        if (is_array($dbg)) {
            $dbg['messages_mode'] = 'new_tables';
        }
    }

    // ==========================================================
    // 2) MENSAJES: Moodle viejo (legacy {message}/{message_read})
    //    Solo si NO hubo tablas nuevas
    // ==========================================================
    if (!$has_new_messages) {
        $has_legacy = $mgr->table_exists('message') || $mgr->table_exists('message_read');

        if (is_array($dbg)) {
            $dbg['messages_mode'] = $has_legacy ? 'legacy_tables' : 'none';
        }

        if ($has_legacy) {
            list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
            $timewhere_msg = '';
            if ($starttime) { $timewhere_msg .= " AND timecreated >= :mstart"; $params['mstart'] = $starttime; }
            if ($endtime)   { $timewhere_msg .= " AND timecreated <= :mend";   $params['mend']   = $endtime; }

            // Recibidos
            if ($mgr->table_exists('message')) {
                $sql = "SELECT useridto AS uid, COUNT(1) AS cnt
                          FROM {message}
                         WHERE useridto $insql
                           AND useridfrom <> useridto
                           $timewhere_msg
                      GROUP BY useridto";
                foreach ($DB->get_records_sql($sql, $params) as $r) {
                    $uid = (int)$r->uid;
                    if (isset($out[$uid])) { $out[$uid]['received_messages'] += (int)$r->cnt; }
                }
            }
            if ($mgr->table_exists('message_read')) {
                $sql = "SELECT useridto AS uid, COUNT(1) AS cnt
                          FROM {message_read}
                         WHERE useridto $insql
                           AND useridfrom <> useridto
                           $timewhere_msg
                      GROUP BY useridto";
                foreach ($DB->get_records_sql($sql, $params) as $r) {
                    $uid = (int)$r->uid;
                    if (isset($out[$uid])) { $out[$uid]['received_messages'] += (int)$r->cnt; }
                }
            }

            // Enviados
            if ($mgr->table_exists('message')) {
                $sql = "SELECT useridfrom AS uid, COUNT(1) AS cnt
                          FROM {message}
                         WHERE useridfrom $insql
                           AND useridfrom <> useridto
                           $timewhere_msg
                      GROUP BY useridfrom";
                foreach ($DB->get_records_sql($sql, $params) as $r) {
                    $uid = (int)$r->uid;
                    if (isset($out[$uid])) { $out[$uid]['sent_messages'] += (int)$r->cnt; }
                }
            }
            if ($mgr->table_exists('message_read')) {
                $sql = "SELECT useridfrom AS uid, COUNT(1) AS cnt
                          FROM {message_read}
                         WHERE useridfrom $insql
                           AND useridfrom <> useridto
                           $timewhere_msg
                      GROUP BY useridfrom";
                foreach ($DB->get_records_sql($sql, $params) as $r) {
                    $uid = (int)$r->uid;
                    if (isset($out[$uid])) { $out[$uid]['sent_messages'] += (int)$r->cnt; }
                }
            }
        }
    }

    // ==========================================================
    // 3) NOTIFICACIONES (esto suele ser lo que llaman “mensajes internos”)
    //    Moodle moderno: {notifications}
    //    Moodle viejo: {message_popup_notifications}
    // ==========================================================
    $has_notifications = $mgr->table_exists('notifications');
    $has_popup = $mgr->table_exists('message_popup_notifications');

    if ($has_notifications) {
        list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $timewhere = $add_time_where('n', $params);

        // Recibidas
        $sql = "SELECT n.useridto AS uid, COUNT(1) AS cnt
                  FROM {notifications} n
                 WHERE n.useridto $insql
                   AND n.useridfrom <> n.useridto
                   $timewhere
              GROUP BY n.useridto";
        foreach ($DB->get_records_sql($sql, $params) as $r) {
            $uid = (int)$r->uid;
            if (isset($out[$uid])) { $out[$uid]['received_notifications'] = (int)$r->cnt; }
        }

        // Enviadas
        $sql = "SELECT n.useridfrom AS uid, COUNT(1) AS cnt
                  FROM {notifications} n
                 WHERE n.useridfrom $insql
                   AND n.useridfrom <> n.useridto
                   $timewhere
              GROUP BY n.useridfrom";
        foreach ($DB->get_records_sql($sql, $params) as $r) {
            $uid = (int)$r->uid;
            if (isset($out[$uid])) { $out[$uid]['sent_notifications'] = (int)$r->cnt; }
        }

        if (is_array($dbg)) { $dbg['notifications_mode'] = 'notifications'; }
    } else if ($has_popup) {
        list($insql, $params) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
        $timewhere = $add_time_where('pn', $params);

        // Recibidas
        $sql = "SELECT pn.useridto AS uid, COUNT(1) AS cnt
                  FROM {message_popup_notifications} pn
                 WHERE pn.useridto $insql
                   AND pn.useridfrom <> pn.useridto
                   $timewhere
              GROUP BY pn.useridto";
        foreach ($DB->get_records_sql($sql, $params) as $r) {
            $uid = (int)$r->uid;
            if (isset($out[$uid])) { $out[$uid]['received_notifications'] = (int)$r->cnt; }
        }

        // Enviadas
        $sql = "SELECT pn.useridfrom AS uid, COUNT(1) AS cnt
                  FROM {message_popup_notifications} pn
                 WHERE pn.useridfrom $insql
                   AND pn.useridfrom <> pn.useridto
                   $timewhere
              GROUP BY pn.useridfrom";
        foreach ($DB->get_records_sql($sql, $params) as $r) {
            $uid = (int)$r->uid;
            if (isset($out[$uid])) { $out[$uid]['sent_notifications'] = (int)$r->cnt; }
        }

        if (is_array($dbg)) { $dbg['notifications_mode'] = 'popup_notifications'; }
    } else {
        if (is_array($dbg)) { $dbg['notifications_mode'] = 'none'; }
    }

    // ==========================================================
    // 4) TOTAL FINAL (lo que usas en la tabla)
    // ==========================================================
    foreach ($out as $uid => $vals) {
        $out[$uid]['received'] = (int)$vals['received_messages'] + (int)$vals['received_notifications'];
        $out[$uid]['sent']     = (int)$vals['sent_messages']     + (int)$vals['sent_notifications'];
    }

    // Debug extra (para que veas si hay algo que contar)
    if (is_array($dbg)) {
        $dbg['messages_totals_debug'] = [
            'received_messages_sum' => array_sum(array_column($out, 'received_messages')),
            'sent_messages_sum'     => array_sum(array_column($out, 'sent_messages')),
            'received_notifications_sum' => array_sum(array_column($out, 'received_notifications')),
            'sent_notifications_sum'     => array_sum(array_column($out, 'sent_notifications')),
        ];
    }

    return $out;
}


/* =========================================================
 * Completion (solo para progreso)
 * ========================================================= */

function local_mai_participation_get_trackable_cmids(int $courseid): array {
    $course = get_course($courseid);
    $modinfo = get_fast_modinfo($course);

    $cmids = [];
    foreach ($modinfo->get_cms() as $cm) {
        if (!empty($cm->deletioninprogress)) { continue; }
        if (empty($cm->completion) || (int)$cm->completion === COMPLETION_TRACKING_NONE) { continue; }
        if (empty($cm->uservisible)) { continue; }
        $cmids[] = (int)$cm->id;
    }
    return $cmids;
}

function local_mai_participation_get_completed_cmids_map_via_completioninfo(int $courseid, array $userids): array {
    global $CFG;

    $out = [];
    $userids = array_values(array_unique(array_map('intval', $userids)));
    if (empty($userids)) { return $out; }

    require_once($CFG->libdir . '/completionlib.php');

    $course = get_course($courseid);
    $completion = new completion_info($course);
    if (!$completion->is_enabled()) { return $out; }

    $modinfo = get_fast_modinfo($course);
    $cms = [];
    foreach ($modinfo->get_cms() as $cm) {
        if (!empty($cm->deletioninprogress)) { continue; }
        if (empty($cm->completion) || (int)$cm->completion === COMPLETION_TRACKING_NONE) { continue; }
        if (empty($cm->uservisible)) { continue; }
        $cms[] = $cm;
    }

    foreach ($userids as $uid) {
        foreach ($cms as $cm) {
            try {
                $data = $completion->get_data($cm, false, $uid);
                if (!empty($data) && !empty($data->completionstate) && (int)$data->completionstate > 0) {
                    $out[$uid][] = (int)$cm->id;
                }
            } catch (Throwable $e) {
                // no-op
            }
        }
    }

    foreach ($out as $uid => $cmids) {
        $out[$uid] = array_values(array_unique(array_map('intval', $cmids)));
    }
    return $out;
}

/* =========================================================
 * Pendientes por calificar (GLOBAL del curso) para profesores
 * - Assign: submitted sin grade
 * - Quiz: needsgrading
 * - Forum: posts sin grade (solo si el foro es calificable en gradebook)
 * ========================================================= */
function local_mai_participation_get_pending_grading_totals(int $courseid, int $starttime = 0, int $endtime = 0, array &$dbg = null): array {
    global $DB;

    $mgr = $DB->get_manager();
    $totals = ['total' => 0, 'assign' => 0, 'quiz' => 0, 'forum' => 0];

    if (is_array($dbg)) {
        $dbg['pending_totals'] = $totals;
    }

    // ASSIGN.
    if ($mgr->table_exists('assign') && $mgr->table_exists('assign_submission') && $mgr->table_exists('assign_grades')
        && $mgr->table_exists('course_modules') && $mgr->table_exists('modules')) {

        $timewhere = '';
        $params = [
            'courseid_a' => $courseid,
            'courseid_cm' => $courseid,
            'st' => 'submitted',
        ];
        // usaremos timemodified como aproximación de “se entregó”
        if ($starttime) { $timewhere .= " AND s.timemodified >= :stt"; $params['stt'] = $starttime; }
        if ($endtime)   { $timewhere .= " AND s.timemodified <= :ett"; $params['ett'] = $endtime; }

        $sql = "SELECT COUNT(DISTINCT s.id) AS cnt
                  FROM {assign_submission} s
                  JOIN {assign} a
                    ON a.id = s.assignment
                   AND a.course = :courseid_a
                  JOIN {course_modules} cm
                    ON cm.course = :courseid_cm
                   AND cm.instance = a.id
                  JOIN {modules} m
                    ON m.id = cm.module
                   AND m.name = 'assign'
             LEFT JOIN {assign_grades} g
                    ON g.assignment = s.assignment
                   AND g.userid = s.userid
                   AND (g.attemptnumber = s.attemptnumber OR g.attemptnumber IS NULL OR g.attemptnumber = -1)
                 WHERE s.latest = 1
                   AND s.status = :st
                   AND cm.deletioninprogress = 0
                   AND cm.visible = 1
                   AND cm.completion <> 0
                   $timewhere
                   AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0)";

        try {
            $cnt = (int)$DB->get_field_sql($sql, $params);
            $totals['assign'] += $cnt;
        } catch (Throwable $e) {
            if (is_array($dbg)) { $dbg['pending_totals_error_assign'] = $e->getMessage(); }
        }

        // Team submissions (userid=0 + groupid>0) -> lo contamos también
        if ($mgr->table_exists('groups_members')) {
            $params2 = [
                'courseid_a' => $courseid,
                'courseid_cm' => $courseid,
                'st' => 'submitted',
            ];
            $timewhere2 = '';
            if ($starttime) { $timewhere2 .= " AND s.timemodified >= :stt"; $params2['stt'] = $starttime; }
            if ($endtime)   { $timewhere2 .= " AND s.timemodified <= :ett"; $params2['ett'] = $endtime; }

            $sql2 = "SELECT COUNT(DISTINCT s.id) AS cnt
                       FROM {assign_submission} s
                       JOIN {assign} a
                         ON a.id = s.assignment
                        AND a.course = :courseid_a
                       JOIN {course_modules} cm
                         ON cm.course = :courseid_cm
                        AND cm.instance = a.id
                       JOIN {modules} m
                         ON m.id = cm.module
                        AND m.name = 'assign'
                       JOIN {groups_members} gm
                         ON gm.groupid = s.groupid
                  LEFT JOIN {assign_grades} g
                         ON g.assignment = s.assignment
                        AND g.userid = gm.userid
                        AND (g.attemptnumber = s.attemptnumber OR g.attemptnumber IS NULL OR g.attemptnumber = -1)
                      WHERE s.latest = 1
                        AND s.userid = 0
                        AND s.groupid > 0
                        AND s.status = :st
                        AND cm.deletioninprogress = 0
                        AND cm.visible = 1
                        AND cm.completion <> 0
                        $timewhere2
                        AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0)";
            try {
                $cnt2 = (int)$DB->get_field_sql($sql2, $params2);
                $totals['assign'] += $cnt2;
            } catch (Throwable $e) {
                if (is_array($dbg)) { $dbg['pending_totals_error_assign_team'] = $e->getMessage(); }
            }
        }
    }

    // QUIZ needsgrading.
    if ($mgr->table_exists('quiz') && $mgr->table_exists('quiz_attempts') &&
        $mgr->table_exists('question_attempts') && $mgr->table_exists('question_attempt_steps') &&
        $mgr->table_exists('course_modules') && $mgr->table_exists('modules')) {

        $haspreview = $mgr->field_exists('quiz_attempts', 'preview');
        $previewwhere = $haspreview ? " AND qa.preview = 0 " : "";

        $params = [
            'courseid_q' => $courseid,
            'courseid_cm' => $courseid,
            'finished' => 'finished',
            'overdue' => 'overdue',
            'abandoned' => 'abandoned',
            'needs' => 'needsgrading',
        ];

        $timewhere = '';
        if ($starttime) { $timewhere .= " AND qa.timefinish >= :stt"; $params['stt'] = $starttime; }
        if ($endtime)   { $timewhere .= " AND qa.timefinish <= :ett"; $params['ett'] = $endtime; }

        $lastStepsSql = "SELECT questionattemptid, MAX(id) AS maxid
                           FROM {question_attempt_steps}
                       GROUP BY questionattemptid";

        $sql = "SELECT COUNT(DISTINCT qa.id) AS cnt
                  FROM {quiz_attempts} qa
                  JOIN {quiz} q
                    ON q.id = qa.quiz
                   AND q.course = :courseid_q
                  JOIN {course_modules} cm
                    ON cm.course = :courseid_cm
                   AND cm.instance = q.id
                  JOIN {modules} m
                    ON m.id = cm.module
                   AND m.name = 'quiz'
                  JOIN {question_attempts} qat
                    ON qat.questionusageid = qa.uniqueid
                  JOIN ($lastStepsSql) ls
                    ON ls.questionattemptid = qat.id
                  JOIN {question_attempt_steps} qas
                    ON qas.id = ls.maxid
                 WHERE 1=1
                   $previewwhere
                   AND qa.state IN (:finished, :overdue, :abandoned)
                   AND qa.timefinish > 0
                   $timewhere
                   AND cm.deletioninprogress = 0
                   AND cm.visible = 1
                   AND cm.completion <> 0
                   AND qas.state = :needs";

        try {
            $totals['quiz'] = (int)$DB->get_field_sql($sql, $params);
        } catch (Throwable $e) {
            if (is_array($dbg)) { $dbg['pending_totals_error_quiz'] = $e->getMessage(); }
        }
    }

    // FORUM (solo si es calificable en gradebook).
    if ($mgr->table_exists('forum') && $mgr->table_exists('forum_discussions') && $mgr->table_exists('forum_posts') &&
        $mgr->table_exists('grade_items') && $mgr->table_exists('grade_grades') &&
        $mgr->table_exists('course_modules') && $mgr->table_exists('modules')) {

        $params = [
            'courseid_f' => $courseid,
            'courseid_cm' => $courseid,
            'courseid_gi' => $courseid,
        ];

        $timewhere = '';
        // forum_posts tiene created; si no existe, no filtramos por fecha
        if ($mgr->field_exists('forum_posts', 'created')) {
            if ($starttime) { $timewhere .= " AND p.created >= :stt"; $params['stt'] = $starttime; }
            if ($endtime)   { $timewhere .= " AND p.created <= :ett"; $params['ett'] = $endtime; }
        }

        $postdeletedwhere = '';
        if ($mgr->field_exists('forum_posts', 'deleted')) {
            $postdeletedwhere = " AND p.deleted = 0 ";
        }

        $sql = "SELECT COUNT(DISTINCT p.id) AS cnt
                  FROM {forum_posts} p
                  JOIN {forum_discussions} d
                    ON d.id = p.discussion
                  JOIN {forum} f
                    ON f.id = d.forum
                   AND f.course = :courseid_f
                  JOIN {course_modules} cm
                    ON cm.course = :courseid_cm
                   AND cm.instance = f.id
                  JOIN {modules} m
                    ON m.id = cm.module
                   AND m.name = 'forum'
                  JOIN {grade_items} gi
                    ON gi.courseid = :courseid_gi
                   AND gi.itemtype = 'mod'
                   AND gi.itemmodule = 'forum'
                   AND gi.iteminstance = f.id
             LEFT JOIN {grade_grades} gg
                    ON gg.itemid = gi.id
                   AND gg.userid = p.userid
                 WHERE 1=1
                   $postdeletedwhere
                   $timewhere
                   AND cm.deletioninprogress = 0
                   AND cm.visible = 1
                   AND cm.completion <> 0
                   AND (gg.id IS NULL OR gg.finalgrade IS NULL)";

        try {
            $totals['forum'] = (int)$DB->get_field_sql($sql, $params);
        } catch (Throwable $e) {
            if (is_array($dbg)) { $dbg['pending_totals_error_forum'] = $e->getMessage(); }
        }
    }

    $totals['total'] = (int)$totals['assign'] + (int)$totals['quiz'] + (int)$totals['forum'];

    if (is_array($dbg)) {
        $dbg['pending_totals'] = $totals;
    }

    return $totals;
}

/* =========================================================
 * DEBUG helpers (meta de cm + grade items)
 * ========================================================= */

function local_mai_participation_get_cmid_meta(int $courseid, array $cmids): array {
    $course = get_course($courseid);
    $modinfo = get_fast_modinfo($course);

    $out = [];
    foreach (array_values(array_unique(array_map('intval', $cmids))) as $cmid) {
        if (!empty($modinfo->cms[$cmid])) {
            $cm = $modinfo->cms[$cmid];
            $out[$cmid] = [
                'cmid' => (int)$cmid,
                'mod'  => (string)$cm->modname,
                'name' => (string)$cm->name,
                'uservisible' => (int)!empty($cm->uservisible),
                'completion'  => (int)($cm->completion ?? 0),
            ];
        } else {
            $out[$cmid] = [
                'cmid' => (int)$cmid,
                'mod'  => '?',
                'name' => '(cm no encontrado en modinfo)',
                'uservisible' => 0,
                'completion'  => 0,
            ];
        }
    }
    return $out;
}

function local_mai_participation_get_gradable_activities_via_gradeitems(int $courseid): array {
    global $DB;

    $mgr = $DB->get_manager();
    if (!$mgr->table_exists('grade_items') || !$mgr->table_exists('course_modules') || !$mgr->table_exists('modules')) {
        return [];
    }

    $sql = "SELECT gi.id AS gradeitemid,
                   gi.itemmodule,
                   gi.iteminstance,
                   gi.itemname,
                   cm.id AS cmid
              FROM {grade_items} gi
              JOIN {modules} m ON m.name = gi.itemmodule
              JOIN {course_modules} cm
                ON cm.course = gi.courseid
               AND cm.module = m.id
               AND cm.instance = gi.iteminstance
             WHERE gi.courseid = :courseid
               AND gi.itemtype = 'mod'
               AND gi.itemmodule IS NOT NULL";

    try {
        $rows = $DB->get_records_sql($sql, ['courseid' => $courseid]);
    } catch (Throwable $e) {
        return [];
    }

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'cmid' => (int)($r->cmid ?? 0),
            'mod'  => (string)($r->itemmodule ?? ''),
            'itemname' => (string)($r->itemname ?? ''),
            'gradeitemid' => (int)($r->gradeitemid ?? 0),
        ];
    }
    return $out;
}

/* =========================================================
 * Entregadas sin calificar por alumno:
 * - Assign submitted sin grade
 * - Quiz needsgrading
 * - Forum calificable sin grade
 * - Feedback (opcional)
 * ========================================================= */
function local_mai_participation_get_submitted_ungraded_cmids_map(int $courseid, array $userids, array &$dbg = null): array {
    global $DB;

    $out = [];
    $userids = array_values(array_unique(array_map('intval', $userids)));
    if (empty($userids)) { return $out; }

    $mgr = $DB->get_manager();
    list($insql, $inparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');

    // ✅ Si quieres que "feedback" cuente como "entregado pendiente de revisión"
    // (aunque NO sea calificable en Moodle), ponlo en true.
    $countfeedbackasungraded = false;

    if (is_array($dbg)) {
        $dbg['assign_rows'] = 0;
        $dbg['quiz_rows'] = 0;
        $dbg['forum_rows'] = 0;
        $dbg['feedback_rows'] = 0;

        $dbg['assign_samples'] = [];
        $dbg['quiz_samples'] = [];
        $dbg['forum_samples'] = [];
        $dbg['feedback_samples'] = [];

        $dbg['assign_status_counts'] = [];
        $dbg['errors'] = [];
    }

    /* ---------------- ASSIGN ---------------- */
    if ($mgr->table_exists('assign') && $mgr->table_exists('assign_submission') && $mgr->table_exists('assign_grades')) {

        $paramsA = $inparams + [
            'courseid_a'  => $courseid,
            'courseid_cm' => $courseid,
            'st_sub'      => 'submitted',
        ];

        if (is_array($dbg)) {
            $sqlStatus = "SELECT s.status, COUNT(DISTINCT s.userid) AS cnt
                            FROM {assign_submission} s
                            JOIN {assign} a
                              ON a.id = s.assignment
                             AND a.course = :courseid_a
                            WHERE s.latest = 1
                              AND s.userid $insql
                           GROUP BY s.status";
            try {
                $rows = $DB->get_records_sql($sqlStatus, $paramsA);
                foreach ($rows as $r) {
                    $dbg['assign_status_counts'][] = [
                        'status' => (string)$r->status,
                        'cnt'    => (int)$r->cnt,
                    ];
                }
            } catch (Throwable $e) {
                $dbg['errors'][] = 'ASSIGN(status): '.$e->getMessage();
            }
        }

        $sqlInd = "SELECT DISTINCT
                          s.userid AS userid,
                          cm.id    AS cmid,
                          a.name   AS activityname,
                          s.status AS sstatus,
                          g.grade  AS ggrade
                     FROM {assign_submission} s
                     JOIN {assign} a
                       ON a.id = s.assignment
                      AND a.course = :courseid_a
                     JOIN {course_modules} cm
                       ON cm.course = :courseid_cm
                      AND cm.instance = a.id
                     JOIN {modules} m
                       ON m.id = cm.module
                      AND m.name = 'assign'
                LEFT JOIN {assign_grades} g
                       ON g.assignment = s.assignment
                      AND g.userid = s.userid
                      AND (g.attemptnumber = s.attemptnumber OR g.attemptnumber IS NULL OR g.attemptnumber = -1)
                    WHERE s.latest = 1
                      AND s.userid <> 0
                      AND s.userid $insql
                      AND s.status = :st_sub
                      AND cm.deletioninprogress = 0
                      AND cm.visible = 1
                      AND cm.completion <> 0
                      AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0)";

        try {
            $rs = $DB->get_recordset_sql($sqlInd, $paramsA);
            foreach ($rs as $r) {
                $uid  = (int)$r->userid;
                $cmid = (int)$r->cmid;
                if ($uid > 0 && $cmid > 0) { $out[$uid][] = $cmid; }

                if (is_array($dbg)) {
                    $dbg['assign_rows']++;
                    if (count($dbg['assign_samples']) < 25) {
                        $dbg['assign_samples'][] = [
                            'userid' => $uid,
                            'cmid' => $cmid,
                            'activityname' => (string)$r->activityname,
                            'sstatus' => (string)$r->sstatus,
                            'ggrade' => is_null($r->ggrade) ? null : (float)$r->ggrade,
                        ];
                    }
                }
            }
            $rs->close();
        } catch (Throwable $e) {
            if (is_array($dbg)) { $dbg['errors'][] = 'ASSIGN(ind): '.$e->getMessage(); }
        }

        // Team submissions.
        if ($mgr->table_exists('groups_members')) {
            $paramsT = $inparams + [
                'courseid_a_t'  => $courseid,
                'courseid_cm_t' => $courseid,
                'st_sub_t'      => 'submitted',
            ];

            $sqlTeam = "SELECT DISTINCT
                               gm.userid AS userid,
                               cm.id     AS cmid,
                               g.grade   AS ggrade
                          FROM {assign_submission} s
                          JOIN {assign} a
                            ON a.id = s.assignment
                           AND a.course = :courseid_a_t
                          JOIN {course_modules} cm
                            ON cm.course = :courseid_cm_t
                           AND cm.instance = a.id
                          JOIN {modules} m
                            ON m.id = cm.module
                           AND m.name = 'assign'
                          JOIN {groups_members} gm
                            ON gm.groupid = s.groupid
                     LEFT JOIN {assign_grades} g
                            ON g.assignment = s.assignment
                           AND g.userid = gm.userid
                           AND (g.attemptnumber = s.attemptnumber OR g.attemptnumber IS NULL OR g.attemptnumber = -1)
                         WHERE s.latest = 1
                           AND s.userid = 0
                           AND s.groupid > 0
                           AND gm.userid $insql
                           AND s.status = :st_sub_t
                           AND cm.deletioninprogress = 0
                           AND cm.visible = 1
                           AND cm.completion <> 0
                           AND (g.id IS NULL OR g.grade IS NULL OR g.grade < 0)";

            try {
                $rs = $DB->get_recordset_sql($sqlTeam, $paramsT);
                foreach ($rs as $r) {
                    $uid  = (int)$r->userid;
                    $cmid = (int)$r->cmid;
                    if ($uid > 0 && $cmid > 0) { $out[$uid][] = $cmid; }
                    if (is_array($dbg)) { $dbg['assign_rows']++; }
                }
                $rs->close();
            } catch (Throwable $e) {
                if (is_array($dbg)) { $dbg['errors'][] = 'ASSIGN(team): '.$e->getMessage(); }
            }
        }
    }

    /* ---------------- QUIZ needsgrading ---------------- */
    if ($mgr->table_exists('quiz') && $mgr->table_exists('quiz_attempts') &&
        $mgr->table_exists('question_attempts') && $mgr->table_exists('question_attempt_steps')) {

        $haspreview = $mgr->field_exists('quiz_attempts', 'preview');
        $previewwhere = $haspreview ? " AND qa.preview = 0 " : "";

        $paramsQ = $inparams + [
            'courseid_q'  => $courseid,
            'courseid_cm' => $courseid,
            'finished'    => 'finished',
            'overdue'     => 'overdue',
            'abandoned'   => 'abandoned',
            'needs'       => 'needsgrading',
        ];

        $lastStepsSql = "SELECT questionattemptid, MAX(id) AS maxid
                           FROM {question_attempt_steps}
                       GROUP BY questionattemptid";

        $sqlQuiz = "SELECT DISTINCT
                           qa.userid AS userid,
                           cm.id     AS cmid,
                           q.name    AS activityname,
                           qas.state AS stepstate
                      FROM {quiz_attempts} qa
                      JOIN {quiz} q
                        ON q.id = qa.quiz
                       AND q.course = :courseid_q
                      JOIN {course_modules} cm
                        ON cm.course = :courseid_cm
                       AND cm.instance = q.id
                      JOIN {modules} m
                        ON m.id = cm.module
                       AND m.name = 'quiz'
                      JOIN {question_attempts} qat
                        ON qat.questionusageid = qa.uniqueid
                      JOIN ($lastStepsSql) ls
                        ON ls.questionattemptid = qat.id
                      JOIN {question_attempt_steps} qas
                        ON qas.id = ls.maxid
                     WHERE qa.userid $insql
                           $previewwhere
                       AND qa.state IN (:finished, :overdue, :abandoned)
                       AND qa.timefinish > 0
                       AND cm.deletioninprogress = 0
                       AND cm.visible = 1
                       AND cm.completion <> 0
                       AND qas.state = :needs";

        try {
            $rs = $DB->get_recordset_sql($sqlQuiz, $paramsQ);
            foreach ($rs as $r) {
                $uid  = (int)$r->userid;
                $cmid = (int)$r->cmid;
                if ($uid > 0 && $cmid > 0) { $out[$uid][] = $cmid; }

                if (is_array($dbg)) {
                    $dbg['quiz_rows']++;
                    if (count($dbg['quiz_samples']) < 25) {
                        $dbg['quiz_samples'][] = [
                            'userid' => $uid,
                            'cmid' => $cmid,
                            'activityname' => (string)$r->activityname,
                            'stepstate' => (string)$r->stepstate,
                        ];
                    }
                }
            }
            $rs->close();
        } catch (Throwable $e) {
            if (is_array($dbg)) { $dbg['errors'][] = 'QUIZ: '.$e->getMessage(); }
        }
    }

    /* ---------------- FORUM calificable sin grade ---------------- */
    if ($mgr->table_exists('forum') && $mgr->table_exists('forum_discussions') && $mgr->table_exists('forum_posts') &&
        $mgr->table_exists('grade_items') && $mgr->table_exists('grade_grades')) {

        $paramsF = $inparams + [
            'courseid_f'  => $courseid,
            'courseid_cm' => $courseid,
            'courseid_gi' => $courseid,
        ];

        $postdeletedwhere = '';
        if ($mgr->field_exists('forum_posts', 'deleted')) {
            $postdeletedwhere = " AND p.deleted = 0 ";
        }

        $sqlForum = "SELECT DISTINCT
                            p.userid AS userid,
                            cm.id    AS cmid,
                            f.name   AS activityname,
                            gg.finalgrade AS finalgrade
                       FROM {forum_posts} p
                       JOIN {forum_discussions} d
                         ON d.id = p.discussion
                       JOIN {forum} f
                         ON f.id = d.forum
                        AND f.course = :courseid_f
                       JOIN {course_modules} cm
                         ON cm.course = :courseid_cm
                        AND cm.instance = f.id
                       JOIN {modules} m
                         ON m.id = cm.module
                        AND m.name = 'forum'
                       JOIN {grade_items} gi
                         ON gi.courseid = :courseid_gi
                        AND gi.itemtype = 'mod'
                        AND gi.itemmodule = 'forum'
                        AND gi.iteminstance = f.id
                LEFT JOIN {grade_grades} gg
                         ON gg.itemid = gi.id
                        AND gg.userid = p.userid
                      WHERE p.userid $insql
                            $postdeletedwhere
                        AND cm.deletioninprogress = 0
                        AND cm.visible = 1
                        AND cm.completion <> 0
                        AND (gg.id IS NULL OR gg.finalgrade IS NULL)";

        try {
            $rs = $DB->get_recordset_sql($sqlForum, $paramsF);
            foreach ($rs as $r) {
                $uid  = (int)$r->userid;
                $cmid = (int)$r->cmid;
                if ($uid > 0 && $cmid > 0) { $out[$uid][] = $cmid; }

                if (is_array($dbg)) {
                    $dbg['forum_rows']++;
                    if (count($dbg['forum_samples']) < 25) {
                        $dbg['forum_samples'][] = [
                            'userid' => $uid,
                            'cmid' => $cmid,
                            'activityname' => (string)$r->activityname,
                            'finalgrade' => is_null($r->finalgrade) ? null : (float)$r->finalgrade,
                        ];
                    }
                }
            }
            $rs->close();
        } catch (Throwable $e) {
            if (is_array($dbg)) { $dbg['errors'][] = 'FORUM: '.$e->getMessage(); }
        }
    }

    /* ---------------- FEEDBACK (OPCIONAL) ---------------- */
    if ($countfeedbackasungraded &&
        $mgr->table_exists('feedback') && $mgr->table_exists('feedback_completed')) {

        $paramsFB = $inparams + [
            'courseid_fb'  => $courseid,
            'courseid_cm'  => $courseid,
        ];

        $sqlFb = "SELECT DISTINCT
                         fc.userid AS userid,
                         cm.id     AS cmid,
                         fb.name   AS activityname
                    FROM {feedback_completed} fc
                    JOIN {feedback} fb
                      ON fb.id = fc.feedback
                     AND fb.course = :courseid_fb
                    JOIN {course_modules} cm
                      ON cm.course = :courseid_cm
                     AND cm.instance = fb.id
                    JOIN {modules} m
                      ON m.id = cm.module
                     AND m.name = 'feedback'
                   WHERE fc.userid $insql
                     AND cm.deletioninprogress = 0
                     AND cm.visible = 1
                     AND cm.completion <> 0";

        try {
            $rs = $DB->get_recordset_sql($sqlFb, $paramsFB);
            foreach ($rs as $r) {
                $uid  = (int)$r->userid;
                $cmid = (int)$r->cmid;
                if ($uid > 0 && $cmid > 0) { $out[$uid][] = $cmid; }

                if (is_array($dbg)) {
                    $dbg['feedback_rows']++;
                    if (count($dbg['feedback_samples']) < 25) {
                        $dbg['feedback_samples'][] = [
                            'userid' => $uid,
                            'cmid' => $cmid,
                            'activityname' => (string)$r->activityname,
                        ];
                    }
                }
            }
            $rs->close();
        } catch (Throwable $e) {
            if (is_array($dbg)) { $dbg['errors'][] = 'FEEDBACK: '.$e->getMessage(); }
        }
    }

    foreach ($out as $uid => $cmids) {
        $out[$uid] = array_values(array_unique(array_map('intval', $cmids)));
    }

    return $out;
}

/* =========================================================
 * MAIN: data (students/teachers)
 * ========================================================= */

function local_mai_get_participation_data(int $courseid, array $filters = []): array {
    global $DB;

    $course = get_course($courseid);
    $coursecontext = context_course::instance($courseid);

    $categoryid = isset($filters['categoryid']) ? (int)$filters['categoryid'] : 0;
    $cohortid   = isset($filters['cohortid']) ? (int)$filters['cohortid'] : 0;
    $groupid    = isset($filters['groupid']) ? (int)$filters['groupid'] : 0;

    $usertype    = isset($filters['usertype']) ? (string)$filters['usertype'] : 'students';
    $teachermode = isset($filters['teachermode']) ? (string)$filters['teachermode'] : 'all';

    $startdatestr = isset($filters['startdate']) ? trim((string)$filters['startdate']) : '';
    $enddatestr   = isset($filters['enddate']) ? trim((string)$filters['enddate']) : '';

    $debugflag = !empty($filters['debug']);

    $starttime = 0;
    $endtime = 0;
    if ($startdatestr !== '' && $startdatestr !== '0') { $starttime = strtotime($startdatestr.' 00:00:00') ?: 0; }
    if ($enddatestr   !== '' && $enddatestr   !== '0') { $endtime   = strtotime($enddatestr.' 23:59:59') ?: 0; }

    $datesfilteron = ($starttime || $endtime) ? true : false;

    if ($categoryid && (int)$course->category !== $categoryid) {
        return [
            'usertype' => $usertype,
            'course' => $course,
            'activos' => [],
            'inactivos' => [],
            'nuncaingresaron' => [],
            'profesores' => [],
            'counts' => ['active' => 0, 'inactive' => 0, 'never' => 0],
            'total' => 0,
            'debug' => $debugflag ? ['note' => 'category mismatch'] : null,
        ];
    }

    $effectivecohortid = ($usertype === 'teachers') ? 0 : $cohortid;
    $effectivegroupid  = ($usertype === 'teachers') ? 0 : $groupid;

    $fields = 'u.id, u.firstname, u.lastname, u.email, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename';
    $enrolled = get_enrolled_users($coursecontext, '', $effectivegroupid ?: 0, $fields, 'u.lastname, u.firstname', 0, 0, false);

    if (empty($enrolled)) {
        return [
            'usertype' => $usertype,
            'course' => $course,
            'activos' => [],
            'inactivos' => [],
            'nuncaingresaron' => [],
            'profesores' => [],
            'counts' => ['active' => 0, 'inactive' => 0, 'never' => 0],
            'total' => 0,
            'debug' => $debugflag ? ['note' => 'no enrolled'] : null,
        ];
    }

    $enrolledids = array_map(function($u){ return (int)$u->id; }, $enrolled);

    // cohort filter
    $cohortuserids = null;
    if ($effectivecohortid) {
        $cohortuserids = $DB->get_fieldset_sql("SELECT userid FROM {cohort_members} WHERE cohortid = :cid", ['cid' => $effectivecohortid]);
        $cohortuserids = array_map('intval', $cohortuserids);
        if (empty($cohortuserids)) {
            return [
                'usertype' => $usertype,
                'course' => $course,
                'activos' => [],
                'inactivos' => [],
                'nuncaingresaron' => [],
                'profesores' => [],
                'counts' => ['active' => 0, 'inactive' => 0, 'never' => 0],
                'total' => 0,
                'debug' => $debugflag ? ['note' => 'cohort empty'] : null,
            ];
        }
    }

    // role filter
    if ($usertype === 'teachers') {
        $roleids_editing = local_mai_participation_get_roleids_by_archetype(['editingteacher']);
        $roleids_teacher = local_mai_participation_get_roleids_by_archetype(['teacher']);

        if ($teachermode === 'editing') {
            $roleids = $roleids_editing;
        } else if ($teachermode === 'nonediting') {
            $roleids = $roleids_teacher;
        } else {
            $roleids = array_values(array_unique(array_merge($roleids_editing, $roleids_teacher)));
        }

        $targetuserids = local_mai_participation_get_userids_with_roleids($coursecontext->id, $roleids);
    } else {
        $roleids_student = local_mai_participation_get_roleids_by_archetype(['student']);
        $targetuserids = local_mai_participation_get_userids_with_roleids($coursecontext->id, $roleids_student);
    }

    $targetset = array_flip(array_map('intval', $targetuserids));

    $finaluserids = [];
    foreach ($enrolledids as $uid) {
        if (!isset($targetset[$uid])) { continue; }
        if ($cohortuserids !== null && !in_array($uid, $cohortuserids, true)) { continue; }
        $finaluserids[] = (int)$uid;
    }

    if (empty($finaluserids)) {
        return [
            'usertype' => $usertype,
            'course' => $course,
            'activos' => [],
            'inactivos' => [],
            'nuncaingresaron' => [],
            'profesores' => [],
            'counts' => ['active' => 0, 'inactive' => 0, 'never' => 0],
            'total' => 0,
            'debug' => $debugflag ? ['note' => 'finaluserids empty'] : null,
        ];
    }

    $enroltimes = local_mai_participation_get_enroltimes($courseid, $finaluserids);
    $groupsmap  = local_mai_participation_get_groups_map($courseid, $finaluserids);
    $cohortsmap = local_mai_participation_get_cohorts_map($finaluserids);

    $usersbyid = [];
    foreach ($enrolled as $u) {
        $uid = (int)$u->id;
        if (in_array($uid, $finaluserids, true)) { $usersbyid[$uid] = $u; }
    }

        /* =========================
     * TEACHERS MODE
     * ========================= */
    if ($usertype === 'teachers') {
        $debug = $debugflag ? ['note' => 'teachers mode'] : null;

        // 1) Pendientes globales del curso
        $pendingtotals = local_mai_participation_get_pending_grading_totals($courseid, $starttime, $endtime, $debug);

        // 2) Mensajes internos
      $msgcounts = local_mai_participation_get_message_counts($finaluserids, $starttime, $endtime, $debug);


        $profesores = [];
        foreach ($finaluserids as $uid) {
            $user = $usersbyid[$uid] ?? null;
            if (!$user) { continue; }

            $fullname = fullname($user);
            $lastaccess = (int)$DB->get_field('user_lastaccess', 'timeaccess', ['userid' => $uid, 'courseid' => $courseid]);
            $enroltime  = (int)($enroltimes[$uid] ?? 0);

            $m = $msgcounts[$uid] ?? ['received' => 0, 'sent' => 0];

            $profesores[] = (object)[
                'fullname' => $fullname,
                'email' => $user->email,
                'group' => '-',
                'lastaccess' => $lastaccess,
                'enroltime' => $enroltime,
                'ungraded' => (int)($pendingtotals['total'] ?? 0),
                'messages_received' => (int)($m['received'] ?? 0),
                'messages_sent' => (int)($m['sent'] ?? 0),
            ];
        }

        return [
            'usertype' => 'teachers',
            'course' => $course,
            'activos' => [],
            'inactivos' => [],
            'nuncaingresaron' => [],
            'profesores' => $profesores,
            'counts' => ['active' => count($profesores), 'inactive' => 0, 'never' => 0],
            'total' => count($profesores),
            'debug' => $debugflag ? $debug : null,
        ];
    }

    /* =========================
     * STUDENTS MODE
     * ========================= */

    $logstats = local_mai_participation_get_log_stats($courseid, $finaluserids, $starttime, $endtime);

    $trackablecmids = local_mai_participation_get_trackable_cmids($courseid);
    $trackableset = array_flip($trackablecmids);
    $totalactivities = count($trackablecmids);

    $completedcmidsmap = local_mai_participation_get_completed_cmids_map_via_completioninfo($courseid, $finaluserids);

    $debug = null;
    if ($debugflag) {
        $debug = [
            'debug' => 1,
            'courseid' => $courseid,
            'usercount' => count($finaluserids),
            'gradable_gradeitems' => local_mai_participation_get_gradable_activities_via_gradeitems($courseid),
        ];
    }

    $submittedungradedmap = local_mai_participation_get_submitted_ungraded_cmids_map($courseid, $finaluserids, $debug);

    if (is_array($debug)) {
        $cmidsAll = [];
        $activityUserCount = [];
        foreach ($submittedungradedmap as $uid => $cmids) {
            foreach ($cmids as $cmid) {
                $cmid = (int)$cmid;
                $cmidsAll[$cmid] = true;
                $activityUserCount[$cmid] = ($activityUserCount[$cmid] ?? 0) + 1;
            }
        }
        $meta = local_mai_participation_get_cmid_meta($courseid, array_keys($cmidsAll));
        $list = [];
        foreach ($activityUserCount as $cmid => $cnt) {
            $m = $meta[$cmid] ?? ['cmid'=>$cmid,'mod'=>'?','name'=>'?'];
            $list[] = [
                'cmid' => (int)$cmid,
                'mod'  => (string)$m['mod'],
                'name' => (string)$m['name'],
                'users' => (int)$cnt,
            ];
        }
        usort($list, function($a,$b){ return $b['users'] <=> $a['users']; });

        $debug['detected_pending_activities'] = $list;
        $debug['detected_pending_total_users_with_any'] = count(array_filter($submittedungradedmap, function($cmids){ return !empty($cmids); }));
    }

    $activos = [];
    $inactivos = [];
    $nuncaingresaron = [];

    foreach ($finaluserids as $uid) {
        $user = $usersbyid[$uid] ?? null;
        if (!$user) { continue; }

        $fullname = fullname($user);

        $cohortname = $effectivecohortid
            ? ((string)($DB->get_field('cohort', 'name', ['id' => $effectivecohortid]) ?: ''))
            : ((string)($cohortsmap[$uid] ?? ''));

        $groupname = $groupsmap[$uid] ?? '';
        $enroltime = (int)($enroltimes[$uid] ?? 0);

        $lastaccess_historical = (int)$DB->get_field('user_lastaccess', 'timeaccess', ['userid' => $uid, 'courseid' => $courseid]);

        $ls = $logstats[$uid] ?? ['clicks' => 0, 'minutes' => 0, 'firstlog' => 0, 'lastlog' => 0];
        $clicks = (int)($ls['clicks'] ?? 0);
        $minutes = (int)($ls['minutes'] ?? 0);

        $lastaccess_for_report = $datesfilteron ? (int)($ls['lastlog'] ?? 0) : $lastaccess_historical;
        $has_access_in_period = $datesfilteron ? ($clicks > 0) : (!empty($lastaccess_historical));

        $completedcmids = $completedcmidsmap[$uid] ?? [];
        $completedcmids = array_values(array_unique(array_map('intval', $completedcmids)));
        $completedcmids = array_values(array_filter($completedcmids, function($cmid) use ($trackableset){
            return isset($trackableset[(int)$cmid]);
        }));
        $completedactivities = count($completedcmids);

        $ungradedcmids = $submittedungradedmap[$uid] ?? [];
        $ungradedcmids = array_values(array_unique(array_map('intval', $ungradedcmids)));
        $submittedungraded = count($ungradedcmids);

        $progress = $totalactivities > 0 ? (int)round(($completedactivities / $totalactivities) * 100) : 0;

        if ($has_access_in_period) {
            if (($completedactivities + $submittedungraded) > 0) {
                $activos[] = (object)[
                    'fullname' => $fullname,
                    'email' => $user->email,
                    'cohort' => $cohortname,
                    'group' => $groupname ?: '-',
                    'enroltime' => $enroltime,
                    'lastaccess' => $lastaccess_for_report,
                    'completedactivities' => $completedactivities,
                    'submittedungraded' => $submittedungraded,
                    'progress' => $progress,
                    'minutes' => $minutes,
                    'clicks' => $clicks,
                ];
            } else {
                $inactivos[] = (object)[
                    'fullname' => $fullname,
                    'email' => $user->email,
                    'cohort' => $cohortname,
                    'group' => $groupname ?: '-',
                    'enroltime' => $enroltime,
                    'lastaccess' => $lastaccess_for_report,
                    'minutes' => $minutes,
                    'clicks' => $clicks,
                    'completedactivities' => 0,
                    'submittedungraded' => 0,
                    'progress' => 0,
                ];
            }
            continue;
        }

        if ($datesfilteron && $enroltime) {
            if ($starttime && $enroltime < $starttime) { continue; }
            if ($endtime && $enroltime > $endtime) { continue; }
        }

        $nuncaingresaron[] = (object)[
            'fullname' => $fullname,
            'email' => $user->email,
            'cohort' => $cohortname,
            'group' => $groupname ?: '-',
            'enroltime' => $enroltime,
        ];
    }

    $counts = [
        'active' => count($activos),
        'inactive' => count($inactivos),
        'never' => count($nuncaingresaron),
    ];

    $result = [
        'usertype' => 'students',
        'course' => $course,
        'activos' => $activos,
        'inactivos' => $inactivos,
        'nuncaingresaron' => $nuncaingresaron,
        'profesores' => [],
        'counts' => $counts,
        'total' => array_sum($counts),
        'totalactivities' => $totalactivities,
    ];

    if ($debugflag) {
        $result['debug'] = $debug;
    }

    return $result;
}
