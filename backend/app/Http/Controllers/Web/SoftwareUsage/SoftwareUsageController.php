<?php

namespace App\Http\Controllers\Web\SoftwareUsage;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\SoftwareUsage\LicensedProgram;
use App\Services\AuditLogger;
use App\Services\SoftwareUsage\SoftwareUsageIngestor;
use App\Services\SoftwareUsage\SoftwareUsageReport;
use App\Services\SoftwareUsage\SoftwareUsageSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Software usage: which licensed programs are used, on how many PCs and for how long, so unneeded licences can be cut.
 * Read-only on PCs: nothing is uninstalled from here. Viewing needs software_usage.view, changing programs software_usage.manage.
 */
class SoftwareUsageController extends Controller
{
    public function __construct(
        private readonly SoftwareUsageReport $report,
        private readonly SoftwareUsageSettings $settings,
    ) {
    }

    public function index(Request $request): View
    {
        $days = SoftwareUsageReport::periodDays($request->query('days'));
        $data = $this->report->summaries($days);

        return view('admin.software-usage.index', [
            'days' => $days, 'rows' => $data['rows'], 'coverage' => $data['coverage'], 'currency' => $this->settings->currency(),
            'can' => $this->can($request),
        ]);
    }

    public function all(Request $request): View
    {
        $days = SoftwareUsageReport::periodDays($request->query('days'));
        $search = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        return view('admin.software-usage.all', [
            'days' => $days, 'q' => $search, 'programs' => $this->report->allPrograms($days, $search),
            'coverage' => $this->report->coverage($days), 'tracked' => $this->report->trackedExes(), 'can' => $this->can($request),
        ]);
    }

    public function show(string $programId, Request $request): View
    {
        $program = LicensedProgram::query()->findOrFail($programId);
        $days = SoftwareUsageReport::periodDays($request->query('days'));
        $coverage = $this->report->coverage($days);
        $summary = $this->report->summarize($program, $days, $coverage, $this->report->inventoryNames());

        $ids = array_values(array_unique(array_merge($summary['per_pc']->pluck('device_id')->all(), $summary['unused_installed_ids'] ?? [])));
        $hosts = Device::query()->whereIn('id', $ids)->pluck('hostname', 'id');

        return view('admin.software-usage.show', [
            'days' => $days, 'program' => $program, 's' => $summary, 'coverage' => $coverage, 'hosts' => $hosts,
            'currency' => $this->settings->currency(), 'can' => $this->can($request),
        ]);
    }

    public function create(Request $request): View
    {
        $program = new LicensedProgram([
            'name' => mb_substr(trim((string) $request->query('name', '')), 0, 120),
            'match_exe' => $this->exeList((string) $request->query('exe', '')),
            'match_name_contains' => mb_substr(trim((string) $request->query('name', '')), 0, 200) ?: null,
        ]);

        return view('admin.software-usage.form', ['program' => $program, 'currency' => $this->settings->currency(), 'can' => $this->can($request)]);
    }

