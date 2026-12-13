{{-- Why DMS can or cannot import the queues of one print server, with the fix. Needs $s (a servers() row) and $can. --}}
@if ($s['reason'] === 'ok')
    <span class="text-emerald-800">Can import queues</span>
@elseif ($s['reason'] === 'windows')
    <span>Windows print server: DMS lists its shared printers below</span>
@elseif ($s['reason'] === 'host_key')
    <span>Waiting for the host key.</span> <a class="underline" href="#setup-{{ $s['instance']->id }}">Confirm the host key</a>
@else
    <span>SSH is off.</span> @if ($can['integrations'])<a class="underline" href="{{ route('admin.integrations.edit', ['id' => $s['instance']->id, 'return' => 'printing-servers']) }}">Turn on SSH in the server settings</a>@else<span>Turn on SSH in the server settings</span>@endif
@endif
