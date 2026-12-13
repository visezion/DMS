@props(['message' => null])
@php
    // "<agent message> Not offered by this printer: colour, paper tray." is split so each part translates on its own.
    $message = trim((string) $message);
    $marker = 'Not offered by this printer: ';
    $at = $message === '' ? false : mb_strpos($message, $marker);
    $lead = $at === false ? $message : trim(mb_substr($message, 0, $at));
    $items = $at === false ? [] : array_values(array_filter(array_map('trim', explode(',', rtrim(mb_substr($message, $at + mb_strlen($marker)), '.')))));
@endphp
@if ($message !== '')
<span {{ $attributes }}>@if ($lead !== '')<span>{{ \App\Services\Printing\PrintStatusText::message($lead) }}</span> @endif @if ($items !== [])<span>Not offered by this printer:</span> @foreach ($items as $item)<span>{{ $item }}</span>{{ $loop->last ? '.' : ',' }} @endforeach @endif</span>
@endif
