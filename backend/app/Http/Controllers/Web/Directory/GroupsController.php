<?php

namespace App\Http\Controllers\Web\Directory;

use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryGroupMember;
use App\Models\Identity\DirectoryOu;
use App\Models\Identity\DirectoryUser;
use App\Services\Identity\DirectoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GroupsController extends DirectoryController
{
    public function __construct(private readonly DirectoryService $directory)
    {
    }

    public function index(Request $request): View
    {
        $q = trim(\App\Support\QueryText::get($request, 'q', ''));
        $groups = DirectoryGroup::query()->when($q !== '', fn ($w) => $w->whereRaw('lower(name) like ?', ['%'.mb_strtolower(str_replace(['%', '_'], '', $q)).'%']))->orderBy('name')->paginate(50)->withQueryString();
        $counts = DirectoryGroupMember::query()->whereIn('group_id', $groups->pluck('id'))->selectRaw('group_id, count(*) as n')->groupBy('group_id')->pluck('n', 'group_id');

        return view('admin.directory.groups', [
            'groups' => $groups, 'counts' => $counts, 'q' => $q, 'ous' => DirectoryOu::query()->orderBy('path')->get(),
            'canManage' => $request->user()->hasPermission('directory.manage'),
            'ruleAttributes' => DirectoryService::RULE_ATTRIBUTES, 'ruleOps' => DirectoryService::RULE_OPS,
        ]);
    }

    public function show(Request $request, string $id): View
    {
        $group = DirectoryGroup::query()->findOrFail($id);
        $members = DirectoryGroupMember::query()->where('group_id', $group->id)->get();
        $users = DirectoryUser::query()->whereIn('id', $members->where('member_type', 'user')->pluck('member_id'))->orderBy('username')->get();
        $computers = DirectoryComputer::query()->whereIn('id', $members->where('member_type', 'computer')->pluck('member_id'))->orderBy('name')->get();
        $children = DirectoryGroup::query()->whereIn('id', $members->where('member_type', 'group')->pluck('member_id'))->orderBy('name')->get();
        $parents = DirectoryGroup::query()->whereIn('id', DirectoryGroupMember::query()->where('member_type', 'group')->where('member_id', $group->id)->pluck('group_id'))->get();

        return view('admin.directory.group', [
            'group' => $group, 'users' => $users, 'computers' => $computers, 'children' => $children, 'parents' => $parents,
            'effective' => count($this->directory->effectiveUserIds($group->id)),
            'readOnly' => $group->source !== 'local', 'sourceLabel' => $this->directory->sourceLabel($group->source),
            'canManage' => $request->user()->hasPermission('directory.manage'),
            'allUsers' => DirectoryUser::query()->where('state', 'active')->orderBy('username')->limit(1000)->get(['id', 'username', 'display_name']),
            'allComputers' => DirectoryComputer::query()->where('state', '!=', 'deleted')->orderBy('name')->limit(1000)->get(['id', 'name']),
            'allGroups' => DirectoryGroup::query()->where('id', '!=', $group->id)->orderBy('name')->limit(1000)->get(['id', 'name']),
            'ruleAttributes' => DirectoryService::RULE_ATTRIBUTES, 'ruleOps' => DirectoryService::RULE_OPS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $nameMessage = 'The group name is required, at most 190 characters, and cannot contain "/".';
        $data = $request->validate(['name' => ['required', 'string', 'max:190', 'not_regex:/\//'], 'kind' => ['required', 'in:static,dynamic'], 'description' => ['nullable', 'string', 'max:500'], 'ou_id' => ['nullable', 'uuid']],
            $this->nameMessages($nameMessage), ['description' => trans('validation.labels.field_description')]);
        $rule = $data['kind'] === 'dynamic' ? $this->ruleFrom($request) : null;
        $created = null;

        $response = $this->attempt(function () use ($data, $rule, $request, &$created) {
            $created = $this->directory->createGroup($data['name'], $data['kind'], $rule, $data['description'] ?? null, $data['ou_id'] ?? null, $request->user()->id);
        }, 'Group created.');

        return $created ? redirect()->route('admin.directory.groups.show', $created->id)->with('status', 'Group created.') : $response;
    }

    /** @return array<string,string> one message for every way a group name can be wrong */
    private function nameMessages(string $message): array
    {
        return array_fill_keys(['name.required', 'name.max', 'name.not_regex', 'name.string'], $message);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $group = DirectoryGroup::query()->findOrFail($id);
        $nameMessage = 'The group name is required, at most 190 characters, and cannot contain "/".';
        $data = $request->validate(['name' => ['required', 'string', 'max:190', 'not_regex:/\//'], 'description' => ['nullable', 'string', 'max:500']],
            $this->nameMessages($nameMessage), ['description' => trans('validation.labels.field_description')]);
        $rule = $group->kind === 'dynamic' ? $this->ruleFrom($request) : null;

        return $this->attempt(fn () => $this->directory->updateGroup($group, $data['name'], $data['description'] ?? null, $rule, $request->user()->id), 'Saved.');
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $group = DirectoryGroup::query()->findOrFail($id);

        return $this->attempt(fn () => $this->directory->deleteGroup($group, $request->user()->id), 'Group deleted.', route('admin.directory.groups.index'));
    }

    public function addMember(Request $request, string $id): RedirectResponse
    {
        $group = DirectoryGroup::query()->findOrFail($id);
        $data = $request->validate(['member_type' => ['required', 'in:user,computer,group'], 'member_id' => ['required', 'uuid']]);

        return $this->attempt(fn () => $this->directory->addMember($group, $data['member_type'], $data['member_id'], $request->user()->id), 'Member added.');
    }

    public function removeMember(Request $request, string $id): RedirectResponse
    {
        $group = DirectoryGroup::query()->findOrFail($id);
        $data = $request->validate(['member_type' => ['required', 'in:user,computer,group'], 'member_id' => ['required', 'uuid']]);

        return $this->attempt(fn () => $this->directory->removeMember($group, $data['member_type'], $data['member_id'], $request->user()->id), 'Member removed.');
    }

    /**
     * @return array<string,mixed>
     */
    private function ruleFrom(Request $request): array
    {
        $conditions = [];
        foreach ((array) $request->input('rule_attribute', []) as $i => $attribute) {
            $conditions[] = ['attribute' => (string) $attribute, 'op' => (string) ($request->input('rule_op', [])[$i] ?? 'equals'), 'value' => (string) ($request->input('rule_value', [])[$i] ?? '')];
        }

        return ['match' => (string) $request->input('rule_match', 'all'), 'conditions' => $conditions];
    }
}
