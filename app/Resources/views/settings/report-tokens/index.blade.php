<x-admin::layouts>
    <x-slot:title>
        @lang('report_tokens.title')
    </x-slot>

    {{--
        Real CSS rather than Tailwind utilities. The admin build only scans
        `packages/Webkul/Admin/src/Resources`, so any class used solely here
        is purged out of the stylesheet and silently renders unstyled — the
        colour is the whole point of the expiry column, so it cannot depend
        on a class that may not survive the build.
    --}}
    @pushOnce('styles')
        <style>
            .token-callout {
                border: 1px solid #86efac;
                background-color: #f0fdf4;
                border-radius: 0.5rem;
                padding: 1rem;
            }

            .token-secret {
                display: block;
                user-select: all;
                word-break: break-all;
                background-color: #ffffff;
                border-radius: 0.25rem;
                padding: 0.75rem;
                font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
                font-size: 0.875rem;
            }

            .token-expiry-soon { color: #b45309; font-weight: 600; }
            .token-expiry-over { color: #dc2626; font-weight: 600; }
            .token-revoke { color: #dc2626; }
            .token-revoke:hover { text-decoration: underline; }

            .dark .token-callout { border-color: #14532d; background-color: #052e16; }
            .dark .token-secret { background-color: #111827; color: #ffffff; }
            .dark .token-expiry-soon { color: #fbbf24; }
            .dark .token-expiry-over { color: #f87171; }
            .dark .token-revoke { color: #f87171; }
        </style>
    @endPushOnce

    <div class="flex flex-col gap-4">
        <div class="flex items-center justify-between rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm shadow-sm dark:border-gray-800 dark:bg-gray-900 dark:text-gray-300">
            <div class="flex flex-col gap-2">
                <x-admin::breadcrumbs name="settings.report_tokens" />

                <div class="text-xl font-bold dark:text-white">
                    @lang('report_tokens.title')
                </div>
            </div>
        </div>

        {{--
            Shown once, straight after generation. It lives in the flash bag
            for exactly one redirect — the database only ever holds the hash,
            so there is no second chance to read it.
        --}}
        @if (session('plain_text_token'))
            <div class="token-callout">
                <div class="mb-2 text-base font-semibold dark:text-white">
                    @lang('report_tokens.new-token-title')
                </div>

                <code class="token-secret">{{ session('plain_text_token') }}</code>

                <div class="mt-2 text-sm dark:text-gray-300">
                    @lang('report_tokens.new-token-warning')
                </div>
            </div>
        @endif

        <div class="rounded-lg border border-gray-300 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
            <p class="mb-4 text-sm text-gray-600 dark:text-gray-300">
                @lang('report_tokens.intro', ['endpoint' => url('/api/reports/leads')])
            </p>

            <form
                method="POST"
                action="{{ route('admin.settings.report_tokens.store') }}"
                class="flex flex-wrap items-end gap-4"
            >
                @csrf

                <x-admin::form.control-group class="!mb-0">
                    <x-admin::form.control-group.label>
                        @lang('report_tokens.name')
                    </x-admin::form.control-group.label>

                    <x-admin::form.control-group.control
                        type="text"
                        name="name"
                        value="reportes"
                        :placeholder="trans('report_tokens.name-placeholder')"
                        rules="required"
                    />

                    <x-admin::form.control-group.error control-name="name" />
                </x-admin::form.control-group>

                <x-admin::form.control-group class="!mb-0">
                    <x-admin::form.control-group.label>
                        @lang('report_tokens.days')
                    </x-admin::form.control-group.label>

                    <x-admin::form.control-group.control
                        type="text"
                        name="days"
                        value="90"
                        rules="required"
                    />

                    <span class="text-xs text-gray-500 dark:text-gray-400">
                        @lang('report_tokens.days-hint')
                    </span>

                    <x-admin::form.control-group.error control-name="days" />
                </x-admin::form.control-group>

                <button type="submit" class="primary-button mb-1">
                    @lang('report_tokens.generate-btn')
                </button>
            </form>
        </div>

        <div class="rounded-lg border border-gray-300 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
            @if ($tokens->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    @lang('report_tokens.empty')
                </p>
            @else
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-gray-200 text-gray-600 dark:border-gray-800 dark:text-gray-300">
                        <tr>
                            <th class="py-2 pr-4">@lang('report_tokens.table-name')</th>
                            <th class="py-2 pr-4">@lang('report_tokens.table-user')</th>
                            <th class="py-2 pr-4">@lang('report_tokens.table-created')</th>
                            <th class="py-2 pr-4">@lang('report_tokens.table-expires')</th>
                            <th class="py-2 pr-4">@lang('report_tokens.table-last-used')</th>
                            <th class="py-2"></th>
                        </tr>
                    </thead>

                    <tbody class="dark:text-gray-300">
                        @foreach ($tokens as $token)
                            @php
                                $daysLeft = $token->expires_at
                                    ? (int) floor(now()->diffInDays($token->expires_at, false))
                                    : null;
                            @endphp

                            <tr class="border-b border-gray-100 last:border-0 dark:border-gray-800">
                                <td class="py-3 pr-4 font-medium dark:text-white">
                                    {{ $token->name }}
                                </td>

                                <td class="py-3 pr-4">
                                    {{ $token->tokenable?->name ?? '—' }}
                                </td>

                                <td class="py-3 pr-4">
                                    {{ $token->created_at?->format('Y-m-d') }}
                                </td>

                                <td class="py-3 pr-4">
                                    @if ($daysLeft === null)
                                        <span class="text-gray-500 dark:text-gray-400">
                                            @lang('report_tokens.no-expiry')
                                        </span>
                                    @elseif ($daysLeft < 0)
                                        <span class="token-expiry-over">
                                            @lang('report_tokens.expired')
                                        </span>
                                    @elseif ($daysLeft === 0)
                                        <span class="token-expiry-over">
                                            @lang('report_tokens.expires-today')
                                        </span>
                                    @else
                                        {{-- Amber inside two weeks: enough runway to rotate
                                             it and update the reporting app before it stops. --}}
                                        <span class="{{ $daysLeft <= 14 ? 'token-expiry-soon' : 'text-gray-600 dark:text-gray-300' }}">
                                            @lang('report_tokens.days-left', ['days' => $daysLeft])
                                        </span>

                                        <span class="block text-xs text-gray-400">
                                            {{ $token->expires_at->format('Y-m-d') }}
                                        </span>
                                    @endif
                                </td>

                                <td class="py-3 pr-4">
                                    @if ($token->last_used_at)
                                        {{ $token->last_used_at->diffForHumans() }}
                                    @else
                                        <span class="text-gray-400">
                                            @lang('report_tokens.never-used')
                                        </span>
                                    @endif
                                </td>

                                <td class="py-3 text-right">
                                    <form
                                        method="POST"
                                        action="{{ route('admin.settings.report_tokens.destroy', $token->id) }}"
                                        onsubmit="return confirm('{{ trans('report_tokens.revoke-confirm') }}')"
                                    >
                                        @csrf
                                        @method('DELETE')

                                        <button type="submit" class="token-revoke">
                                            @lang('report_tokens.revoke-btn')
                                        </button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</x-admin::layouts>
