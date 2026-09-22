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
        return view('crm::settings.report-tokens.index', [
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

        /**
         * Cast, not just validated: `integer` checks the value looks like one
         * but leaves it a string, and a form posts "90". Carbon rejects a
         * string outright, so this threw only for real requests.
         */
        $days = (int) $data['days'];

        $expiresAt = $days > 0 ? now()->addDays($days) : null;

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
        /**
         * The same query the list is built from, so the screen can always
         * revoke exactly what it shows. Keeping two separate predicates is
         * what made wildcard tokens appear in the list with a Revoke button
         * that answered 404 — and those are the ones most worth rotating.
         */
        $token = $this->reportingTokens()->where('id', $id)->first();

        if (! $token) {
            abort(404);
        }

        $token->delete();

        return back()->with('success', trans('report_tokens.revoked'));
    }

    /**
     * Reporting tokens, newest first.
     */
    protected function tokens()
    {
        return $this->reportingTokens()
            ->with('tokenable')
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * What this screen considers its own: tokens carrying the reporting
     * ability, plus the wildcard tokens issued before abilities existed.
     * Anything else belongs to another part of the app and is neither listed
     * nor revocable from here.
     */
    protected function reportingTokens()
    {
        return PersonalAccessToken::query()->where(function ($query) {
            $query->whereJsonContains('abilities', IssueApiToken::ABILITY)
                ->orWhereJsonContains('abilities', '*');
        });
    }
}
