@props(['number' => null, 'state' => 'todo', 'title' => null, 'icon' => null])
{{--
    One step of a numbered path; put steps inside <ol class="ds-steps">. state: done (check mark), current (highlighted), todo, skipped.
    The dot shows the number, a check when done, or an icon when given. Content goes in the slot under the title.
--}}
@php $state = in_array($state, ['done', 'current', 'todo', 'skipped'], true) ? $state : 'todo'; @endphp
<li {{ $attributes->class(['ds-step']) }} data-state="{{ $state }}">
    <span class="ds-step__dot" aria-hidden="true">
        @if ($state === 'done')<x-icon name="check" :size="16" />@elseif ($icon)<x-icon :name="$icon" :size="16" />@else<span translate="no">{{ $number }}</span>@endif
    </span>
    <div class="ds-step__body">
        @if ($title)<p class="ds-step__title">{{ $title }}</p>@endif
        {{ $slot }}
    </div>
</li>
