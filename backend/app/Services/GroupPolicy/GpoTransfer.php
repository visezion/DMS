<?php

namespace App\Services\GroupPolicy;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * GPOs in and out of DMS as files.
 *
 * Export: a JSON document (format "dms-gpo-export", version 1) with the GPO's name, which parts are on, its registry settings,
 * its WMI filter (name and queries) and its security filtering (group names). No secrets are in a GPO's registry settings DMS
 * writes; links are not exported (they belong to the domain the GPO lives in).
 *
 * Import: a new GPO (never an existing one is overwritten) from such a document, or from a Registry.pol file of a GPMC backup.
 * Settings are checked like the editor checks them. Security filtering and the WMI filter are applied only when asked and only
 * with groups and filters this domain has (a missing group is reported, never invented); a missing WMI filter is created from
 * the exported queries.
 */
class GpoTransfer
{
    public const FORMAT = 'dms-gpo-export';

    public function __construct(
        private readonly GpoService $service,
        private readonly GpoFilters $filters,
        private readonly GpoDirectoryReader $reader,
    ) {
    }

    /** @return array<string,mixed> */
    public function export(string $guid): array
    {
        $this->service->requireManagement();
        $gpo = $this->reader->gpo($guid, true) ?? throw new RuntimeException('That GPO was not found in the directory.');
        $entries = $this->service->show($gpo->guid);
        $wmi = null;
        if (($filterId = $this->filters->wmiFilterOf($gpo->guid)) !== null) {
            $filter = collect($this->reader->wmiFilters(true))->firstWhere('id', $filterId);
            $wmi = $filter ? ['name' => $filter['name'], 'description' => $filter['description'], 'queries' => $filter['queries']] : null;
        }
        $security = array_map(fn ($a) => $a['name'], $this->filters->securityFilter($gpo->guid)['apply']);

        return [
            'format' => self::FORMAT, 'version' => 1, 'exported_at' => now('UTC')->toIso8601String(),
            'name' => $gpo->name, 'computer_enabled' => $gpo->computerEnabled(), 'user_enabled' => $gpo->userEnabled(),
            'settings' => array_map(fn (GpoRegistryEntry $e) => $e->toArray(), array_values(array_filter($entries, fn ($e) => ! $e->readOnly()))),
            'not_exported' => count(array_filter($entries, fn ($e) => $e->readOnly())),
            'wmi_filter' => $wmi,
            'security_filter' => $security,
        ];
    }

    /**
     * @param  array<string,mixed>  $doc
     * @return array{guid:string,settings:int,notes:list<string>}
     */
    public function import(array $doc, string $name, bool $withFilters, ?int $actor): array
    {
        if (($doc['format'] ?? null) !== self::FORMAT || (int) ($doc['version'] ?? 0) !== 1) {
            throw new InvalidArgumentException('This is not a DMS GPO export (format dms-gpo-export, version 1).');
        }
        $entries = self::validEntries((array) ($doc['settings'] ?? []));
        $guid = $this->createWith($name, $entries, $actor);
        $notes = [];
        $computer = (bool) ($doc['computer_enabled'] ?? true);
        $user = (bool) ($doc['user_enabled'] ?? true);
        if (! $computer || ! $user) {
            $this->service->setStatus($guid, $computer, $user, $actor);
        }
        if ($withFilters) {
            $notes = array_merge($notes, $this->applyFilters($guid, $doc, $actor));
        }

        return ['guid' => $guid, 'settings' => count($entries), 'notes' => $notes];
    }

    /** @return array{guid:string,settings:int,skipped:int} */
    public function importRegistryPol(string $bytes, string $class, string $name, ?int $actor): array
    {
        $parsed = GpoRegistryPol::parse($bytes, $class);
        $entries = self::validEntries(array_map(fn (GpoRegistryEntry $e) => $e->toArray(), $parsed['entries']));
        $guid = $this->createWith($name, $entries, $actor);

        return ['guid' => $guid, 'settings' => count($entries), 'skipped' => $parsed['skipped']];
    }

