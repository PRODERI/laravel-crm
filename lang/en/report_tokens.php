<?php

return [
    'title' => 'Reporting API tokens',
    'title-info' => 'Issue and revoke the tokens the reporting app uses.',

    'intro' => 'These tokens grant read access to the reporting feed (:endpoint). Each is shown once: only a hash is stored, so it cannot be read back.',

    'generate-btn' => 'Generate token',
    'name' => 'Name',
    'name-placeholder' => 'reports',
    'days' => 'Days until expiry',
    'days-hint' => '0 issues a token that never expires.',

    'new-token-title' => 'New token — copy it now',
    'new-token-warning' => 'This is the only time it is shown. If you lose it, generate another.',

    'table-name' => 'Name',
    'table-user' => 'User',
    'table-created' => 'Created',
    'table-expires' => 'Expires',
    'table-last-used' => 'Last used',
    'table-actions' => '',

    'never' => 'Never',
    'never-used' => 'Not used yet',
    'no-expiry' => 'Never expires',
    'expired' => 'Expired',
    'days-left' => ':days days',
    'expires-today' => 'Expires today',

    'empty' => 'No tokens issued. The reporting app needs one to read anything.',

    'revoke-btn' => 'Revoke',
    'revoke-confirm' => 'Revoke this token? Anything using it loses access immediately.',

    'created' => 'Token generated.',
    'revoked' => 'Token revoked.',
    'not-allowed' => 'Only users with a full-permission role can issue reporting tokens, because the feed returns every Lead with no per-user filtering.',
];
