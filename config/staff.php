<?php

return [

    'invitations' => [
        'expires_hours' => (int) env('STAFF_INVITATION_EXPIRES_HOURS', 72),
        'max_pending' => (int) env('STAFF_INVITATION_MAX_PENDING', 50),
    ],

    /*
     * Dialing codes used to turn local phone numbers into E.164,
     * keyed by the account's country_code. Other countries use the
     * dialing code in config/workspace.php.
     */
    'dialing_codes' => [
        'UG' => '256',
        'KE' => '254',
        'TZ' => '255',
        'RW' => '250',
        'BI' => '257',
        'SS' => '211',
        'ET' => '251',
        'CD' => '243',
        'NG' => '234',
        'GH' => '233',
        'ZA' => '27',
        'ZM' => '260',
        'MW' => '265',
        'ZW' => '263',
        'US' => '1',
        'GB' => '44',
        'IN' => '91',
    ],

];