    public function edit(string $programId, Request $request): View
    {
        return view('admin.software-usage.form', [
            'program' => LicensedProgram::query()->findOrFail($programId), 'currency' => $this->settings->currency(), 'can' => $this->can($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $program = new LicensedProgram();
        $program->forceFill($this->input($request, null) + ['created_by' => $request->user()?->id])->save();
        $this->audit('software_usage.program.created', $program, $request);

        return redirect()->route('admin.software-usage.show', ['programId' => $program->id])->with('status', 'Licensed program saved.');
    }

    public function update(string $programId, Request $request): RedirectResponse
    {
        $program = LicensedProgram::query()->findOrFail($programId);
        $program->forceFill($this->input($request, $program))->save();
        $this->audit('software_usage.program.updated', $program, $request);

        return redirect()->route('admin.software-usage.show', ['programId' => $program->id])->with('status', 'Licensed program saved.');
    }

    public function destroy(string $programId, Request $request): RedirectResponse
    {
        $program = LicensedProgram::query()->findOrFail($programId);
        $this->audit('software_usage.program.deleted', $program, $request);
        $program->delete();

        return redirect()->route('admin.software-usage.index')->with('status', 'Licensed program deleted. The recorded usage is kept.');
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $data = $request->validate(['currency' => ['nullable', 'string', 'max:20']]);
        $this->settings->setCurrency((string) ($data['currency'] ?? ''), $request->user()?->id);

        return redirect()->route('admin.software-usage.index', ['days' => $request->input('days')])->with('status', 'Currency label saved.');
    }

    public function export(Request $request): StreamedResponse
    {
        $days = SoftwareUsageReport::periodDays($request->query('days'));
        $rows = $this->report->summaries($days)['rows'];
        $currency = $this->settings->currency();

        return response()->streamDownload(function () use ($rows, $days, $currency): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['program', 'period_days', 'seats_owned', 'installed_pcs', 'used_pcs', 'total_hours', 'peak_pcs_one_day', 'installed_but_unused_pcs',
                'suggested_seats', 'spare_seats', 'cost_per_seat', 'possible_saving', 'currency']);
            foreach ($rows as $r) {
                /** @var LicensedProgram $p */
                $p = $r['program'];
                fputcsv($out, array_map([self::class, 'csvCell'], [
                    $p->name, $days, $r['seats_owned'] ?? '', $r['installed_pcs'] ?? 'unknown', $r['used_pcs'], $r['total_hours'], $r['peak_pcs'],
                    $r['unused_installed_pcs'] ?? 'unknown', $r['suggested_seats'] ?? 'unknown', $r['spare_seats'] ?? '',
                    $p->cost_per_seat ?? '', $r['possible_saving'] ?? '', $currency,
                ]));
            }
            fclose($out);
        }, 'software-usage-'.now()->format('Ymd').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** A cell a spreadsheet would run as a formula gets a leading quote. */
    public static function csvCell(mixed $value): string
    {
        $text = (string) $value;

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$text : $text;
    }

    /** @return array<string,mixed> */
    private function input(Request $request, ?LicensedProgram $existing): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'match_exe' => ['required', 'string', 'max:1000'],
            'match_path_contains' => ['nullable', 'string', 'max:200'],
            'match_name_contains' => ['nullable', 'string', 'max:200'],
            'seats_owned' => ['nullable', 'integer', 'between:0,1000000'],
            'cost_per_seat' => ['nullable', 'numeric', 'between:0,99999999'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $exes = $this->exeList($data['match_exe']);
        if ($exes === []) {
            throw ValidationException::withMessages(['match_exe' => 'Give at least one program file name, such as stats.exe.']);
        }
        $name = SoftwareUsageIngestor::clean($data['name'], 120);
        $taken = LicensedProgram::query()->where('name', $name)->when($existing, fn ($q) => $q->where('id', '!=', $existing->id))->exists();
        if ($taken) {
            throw ValidationException::withMessages(['name' => 'A licensed program with this name already exists.']);
        }

        return [
            'name' => $name,
            'match_exe' => $exes,
            'match_path_contains' => SoftwareUsageIngestor::cleanOrNull($data['match_path_contains'] ?? null, 200),
            'match_name_contains' => SoftwareUsageIngestor::cleanOrNull($data['match_name_contains'] ?? null, 200),
            'seats_owned' => isset($data['seats_owned']) ? (int) $data['seats_owned'] : null,
            'cost_per_seat' => isset($data['cost_per_seat']) ? round((float) $data['cost_per_seat'], 2) : null,
            'notes' => SoftwareUsageIngestor::cleanOrNull($data['notes'] ?? null, 1000),
        ];
    }

    /**
     * Exe file names from text split on commas, semicolons and new lines; a pasted path keeps only the file name.
     *
     * @return list<string>
     */
    private function exeList(string $text): array
    {
        $out = [];
        foreach (preg_split('/[,;\r\n]+/', $text) ?: [] as $part) {
            $part = SoftwareUsageIngestor::clean(basename(str_replace('\\', '/', trim($part))), 200);
            if ($part !== '') {
                $out[mb_strtolower($part)] ??= $part;
            }
        }

        return array_slice(array_values($out), 0, 20);
    }

    /** @return array{manage:bool} */
    private function can(Request $request): array
    {
        return ['manage' => $request->user()?->hasPermission('software_usage.manage') === true];
    }

    private function audit(string $action, LicensedProgram $program, Request $request): void
    {
        app(AuditLogger::class)->log($action, 'licensed_program', (string) $program->id, null, ['name' => $program->name, 'seats_owned' => $program->seats_owned], $request->user()?->id);
    }
}
