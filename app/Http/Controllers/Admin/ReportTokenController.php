<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\IssueApiToken;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Laravel\Sanctum\PersonalAccessToken;
use Webkul\Admin\Http\Controllers\Controller;

/**
 * Settings screen for the reporting API tokens.
 *
 * The `crm:api-token` command still works and does the same thing, but it
 * needs a shell on the server. Tokens now expire, and an expiry nobody can
 * see or renew without SSH is a scheduled outage rather than a safeguard:
 * this is what makes rotating one a normal piece of admin work.
 */
class ReportTokenController extends Controller
{
    public function index(): View
    {
        return view('admin.settings.report-tokens.index', [
            'tokens' => $this->tokens(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:60',
            'days' => 'required|integer|min:0|max:3650',
        ]);

        /**
         * The same rule the console command enforces. Without it this screen
         * would quietly hand out from the browser exactly what the command
         * refuses to issue from the shell.
         */
        if ($request->user()->role?->permission_type !== 'all') {
            return back()->with('error', trans('report_tokens.not-allowed'));
        }

        $expiresAt = $data['days'] > 0 ? now()->addDays($data['days']) : null;

        $token = $request->user()->createToken(
            $data['name'],
            [IssueApiToken::ABILITY],
            $expiresAt
        )->plainTextToken;

        /**
         * Flashed, not stored: the database only ever holds the hash. It
         * survives exactly one redirect and is never written to the log.
         */
        return back()
            ->with('success', trans('report_tokens.created'))
            ->with('plain_text_token', $token);
    }

    public function destroy(Request $request, int $id): RedirectResponse
    {
        $token = PersonalAccessToken::query()
            ->where('id', $id)
            ->whereJsonContains('abilities', IssueApiToken::ABILITY)
            ->first();

        /**
         * Scoped to reporting tokens so this screen cannot be used to revoke
         * tokens that belong to some other part of the app.
         */
        if (! $token) {
            abort(404);
        }

        $token->delete();

        return back()->with('success', trans('report_tokens.revoked'));
    }

    /**
     * Only reporting tokens, newest first. Tokens issued before abilities
     * existed carry `['*']` and are listed too — they still work, so hiding
     * them would hide the one most worth rotating.
     */
    protected function tokens()
    {
        return PersonalAccessToken::query()
            ->with('tokenable')
            ->where(function ($query) {
                $query->whereJsonContains('abilities', IssueApiToken::ABILITY)
                    ->orWhereJsonContains('abilities', '*');
            })
            ->orderByDesc('created_at')
            ->get();
    }
}
