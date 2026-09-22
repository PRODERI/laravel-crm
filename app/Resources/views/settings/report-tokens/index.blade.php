<x-admin::layouts>
    <x-slot:title>
        @lang('report_tokens.title')
    </x-slot>

    {{--
        Real CSS, not Tailwind utilities. The admin build only scans
        `packages/Webkul/Admin/src/Resources`, so a class used only here is
        purged and renders unstyled. Everything else on this page reuses
        classes core already ships.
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
                border: 1px solid #d1d5db;
                border-radius: 0.375rem;
                padding: 0.75rem;
                font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
                font-size: 0.8125rem;
                line-height: 1.5;
            }

            .token-expiry-soon { color: #b45309; font-weight: 600; }
            .token-expiry-over { color: #dc2626; font-weight: 600; }

            .token-revoke {
                color: #dc2626;
                font-size: 0.875rem;
            }

            .token-revoke:hover { text-decoration: underline; }

            .dark .token-callout { border-color: #14532d; background-color: #052e16; }
            .dark .token-secret { background-color: #111827; border-color: #374151; color: #ffffff; }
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
            Shown on the redirect that follows generation, and only there: the
            database keeps a hash, so there is no second chance to read it.
        --}}
        @if (session('plain_text_token'))
            <div class="token-callout">
                <p class="mb-1 text-base font-semibold text-gray-800 dark:text-white">
                    @lang('report_tokens.new-token-title')
                </p>

                <p class="mb-4 text-xs text-gray-500 dark:text-gray-400">
                    @lang('report_tokens.new-token-warning')
                </p>

                <code class="token-secret">{{ session('plain_text_token') }}</code>
            </div>
        @endif

        {{--
            `x-admin::form` rather than a bare `<form>`: the control-group
            components read their validation state from it, and outside one
            every field renders permanently in its error colour.
        --}}
        <x-admin::form
            :action="route('admin.settings.report_tokens.store')"
            method="POST"
        >
            <div class="rounded-lg border border-gray-300 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
                <p class="mb-1 text-base font-semibold text-gray-800 dark:text-white">
                    @lang('report_tokens.generate-title')
                </p>

                <p class="mb-4 text-xs text-gray-500 dark:text-gray-400">
                    @lang('report_tokens.intro', ['endpoint' => url('/api/reports/leads')])
                </p>

                {{--
                    Aligned on the baseline of the inputs, not the top of the
                    group: the labels are single-line by design (a wrapping
                    one pushed its own field down and left the button
                    floating) and `items-end` keeps the button on the same
                    line as the boxes whatever the label does.
                --}}
                <div class="flex flex-wrap items-end gap-4">
                    <x-admin::form.control-group class="!mb-0 w-full max-w-xs">
                        <x-admin::form.control-group.label class="required">
                            @lang('report_tokens.name')
                        </x-admin::form.control-group.label>

                        <x-admin::form.control-group.control
                            type="text"
                            name="name"
                            value="reportes"
                            rules="required"
                            :label="trans('report_tokens.name')"
                            :placeholder="trans('report_tokens.name-placeholder')"
                        />

                        <x-admin::form.control-group.error control-name="name" />
                    </x-admin::form.control-group>

                    <x-admin::form.control-group class="!mb-0 w-40">
                        <x-admin::form.control-group.label class="required">
                            @lang('report_tokens.days')
                        </x-admin::form.control-group.label>

                        <x-admin::form.control-group.control
                            type="text"
                            name="days"
                            value="90"
                            rules="required|numeric"
                            :label="trans('report_tokens.days')"
                        />

                        <x-admin::form.control-group.error control-name="days" />
                    </x-admin::form.control-group>

                    <x-admin::button
                        button-type="submit"
                        class="primary-button"
                        :title="trans('report_tokens.generate-btn')"
                    />
                </div>

                {{-- Its own line: inside the days group it would have become
                     that column's bottom edge, lifting the input above the
                     other one. --}}
                <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                    @lang('report_tokens.days-hint')
                </p>
            </div>
        </x-admin::form>

        <div class="rounded-lg border border-gray-300 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
            <p class="mb-1 text-base font-semibold text-gray-800 dark:text-white">
                @lang('report_tokens.list-title')
            </p>

            @if ($tokens->isEmpty())
                <p class="text-xs text-gray-500 dark:text-gray-400">
                    @lang('report_tokens.empty')
                </p>
            @else
                <p class="mb-4 text-xs text-gray-500 dark:text-gray-400">
                    @lang('report_tokens.list-info')
                </p>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="border-b border-gray-200 text-xs uppercase text-gray-500 dark:border-gray-800 dark:text-gray-400">
                            <tr>
                                <th class="whitespace-nowrap py-2 pr-4 font-semibold">@lang('report_tokens.table-name')</th>
                                <th class="whitespace-nowrap py-2 pr-4 font-semibold">@lang('report_tokens.table-user')</th>
                                <th class="whitespace-nowrap py-2 pr-4 font-semibold">@lang('report_tokens.table-created')</th>
                                <th class="whitespace-nowrap py-2 pr-4 font-semibold">@lang('report_tokens.table-expires')</th>
                                <th class="whitespace-nowrap py-2 pr-4 font-semibold">@lang('report_tokens.table-last-used')</th>
                                <th class="py-2"></th>
                            </tr>
                        </thead>

                        <tbody class="text-gray-800 dark:text-gray-300">
                            @foreach ($tokens as $token)
                                @php
                                    $daysLeft = $token->expires_at
                                        ? (int) floor(now()->diffInDays($token->expires_at, false))
                                        : null;
                                @endphp

                                <tr class="border-b border-gray-100 last:border-0 dark:border-gray-800">
                                    <td class="whitespace-nowrap py-3 pr-4 font-semibold dark:text-white">
                                        {{ $token->name }}
                                    </td>

                                    <td class="whitespace-nowrap py-3 pr-4">
                                        {{ $token->tokenable?->name ?? '—' }}
                                    </td>

                                    <td class="whitespace-nowrap py-3 pr-4">
                                        {{ $token->created_at?->format('Y-m-d') }}
                                    </td>

                                    <td class="whitespace-nowrap py-3 pr-4">
                                        @if ($daysLeft === null)
                                            <span class="text-gray-500 dark:text-gray-400">
                                                @lang('report_tokens.no-expiry')
                                            </span>
                                        @elseif ($daysLeft < 0)
                                            <span class="token-expiry-over">@lang('report_tokens.expired')</span>
                                        @elseif ($daysLeft === 0)
                                            <span class="token-expiry-over">@lang('report_tokens.expires-today')</span>
                                        @else
                                            {{-- Amber inside two weeks: still enough runway to
                                                 rotate it and update the reporting app. --}}
                                            <span class="{{ $daysLeft <= 14 ? 'token-expiry-soon' : '' }}">
                                                @lang('report_tokens.days-left', ['days' => $daysLeft])
                                            </span>

                                            <span class="block text-xs text-gray-400">
                                                {{ $token->expires_at->format('Y-m-d') }}
                                            </span>
                                        @endif
                                    </td>

                                    <td class="whitespace-nowrap py-3 pr-4">
                                        @if ($token->last_used_at)
                                            {{ $token->last_used_at->diffForHumans() }}
                                        @else
                                            <span class="text-gray-400">@lang('report_tokens.never-used')</span>
                                        @endif
                                    </td>

                                    <td class="whitespace-nowrap py-3 text-right">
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
                </div>
            @endif
        </div>
    </div>
</x-admin::layouts>
