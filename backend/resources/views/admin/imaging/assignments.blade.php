<x-admin-layout title="Group images" heading="Imaging">
    @php $days = ['' => 'every day', 0 => 'Sunday', 1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday']; @endphp
    <div class="space-y-5" data-img-page data-imaging-assignments>
        @include('admin.imaging.partials.subnav', ['title' => 'Group images', 'description' => 'Which image each lab should run', 'icon' => 'layers'])

        @include('admin.imaging.partials.modern-assignments')

        <div data-img-classic class="space-y-5">
        <x-ui.alert tone="info">
            <div>Give a group (a lab) its image. The list shows which PCs run it (DMS writes a marker when it re-images a PC). With
                <strong>automatic replacement</strong>, DMS re-images a wave of the other PCs in a weekly or daily window, with the newest version that passed its pilot (or the version you pinned).</div>
        </x-ui.alert>

        @forelse ($assignments as $item)
            @php $a = $item['assignment']; $rows = collect($item['rows']); $ok = $rows->where('compliant', true)->count(); @endphp
            <x-ui.card :title="($a->group?->name ?? 'deleted group').': '.($a->image?->name ?? 'deleted image')" icon="layers"
                :description="'Target: '.($item['target'] ? 'v'.$item['target']->version : 'no approved version that passed its pilot').'. '.$ok.' of '.$rows->count().' PC(s) run it.'.($a->auto_replace ? ' Automatic replacement '.$days[$a->replace_weekday ?? ''].' at '.$a->replace_time.', '.$a->wave_size.' PC(s) per window.' : '')" flush>
                <div class="ds-table-wrap"><table class="ds-table" data-imaging-compliance="{{ $a->id }}">
                    <thead><tr><th>Computer</th><th>Runs</th><th>State</th></tr></thead>
                    <tbody>
                    @foreach ($rows as $r)
                        <tr data-compliant="{{ $r['compliant'] ? '1' : '0' }}">
                            <td>{{ $r['device']->hostname }}</td>
                            <td>{{ $r['current'] ? 'v'.$r['current']->version : 'not imaged by DMS' }}</td>
                            <td>@if ($r['compliant'])<x-ui.badge tone="success">up to date</x-ui.badge>@elseif ($r['in_progress'])<x-ui.badge tone="info">being re-imaged</x-ui.badge>@elseif ($r['blocker'])<x-ui.badge tone="warning">cannot be re-imaged</x-ui.badge><div class="text-xs">{{ $r['blocker'] }}</div>@else<x-ui.badge tone="warning">different image</x-ui.badge>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
                @if ($canDeploy)
                    <div class="flex gap-2 p-3">
                        @if ($item['target'])<x-ui.button size="sm" :href="route('admin.imaging.deploy', $item['target'])">Re-image now…</x-ui.button>@endif
                        <form method="POST" action="{{ route('admin.imaging.assignments.destroy', $a) }}" onsubmit="return confirm('Remove this group image? No computer is changed.')">@csrf<x-ui.button type="submit" size="sm" variant="danger">Remove</x-ui.button></form>
                    </div>
                @endif
            </x-ui.card>
        @empty
            <x-ui.empty icon="layers" title="No group image yet" text="Give a group its image below." />
        @endforelse

        @if ($canDeploy)
            <x-ui.card title="Give a group its image" icon="plus" description="Saving again for the same group replaces its settings.">
                <form method="POST" action="{{ route('admin.imaging.assignments.store') }}" class="grid gap-3 md:grid-cols-3" data-imaging-assign>@csrf
                    <x-ui.field label="Group" for="a-group"><select id="a-group" class="ds-select" name="group_id" required>@foreach ($groups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="Image" for="a-image"><select id="a-image" class="ds-select" name="golden_image_id" required @disabled($images->isEmpty())>@foreach ($images as $i)<option value="{{ $i->id }}" translate="no">{{ $i->name }}</option>@endforeach</select>@if ($images->isEmpty())<p class="mt-1 text-xs text-amber-700" data-no-images><span>Create an image first.</span> <a class="underline" href="{{ route('admin.imaging.index') }}">Open the image library</a></p>@endif</x-ui.field>
                    <x-ui.field label="Version" for="a-pin"><select id="a-pin" class="ds-select" name="pinned_version_id"><option value="">newest version that passed its pilot</option>@foreach ($images as $i)@foreach ($i->versions->where('status', 'approved') as $v)<option value="{{ $v->id }}">{{ $i->name }} v{{ $v->version }} (pinned)</option>@endforeach @endforeach</select></x-ui.field>
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="auto_replace" value="1"> Replace other PCs automatically</label>
                    <x-ui.field label="On" for="a-day"><select id="a-day" class="ds-select" name="replace_weekday">@foreach ($days as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select></x-ui.field>
                    <x-ui.field label="At (start of the window, 1 hour)" for="a-time"><input id="a-time" type="time" class="ds-input" name="replace_time" value="22:00"></x-ui.field>
                    <x-ui.field label="PCs per window" for="a-wave"><input id="a-wave" type="number" min="1" max="100" class="ds-input" name="wave_size" value="10"></x-ui.field>
                    <div class="md:col-span-3"><x-ui.button type="submit" variant="primary" icon="circle-check" :disabled="$images->isEmpty()">Save group image</x-ui.button></div>
                </form>
            </x-ui.card>
        @endif
        </div>
    </div>
</x-admin-layout>
