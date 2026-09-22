<?php

return [
    'title' => 'Tokens de la API de reportes',
    'title-info' => 'Emitir y revocar los tokens que consume la app de reportes.',

    'intro' => 'Estos tokens dan lectura al feed de reportes (:endpoint). Se muestran una sola vez: en la base quedan hasheados y no se pueden volver a ver.',

    'generate-btn' => 'Generar token',
    'name' => 'Nombre',
    'name-placeholder' => 'reportes',
    'days' => 'Días hasta vencer',
    'days-hint' => '0 emite un token que no vence.',

    'new-token-title' => 'Token nuevo — copialo ahora',
    'new-token-warning' => 'Esta es la única vez que se muestra. Si lo perdés, generá otro.',

    'table-name' => 'Nombre',
    'table-user' => 'Usuario',
    'table-created' => 'Creado',
    'table-expires' => 'Vence',
    'table-last-used' => 'Último uso',
    'table-actions' => '',

    'never' => 'Nunca',
    'never-used' => 'Sin usar todavía',
    'no-expiry' => 'No vence',
    'expired' => 'Vencido',
    'days-left' => ':days días',
    'expires-today' => 'Vence hoy',

    'empty' => 'No hay tokens emitidos. La app de reportes necesita uno para poder leer.',

    'revoke-btn' => 'Revocar',
    'revoke-confirm' => '¿Revocar este token? La app que lo esté usando va a dejar de tener acceso de inmediato.',

    'created' => 'Token generado.',
    'revoked' => 'Token revocado.',
    'not-allowed' => 'Solo los usuarios con un rol de permisos totales pueden emitir tokens de reportes, porque el feed devuelve todos los Leads sin filtrar por usuario.',
];
