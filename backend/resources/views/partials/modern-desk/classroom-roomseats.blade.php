{{--
    Modern view, Rooms and PCs: the seat strip at the top of a room sheet, one square per seat (the room's seat count, or its PCs when no count is
    set), lit for every PC placed in the room. Included by admin/classroom/rooms.blade.php inside each room card; it reads that view's $room and
    $members (the room's PC links). Shown only in the modern view (.mu-only). Styles are in partials/modern-desk/classroom-forms.
--}}
@php
    $rsPcs = $members->count();
    $rsSeats = max((int) ($room->capacity ?? 0), $rsPcs);
    $rsShown = min($rsSeats, 80);
@endphp
<div class="mu-only cr-rs" aria-hidden="false">
    <div class="cr-rs__dots" aria-hidden="true">@for ($k = 0; $k < $rsShown; $k++)<i @if ($k < $rsPcs) data-on @endif style="--k: {{ $k }}"></i>@endfor</div>
    <div class="cr-rs__txt"><span><b translate="no">{{ $rsPcs }}</b> <span>PCs</span></span><span><span translate="no">{{ $rsSeats }}</span> <span>seats</span></span></div>
</div>
