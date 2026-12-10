<?php

namespace App\Http\Controllers\Web\GroupPolicy;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\GroupPolicy\GpoDirectoryReader;
use App\Services\GroupPolicy\GpoRules;
use App\Services\GroupPolicy\GpoService;
use App\Services\GroupPolicy\OuTree;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use RuntimeException;
use Throwable;

/**
 * The Organisation page: the domain and its OUs as a tree, the computers in each OU, and the GPOs linked to it or reaching it from
 * above. Also every change made there: OUs (create, several at once, rename, move, delete), computers (move one or several), links
 * (enforce, disable, order, unlink, a new GPO linked straight away) and blocked inheritance.
 */
class GpoLinkController extends Controller
{
    use HandlesGpoErrors;

    /** At most this many OUs from one "create several" form, and computers from one "add PCs" form (each is one samba-tool call). */
    private const BULK_OUS = 40;

    private const BULK_COMPUTERS = 25;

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

        $tree = new OuTree($containers, $computers);
        $wanted = \App\Support\QueryText::get($request, 'ou', '');
        $selected = $wanted === 'unplaced' ? 'unplaced' : ($wanted !== '' && $tree->has(OuTree::key($wanted)) ? OuTree::key($wanted) : $tree->root());

        // DMS devices by host name: whether each computer account is a PC DMS manages, and if it is online.
        $devices = [];
        if ($computers !== []) {
            foreach (Device::query()->get(['id', 'hostname', 'status', 'last_seen_at']) as $device) {
                $devices[strtoupper((string) $device->hostname)] = $device;
            }
        }