    /** @param list<GpoRegistryEntry> $entries */
    private function createWith(string $name, array $entries, ?int $actor): string
    {
        $this->service->requireManagement();
        if (count($entries) > (int) config('gpo.max_entries', 500)) {
            throw new InvalidArgumentException('The file holds more settings than DMS edits in one GPO ('.(int) config('gpo.max_entries', 500).').');
        }
        foreach ($this->reader->gpos(true) as $existing) {
            if (strcasecmp($existing->name, trim($name)) === 0) {
                throw new InvalidArgumentException('A GPO named "'.trim($name).'" already exists. Import under another name.');
            }
        }
        $guid = (string) $this->service->create($name, $actor)->gpo_guid;
        if ($entries !== []) {
            $this->service->applySettings($guid, $entries, $this->reader->gpo($guid, true)?->versionNumber ?? 0, $actor);
        }

        return $guid;
    }

    /** @return list<string> notes for the person */
    private function applyFilters(string $guid, array $doc, ?int $actor): array
    {
        $notes = [];
        $wmi = is_array($doc['wmi_filter'] ?? null) ? $doc['wmi_filter'] : null;
        if ($wmi !== null && trim((string) ($wmi['name'] ?? '')) !== '') {
            try {
                $filter = collect($this->reader->wmiFilters(true))->first(fn ($f) => strcasecmp($f['name'], (string) $wmi['name']) === 0);
                $id = $filter['id'] ?? $this->filters->createWmiFilter((string) $wmi['name'], (string) ($wmi['description'] ?? ''), (array) ($wmi['queries'] ?? []), $actor)['id'];
                $this->filters->setWmiFilter($guid, $id, $actor);
                $notes[] = $filter ? 'The WMI filter of the same name was linked.' : 'The WMI filter was created and linked.';
            } catch (Throwable $e) {
                $notes[] = 'The WMI filter was not applied: '.$e->getMessage();
            }
        }
        $names = array_values(array_filter(array_map('strval', (array) ($doc['security_filter'] ?? []))));
        if ($names !== [] && ! (count($names) === 1 && strcasecmp($names[0], 'Authenticated Users') === 0)) {
            $groups = collect($this->reader->securityGroups(true))->filter(fn ($g) => ! $g['builtin']);
            $sids = [];
            $missing = [];
            foreach ($names as $groupName) {
                if (strcasecmp($groupName, 'Authenticated Users') === 0) {
                    $sids[] = GpoFilters::AUTHENTICATED_USERS;
                } elseif (($g = $groups->first(fn ($g) => strcasecmp($g['name'], $groupName) === 0)) !== null) {
                    $sids[] = $g['sid'];
                } else {
                    $missing[] = $groupName;
                }
            }
            if ($sids === []) {
                $notes[] = 'Security filtering was left at Authenticated Users: none of the '.count($missing).' group(s) exists in this domain.';
            } else {
                try {
                    $this->filters->setSecurityFilter($guid, $sids, $actor);
                    $notes[] = $missing !== [] ? 'Security filtering was set; '.count($missing).' group(s) do not exist in this domain and were left out.' : 'Security filtering was set.';
                } catch (Throwable $e) {
                    $notes[] = 'Security filtering was not applied: '.$e->getMessage();
                }
            }
        }

        return $notes;
    }

    /**
     * @param  array<int,mixed>  $rows
     * @return list<GpoRegistryEntry>
     */
    private static function validEntries(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $row) {
            try {
                $entry = GpoEntryValidator::validate(array_merge((array) $row, ['data' => (string) (is_scalar($row['data'] ?? null) ? $row['data'] : '')]));
            } catch (InvalidArgumentException $e) {
                throw new InvalidArgumentException('Setting '.($i + 1).' in the file: '.$e->getMessage());
            }
            $out[$entry->key()] = $entry;
        }

        return array_values($out);
    }
}
