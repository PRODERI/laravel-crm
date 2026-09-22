<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('inbound-emails:process')->everyFiveMinutes();

/*
| Backups (spatie/laravel-backup)
|
| Orden intencionado: primero se purgan los antiguos y luego se crea el nuevo,
| para que la purga no pueda borrar el backup recien hecho. El monitor corre al
| final y avisa por mail si el ultimo backup es demasiado viejo o si el conjunto
| ocupa mas de BACKUP_MAX_STORAGE_MB.
|
| Requiere que el scheduler de Laravel este corriendo (`php artisan schedule:work`
| en local, o una entrada de cron/Tarea Programada en el servidor).
*/
Schedule::command('backup:clean')->dailyAt('01:00')->withoutOverlapping();
Schedule::command('backup:run --only-db')->dailyAt('01:30')->withoutOverlapping();
Schedule::command('backup:monitor')->dailyAt('02:00')->withoutOverlapping();