        return view('admin.group-policy.containers', [
            'containers' => $containers, 'gpos' => $gpos, 'computers' => $computers, 'readError' => $readError, 'tree' => $tree,
            'selected' => $selected, 'devices' => $devices, 'onlineSince' => now()->subMinutes(5), 'bulkComputers' => self::BULK_COMPUTERS,
            'protectedOus' => $readError === null ? $this->service->protectedOus() : [],
        ] + $this->common($request));
    }

    public function renameOu(Request $request): RedirectResponse
    {
        $data = $request->validate(['dn' => ['required', 'string', 'max:1000'], 'name' => ['required', 'string', 'max:64']]);

        return $this->attempt(function () use ($data, $request) {
            $change = $this->service->renameOu($data['dn'], $data['name'], $request->user()?->id);

            return $this->showOu($change->container_dn)->with('status', 'OU renamed. Its GPO links, computers and OUs inside stay with it.');
        });
    }

    public function moveOu(Request $request): RedirectResponse
    {
        $data = $request->validate(['dn' => ['required', 'string', 'max:1000'], 'parent_dn' => ['required', 'string', 'max:1000']]);

        return $this->attempt(function () use ($data, $request) {
            $change = $this->service->moveOu($data['dn'], $data['parent_dn'], $request->user()?->id);

            return $this->showOu($change->container_dn)->with('status', 'OU moved with everything in it. Its computers now also get the GPOs of the new place above them.');
        });
    }

    /**
     * Several OUs at once: one name per line, sub-OUs indented under their parent (spaces or tabs), for example a whole faculty.
     * OUs that already exist are kept and used as parents; the first refusal stops the run and says what was made before it.
     */
    public function createOus(Request $request): RedirectResponse
    {
        $data = $request->validate(['parent_dn' => ['required', 'string', 'max:1000'], 'names' => ['required', 'string', 'max:6000']]);
        $lines = self::outline($data['names']);
        if ($lines === []) {
            return back()->withInput()->withErrors(['gpo' => 'Write one OU name per line.']);
        }
        if (count($lines) > self::BULK_OUS) {
            return back()->withInput()->withErrors(['gpo' => 'At most '.self::BULK_OUS.' OUs at once.']);
        }
        self::allowLongRequest();
        $made = 0;
        $kept = 0;
        $stack = [[-1, $data['parent_dn']]];
        foreach ($lines as [$indent, $name]) {
            while (count($stack) > 1 && $stack[count($stack) - 1][0] >= $indent) {
                array_pop($stack);
            }
            $parent = $stack[count($stack) - 1][1];
            $dn = 'OU='.$name.','.$parent;
            try {
                if ($this->reader->container($dn, true) !== null) {
                    $kept++;
                } else {
                    $this->service->createOu($parent, $name, $request->user()?->id);
                    $made++;
                }
            } catch (RuntimeException $e) {
                return back()->withInput()->withErrors(['gpo' => '"'.$name.'": '.$e->getMessage().($made > 0 ? ' The OUs above it in the list were created.' : '')]);
            }
            $stack[] = [$indent, $dn];
        }

        return $this->showOu($data['parent_dn'])->with('status', $made.' OU(s) created'.($kept > 0 ? ', '.$kept.' already existed' : '').'.');
    }

    /** A new GPO, linked straight away to this container; its page opens next so settings can be added. */
    public function createGpo(Request $request): RedirectResponse
    {
        $data = $request->validate(['dn' => ['required', 'string', 'max:1000'], 'name' => ['required', 'string', 'max:200'], 'confirm_sensitive' => ['nullable', 'in:1']]);

        return $this->attempt(function () use ($data, $request) {
            $change = $this->service->create($data['name'], $request->user()?->id);
            $guid = (string) $change->gpo_guid;
            try {
                $this->service->link($data['dn'], $guid, false, false, (bool) ($data['confirm_sensitive'] ?? false), $request->user()?->id);
            } catch (RuntimeException $e) {
                return redirect()->route('admin.gpo.show', trim($guid, '{}'))->withErrors(['gpo' => 'The GPO was created but not linked: '.$e->getMessage()]);
            }

            return redirect()->route('admin.gpo.show', trim($guid, '{}'))->with('status', 'GPO created and linked. Add its settings here; PCs apply them at their next Group Policy refresh.');
        });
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
            $change = $this->service->createOu($data['parent_dn'], $data['name'], $request->user()?->id);

            return $this->showOu($change->container_dn)->with('status', 'OU created. Add PCs to it and link GPOs to it.');
        });
    }

    public function deleteOu(Request $request): RedirectResponse
    {
        $data = $request->validate(['dn' => ['required', 'string', 'max:1000']]);

        return $this->attempt(function () use ($data, $request) {
            $this->service->deleteOu($data['dn'], $request->user()?->id);

            return $this->showOu(OuTree::parentDn($data['dn']))->with('status', 'OU deleted.');
        });
    }

    /** One computer ("computer") or several ticked at once ("computers[]") into an OU or the default Computers container. */
    public function moveComputer(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'computer' => ['required_without:computers', 'nullable', 'string', 'max:15'],
            'computers' => ['required_without:computer', 'array', 'max:'.self::BULK_COMPUTERS], 'computers.*' => ['string', 'max:15'],
            'target_dn' => ['required', 'string', 'max:1000'],
        ], ['computers.max' => 'At most '.self::BULK_COMPUTERS.' PCs at once.', 'computers.required_without' => 'Tick the PCs to add.']);
        $names = array_values(array_unique(array_filter(array_map('strval', $data['computers'] ?? [$data['computer']]))));
        self::allowLongRequest();
        $moved = [];
        foreach ($names as $name) {
            try {
                $this->service->moveComputer($name, $data['target_dn'], $request->user()?->id);
                $moved[] = strtoupper($name);
            } catch (RuntimeException $e) {
                return back()->withInput()->withErrors(['gpo' => $e->getMessage().($moved !== [] ? ' (Moved before it: '.implode(', ', $moved).'.)' : '')]);
            }
        }

        return back()->with('status', 'Moved: '.implode(', ', $moved).'. PCs apply the GPOs of their new place at the next Group Policy refresh (or use Refresh Group Policy).');
    }

    /** Several samba-tool calls in one request: raise a short time limit (php-fpm) to 5 minutes, never limit an unlimited one. */
    private static function allowLongRequest(): void
    {
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < 300) {
            @set_time_limit(300);
        }
    }

    /** The Organisation page with this container selected. */
    private function showOu(?string $dn): RedirectResponse
    {
        return redirect()->route('admin.gpo.containers', $dn !== null && $dn !== '' ? ['ou' => $dn] : []);
    }

    /**
     * Lines of an indented outline: [indent, name], empty lines skipped. Tabs count as four spaces; list bullets (- * •) and a
     * trailing "(OU)" are taken off, so a structure copied from a document can be pasted as it is.
     *
     * @return list<array{0:int,1:string}>
     */
    private static function outline(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = str_replace("\t", '    ', rtrim($line));
            $name = trim((string) preg_replace(['/^[\s\-*•·]+/u', '/\s*\(OU\)\s*$/i'], '', $line));
            if ($name !== '') {
                $out[] = [strlen($line) - strlen(ltrim($line)), $name];
            }
        }

        return $out;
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
