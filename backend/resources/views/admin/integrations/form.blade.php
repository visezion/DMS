<x-admin-layout title="{{ $instance ? 'Edit integration' : 'Add integration' }}" heading="{{ $instance ? 'Edit integration' : 'Add integration' }}">
    @php
        $properties = collect($manifest->schema['properties'] ?? [])->sortBy(fn ($def) => $def['x-order'] ?? 99);
        $required = $manifest->requiredFields();
        $action = $instance ? route('admin.integrations.update', $instance->id) : route('admin.integrations.store', $manifest->id);
        $inputClass = 'mt-1 w-full rounded border border-slate-300 px-3 py-2 text-sm';
    @endphp

    <div class="rounded-2xl bg-white border border-slate-200 p-4 mb-4">
        <div class="flex items-start justify-between gap-4">
            <div>
                <h3 class="font-semibold">{{ $manifest->name }}</h3>
                <p class="text-xs text-slate-600 mt-1">{{ $manifest->description }}</p>
            </div>
            <a href="{{ route('admin.integrations.index') }}" class="rounded bg-slate-100 text-slate-700 px-3 py-2 text-xs">Back to Integrations</a>
        </div>
    </div>

    <form method="POST" action="{{ $action }}" class="rounded-2xl bg-white border border-slate-200 p-4 grid gap-4 md:grid-cols-2" autocomplete="off" data-integration-form>
        @csrf
        <div class="md:col-span-2">
            <label class="text-xs uppercase text-slate-500" for="name">Name <span class="text-red-600">*</span></label>
            <input id="name" name="name" value="{{ old('name', $instance->name ?? $manifest->name) }}" maxlength="120" required class="{{ $inputClass }}" />
            @error('name')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
        </div>

        @foreach($properties as $field => $def)
            @php
                $type = $def['type'] ?? 'string';
                $isSecret = ! empty($def['x-secret']);
                $isRequired = in_array($field, $required, true);
                $current = old('config.'.$field, $values[$field] ?? ($def['default'] ?? null));
                $inputId = 'cfg_'.$field;
            @endphp
            <div class="{{ $type === 'boolean' ? 'md:col-span-2' : '' }}">
                @if($type === 'boolean')
                    <label class="flex items-start gap-2 text-sm text-slate-800">
                        <input type="checkbox" name="config[{{ $field }}]" value="1" @checked((bool) $current) class="mt-1" />
                        <span>{{ $def['title'] ?? $field }}
                            @isset($def['x-help'])<span class="block text-xs text-slate-500">{{ $def['x-help'] }}</span>@endisset
                        </span>
                    </label>
                @else
                    <label class="text-xs uppercase text-slate-500" for="{{ $inputId }}">{{ $def['title'] ?? $field }} @if($isRequired)<span class="text-red-600">*</span>@endif</label>
                    @if(isset($def['enum']))
                        <select id="{{ $inputId }}" name="config[{{ $field }}]" class="{{ $inputClass }}">
                            @foreach($def['enum'] as $option)
                                <option value="{{ $option }}" @selected((string) $current === (string) $option)>{{ $option }}</option>
                            @endforeach
                        </select>
                    @elseif($isSecret)
                        {{-- Write-only: the stored value is never sent to the browser. A blank field keeps it. --}}
                        <input id="{{ $inputId }}" type="password" name="config[{{ $field }}]" value="" autocomplete="new-password"
                               placeholder="{{ ($secretsSet[$field] ?? false) ? 'Saved - leave blank to keep' : ($def['x-placeholder'] ?? '') }}" class="{{ $inputClass }}" />
                        @if($secretsSet[$field] ?? false)
                            <label class="mt-1 flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" name="clear_secret[{{ $field }}]" value="1" /> Remove the saved value</label>
                        @endif
                    @elseif(in_array($type, ['integer', 'number'], true))
                        <input id="{{ $inputId }}" type="number" name="config[{{ $field }}]" value="{{ $current }}" @isset($def['minimum']) min="{{ $def['minimum'] }}" @endisset @isset($def['maximum']) max="{{ $def['maximum'] }}" @endisset class="{{ $inputClass }}" />
                    @else
                        <input id="{{ $inputId }}" type="text" name="config[{{ $field }}]" value="{{ $current }}" placeholder="{{ $def['x-placeholder'] ?? '' }}" @isset($def['maxLength']) maxlength="{{ $def['maxLength'] }}" @endisset class="{{ $inputClass }}" />
                    @endif
                    @isset($def['x-help'])<p class="mt-1 text-xs text-slate-500">{{ $def['x-help'] }}</p>@endisset
                @endif
                @error($field)<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
        @endforeach

        <div class="md:col-span-2 flex gap-2">
            <button class="rounded bg-skyline text-white px-4 py-2 text-sm">Save</button>
            <a href="{{ route('admin.integrations.index') }}" class="rounded bg-slate-100 text-slate-700 px-4 py-2 text-sm">Cancel</a>
        </div>
        <p class="md:col-span-2 text-xs text-slate-500">Secret values are stored encrypted and are never shown again after saving. Saving does not switch the integration on; test it first.</p>
    </form>
</x-admin-layout>
