<?php
defined('MOODLE_INTERNAL') || die();

$messageproviders = [
    'alert_student_inactivity' => [
        'capability' => 'moodle/site:sendmessage',
        'defaults'   => [
            'popup' => MESSAGE_PERMITTED,
            'email' => MESSAGE_PERMITTED,
        ],
    ],
];
