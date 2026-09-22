<?php

namespace App\Providers;

use Diglactic\Breadcrumbs\Breadcrumbs;
use Diglactic\Breadcrumbs\Generator as BreadcrumbTrail;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /**
         * Same mechanism the addons use to appear under Settings, kept here
         * rather than edited into `packages/Webkul` so upstream files stay
         * untouched.
         */
        $this->mergeConfigFrom(base_path('app/Config/reports-menu.php'), 'menu.admin');

        $this->mergeConfigFrom(base_path('app/Config/reports-acl.php'), 'acl');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /**
         * Views live under `app/` rather than `resources/views`, because
         * `resources/views/.gitignore` ignores that whole directory in this
         * Krayin layout — everything there is expected to come from a
         * package. A view left in it is never committed, so it works locally
         * and 500s in production with "view not found".
         */
        $this->loadViewsFrom(base_path('app/Resources/views'), 'crm');

        Breadcrumbs::for('settings.report_tokens', function (BreadcrumbTrail $trail) {
            $trail->parent('settings');

            $trail->push(
                menu()->getLabel('settings.other_settings.report_tokens', 'report_tokens.title'),
                route('admin.settings.report_tokens.index')
            );
        });
    }
}
