<?php
// local/mai/classes/task/check_inactivity_alerts.php

namespace local_mai\task;

defined('MOODLE_INTERNAL') || die();

global $CFG;

require_once($CFG->libdir . '/enrollib.php');
require_once($CFG->libdir . '/pdflib.php');
require_once($CFG->libdir . '/excellib.class.php');

use core\task\scheduled_task;

class check_inactivity_alerts extends scheduled_task {

    public function get_name() {
        return get_string('task_check_inactividad_alerts', 'local_mai');
    }

    public function execute() {
        global $DB;

        // ====== FLAGS de prueba (para forzar envío) ======
        // MAI_FORCE_SEND=1 MAI_IGNORE_WINDOW=1 php admin/cli/scheduled_task.php --execute="\\local_mai\\task\\check_inactivity_alerts" --showdebugging
        $forcesend     = (int)(getenv('MAI_FORCE_SEND') ?: 0) === 1;
        $ignorewindow  = (int)(getenv('MAI_IGNORE_WINDOW') ?: 0) === 1;

        mtrace('[local_mai] Ejecutando tarea: check_inactivity_alerts'
            . ($forcesend ? ' [MAI_FORCE_SEND=1]' : '')
            . ($ignorewindow ? ' [MAI_IGNORE_WINDOW=1]' : ''));

        $globalconfig = get_config('local_mai');

        if (isset($globalconfig->alerts_enabled) && (int)$globalconfig->alerts_enabled === 0) {
            mtrace('[local_mai] Sistema global de alertas desactivado (config local_mai->alerts_enabled=0).');
            return;
        }

        $rules = $DB->get_records('local_mai_notif_rules', ['enabled' => 1], 'programid ASC, termid ASC, name ASC');
        if (empty($rules)) {
            mtrace('[local_mai] No hay reglas activas en local_mai_notif_rules. Nada que hacer.');
            return;
        }

        $now = time();
        $supportuser = \core_user::get_support_user();

        foreach ($rules as $rule) {
            mtrace('--------------------------------------------------');
            mtrace('[local_mai] Procesando regla ID ' . $rule->id . ' - "' . $rule->name . '"');

            if (empty($rule->alertsenabled)) {
                mtrace('[local_mai] Alertas desactivadas para esta regla. Se omite.');
                continue;
            }

            // Ventana 6h por regla (en test puedes ignorarla)
            $lastcheck = isset($rule->last_alerts_checked) ? (int)$rule->last_alerts_checked : 0;
            if (!$ignorewindow && !empty($lastcheck)) {
                $diff = $now - $lastcheck;
                if ($diff < (6 * HOURSECS)) {
                    mtrace('[local_mai] Regla revisada hace ' . round($diff / 3600, 1) . ' h. Se omite por ventana de 6h.');
                    continue;
                }
            }

            // Parámetros
            $days      = max(1, (int)($rule->alert_days_inactive ?? 7));
            $threshold = max(0, (int)($rule->alert_group_inactivity ?? 0));
            $cutoff    = $now - ($days * DAYSECS);

            // Canales
            $channelsstr = $rule->alert_channels ?? '';
            if ($channelsstr === '' && !empty($globalconfig->alert_channels)) {
                $channelsstr = $globalconfig->alert_channels;
            }
            if ($channelsstr === '') {
                $channelsstr = 'internal';
            }
            $channels = array_filter(array_map('trim', explode(',', strtolower($channelsstr))));

            // Mensajes
            $studentmsg = trim($rule->alert_student_message ?? '');
            if ($studentmsg === '') {
                $studentmsg = !empty($globalconfig->alert_student_message)
                    ? $globalconfig->alert_student_message
                    : '{{fullname}}, te invitamos a continuar tus actividades en la plataforma. Tu progreso es importante.';
            }

            $coordmsg = trim($rule->alert_coord_message ?? '');
            if ($coordmsg === '') {
                $coordmsg = !empty($globalconfig->alert_coord_message)
                    ? $globalconfig->alert_coord_message
                    : 'Se ha detectado un grupo con alta inactividad. Te sugerimos revisar las actividades y contactar a los estudiantes.';
            }

            $alertrecipients = trim($rule->alert_recipients ?? '');
            if ($alertrecipients === '' && !empty($globalconfig->alert_recipients)) {
                $alertrecipients = $globalconfig->alert_recipients;
            }

            $reportformat = $rule->report_format ?? ($globalconfig->report_format ?? 'pdf');
            if ($reportformat !== 'xlsx') {
                $reportformat = 'pdf';
            }

            // Cursos en ámbito
            $monitoredcourseids = $this->resolve_courses_for_rule($rule);
            if (empty($monitoredcourseids)) {
                mtrace('[local_mai] La regla no tiene cursos visibles dentro de su ámbito. Se omite.');
                $this->mark_rule_checked($rule->id);
                continue;
            }

            mtrace('[local_mai] Umbral estudiante: ' . $days . ' días, umbral grupo: ' . $threshold
                . '%. Cursos monitoreados: ' . implode(',', $monitoredcourseids));

            // ==========================================================
            // Construir usuarios monitoreados SOLO "student"
            // y EXCLUIR cualquier teacher/editingteacher.
            // ==========================================================
            $studentroleids = $this->get_student_roleids();
            $teacherroleids = $this->get_teacher_roleids();

            if (empty($studentroleids)) {
                mtrace('[local_mai] ADVERTENCIA: No encontré roles con archetype/shortname "student". Haré fallback a inscritos, excluyendo docentes.');
            }

            $monitoreduserids = $this->get_monitored_student_userids_for_courses(
                $monitoredcourseids,
                $studentroleids,
                $teacherroleids
            );

            mtrace('[local_mai] Usuarios monitoreados (solo estudiantes; docentes excluidos): ' . count($monitoreduserids));

            $userfields = 'id, username, firstname, lastname, email, lastaccess,
               firstnamephonetic, lastnamephonetic, middlename, alternatename';

            // ===== 1) Estudiantes inactivos =====
            $inactiveusers = [];
            if (!empty($monitoreduserids) && !$forcesend) {
                list($insql, $params) = $DB->get_in_or_equal($monitoreduserids, SQL_PARAMS_NAMED, 'uid');
                $params['cutoff'] = $cutoff;

                $select = "id $insql
                           AND deleted = 0
                           AND suspended = 0
                           AND (lastaccess = 0 OR lastaccess <= :cutoff)";

                $inactiveusers = $DB->get_records_select('user', $select, $params, 'lastname, firstname', $userfields);
            }

            // Si MAI_FORCE_SEND=1, tomamos 1 usuario cualquiera para probar.
            if ($forcesend) {
                if (!empty($monitoreduserids)) {
                    $firstid = reset($monitoreduserids);
                    $u = $DB->get_record('user', ['id' => $firstid], $userfields, IGNORE_MISSING);
                    if ($u) {
                        $inactiveusers = [$u->id => $u];
                        mtrace('[local_mai] FORCE: usando usuario id ' . $u->id . ' para prueba (ignora umbral).');
                    } else {
                        mtrace('[local_mai] FORCE: no pude cargar usuario para prueba.');
                    }
                } else {
                    mtrace('[local_mai] FORCE: no hay usuarios monitoreados en cursos para probar.');
                }
            }

            if (!empty($inactiveusers) && !empty($channels)) {
                mtrace('[local_mai] Usuarios a notificar en esta regla: ' . count($inactiveusers));

                foreach ($inactiveusers as $u) {

                    // Cursos del usuario dentro de la regla (para mostrar en email)
                    $usercourses = enrol_get_users_courses($u->id, true, 'id, fullname, category');
                    $coursenames = [];
                    foreach ($usercourses as $c) {
                        if (!in_array($c->id, $monitoredcourseids)) {
                            continue;
                        }
                        $coursenames[] = format_string($c->fullname, true, ['context' => \context_course::instance($c->id)]);
                    }

                    $courseslinehtml = '';
                    if (!empty($coursenames)) {
                        $label = (count($coursenames) === 1) ? 'Curso' : 'Cursos';
                        $courseslinehtml = '<p style="margin:10px 0 0;font-size:13px;color:#111827;"><strong>' . $label . ':</strong> '
                            . s(implode(', ', $coursenames)) . '</p>';
                    }

                    $bodycontent = str_replace(
                        ['{{fullname}}', '{{fulname}}'],
                        fullname($u),
                        $studentmsg
                    );

                    $subject = 'Recordatorio de actividades en la plataforma';

                    $messagehtml = '
                        <div style="font-family:system-ui,Arial,sans-serif;max-width:640px;margin:0 auto;padding:16px;background:#f3f4f6;">
                          <div style="background:#ffffff;border-radius:12px;border:1px solid #e5e7eb;overflow:hidden;">
                            <div style="background:#8C253E;color:#ffffff;padding:12px 18px;text-align:center;border-bottom:3px solid #FF7000;">
                              <h2 style="margin:0;font-size:16px;font-weight:600;">' . s($subject) . '</h2>
                            </div>
                            <div style="padding:18px;">
                              <div style="margin:0 0 10px;font-size:13px;color:#111827;line-height:1.6;">' . $bodycontent . '</div>
                              ' . $courseslinehtml . '
                              <p style="margin:16px 0 0;font-size:12px;color:#6b7280;">
                                Si ya retomaste tus actividades recientemente, puedes ignorar este mensaje.
                              </p>
                            </div>
                          </div>
                          <p style="margin:12px 0 0;font-size:11px;color:#9ca3af;text-align:center;">
                            Mensaje generado autom&aacute;ticamente desde el m&oacute;dulo MAI.
                          </p>
                        </div>';

                    $messagetext = html_to_text($messagehtml, 0, false);

                    // ===== A) Notificación interna =====
                    if (in_array('internal', $channels)) {
                        $eventdata = new \core\message\message();
                        $eventdata->component         = 'local_mai';
                        $eventdata->name              = 'alert_student_inactivity';
                        $eventdata->userfrom          = $supportuser;
                        $eventdata->userto            = \core_user::get_user($u->id, '*', MUST_EXIST);
                        $eventdata->subject           = $subject;
                        $eventdata->courseid          = SITEID;
                        $eventdata->fullmessage       = $messagetext;
                        $eventdata->fullmessageformat = FORMAT_PLAIN;
                        $eventdata->fullmessagehtml   = $messagehtml;
                        $eventdata->smallmessage      = 'Recordatorio de actividades en la plataforma.';
                        $eventdata->notification      = 1;

                        try {
                            $result = message_send($eventdata);
                            mtrace('[local_mai] message_send (internal) user ' . $u->id . ': ' . ($result ? 'OK' : 'FAIL'));
                        } catch (\Throwable $e) {
                            mtrace('[local_mai] ERROR message_send user ' . $u->id . ': ' . $e->getMessage());
                            mtrace($e->getTraceAsString());
                        }
                    }

                    // ===== B) Email directo =====
                    if (in_array('email', $channels)) {
                        try {
                            $sent = email_to_user(
                                $u,
                                $supportuser,
                                $subject,
                                $messagetext,
                                $messagehtml
                            );

                            mtrace('[local_mai] email_to_user user ' . $u->id . ' (' . $u->email . '): ' . ($sent ? 'OK' : 'FAIL'));

                            if (!$sent) {
                                $debuginfo = $this->get_mailer_debug_info();
                                if ($debuginfo) {
                                    mtrace('[local_mai] Mailer debug: ' . $debuginfo);
                                }
                            }
                        } catch (\Throwable $e) {
                            mtrace('[local_mai] ERROR email_to_user user ' . $u->id . ': ' . $e->getMessage());
                            mtrace($e->getTraceAsString());

                            $debuginfo = $this->get_mailer_debug_info();
                            if ($debuginfo) {
                                mtrace('[local_mai] Mailer debug: ' . $debuginfo);
                            }
                        }
                    }
                }

            } else if (empty($inactiveusers)) {
                mtrace('[local_mai] No se encontraron usuarios (o no hay usuarios para probar).');
            } else {
                mtrace('[local_mai] No hay canales de alerta configurados para esta regla.');
            }

            // ===== 2) Alertas por grupo a coordinadores (email) =====
            $groupsummary = [];
            $coursesfilter = '';
            $params = [];

            if (!empty($monitoredcourseids)) {
                list($insql, $params) = $DB->get_in_or_equal($monitoredcourseids, SQL_PARAMS_NAMED, 'cid');
                $coursesfilter = "AND c.id $insql";
            }

            $sqlgroups = "SELECT g.id, g.courseid, g.name, c.fullname AS coursename
                            FROM {groups} g
                            JOIN {course} c ON c.id = g.courseid
                           WHERE c.id <> 1 $coursesfilter";
            $groups = $DB->get_records_sql($sqlgroups, $params);

            foreach ($groups as $g) {

                // Solo miembros con rol "student" en ese curso (docentes excluidos).
                $members = $this->get_group_student_members(
                    (int)$g->id,
                    (int)$g->courseid,
                    $studentroleids,
                    $teacherroleids
                );

                $total = count($members);
                if ($total === 0) {
                    continue;
                }

                $inactive = 0;
                $membersdetails = [];

                foreach ($members as $uu) {
                    if ((int)$uu->lastaccess === 0) {
                        $segment = 'Nunca ingresó';
                        $inactive++;
                    } else if ((int)$uu->lastaccess <= $cutoff) {
                        $segment = 'Inactivo';
                        $inactive++;
                    } else {
                        $segment = 'Activo';
                    }

                    $membersdetails[] = (object)[
                        'fullname'   => fullname($uu),
                        'email'      => $uu->email,
                        'lastaccess' => (int)$uu->lastaccess,
                        'segment'    => $segment,
                    ];
                }

                $percent = ($inactive * 100) / $total;
                if ($percent >= $threshold) {
                    $groupsummary[] = [
                        'course'  => $g->coursename,
                        'group'   => $g->name,
                        'percent' => round($percent, 1),
                        'members' => $membersdetails,
                    ];
                }
            }

            $attachmentpath = $attachmentname = null;
            if (!empty($alertrecipients) && !empty($groupsummary)) {
                list($attachmentpath, $attachmentname) = $this->generate_alerts_report($groupsummary, $cutoff, $reportformat);
            }

            if (!empty($alertrecipients) && !empty($groupsummary)) {
                $emails = preg_split('/[,;]+/', $alertrecipients, -1, PREG_SPLIT_NO_EMPTY);
                $emails = array_map('trim', $emails);

                if (!empty($emails)) {
                    $summaryhtml = '<ul style="margin:0 0 0 18px;padding:0;font-size:13px;color:#111827;">';
                    foreach ($groupsummary as $gg) {
                        $summaryhtml .= '<li><strong>Curso:</strong> ' . s($gg['course'])
                            . ' | <strong>Grupo:</strong> ' . s($gg['group'])
                            . ' (' . $gg['percent'] . '% inactivos)</li>';
                    }
                    $summaryhtml .= '</ul>';

                    $bodyhtml = '
                        <div style="font-family:system-ui,Arial,sans-serif;max-width:640px;margin:0 auto;padding:16px;background:#f3f4f6;">
                          <div style="background:#ffffff;border-radius:12px;border:1px solid #e5e7eb;overflow:hidden;">
                            <div style="background:#8C253E;color:#ffffff;padding:12px 18px;text-align:center;border-bottom:3px solid #FF7000;">
                              <h2 style="margin:0;font-size:16px;font-weight:600;">Alerta de inactividad en grupos</h2>
                              <p style="margin:4px 0 0;font-size:12px;color:#F9FAFB;">Resumen de grupos con alta inactividad.</p>
                            </div>
                            <div style="padding:18px;">
                              <p style="margin:0 0 10px;font-size:13px;color:#111827;line-height:1.6;">' . $coordmsg . '</p>
                              <div style="margin-top:8px;">' . $summaryhtml . '</div>
                              <p style="margin:14px 0 0;font-size:12px;color:#6b7280;">
                                El detalle por curso, grupo y estudiante se incluye en el archivo adjunto.
                              </p>
                            </div>
                          </div>
                          <p style="margin:12px 0 0;font-size:11px;color:#9ca3af;text-align:center;">
                            Mensaje generado autom&aacute;ticamente desde el m&oacute;dulo MAI.
                          </p>
                        </div>';

                    $bodytext = html_to_text($bodyhtml, 0, false);
                    $subject  = 'Alerta de inactividad en grupos - MAI';

                    foreach ($emails as $email) {
                        if (empty($email)) {
                            continue;
                        }

                        $fakeuser = (object)[
                            'id'         => -1,
                            'email'      => $email,
                            'username'   => $email,
                            'firstname'  => 'Coordinador',
                            'lastname'   => 'MAI',
                            'mailformat' => 1,
                        ];

                        try {
                            $sent = email_to_user(
                                $fakeuser,
                                $supportuser,
                                $subject,
                                $bodytext,
                                $bodyhtml,
                                $attachmentpath,
                                $attachmentname
                            );

                            mtrace('[local_mai] email_to_user (coord) a ' . $email . ': ' . ($sent ? 'OK' : 'FAIL'));

                            if (!$sent) {
                                $debuginfo = $this->get_mailer_debug_info();
                                if ($debuginfo) {
                                    mtrace('[local_mai] Mailer debug: ' . $debuginfo);
                                }
                            }
                        } catch (\Throwable $e) {
                            mtrace('[local_mai] ERROR email_to_user (coord) ' . $email . ': ' . $e->getMessage());
                            mtrace($e->getTraceAsString());

                            $debuginfo = $this->get_mailer_debug_info();
                            if ($debuginfo) {
                                mtrace('[local_mai] Mailer debug: ' . $debuginfo);
                            }
                        }
                    }
                }
            } else {
                mtrace('[local_mai] No hay grupos sobre el umbral o no hay destinatarios configurados para alertas de grupo en esta regla.');
            }

            $this->mark_rule_checked($rule->id);
            mtrace('[local_mai] Regla ID ' . $rule->id . ' procesada.');
        }

        mtrace('[local_mai] Tarea check_inactivity_alerts finalizada.');
    }

