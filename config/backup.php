<?php

use Spatie\Backup\Notifications\Notifiable;
use Spatie\Backup\Notifications\Notifications\BackupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\BackupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\CleanupHasFailedNotification;
use Spatie\Backup\Notifications\Notifications\CleanupWasSuccessfulNotification;
use Spatie\Backup\Notifications\Notifications\HealthyBackupWasFoundNotification;
use Spatie\Backup\Notifications\Notifications\UnhealthyBackupWasFoundNotification;
use Spatie\Backup\Tasks\Cleanup\Strategies\DefaultStrategy;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumStorageInMegabytes;

/*
 * Discos de destino. El disco local 'backups' siempre esta activo; el externo
 * 'backups_s3' se anade solo si hay bucket configurado, de modo que la misma
 * config sirve en local (sin S3) y en produccion (con S3) sin tocar codigo.
 *
 * Ambos discos estan definidos en config/filesystems.php.
 */
$backupDisks = array_values(array_filter([
    'backups',
    env('BACKUP_S3_BUCKET') ? 'backups_s3' : null,
]));

/*
 * Tamano maximo que puede ocupar el conjunto de backups de una instalacion.
 * Se usa a la vez como umbral de alerta (monitor) y de purga (cleanup), para
 * que no puedan desincronizarse.
 */
$maxStorageInMegabytes = (int) env('BACKUP_MAX_STORAGE_MB', 2000);

return [

    'backup' => [
        /*
         * Nombre de la instalacion. Es tambien el nombre del directorio dentro
         * de cada disco, asi que PRODERI y ACOFICUM deben tener APP_NAME (o
         * BACKUP_NAME) distintos si algun dia comparten un bucket S3.
         */
        'name' => env('BACKUP_NAME', env('APP_NAME', 'laravel-backup')),

        'source' => [
            'files' => [
                /*
                 * Backup solo de base de datos: no se incluye ningun fichero.
                 *
                 * El codigo ya esta versionado en git y vendor/ se reconstruye con
                 * composer install, asi que meterlos aqui solo anadiria peso. Si en
                 * el futuro se quieren respaldar tambien los adjuntos subidos
                 * (media de WhatsApp, PDFs de cotizaciones, imports), anadir
                 * storage_path('app/public') a 'include'.
                 */
                'include' => [],

                'exclude' => [],

                'follow_links' => false,

                'ignore_unreadable_directories' => false,

                'relative_path' => base_path(),
            ],

            /*
             * Conexiones de base de datos a volcar. Las opciones del volcado
             * (ruta de mysqldump, timeout, --single-transaction) estan en la
             * clave 'dump' de la conexion mysql en config/database.php.
             */
            'databases' => [
                env('DB_CONNECTION', 'mysql'),
            ],
        ],

        /*
         * Sin compresor de volcado: GzipCompressor necesita el binario `gzip`,
         * que no existe en Windows. El propio ZIP ya comprime a nivel 9.
         */
        'database_dump_compressor' => null,

        /*
         * Marca de tiempo en el nombre del .sql, util al descomprimir varios
         * backups en el mismo directorio.
         */
        'database_dump_file_timestamp_format' => 'Y-m-d-H-i-s',

        'database_dump_filename_base' => 'database',

        'database_dump_file_extension' => '',

        'destination' => [
            'compression_method' => ZipArchive::CM_DEFAULT,

            'compression_level' => 9,

            'filename_prefix' => '',

            'disks' => $backupDisks,

            /*
             * Con S3 activo, que falle la subida externa no debe dejarnos sin el
             * backup local: se guarda lo que se pueda y el fallo se notifica.
             */
            'continue_on_failure' => true,
        ],

        'temporary_directory' => storage_path('app/backup-temp'),

        /*
         * Cifrado AES-256 del ZIP. Muy recomendable en produccion, porque el
         * volcado contiene datos personales de leads y contactos.
         *
         * OJO: sin esta contrasena el backup no se puede restaurar. Guardala
         * fuera del servidor (gestor de contrasenas), no solo en el .env.
         */
        'password' => env('BACKUP_ARCHIVE_PASSWORD'),

        'encryption' => 'default',

        /*
         * Comprueba que el ZIP generado se puede abrir y no esta vacio. Un
         * backup que no se puede abrir es peor que no tener backup.
         */
        'verify_backup' => true,

        'tries' => 3,

        'retry_delay' => 60,
    ],

    /*
     * Solo se notifica lo que requiere actuar: fallos y backups obsoletos.
     * Los exitos quedan en el log y en `php artisan backup:list`.
     */
    'notifications' => [
        'notifications' => [
            BackupHasFailedNotification::class => ['mail'],
            UnhealthyBackupWasFoundNotification::class => ['mail'],
            CleanupHasFailedNotification::class => ['mail'],
            BackupWasSuccessfulNotification::class => [],
            HealthyBackupWasFoundNotification::class => [],
            CleanupWasSuccessfulNotification::class => [],
        ],

        'notifiable' => Notifiable::class,

        'mail' => [
            'to' => env('BACKUP_NOTIFICATION_EMAIL', env('MAIL_FROM_ADDRESS')),

            'from' => [
                'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
                'name' => env('MAIL_FROM_NAME', 'Example'),
            ],
        ],

        'slack' => [
            'webhook_url' => '',

            'channel' => null,

            'username' => null,

            'icon' => null,
        ],

        'discord' => [
            'webhook_url' => '',

            'username' => '',

            'avatar_url' => '',
        ],

        'webhook' => [
            'url' => '',
        ],
    ],

    'log_channel' => null,

    'monitor_backups' => [
        [
            'name' => env('BACKUP_NAME', env('APP_NAME', 'laravel-backup')),
            'disks' => $backupDisks,
            'health_checks' => [
                MaximumAgeInDays::class => 1,
                MaximumStorageInMegabytes::class => $maxStorageInMegabytes,
            ],
        ],
    ],

    'cleanup' => [
        'strategy' => DefaultStrategy::class,

        'default_strategy' => [
            'keep_all_backups_for_days' => 7,

            'keep_daily_backups_for_days' => 16,

            'keep_weekly_backups_for_weeks' => 8,

            'keep_monthly_backups_for_months' => 4,

            'keep_yearly_backups_for_years' => 2,

            'delete_oldest_backups_when_using_more_megabytes_than' => $maxStorageInMegabytes,
        ],

        'tries' => 3,

        'retry_delay' => 60,
    ],

];
