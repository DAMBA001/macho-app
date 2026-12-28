<?php

return [

    // Workspaces shown on each page of the platform admin list.
    'per_page' => 25,

    // Longest reason accepted for suspending or restoring a workspace.
    'max_reason' => 500,

    // Status used when restoring a workspace that has no recorded suspension.
    'fallback_restore_status' => 'trial',

];
