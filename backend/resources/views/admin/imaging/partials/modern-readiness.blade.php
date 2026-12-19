{{--
    Modern view, Imaging > Readiness: "The gauge". A ring that fills to the criteria met and one inset row per criterion with its evidence.
    Same $met and $criteria as the classic page.
--}}
@php
    $mrTotal = max(1, count($criteria));
    $mrAll = $met === count($criteria);
    $mrLen = round(2 * M_PI * 44, 2);
    $mrOff = round($mrLen * (1 - $met / $mrTotal), 2);
@endphp
<div class="mu-only space-y-5" data-img-modern="readiness">
    <section class="mi-gauge mu-lg" aria-label="Criteria met">
        <div class="mi-ring" data-all="{{ $mrAll ? '1' : '0' }}" style="--len: {{ $mrLen }}; --off: {{ $mrOff }}" role="img" aria-label="Criteria met: {{ $met }} / {{ count($criteria) }}">
            <svg viewBox="0 0 100 100" aria-hidden="true"><circle cx="50" cy="50" r="44"></circle><circle cx="50" cy="50" r="44"></circle></svg>
            <b>{{ $met }}/{{ count($criteria) }}</b>
        </div>
        <div>
            <h2>{{ $met }} of {{ count($criteria) }} criteria met.</h2>
            <p>{{ $mrAll ? 'Every criterion holds. Review the evidence, then decide whether to use Imaging outside the pilot.' : 'Imaging stays a pilot. Use it on lab PCs whose contents may be replaced (take a VM snapshot first) until every line below holds.' }}</p>
        </div>
    </section>
    <ol class="mi-crit mu-lg" aria-label="Criteria">
        @foreach ($criteria as $c)
            <li style="--i: {{ $loop->index }}" data-readiness-criterion="{{ $c['key'] }}" data-ok="{{ $c['ok'] ? '1' : '0' }}">
                <span class="mi-dot {{ $c['ok'] ? 'mi-dot--ok' : 'mi-dot--warn' }}" aria-hidden="true"></span>
                <div><strong>{{ $c['label'] }}</strong><span>{{ $c['evidence'] }}</span></div>
                <em>{{ $c['ok'] ? 'Met' : 'Not yet' }}</em>
            </li>
        @endforeach
    </ol>
</div>
