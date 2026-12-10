{{-- A stored verification result is English sentences joined together. Each sentence is its own text so it can be translated; the key id stays as it is. --}}
@php $sentences = preg_split('/(?<=[.)])\s+(?=[A-Z(])/', trim((string) $text)) ?: []; @endphp
@foreach ($sentences as $sentence)
    @if (preg_match('/^Encrypted container intact \((\d+) chunk\(s\), key (.+)\)\.$/', $sentence, $m))
        <span>Encrypted container intact</span> (<span>{{ $m[1] }} chunk(s),</span> <span>key</span> <code>{{ $m[2] }}</code>)
    @else
        <span>{{ $sentence }}</span>
    @endif
@endforeach
