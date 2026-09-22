<p>@lang('whatsapp::app.mail.session-disconnected.greeting')</p>

<p>
    @if ($number)
        {{--
            `{{ }}` rather than `@lang`: the directive compiles to a raw echo
            and the translator substitutes `:number` without escaping, so the
            value would land unescaped in the HTML body of the mail. `$number`
            comes from the microservice payload, not from us.
        --}}
        {{ trans('whatsapp::app.mail.session-disconnected.body-with-number', ['number' => $number]) }}
    @else
        @lang('whatsapp::app.mail.session-disconnected.body')
    @endif
</p>

<p>
    <a href="{{ route('admin.settings.whatsapp.index') }}">
        @lang('whatsapp::app.mail.session-disconnected.action')
    </a>
</p>
