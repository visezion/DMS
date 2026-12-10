{{-- One history line. The summary is stored as English text with the values inside; it is shown here in parts (a sentence, then the data) so the sentence can be translated and the data stays as entered. --}}
@php
    $changes = is_array($event->details['changes'] ?? null) ? $event->details['changes'] : null;
    $summary = (string) $event->summary;
    $statusLabel = fn ($v) => \App\Models\Assets\Asset::STATUSES[$v] ?? $v;
    $heads = ['moved' => 'Location changed:', 'status' => 'Status changed:', 'condition' => 'Condition changed:', 'purchase' => 'Purchase or warranty details changed:', 'note' => 'Details changed:', 'inventory' => 'Hardware inventory changed:'];
@endphp
@if ($changes !== null && isset($heads[$event->type]))
    <span>{{ $heads[$event->type] }}</span>
    @foreach ($changes as $field => $c)
        @php
            $from = $c['from'] ?? null; $to = $c['to'] ?? null;
            if ($field === 'status') { $from = $statusLabel($from); $to = $statusLabel($to); }
        @endphp
        @if ($event->type === 'inventory')
            <span translate="no">{{ str_replace('_', ' ', (string) $field) }}</span>@unless ($loop->last), @endunless
        @else
            <span>{{ str_replace('_', ' ', (string) $field) }}:</span>
            @if ($from === null || $from === '')<span>empty</span>@elseif ($field === 'status')<span>{{ $from }}</span>@else<span translate="no">{{ $from }}</span>@endif
            &rarr;
            @if ($to === null || $to === '')<span>empty</span>@elseif ($field === 'status')<span>{{ $to }}</span>@else<span translate="no">{{ $to }}</span>@endif
            @unless ($loop->last);@endunless
        @endif
    @endforeach
@elseif ($event->type === 'created' && preg_match('/^Asset registered \((.*)\)\.$/s', $summary, $m))
    <span>Asset registered</span> <span translate="no">{{ $m[1] }}</span>
@elseif ($event->type === 'assigned' && preg_match('/^Assigned to (.*)\.$/s', $summary, $m))
    <span>Assigned to:</span> <span translate="no">{{ $m[1] }}</span>
@elseif ($event->type === 'unassigned' && preg_match('/^Returned to stock(?: \(was (.*)\))?\.$/s', $summary, $m))
    <span>Returned to stock.</span>@if (! empty($m[1])) <span>Was assigned to:</span> <span translate="no">{{ $m[1] }}</span>@endif
@elseif ($event->type === 'linked' && preg_match('/^Created from the managed device (.*)\.$/s', $summary, $m))
    <span>Created from the managed device:</span> <span translate="no">{{ $m[1] }}</span>
@elseif (in_array($event->type, ['retired', 'disposed'], true) && preg_match('/^(Retired|Disposed)(?: \((.*?)\))?(?:: (.*))?\.?$/s', $summary, $m))
    <span>{{ $m[1] }}</span>@if (! empty($m[2])) <span>Method:</span> <span translate="no">{{ $m[2] }}</span>@endif @if (! empty($m[3])) <span>Note:</span> <span translate="no">{{ $m[3] }}</span>@endif
@elseif (preg_match('/^Status changed from (.+) to (.+)\.$/s', $summary, $m))
    <span>Status changed:</span> <span>{{ $m[1] }}</span> &rarr; <span>{{ $m[2] }}</span>
@else
    <span translate="no">{{ $summary }}</span>
@endif
