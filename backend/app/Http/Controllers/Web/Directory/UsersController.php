<?php

namespace App\Http\Controllers\Web\Directory;

use App\Models\Identity\DirectoryComputer;
use App\Models\Identity\DirectoryGroup;
use App\Models\Identity\DirectoryOu;
use App\Models\Identity\DirectoryUser;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Identity\DirectoryException;
use App\Services\Identity\DirectoryService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UsersController extends DirectoryController
{
    public function __construct(private readonly DirectoryService $directory)
    {
    }

    public function index(Request $request): View
    {
        $q = trim(\App\Support\QueryText::get($request, 'q', ''));
        $query = DirectoryUser::query()->orderBy('username');
        if ($q !== '') {
            $like = '%'.str_replace(['%', '_'], ['', ''], mb_strtolower($q)).'%';
            $query->where(fn ($w) => $w->whereRaw('lower(username) like ?', [$like])->orWhereRaw('lower(display_name) like ?', [$like])
                ->orWhereRaw('lower(email) like ?', [$like])->orWhereRaw('lower(employee_id) like ?', [$like])->orWhereRaw('lower(department) like ?', [$like]));
        }
        $state = \App\Support\QueryText::get($request, 'state', 'live');
        if ($state === 'live') {
            $query->where('state', '!=', 'deleted');
        } elseif (in_array($state, DirectoryUser::STATES, true)) {
            $query->where('state', $state);
        }
        $source = \App\Support\QueryText::get($request, 'source', '');
        if ($source === 'local') {
            $query->where('source', 'local');
        } elseif ($source === 'directory') {
            $query->where('source', '!=', 'local');
        }
        if ($ou = \App\Support\QueryText::get($request, 'ou', '')) {
            $query->where('ou_id', $ou);
        }

        return view('admin.directory.users', [
            'users' => $query->paginate(50)->withQueryString(),
            'ous' => DirectoryOu::query()->orderBy('path')->get(),
            'ouPaths' => DirectoryOu::query()->pluck('path', 'id'),
            'filters' => ['q' => $q, 'state' => $state, 'source' => $source, 'ou' => $ou],
            'canManage' => $request->user()->hasPermission('directory.manage'),
        ]);
    }

    public function show(Request $request, string $id): View
    {
        $user = DirectoryUser::query()->findOrFail($id);
        $groupIds = $this->directory->groupsOfMember('user', $user->id);

        return view('admin.directory.user', [
            'person' => $user,
            'ous' => DirectoryOu::query()->orderBy('path')->get(),
            'ouPath' => $user->ou_id ? DirectoryOu::query()->whereKey($user->ou_id)->value('path') : null,
            'groups' => DirectoryGroup::query()->whereIn('id', $groupIds)->orderBy('name')->get(),
            'consoleUser' => $user->console_user_id ? User::query()->find($user->console_user_id) : null,
            'consoleUsers' => User::query()->orderBy('email')->limit(500)->get(['id', 'name', 'email']),
            'readOnly' => $user->source !== 'local',
            'sourceLabel' => $this->directory->sourceLabel($user->source),
            'canManage' => $request->user()->hasPermission('directory.manage'),
            'computers' => DirectoryComputer::query()->count(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules(), $this->messages());
        $actor = $request->user()->id;

        return $this->attempt(function () use ($data, $actor) {
            $this->directory->createUser($data, $actor);
            $this->directory->refreshDynamicGroups();
        }, 'Person added.');
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $user = DirectoryUser::query()->findOrFail($id);
        // A person from a directory source is read-only; only the link to a console account can change.
        $data = $user->source === 'local'
            ? $request->validate($this->rules() + ['console_user_id' => ['nullable', 'integer']], $this->messages())
            : $request->validate(['console_user_id' => ['nullable', 'integer']]) + $request->only(DirectoryService::USER_FIELDS); // the service refuses changes to sourced fields
        if ($user->source === 'local' && $request->has('custom_attributes')) {
            [$attributes, $refused] = $this->customAttributes((string) $request->input('custom_attributes', ''));
            // Refused lines were dropped silently before, so a typing mistake erased the saved details.
            if ($refused !== []) {
                // The lines are what the admin typed: kept apart from the sentence so the page shows them as typed (translate="no").
                return back()->withInput()
                    ->withErrors(['custom_attributes' => 'These lines are not "name = value" (name: letters, digits, _ . -, at most 40; at most 20 lines):'])
                    ->with('custom_attribute_lines', implode(' | ', array_map(fn ($l) => mb_substr($l, 0, 60), $refused)));
            }
            $data['custom_attributes'] = $attributes;
        }

        return $this->attempt(fn () => $this->directory->updateUser($user, $data, $request->user()->id), 'Saved.');
    }

    public function state(Request $request, string $id): RedirectResponse
    {
        $user = DirectoryUser::query()->findOrFail($id);
        $data = $request->validate(['state' => ['required', 'in:active,suspended,disabled,deleted']]);

        return $this->attempt(function () use ($user, $data, $request) {
            $this->directory->setUserState($user, $data['state'], $request->user()->id);
            $this->directory->refreshDynamicGroups();
        }, 'The person is now '.$data['state'].'.');
    }

    public function storeOu(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:190'], 'parent_id' => ['nullable', 'uuid'], 'description' => ['nullable', 'string', 'max:500']]);

        return $this->attempt(fn () => $this->directory->createOu($data['name'], $data['parent_id'] ?? null, $data['description'] ?? null, $request->user()->id), 'Unit created.');
    }

    public function deleteOu(Request $request, string $id): RedirectResponse
    {
        $ou = DirectoryOu::query()->findOrFail($id);

        return $this->attempt(fn () => $this->directory->deleteOu($ou, $request->user()->id), 'Unit deleted.');
    }

    public function importForm(): View
    {
        return view('admin.directory.import', ['columns' => DirectoryService::CSV_COLUMNS, 'result' => null, 'csv' => '']);
    }

    public function import(Request $request): View|RedirectResponse
    {
        $request->validate(['file' => ['nullable', 'file', 'max:2048'], 'csv' => ['nullable', 'string', 'max:2000000'], 'mode' => ['required', 'in:preview,apply']]);
        $csv = $request->hasFile('file') ? (string) file_get_contents($request->file('file')->getRealPath()) : (string) $request->input('csv', '');
        if (trim($csv) === '') {
            return back()->withErrors(['directory' => 'Choose a CSV file or paste its contents.']);
        }
        $apply = $request->input('mode') === 'apply';
        try {
            $result = $this->directory->importCsv($csv, $apply, $request->user()->id);
        } catch (DirectoryException $e) {
            return back()->withErrors(['directory' => $e->getMessage()])->withInput();
        }

        return view('admin.directory.import', ['columns' => DirectoryService::CSV_COLUMNS, 'result' => $result + ['applied' => $apply], 'csv' => $apply ? '' : $csv]);
    }

    public function export(Request $request): StreamedResponse
    {
        app(AuditLogger::class)->log('directory.users.exported', 'directory_user', 'bulk', null, null, $request->user()->id);
        $csv = $this->directory->exportCsv();

        return response()->streamDownload(function () use ($csv) {
            echo $csv;
        }, 'dms-directory-users-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * @return array<string,array<int,string>>
     */
    /** @return array<string,string> */
    private function messages(): array
    {
        return ['username.regex' => 'User names may contain letters, digits and . _ - @ only.'];
    }

    private function rules(): array
    {
        return [
            // The same checks as DirectoryService::cleanUserData, so one submit lists every problem and the typed values stay in the form.
            'username' => ['required', 'string', 'max:190', 'regex:/^[A-Za-z0-9][A-Za-z0-9._@'.chr(92).'-]*$/'], 'display_name' => ['nullable', 'string', 'max:255'], 'email' => ['nullable', 'string', 'max:255', 'email'],
            'employee_id' => ['nullable', 'string', 'max:120'], 'department' => ['nullable', 'string', 'max:190'], 'title' => ['nullable', 'string', 'max:190'],
            'location' => ['nullable', 'string', 'max:190'], 'ou_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * "key = value" lines.
     *
     * @return array{0:array<string,string>,1:list<string>} the details, and the non-empty lines that are not a valid "name = value"
     */
    private function customAttributes(string $text): array
    {
        $out = [];
        $refused = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$k, $v] = str_contains($line, '=') ? array_map('trim', explode('=', $line, 2)) : ['', ''];
            if (preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $k) && $v !== '' && count($out) < 20) {
                $out[$k] = mb_substr($v, 0, 190);
            } else {
                $refused[] = trim($line);
            }
        }

        return [$out, $refused];
    }
}