    /**
     * Roles "student" (incluye fallback por shortname).
     */
    protected function get_student_roleids(): array {
        global $DB;
        $roles = $DB->get_records_select(
            'role',
            "(archetype = 'student' OR shortname = 'student')",
            null,
            '',
            'id'
        );
        return array_keys($roles);
    }

    /**
     * Roles docentes (teacher / editingteacher) con fallback por shortname.
     */
    protected function get_teacher_roleids(): array {
        global $DB;
        $roles = $DB->get_records_select(
            'role',
            "(archetype IN ('teacher','editingteacher') OR shortname IN ('teacher','editingteacher'))",
            null,
            '',
            'id'
        );
        return array_keys($roles);
    }

    /**
     * Obtiene userids por roles en contextos de curso (CONTEXT_COURSE).
     */
    protected function get_userids_by_roles_for_courses(array $courseids, array $roleids): array {
        global $DB;

        $courseids = array_values(array_unique(array_filter(array_map('intval', $courseids))));
        $roleids   = array_values(array_unique(array_filter(array_map('intval', $roleids))));

        if (empty($courseids) || empty($roleids)) {
            return [];
        }

        list($csql, $cparams) = $DB->get_in_or_equal($courseids, SQL_PARAMS_NAMED, 'cid');
        list($rsql, $rparams) = $DB->get_in_or_equal($roleids,   SQL_PARAMS_NAMED, 'rid');

        $params = array_merge(['courselevel' => CONTEXT_COURSE], $cparams, $rparams);

        $sql = "
            SELECT DISTINCT ra.userid
              FROM {role_assignments} ra
              JOIN {context} ctx ON ctx.id = ra.contextid
              JOIN {user} u ON u.id = ra.userid
             WHERE ctx.contextlevel = :courselevel
               AND ctx.instanceid $csql
               AND ra.roleid $rsql
               AND u.deleted = 0
               AND u.suspended = 0
        ";

        $ids = $DB->get_fieldset_sql($sql, $params);
        return array_values(array_unique(array_filter(array_map('intval', $ids))));
    }

