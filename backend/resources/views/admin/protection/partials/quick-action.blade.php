{{--
    One action as a single button. It posts to protection.actions.start exactly like the action picker does, so the review page,
    the reason, the approval rules and the audit trail are unchanged: this only saves choosing the action from a list.
    Inputs: $op (UiOperations key), $label, $deviceId, $ops (UiOperations::picker), optional $class, $hint.
    Renders nothing when the user may not run the action or this engine build refuses it.
--}}
@if (\App\Support\Protection\PlainStatus::available($ops ?? [], $op))
    <form method="POST" action="{{ route('admin.protection.actions.start') }}" class="{{ $formClass ?? '' }}" data-quick-action="{{ $op }}">
        @csrf
        <input type="hidden" name="return_to" value="{{ url()->full() }}">
        <input type="hidden" name="device_ids[]" value="{{ $deviceId }}">
        <input type="hidden" name="op" value="{{ $op }}">
        @if (! empty($force))<input type="hidden" name="force" value="1">@endif
        <button type="submit" class="{{ $class ?? 'pr-btn pr-btn-secondary' }}" @isset($hint) title="{{ $hint }}" @endisset>{{ $label }}</button>
    </form>
@endif
