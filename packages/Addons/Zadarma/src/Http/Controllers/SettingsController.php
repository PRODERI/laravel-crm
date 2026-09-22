<?php

namespace Addons\Zadarma\Http\Controllers;

use Addons\Zadarma\Repositories\ZadarmaExtensionMappingRepository;
use Addons\Zadarma\Repositories\ZadarmaSettingRepository;
use Addons\Zadarma\Services\ZadarmaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\User\Repositories\UserRepository;

class SettingsController extends Controller
{
    public function __construct(
        protected ZadarmaSettingRepository $zadarmaSettingRepository,
        protected ZadarmaExtensionMappingRepository $zadarmaExtensionMappingRepository,
        protected UserRepository $userRepository,
    ) {}

    /**
     * Display the Zadarma integration settings.
     */
    public function index(): View
    {
        $settings = $this->zadarmaSettingRepository->getSettings();

        $users = $this->userRepository->all();

        $extensionMappings = $this->zadarmaExtensionMappingRepository->getAllKeyedByUserId();

        return view('zadarma::settings.index', compact('settings', 'users', 'extensionMappings'));
    }

    /**
     * Update the Zadarma integration settings.
     */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled'    => 'sometimes|boolean',
            'api_key'    => 'nullable|string',
            'api_secret' => 'nullable|string',
        ]);

        $data['enabled'] = $request->boolean('enabled');

        $settings = $this->zadarmaSettingRepository->getSettings();

        /**
         * Keep existing credentials when the field is left blank, so the
         * admin doesn't have to re-paste secrets every time they touch this
         * form (e.g. just to flip the toggle).
         */
        foreach (['api_key', 'api_secret'] as $secretField) {
            if (empty($data[$secretField])) {
                unset($data[$secretField]);
            }
        }

        $this->zadarmaSettingRepository->update($data, $settings->id);

        session()->flash('success', trans('zadarma::app.settings.index.update-success'));

        return redirect()->route('admin.settings.zadarma.index');
    }

    /**
     * Rotate the webhook URL secret. The admin must then update the
     * webhook URL configured on Zadarma's side with the new one shown.
     */
    public function regenerateWebhookSecret(): RedirectResponse
    {
        $this->zadarmaSettingRepository->regenerateWebhookSecret();

        session()->flash('success', trans('zadarma::app.settings.index.webhook-url-regenerated'));

        return redirect()->route('admin.settings.zadarma.index');
    }

    /**
     * Test the configured credentials against the Zadarma API. Falls back to
     * the already-saved credentials when the form fields are left blank, so
     * "Probar conexión" also works right after a save without retyping secrets.
     */
    public function testConnection(Request $request): JsonResponse
    {
        $request->validate([
            'api_key'    => 'nullable|string',
            'api_secret' => 'nullable|string',
        ]);

        $settings = $this->zadarmaSettingRepository->getSettings();

        $apiKey = $request->filled('api_key') ? $request->input('api_key') : $settings->api_key;
        $apiSecret = $request->filled('api_secret') ? $request->input('api_secret') : $settings->api_secret;

        if (empty($apiKey) || empty($apiSecret)) {
            return response()->json([
                'message' => trans('zadarma::app.settings.index.connection-failed', ['error' => trans('zadarma::app.settings.index.missing-credentials')]),
            ], 422);
        }

        try {
            $client = new ZadarmaClient($apiKey, $apiSecret);

            $client->getBalance();

            return response()->json([
                'message' => trans('zadarma::app.settings.index.connection-success'),
            ]);
        } catch (\Throwable $exception) {
            Log::warning('Zadarma: connection test failed.', ['exception' => $exception->getMessage()]);

            /**
             * The one place the raw message is kept. "Probar conexión" exists
             * to say *why* it failed, and the admin who pressed it is the
             * person meant to read the answer — hiding it would leave them
             * reading server logs to configure a settings screen.
             */
            return response()->json([
                'message' => trans('zadarma::app.settings.index.connection-failed', ['error' => $exception->getMessage()]),
            ], 422);
        }
    }
}
