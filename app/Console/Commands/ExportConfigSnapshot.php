<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dumps the installation's configuration (pipelines, stages, sources, custom
 * attributes, roles, applied migrations) as JSON so another environment can
 * be compared against it. Deliberately leaves out anything that identifies a
 * person: no leads, contacts, phone numbers or emails — users are reduced to
 * id, name and role.
 */
class ExportConfigSnapshot extends Command
{
    protected $signature = 'crm:config-snapshot {--file= : Write the JSON to this path instead of stdout}';

    protected $description = 'Export non-personal configuration (pipelines, attributes, roles...) as JSON for comparing environments';

    /** Tables copied whole: they hold configuration only. */
    private const CONFIG_TABLES = [
        'lead_pipelines',
        'lead_stages',
        'lead_pipeline_stages',
        'lead_sources',
        'lead_types',
        'attributes',
        'attribute_options',
        'roles',
    ];

    /** Tables where only the row count is reported. */
    private const COUNT_TABLES = ['leads', 'persons', 'organizations', 'users', 'activities'];

    public function handle(): int
    {
        $snapshot = [
            'generated_at' => now()->toIso8601String(),
            'app_env'      => config('app.env'),
            'db_driver'    => DB::getDriverName(),
            'tables'       => [],
            'users'        => [],
            'counts'       => [],
            'migrations'   => [],
        ];

        foreach (self::CONFIG_TABLES as $table) {
            $snapshot['tables'][$table] = Schema::hasTable($table)
                ? DB::table($table)->orderBy('id')->get()->all()
                : 'missing';
        }

        if (Schema::hasTable('users')) {
            $snapshot['users'] = DB::table('users')
                ->select('id', 'name', 'role_id', 'status')
                ->orderBy('id')
                ->get()
                ->all();
        }

        foreach (self::COUNT_TABLES as $table) {
            $snapshot['counts'][$table] = Schema::hasTable($table) ? DB::table($table)->count() : 'missing';
        }

        if (Schema::hasTable('migrations')) {
            $snapshot['migrations'] = DB::table('migrations')->orderBy('id')->pluck('migration')->all();
        }

        $json = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($path = $this->option('file')) {
            file_put_contents($path, $json);
            $this->info("Snapshot escrito en {$path}");
            $this->warn('No lo subas al repositorio (es público).');
        } else {
            $this->line($json);
        }

        return self::SUCCESS;
    }
}