    /**
     * Fallback: todos los inscritos por curso (si no existe archetype student),
     * sin filtrar por rol.
     */
    protected function get_enrolled_userids_for_courses(array $courseids): array {
        $courseids = array_values(array_unique(array_filter(array_map('intval', $courseids))));
        if (empty($courseids)) {
            return [];
        }
        $ids = [];
        foreach ($courseids as $cid) {
            $context = \context_course::instance($cid);
            $users = get_enrolled_users($context, '', 0, 'u.id', 'u.id');
            foreach ($users as $u) {
                $ids[(int)$u->id] = true;
            }
        }
        return array_keys($ids);
    }

    /**
     *  Lista final monitoreada:
     * - Si hay roles student => SOLO esos
     * - Siempre excluye teacher/editingteacher
     */
    protected function get_monitored_student_userids_for_courses(array $courseids, array $studentroleids, array $teacherroleids): array {
        $courseids = array_values(array_unique(array_filter(array_map('intval', $courseids))));
        if (empty($courseids)) {
            return [];
        }

        if (!empty($studentroleids)) {
            $monitored = $this->get_userids_by_roles_for_courses($courseids, $studentroleids);
        } else {
            $monitored = $this->get_enrolled_userids_for_courses($courseids);
        }

        if (!empty($teacherroleids) && !empty($monitored)) {
            $teachers = $this->get_userids_by_roles_for_courses($courseids, $teacherroleids);
            if (!empty($teachers)) {
                $monitored = array_values(array_diff($monitored, $teachers));
            }
        }

        return array_values(array_unique(array_filter(array_map('intval', $monitored))));
    }

