<?php

namespace App\Http\Controllers\Web\Directory;

use App\Models\Device;
use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryOu;
use App\Services\Identity\DirectoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class ComputersController extends DirectoryController
{
    public function __construct(private readonly DirectoryService $directory)
    {
    }

    public function index(Request $request): View
    {
        $q = trim(\App\Support\QueryText::get($request, 'q', ''));
        $computers = DirectoryComputer::query()->where('state', '!=', 'deleted')
            ->when($q !== '', fn ($w) => $w->whereRaw('lower(name) like ?', ['%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%']))
            ->orderBy('name')->paginate(50)->withQueryString();
        $devices = Device::query()->whereIn('id', $computers->pluck('device_id')->filter())->get(['id', 'hostname'])->keyBy('id');

        return view('admin.directory.computers', [
            'computers' => $computers, 'devices' => $devices, 'q' => $q,
            'allDevices' => Device::query()->orderBy('hostname')->limit(1000)->get(['id', 'hostname']),
            'ous' => DirectoryOu::query()->orderBy('path')->get(), 'ouPaths' => DirectoryOu::query()->pluck('path', 'id'),
            'canManage' => $request->user()->hasPermission('directory.manage'),
            'sourceLabel' => fn (string $s) => $this->directory->sourceLabel($s),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:190'], 'device_id' => ['nullable', 'uuid'], 'ou_id' => ['nullable', 'uuid']]);

        return $this->attempt(fn () => $this->directory->createComputer($data['name'], $data['device_id'] ?? null, $data['ou_id'] ?? null, $request->user()->id), 'Computer added.');
    }

    public function link(Request $request, string $id): RedirectResponse
    {
        $computer = DirectoryComputer::query()->findOrFail($id);
        $data = $request->validate(['device_id' => ['nullable', 'uuid']]);

        return $this->attempt(fn () => $this->directory->linkDevice($computer, $data['device_id'] ?? null, $request->user()->id), 'Saved.');
    }

    public function autoLink(Request $request): RedirectResponse
    {
        $n = $this->directory->autoLinkDevices($request->user()->id);

        return back()->with('status', $n === 0 ? 'No computer matched a device by host name.' : $n.' computer(s) linked to devices with the same host name.');
    }
}
