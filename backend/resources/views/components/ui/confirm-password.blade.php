{{-- The password field of a dangerous action: the acting admin confirms with their own password and the action runs at once. --}}
@props(['label' => 'Confirm with your password', 'id' => 'confirm-password-'.\Illuminate\Support\Str::random(6)])
<div {{ $attributes->merge(['class' => 'space-y-1']) }}>
    <label for="{{ $id }}" class="block text-xs font-medium text-slate-700">{{ $label }}</label>
    <input id="{{ $id }}" type="password" name="confirm_password" required autocomplete="current-password"
           class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
    @error('confirm_password')
        <p class="text-xs text-red-700">{{ $message }}</p>
    @enderror
</div>