    /**
     * Miembros de grupo considerados para % inactividad:
     * Solo estudiantes del curso (y docentes excluidos).
     */
    protected function get_group_student_members(int $groupid, int $courseid, array $studentroleids, array $teacherroleids): array {
        global $DB;

        $groupid  = (int)$groupid;
        $courseid = (int)$courseid;

        $userfields = "u.id, u.username, u.firstname, u.lastname, u.email, u.lastaccess,
                       u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename";

        // Caso ideal: existen roles student.
        if (!empty($studentroleids)) {
            list($rsql, $rparams) = $DB->get_in_or_equal($studentroleids, SQL_PARAMS_NAMED, 'rs');

            $params = array_merge([
                'gid'        => $groupid,
                'courselevel'=> CONTEXT_COURSE,
                'courseid'   => $courseid,
            ], $rparams);

            $teacherfilter = '';
            if (!empty($teacherroleids)) {
                list($tsql, $tparams) = $DB->get_in_or_equal($teacherroleids, SQL_PARAMS_NAMED, 'rt');
                $teacherfilter = "
                    AND NOT EXISTS (
                        SELECT 1
                          FROM {role_assignments} rat
                         WHERE rat.contextid = ctx.id
                           AND rat.userid = u.id
                           AND rat.roleid $tsql
                    )
                ";
                $params = array_merge($params, $tparams);
            }

            $sql = "
                SELECT DISTINCT $userfields
                  FROM {groups_members} gm
                  JOIN {user} u ON u.id = gm.userid
                  JOIN {context} ctx
                    ON ctx.contextlevel = :courselevel
                   AND ctx.instanceid = :courseid
                  JOIN {role_assignments} ras
                    ON ras.contextid = ctx.id
                   AND ras.userid = u.id
                 WHERE gm.groupid = :gid
                   AND ras.roleid $rsql
                   AND u.deleted = 0
                   AND u.suspended = 0
                   $teacherfilter
            ";

            return $DB->get_records_sql($sql, $params);
        }

        // Fallback: tomar miembros del grupo y excluir docentes por rol.
        $sql = "
            SELECT $userfields
              FROM {groups_members} gm
              JOIN {user} u ON u.id = gm.userid
             WHERE gm.groupid = :gid
               AND u.deleted = 0
               AND u.suspended = 0
        ";
        $members = $DB->get_records_sql($sql, ['gid' => $groupid]);

        if (!empty($teacherroleids) && !empty($members)) {
            $teacherids = $this->get_userids_by_roles_for_courses([$courseid], $teacherroleids);
            if (!empty($teacherids)) {
                foreach ($teacherids as $tid) {
                    unset($members[(int)$tid]);
                }
            }
        }

        return $members;
    }

