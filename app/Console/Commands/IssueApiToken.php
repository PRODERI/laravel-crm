<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Webkul\User\Repositories\UserRepository;

/**
 * Issues a Sanctum token for the reporting API. There is no screen for this
 * in Krayin, and the token is shown once — it is hashed in the database, so
 * it cannot be read back later.
 */
class IssueApiToken extends Command
{
    /**
     * The single ability these tokens carry. Sanctum's default is `['*']`,
     * which authorises every route behind `auth:sanctum` rather than just the
     * reporting feed — a token meant to read a sales report could act as the
     * user anywhere the API grows later.
     */
    public const ABILITY = 'reports:read';

    protected $signature = 'crm:api-token {email} {--name=reports} {--days=90 : Days before the token expires; 0 issues one that never expires} {--revoke : Revoke this user\'s existing tokens with the same name first}';

    protected $description = 'Issue a Sanctum API token for the reporting endpoints';

    public function handle(UserRepository $users): int
    {
        $user = $users->findOneWhere(['email' => $this->argument('email')]);

        if (! $user) {
            $this->error("No existe un usuario con el email {$this->argument('email')}.");

            return self::FAILURE;
        }

        /**
         * The feed returns every Lead in the installation with no per-user
         * scoping, so a token for a sales rep would hand them their
         * colleagues' pipeline. Roles with `permission_type = all` are the
         * ones already entitled to see everything in the UI. Checked on the
         * role rather than the role's name, which is seeded in the
         * installation's language ("Administrador" here).
         */
        if ($user->role?->permission_type !== 'all') {
            $this->error("El usuario {$user->email} no tiene un rol con permisos totales.");
            $this->line('Este feed devuelve todos los Leads sin filtrar por usuario, así que');
            $this->line('solo se emiten tokens para roles que ya ven todo en la interfaz.');

            return self::FAILURE;
        }

        $name = $this->option('name');

        if ($this->option('revoke')) {
            $revoked = $user->tokens()->where('name', $name)->delete();

            $this->warn("Tokens revocados con el nombre \"{$name}\": {$revoked}");
        }

        $days = (int) $this->option('days');

        /**
         * Expiry set per token rather than through `sanctum.expiration`: that
         * config is evaluated against each token's `created_at`, so turning it
         * on would retroactively kill every token already in use — including
         * the one the reporting app is running on right now.
         */
        $expiresAt = $days > 0 ? now()->addDays($days) : null;

        $token = $user->createToken($name, [self::ABILITY], $expiresAt)->plainTextToken;

        $this->newLine();
        $this->info("Token para {$user->email} (\"{$name}\"):");
        $this->line($token);
        $this->newLine();
        $this->warn('Guardalo ahora: se muestra una sola vez, en base queda hasheado.');
        $this->line('Permisos: '.self::ABILITY);
        $this->line($expiresAt
            ? 'Vence: '.$expiresAt->toDateTimeString()." ({$days} días)"
            : 'Vence: nunca (--days=0)');
        $this->newLine();
        $this->line('Uso:');
        $this->line('  curl -H "Authorization: Bearer <token>" -H "Accept: application/json" \\');
        $this->line('       '.url('/api/reports/leads'));

        return self::SUCCESS;
    }
}
