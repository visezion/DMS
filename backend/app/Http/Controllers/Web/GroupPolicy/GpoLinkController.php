<?php

namespace App\Http\Controllers\Web\GroupPolicy;

use App\Http\Controllers\Controller;
use App\Services\GroupPolicy\GpoDirectoryReader;
use App\Services\GroupPolicy\GpoRules;
use App\Services\GroupPolicy\GpoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/** Where GPOs apply: the domain and its OUs, their links (enforce, disable, order) and blocked inheritance. */
class GpoLinkController extends Controller
{
    use HandlesGpoErrors;

    public function __construct(private readonly GpoDirectoryReader $reader, private readonly GpoService $service)
    {
    }

    public function containers(Request $request): View
    {
        $containers = [];
        $gpos = [];
        $computers = [];
        $readError = null;
        try {
            $containers = $this->reader->containers();
            foreach ($this->reader->gpos() as $gpo) {
                $gpos[$gpo->guid] = $gpo;
            }
            $computers = $this->reader->computerContainers();
            ksort($computers);
        } catch (Throwable $e) {
            $readError = 'Could not read Group Policy from the domain controller: '.$e->getMessage();
        }

        return view('admin.group-policy.containers', ['containers' => $containers, 'gpos' => $gpos, 'computers' => $computers, 'readError' => $readError] + $this->common($request));
    }

    public function link(Request $request): RedirectResponse
    {
        $data = $this->linkData($request);

        return $this->attempt(function () use ($data, $request) {
            $this->service->link($data['dn'], $data['guid'], (bool) ($data['enforced'] ?? false), (bool) ($data['disabled'] ?? false), (bool) ($data['confirm_sensitive'] ?? false), $request->user()?->id);

            return back()->with('status', 'Linked. PCs in that container apply it at their next Group Policy refresh.');
        });
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $this->linkData($request);

        return $this->attempt(function () use ($data, $request) {
            $this->service->updateLink($data['dn'], $data['guid'], (bool) ($data['enforced'] ?? false), (bool) ($data['disabled'] ?? false), (bool) ($data['confirm_sensitive'] ?? false), $request->user()?->id);

            return back()->with('status', 'Link saved.');
        });
    }

    public function unlink(Request $request): RedirectResponse
    {
        $data = $this->linkData($request);

        return $this->attempt(function () use ($data, $request) {
            $this->service->unlink($data['dn'], $data['guid'], (bool) ($data['confirm_sensitive'] ?? false), $request->user()?->id);

            return back()->with('status', 'Link removed. PCs stop applying it at their next refresh; settings under the Policies keys are removed then too.');
        });
    }

    public function move(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules() + ['direction' => ['required', 'in:up,down']]);

        return $this->attempt(function () use ($data, $request) {
            $this->service->moveLink($data['dn'], $data['guid'], $data['direction'], $request->user()?->id);

            return back()->with('status', 'Link order saved. Order 1 wins when two GPOs set the same thing.');
        });
    }

    public function inheritance(Request $request): RedirectResponse
    {
        $data = $request->validate(['dn' => ['required', 'string', 'max:1000'], 'block' => ['required', 'in:0,1']]);

        return $this->attempt(function () use ($data, $request) {
            $this->service->setInheritance($data['dn'], $data['block'] === '1', $request->user()?->id);

            return back()->with('status', $data['block'] === '1' ? 'Inheritance blocked: GPOs linked above no longer apply here, except enforced ones.' : 'Inheritance restored.');
        });
    }

    public function createOu(Request $request): RedirectResponse
    {
        $data = $request->validate(['parent_dn' => ['required', 'string', 'max:1000'], 'name' => ['required', 'string', 'max:64']]);

        return $this->attempt(function () use ($data, $request) {
            $this->service->createOu($data['parent_dn'], $data['name'], $request->user()?->id);

            return back()->with('status', 'OU "'.$data['name'].'" created. Link GPOs to it and move computers into it.');
        });
    }

    public function deleteOu(Request $request): RedirectResponse
    {
        $data = $request->validate(['dn' => ['required', 'string', 'max:1000']]);

        return $this->attempt(function () use ($data, $request) {
            $this->service->deleteOu($data['dn'], $request->user()?->id);

            return back()->with('status', 'OU deleted.');
        });
    }

    public function moveComputer(Request $request): RedirectResponse
    {
        $data = $request->validate(['computer' => ['required', 'string', 'max:15'], 'target_dn' => ['required', 'string', 'max:1000']]);

        return $this->attempt(function () use ($data, $request) {
            $this->service->moveComputer($data['computer'], $data['target_dn'], $request->user()?->id);

            return back()->with('status', $data['computer'].' moved. It applies the GPOs of its new place at its next Group Policy refresh (or Refresh now on its page).');
        });
    }

    private function linkData(Request $request): array
    {
        return $request->validate($this->rules() + ['enforced' => ['nullable', 'in:0,1'], 'disabled' => ['nullable', 'in:0,1'], 'confirm_sensitive' => ['nullable', 'in:1']]);
    }

    private function rules(): array
    {
        return [
            'dn' => ['required', 'string', 'max:1000'],
            'guid' => ['required', 'string', 'max:38', function ($attribute, $value, $fail) {
                if (GpoRules::normalizeGuid((string) $value) === null) {
                    $fail('That is not a Group Policy object identifier.');
                }
            }],
        ];
    }
}