    /**
     * Intenta extraer debug del mailer si existe (dependiendo versión Moodle).
     */
    protected function get_mailer_debug_info(): string {
        try {
            $mailer = get_mailer();
            if (method_exists($mailer, 'getDebugInfo')) {
                return (string)$mailer->getDebugInfo();
            }
        } catch (\Throwable $e) {
            // ignore
        }
        return '';
    }

    protected function resolve_courses_for_rule(\stdClass $rule): array {
        global $DB;

        // 1) Cursos explícitos
        if (!empty($rule->monitored_courses)) {
            $ids = array_filter(array_map('intval', explode(',', $rule->monitored_courses)));
            if (!empty($ids)) {
                list($insql, $params) = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED);
                $records = $DB->get_records_select('course', "id $insql AND id <> 1 AND visible = 1", $params, '', 'id');
                return array_keys($records);
            }
        }

        // 2) Por termid
        if (!empty($rule->termid)) {
            $records = $DB->get_records('course', ['category' => (int)$rule->termid, 'visible' => 1], '', 'id');
            return array_keys($records);
        }

        // 3) Por programid (subcategorías)
        if (!empty($rule->programid)) {
            $terms = $DB->get_records('course_categories', ['parent' => (int)$rule->programid], '', 'id');
            $termids = array_keys($terms);

            if (!empty($termids)) {
                list($insql, $params) = $DB->get_in_or_equal($termids, SQL_PARAMS_NAMED);
                $records = $DB->get_records_select('course', "category $insql AND visible = 1", $params, '', 'id');
                return array_keys($records);
            }

            // o cursos directos en la categoría
            $records = $DB->get_records('course', ['category' => (int)$rule->programid, 'visible' => 1], '', 'id');
            return array_keys($records);
        }

