<div class="mt-3 overflow-x-auto">
    <table class="w-full text-left text-sm">
        <thead class="text-xs uppercase tracking-wide text-slate-500"><tr><th class="py-1 pr-3">Subnet</th><th class="pr-3">Name</th><th class="pr-3">VLAN</th><th class="pr-3">Seen</th><th class="pr-3">Enrolled</th><th class="pr-3">Unknown</th><th class="pr-3">Used</th><th>Problems</th></tr></thead>
        <tbody>
        @foreach ($stats as $row)
            @php $s = $row['subnet']; @endphp
            <tr class="border-t border-slate-100" data-subnet="{{ $s->cidr }}">
                <td class="py-1.5 pr-3 font-mono">{{ $s->cidr }}</td><td class="pr-3" translate="no">{{ $s->name ?? '' }}</td><td class="pr-3">{{ $s->vlan_id ?? '' }}</td>
                <td class="pr-3">{{ $row['seen'] }} of {{ $row['hosts'] }}</td><td class="pr-3">{{ $row['enrolled'] }}</td><td class="pr-3">{{ $row['unknown'] }}</td>
                <td class="pr-3">{{ $row['utilisation'] !== null ? $row['utilisation'].'%' : '' }}</td>
                <td>@if ($row['conflicts'] > 0)<span class="text-rose-700">{{ $row['conflicts'] }} address conflict(s)</span>@endif</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
