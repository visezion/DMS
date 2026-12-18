<x-admin-layout title="{{ $instance ? 'Edit integration' : 'Add integration' }}" heading="{{ $instance ? 'Edit integration' : 'Add integration' }}">
    @php
        $properties = collect($manifest->schema['properties'] ?? [])->sortBy(fn ($def) => $def['x-order'] ?? 99);
        $required = $manifest->requiredFields();
        $action = $instance ? route('admin.integrations.update', $instance->id) : route('admin.integrations.store', $manifest->id);
        $inputClass = 'ds-input mt-1 w-full';
        // A choice of a connector setting as words (the stored value stays the plain key).
        $optionWords = ['starttls' => 'StartTLS', 'ssl' => 'SSL/TLS', 'tls' => 'TLS', 'ldaps' => 'LDAPS', 'none' => 'None', 'tcp' => 'TCP', 'udp' => 'UDP', 'http' => 'HTTP', 'https' => 'HTTPS'];
        $returnMarker = $returnMarker ?? null;
        $backUrl = match ($returnMarker) { 'printing-servers' => route('admin.printing.servers'), 'printing-settings' => route('admin.printing.settings'), 'printing' => route('admin.printing.index'), default => route('admin.integrations.index') };
        $optionLabel = fn (mixed $option): string => $optionWords[(string) $option] ?? ucfirst(str_replace('_', ' ', (string) $option));
    @endphp

    <x-ui.page-header :title="$manifest->name" description="Integration settings" :help="$manifest->description" icon="plug">
        @if ($returnMarker !== null)<x-ui.button variant="secondary" icon="arrow-right" :href="$backUrl">Back to Printing</x-ui.button>@else<x-ui.button variant="secondary" icon="arrow-right" :href="route('admin.integrations.index')">Back to Integrations</x-ui.button>@endif
    </x-ui.page-header>

    <x-ui.hero tone="accent" icon="plug" :eyebrow="$instance ? 'Edit integration' : 'Add integration'" :title="$manifest->name" :text="$manifest->description">
        @if ($instance)
            <x-ui.badge :tone="['enabled' => 'success', 'degraded' => 'warning'][$instance->state] ?? 'neutral'" :label="\App\Models\ConnectorInstance::stateLabel($instance->state)" />
        @else
            <p class="text-sm text-slate-600">Saving does not switch the integration on; test it first.</p>
        @endif
    </x-ui.hero>

    <form method="POST" action="{{ $action }}" class="grid gap-4" autocomplete="off" data-integration-form>
        @csrf
        @if ($returnMarker !== null)<input type="hidden" name="return" value="{{ $returnMarker }}">@endif
        @if ($secretsUnreadable ?? false)
            <x-ui.alert tone="warning" data-secrets-unreadable>The saved secrets of this integration cannot be read because the server key changed since they were saved (for example after a restore on another server). Enter them again and save.</x-ui.alert>
        @endif
        <x-ui.card title="Connection details" icon="sliders-horizontal" description="Fields marked with a star are required.">
        <div class="grid gap-4 md:grid-cols-2">
        <div class="md:col-span-2">
            <label class="ds-label" for="name">Name <span class="text-red-600">*</span></label>
            <input id="name" name="name" value="{{ old('name', $instance->name ?? app(\App\Support\UiTextLocalizer::class)->translatePlain($manifest->name, app()->getLocale())['text']) }}" maxlength="120" required class="{{ $inputClass }}" />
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
                    <label class="ds-label" for="{{ $inputId }}">{{ $def['title'] ?? $field }} @if($isRequired)<span class="text-red-600">*</span>@endif</label>
                    @if(isset($def['enum']))
                        <select id="{{ $inputId }}" name="config[{{ $field }}]" class="{{ $inputClass }}">
                            @foreach($def['enum'] as $option)
                                <option value="{{ $option }}" @selected((string) $current === (string) $option)>{{ $optionLabel($option) }}</option>
                            @endforeach
                        </select>
                    @elseif($isSecret)
                        {{-- Write-only: the stored value is never sent to the browser. A blank field keeps it. Multi-line secrets (keys) get a text area. --}}
                        @if(isset($def['x-rows']))
                            <textarea id="{{ $inputId }}" name="config[{{ $field }}]" rows="{{ (int) $def['x-rows'] }}" autocomplete="off" spellcheck="false" data-secret-textarea
                                      placeholder="{{ ($secretsSet[$field] ?? false) ? 'Saved - leave blank to keep' : ($def['x-placeholder'] ?? '') }}" class="{{ $inputClass }} font-mono text-xs"></textarea>
                        @else
                            <input id="{{ $inputId }}" type="password" name="config[{{ $field }}]" value="" autocomplete="new-password"
                                   placeholder="{{ ($secretsSet[$field] ?? false) ? 'Saved - leave blank to keep' : ($def['x-placeholder'] ?? '') }}" class="{{ $inputClass }}" />
                        @endif
                        @if($secretsSet[$field] ?? false)
                            <label class="mt-1 flex items-center gap-2 text-xs text-slate-600"><input type="checkbox" name="clear_secret[{{ $field }}]" value="1" /> Remove the saved value</label>
                        @endif
                    @elseif(in_array($type, ['integer', 'number'], true))
                        <input id="{{ $inputId }}" type="number" name="config[{{ $field }}]" value="{{ $current }}" @isset($def['minimum']) min="{{ $def['minimum'] }}" @endisset @isset($def['maximum']) max="{{ $def['maximum'] }}" @endisset class="{{ $inputClass }}" />
                    @elseif(isset($def['x-rows']))
                        <textarea id="{{ $inputId }}" name="config[{{ $field }}]" rows="{{ (int) $def['x-rows'] }}" spellcheck="false" placeholder="{{ $def['x-placeholder'] ?? '' }}" class="{{ $inputClass }} font-mono text-xs">{{ $current }}</textarea>
                    @else
                        <input id="{{ $inputId }}" type="text" name="config[{{ $field }}]" value="{{ $current }}" placeholder="{{ $def['x-placeholder'] ?? '' }}" @isset($def['maxLength']) maxlength="{{ $def['maxLength'] }}" @endisset class="{{ $inputClass }}" />
                    @endif
                    @isset($def['x-help'])<p class="mt-1 text-xs text-slate-500">{{ $def['x-help'] }}</p>@endisset
                @endif
                @error($field)<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
            </div>
        @endforeach

        <p class="md:col-span-2 text-xs text-slate-500">Secret values are stored encrypted and are never shown again after saving. Saving does not switch the integration on; test it first.</p>
        </div>
        </x-ui.card>
        <div class="flex flex-wrap gap-2">
            <x-ui.button variant="primary" type="submit" icon="save">Save</x-ui.button>
            <x-ui.button variant="secondary" icon="x" :href="$backUrl">Cancel</x-ui.button>
        </div>
    </form>
</x-admin-layout>