        // 4) Global
        $records = $DB->get_records_select('course', 'id <> 1 AND visible = 1', null, '', 'id');
        return array_keys($records);
    }

    protected function mark_rule_checked(int $ruleid): void {
        global $DB;
        $now = time();
        $DB->set_field('local_mai_notif_rules', 'last_alerts_checked', $now, ['id' => $ruleid]);
        $DB->set_field('local_mai_notif_rules', 'timemodified', $now, ['id' => $ruleid]);
    }

    protected function generate_alerts_report(array $groupsummary, int $cutoff, string $format): array {
        $grouped = [];
        foreach ($groupsummary as $g) {
            $grouped[$g['course']][] = $g;
        }
        return ($format === 'xlsx')
            ? $this->generate_alerts_report_xlsx($grouped)
            : $this->generate_alerts_report_pdf($grouped);
    }

    protected function generate_alerts_report_pdf(array $grouped): array {
        global $CFG;

        $pdf = new \pdf();
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetFont('helvetica', '', 9);

        $logopath = $CFG->dirroot . '/local/mai/img/logo.svg';
        $haslogo  = file_exists($logopath);

        foreach ($grouped as $coursename => $groups) {
            $pdf->AddPage();

            if ($haslogo) {
                $pdf->ImageSVG($logopath, 15, 10, 35);
                $pdf->SetY(15);
            } else {
                $pdf->SetY(20);
            }

            $pdf->SetFont('helvetica', 'B', 14);
            $pdf->Cell(0, 6, 'Alerta de inactividad en grupos', 0, 1, 'C');

            $pdf->SetFont('helvetica', '', 11);
            $pdf->Cell(0, 6, 'Curso: ' . $coursename, 0, 1, 'C');

            $pdf->SetFont('helvetica', '', 9);
            $pdf->Cell(0, 5, 'Fecha de generación: ' . userdate(time()), 0, 1, 'C');
            $pdf->Ln(4);

            foreach ($groups as $g) {
                $pdf->SetFont('helvetica', 'B', 10);
                $pdf->Cell(0, 5, 'Grupo: ' . $g['group'] . ' (' . $g['percent'] . '% inactivos)', 0, 1, 'L');
                $pdf->Ln(1);

                $pdf->SetFont('helvetica', '', 9);

                $html  = '<table cellspacing="0" cellpadding="3" width="100%">';
                $html .= '<tr style="font-weight:bold;background-color:#f3f4f6;border-bottom:0.5px solid #000;">';
                $html .= '<td width="18%"><strong>Segmento</strong></td>';
                $html .= '<td width="32%"><strong>Nombre completo</strong></td>';
                $html .= '<td width="30%"><strong>Correo</strong></td>';
                $html .= '<td width="20%"><strong>Último acceso</strong></td>';
                $html .= '</tr>';

                foreach ($g['members'] as $m) {
                    $last = $m->lastaccess ? userdate($m->lastaccess) : '-';
                    $html .= '<tr style="border-bottom:0.5px solid #e5e7eb;">';
                    $html .= '<td>' . s($m->segment) . '</td>';
                    $html .= '<td>' . s($m->fullname) . '</td>';
                    $html .= '<td>' . s($m->email) . '</td>';
                    $html .= '<td>' . s($last) . '</td>';
                    $html .= '</tr>';
                }

                $html .= '</table>';

                $pdf->writeHTML($html, true, false, true, false, '');
                $pdf->Ln(3);
            }
        }

        $tempdir  = make_temp_directory('local_mai_alerts');
        $filename = 'alerta_inactividad_grupos_' . date('Ymd_His') . '.pdf';
        $fullpath = $tempdir . '/' . $filename;

        $pdf->Output($fullpath, 'F');
        return [$fullpath, $filename];
    }

    protected function generate_alerts_report_xlsx(array $grouped): array {
        $tempdir  = make_temp_directory('local_mai_alerts');
        $filename = 'alerta_inactividad_grupos_' . date('Ymd_His') . '.xlsx';
        $fullpath = $tempdir . '/' . $filename;

        $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        $usednames = [];

        foreach ($grouped as $coursename => $groups) {
            $basename = clean_param($coursename, PARAM_NOTAGS);
            $basename = preg_replace('/[:\\\\\\/\\?\\*\\[\\]]/', '', $basename);
            $basename = trim($basename);
            if ($basename === '') {
                $basename = 'Curso';
            }

            $base = \core_text::substr($basename, 0, 28);
            $sheetname = $base;
            $suffix = 1;
            while (isset($usednames[$sheetname])) {
                $suffix++;
                $extra = ' (' . $suffix . ')';
                $sheetname = \core_text::substr($base, 0, 31 - strlen($extra)) . $extra;
            }
            $usednames[$sheetname] = true;

            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle($sheetname);

            $sheet->setCellValue('A1', 'Grupo');
            $sheet->setCellValue('B1', 'Segmento');
            $sheet->setCellValue('C1', 'Nombre completo');
            $sheet->setCellValue('D1', 'Correo');
            $sheet->setCellValue('E1', 'Último acceso');
            $sheet->setCellValue('F1', '% de inactividad (grupo)');

            $sheet->getStyle('A1:F1')->getFont()->setBold(true);
            $sheet->getStyle('A1:F1')->getAlignment()->setHorizontal(
                \PhpOffice\PhpSpreadsheet\Style\Alignment::HORIZONTAL_CENTER
            );

            $row = 2;
            foreach ($groups as $g) {
                foreach ($g['members'] as $m) {
                    $last = $m->lastaccess ? userdate($m->lastaccess) : '-';

                    $sheet->setCellValue('A' . $row, $g['group']);
                    $sheet->setCellValue('B' . $row, $m->segment);
                    $sheet->setCellValue('C' . $row, $m->fullname);
                    $sheet->setCellValue('D' . $row, $m->email);
                    $sheet->setCellValue('E' . $row, $last);
                    $sheet->setCellValue('F' . $row, $g['percent']);
                    $row++;
                }
                $row++;
            }

            $sheet->getColumnDimension('A')->setWidth(18);
            $sheet->getColumnDimension('B')->setWidth(14);
            $sheet->getColumnDimension('C')->setWidth(28);
            $sheet->getColumnDimension('D')->setWidth(30);
            $sheet->getColumnDimension('E')->setWidth(18);
            $sheet->getColumnDimension('F')->setWidth(18);
        }

        if ($spreadsheet->getSheetCount() === 0) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle('Reporte');
        }

        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
        $writer->save($fullpath);

        return [$fullpath, $filename];
    }
}
