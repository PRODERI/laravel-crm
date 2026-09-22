<?php

use App\Http\Controllers\Admin\ReportTokenController;
use Illuminate\Support\Facades\Route;

/**
 * Settings screen for the reporting API tokens. Same middleware stack the
 * addons use for their own settings screens — `user` is the admin guard, and
 * the ACL entry in `app/Config/reports-acl.php` is what Bouncer checks.
 */
Route::middleware(['web', 'admin_locale', 'user'])
    ->prefix(config('app.admin_path').'/settings/report-tokens')
    ->controller(ReportTokenController::class)
    ->group(function () {
        Route::get('', 'index')->name('admin.settings.report_tokens.index');

        Route::post('', 'store')->name('admin.settings.report_tokens.store');

        Route::delete('{id}', 'destroy')->name('admin.settings.report_tokens.destroy');
    });
