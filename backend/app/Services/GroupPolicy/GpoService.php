<?php

namespace App\Services\GroupPolicy;

use App\Models\GroupPolicy\GpoChange;
use App\Models\GroupPolicy\GpoSettingsCache;
use App\Services\AuditLogger;
use App\Services\GroupPolicy\SambaTool\SambaToolCommands;
use App\Services\GroupPolicy\SambaTool\SambaToolException;
use App\Services\GroupPolicy\SambaTool\SambaToolInvocation;
use App\Services\GroupPolicy\SambaTool\SambaToolRunner;
use App\Services\Integrations\ConnectorManager;
use Closure;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Every Group Policy change DMS makes. Each one: management must be available; one change at a time per connection; the
 * current state is read fresh; a history row is written as "pending" before anything runs; afterwards the state is read again,
 * the row is finished and the audit log gets a summary. The two built-in GPOs are read-only, and changes on the domain root or
 * the Domain Controllers OU need an explicit confirmation.
 */
class GpoService
{
    public function __construct(
        private readonly GroupPolicyAvailability $availability,
        private readonly GpoDirectoryReader $reader,
        private readonly SambaToolRunner $runner,
        private readonly GpoLdapWriter $writer,
        private readonly AuditLogger $audit,
        private readonly ConnectorManager $connectors,
    ) {
    }

    public function create(string $name, ?int $actor): GpoChange
    {
        $name = SambaToolCommands::name($name);

        return $this->record('create', 'gpo', null, null, $name, $actor, fn () => null, function (GpoChange $change) use ($name) {
            $before = array_map(fn (GpoRecord $g) => $g->guid, $this->reader->gpos(true));
            $command = SambaToolCommands::create($name);
            $change->command = $command->summary();
            try {
                $result = $this->runner->run($this->availability->target(), $command);
            } catch (Throwable $e) {
                // samba-tool can stop half-way (directory object and SYSVOL folder made, permissions not set). Such a GPO has
                // no name and breaks "samba-tool gpo listall", so take away whatever this attempt left behind.
                $notes = [];
                foreach ($this->reader->gpos(true) as $gpo) {
                    if (! in_array($gpo->guid, $before, true)) {
                        try {
                            $this->removeGpo($gpo);
                            $notes[] = 'removed the incomplete GPO '.$gpo->guid;
                        } catch (Throwable) {
                            $notes[] = 'could not remove the incomplete GPO '.$gpo->guid.' (delete it from the list)';
                        }
                    }
                }
                throw new RuntimeException($e->getMessage().($notes !== [] ? ' DMS '.implode('; ', $notes).'.' : ''));
            }
            $guid = SambaToolCommands::createdGuid($result->stdout) ?? throw new RuntimeException('samba-tool did not report the new GPO identifier.');
            $change->gpo_guid = $guid;
            $gpo = $this->reader->gpo($guid, true);
            $this->storeSettings($guid, [], $gpo?->versionNumber ?? 0, 'written');

            return $gpo?->toArray() ?? ['guid' => $guid, 'name' => $name];
        });
    }

    public function delete(string $guid, string $confirmName, ?int $actor): GpoChange
    {
        $gpo = $this->editableGpo($guid);
        if (trim($confirmName) !== $gpo->name) {
            throw new RuntimeException('Type the exact name of the GPO to delete it.');
        }

        return $this->record('delete', 'gpo', $gpo->guid, null, $gpo->name, $actor, fn () => $gpo->toArray() + ['settings' => $this->cachedEntries($gpo->guid)], function (GpoChange $change) use ($gpo) {
            $root = (string) (config('gpo.backup_dir') ?: storage_path('app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'gpo-backups'));
            $dir = $root.DIRECTORY_SEPARATOR.trim($gpo->guid, '{}').'-'.now()->format('Ymd-His');
            try {
                $backup = $this->runner->run($this->availability->target(), SambaToolCommands::backup($gpo->guid, $dir));
                $change->backup_path = $backup->location ?? $dir;
            } catch (Throwable) {
                // Best effort: the history row keeps the settings DMS knew of either way.
            }
            $change->command = SambaToolCommands::delete($gpo->guid)->summary();
            $this->removeGpo($gpo);
            GpoSettingsCache::query()->where('gpo_guid', $gpo->guid)->delete();

            return null;
        });
    }

    public function rename(string $guid, string $newName, ?int $actor): GpoChange
    {
        $gpo = $this->editableGpo($guid);
        $newName = SambaToolCommands::name($newName);

        return $this->record('rename', 'gpo', $gpo->guid, null, $gpo->name, $actor, fn () => ['name' => $gpo->name], function () use ($gpo, $newName) {
            $this->writer->replace($gpo->dn, 'displayName', $gpo->name, $newName);

            return ['name' => $this->reader->gpo($gpo->guid, true)?->name];
        });
    }

    public function setStatus(string $guid, bool $computerOn, bool $userOn, ?int $actor): GpoChange
    {
        $gpo = $this->editableGpo($guid);
        $flags = ($computerOn ? 0 : GpoRules::FLAG_COMPUTER_DISABLED) | ($userOn ? 0 : GpoRules::FLAG_USER_DISABLED);

        return $this->record('status', 'gpo', $gpo->guid, null, $gpo->name, $actor, fn () => ['flags' => $gpo->flags], function () use ($gpo, $flags) {
            if ($flags !== $gpo->flags) {
                $this->writer->replace($gpo->dn, 'flags', (string) $gpo->flags, (string) $flags);
            }

            return ['flags' => $this->reader->gpo($gpo->guid, true)?->flags];
        });
    }

    public function link(string $dn, string $guid, bool $enforced, bool $disabled, bool $confirmSensitive, ?int $actor): GpoChange
    {
        [$container, $gpo] = $this->linkTarget($dn, $guid, $confirmSensitive);
        if ($container->linkFor($gpo->guid) !== null) {
            return $this->updateLink($dn, $guid, $enforced, $disabled, $confirmSensitive, $actor);
        }

        return $this->record('link', 'container', $gpo->guid, $container->dn, $gpo->name, $actor, fn () => ['gplink' => $container->gpLink], function (GpoChange $change) use ($container, $gpo, $enforced, $disabled) {
            $this->runner->run($this->availability->target(), $command = SambaToolCommands::setlink($container->dn, $gpo->guid, $this->availability->baseDn(), $disabled, $enforced));
            $change->command = $command->summary();

            return ['gplink' => $this->reader->container($container->dn, true)?->gpLink];
        });
    }

    public function updateLink(string $dn, string $guid, bool $enforced, bool $disabled, bool $confirmSensitive, ?int $actor): GpoChange
    {
        [$container, $gpo] = $this->linkTarget($dn, $guid, $confirmSensitive);
        $current = $container->linkFor($gpo->guid) ?? throw new RuntimeException('This GPO is not linked there.');
        $options = ($current->options & ~(GpoRules::LINK_DISABLED | GpoRules::LINK_ENFORCED)) | ($disabled ? GpoRules::LINK_DISABLED : 0) | ($enforced ? GpoRules::LINK_ENFORCED : 0);
        $links = array_map(fn (GpLink $l) => $l->guid === $gpo->guid ? $l->withOptions($options) : $l, $container->links);

        return $this->rewriteLinks('link_options', $container, $gpo, $links, $actor);
    }

    public function moveLink(string $dn, string $guid, string $direction, ?int $actor): GpoChange
    {
        [$container, $gpo] = $this->linkTarget($dn, $guid, true);
        $links = $container->links;
        $index = null;
        foreach ($links as $i => $l) {
            if ($l->guid === $gpo->guid) {
                $index = $i;
            }
        }
        $swap = $direction === 'up' ? $index - 1 : $index + 1;
        if ($index === null || ! isset($links[$swap])) {
            throw new RuntimeException('This link cannot move further.');
        }
        [$links[$index], $links[$swap]] = [$links[$swap], $links[$index]];

        return $this->rewriteLinks('link_order', $container, $gpo, array_values($links), $actor);
    }

    public function unlink(string $dn, string $guid, bool $confirmSensitive, ?int $actor): GpoChange
    {
        [$container, $gpo] = $this->linkTarget($dn, $guid, $confirmSensitive);
        if ($container->linkFor($gpo->guid) === null) {
            throw new RuntimeException('This GPO is not linked there.');
        }

        return $this->record('unlink', 'container', $gpo->guid, $container->dn, $gpo->name, $actor, fn () => ['gplink' => $container->gpLink], function (GpoChange $change) use ($container, $gpo) {
            $this->runner->run($this->availability->target(), $command = SambaToolCommands::dellink($container->dn, $gpo->guid, $this->availability->baseDn()));
            $change->command = $command->summary();

            return ['gplink' => $this->reader->container($container->dn, true)?->gpLink];
        });
    }

    public function setInheritance(string $dn, bool $block, ?int $actor): GpoChange
    {
        $container = $this->reader->container($dn, true) ?? throw new RuntimeException('That container was not found in the directory.');
        $base = $this->availability->baseDn();
        if (GpoRules::isDomainRoot($container->dn, $base)) {
            throw new RuntimeException('The domain itself has nothing above it to inherit from.');
        }
        if ($block && GpoRules::isDomainControllersOu($container->dn, $base)) {
            throw new RuntimeException('DMS does not block inheritance on the Domain Controllers OU.');
        }

        return $this->record('inheritance', 'container', null, $container->dn, $container->name, $actor, fn () => ['block' => $container->blocksInheritance], function (GpoChange $change) use ($container, $block, $base) {
            $this->runner->run($this->availability->target(), $command = SambaToolCommands::setinheritance($container->dn, $base, $block));
            $change->command = $command->summary();

            return ['block' => $this->reader->container($container->dn, true)?->blocksInheritance];
        });
    }

    /** Creates an OU under an existing container (the domain or another OU). */
    public function createOu(string $parentDn, string $name, ?int $actor): GpoChange
    {
        $this->requireManagement();
        $parent = $this->reader->container($parentDn, true) ?? throw new RuntimeException('That parent container was not found in the directory.');
        $name = self::ouName($name);
        $dn = 'OU='.$name.','.$parent->dn;
        if ($this->reader->container($dn, true) !== null) {
            throw new RuntimeException('That OU already exists.');
        }

        return $this->record('ou_create', 'container', null, $dn, $name, $actor, fn () => null, function (GpoChange $change) use ($dn) {
            $this->runner->run($this->availability->target(), $command = SambaToolCommands::ouAdd($dn, $this->availability->baseDn(), 'Created from DMS'));
            $change->command = $command->summary();

            return ['dn' => $this->reader->container($dn, true)?->dn];
        });
    }

    /** Deletes an empty OU. The Domain Controllers OU and the OUs DMS works in are never deleted. */
    public function deleteOu(string $dn, ?int $actor): GpoChange
    {
        $this->requireManagement();
        $container = $this->reader->container($dn, true) ?? throw new RuntimeException('That OU was not found in the directory.');
        if ($container->type !== 'ou' || in_array(strtolower(GpoRules::squash($container->dn)), $this->protectedOus(), true)) {
            throw new RuntimeException('"'.$container->name.'" is needed by the domain or by DMS and is not deleted from DMS.');
        }
        foreach ($this->reader->containers(true) as $other) {
            if ($other->dn !== $container->dn && str_ends_with(strtolower(GpoRules::squash($other->dn)), ','.strtolower(GpoRules::squash($container->dn)))) {
                throw new RuntimeException('"'.$container->name.'" still holds other OUs. Delete or move them first.');
            }
        }
        foreach ($this->reader->computerContainers(true) as $host => $where) {
            if (strcasecmp(GpoRules::squash($where), GpoRules::squash($container->dn)) === 0) {
                throw new RuntimeException('"'.$container->name.'" still holds computers ('.$host.'). Move them first.');
            }
        }

        return $this->record('ou_delete', 'container', null, $container->dn, $container->name, $actor, fn () => ['dn' => $container->dn, 'gplink' => $container->gpLink], function (GpoChange $change) use ($container) {
            // Samba refuses an OU that still holds users or other objects (no subtree delete is ever asked for).
            $this->runner->run($this->availability->target(), $command = SambaToolCommands::ouDelete($container->dn, $this->availability->baseDn()));
            $change->command = $command->summary();

            return null;
        });
    }

    /** Renames an OU. Its GPO links, computers and child OUs stay with it. The OUs the domain or DMS needs are never renamed. */
    public function renameOu(string $dn, string $newName, ?int $actor): GpoChange
    {
        $container = $this->changeableOu($dn, 'renamed');
        $newName = self::ouName($newName);
        $newDn = 'OU='.$newName.','.OuTree::parentDn($container->dn);
        if (strcmp(GpoRules::squash($newDn), GpoRules::squash($container->dn)) === 0) {
            throw new RuntimeException('That is already its name.');
        }
        if (strcasecmp(GpoRules::squash($newDn), GpoRules::squash($container->dn)) !== 0 && $this->reader->container($newDn, true) !== null) {
            throw new RuntimeException('An OU with that name already exists there.');
        }

        return $this->record('ou_rename', 'container', null, $newDn, $newName, $actor, fn () => ['dn' => $container->dn, 'name' => $container->name], function (GpoChange $change) use ($container, $newDn) {
            $this->runner->run($this->availability->target(), $command = SambaToolCommands::ouRename($container->dn, $newDn, $this->availability->baseDn()));
            $change->command = $command->summary();

            return ['dn' => $this->reader->container($newDn, true)?->dn];
        });
    }

    /** Moves an OU with everything in it under another container (the domain or another OU, never into itself). */
    public function moveOu(string $dn, string $newParentDn, ?int $actor): GpoChange
    {
        $container = $this->changeableOu($dn, 'moved');
        $base = $this->availability->baseDn();
        $parent = $this->reader->container($newParentDn, true) ?? throw new RuntimeException('That target was not found in the directory.');
        $self = strtolower(GpoRules::squash($container->dn));
        $target = strtolower(GpoRules::squash($parent->dn));
        if ($target === $self || str_ends_with($target, ','.$self)) {
            throw new RuntimeException('An OU cannot be moved into itself or into one of its own OUs.');
        }
        if (GpoRules::isDomainControllersOu($parent->dn, $base)) {
            throw new RuntimeException('Nothing is moved into the Domain Controllers OU.');
        }
        if (strcasecmp(OuTree::parentDn($container->dn), GpoRules::squash($parent->dn)) === 0) {
            throw new RuntimeException('"'.$container->name.'" is already there.');
        }
        $newDn = 'OU='.$container->name.','.$parent->dn;
        if ($this->reader->container($newDn, true) !== null) {
            throw new RuntimeException('There is already an OU with this name there: "'.$container->name.'".');
        }

        return $this->record('ou_move', 'container', null, $newDn, $container->name, $actor, fn () => ['dn' => $container->dn], function (GpoChange $change) use ($container, $parent, $newDn, $base) {
            $this->runner->run($this->availability->target(), $command = SambaToolCommands::ouMove($container->dn, $parent->dn, $base));
            $change->command = $command->summary();

            return ['dn' => $this->reader->container($newDn, true)?->dn];
        });
    }

    /** An OU DMS may rename or move: it exists, and neither the domain nor DMS depends on its place. */
    private function changeableOu(string $dn, string $verb): GpoContainer
    {
        $this->requireManagement();
        $container = $this->reader->container($dn, true) ?? throw new RuntimeException('That OU was not found in the directory.');
        if ($container->type !== 'ou' || in_array(strtolower(GpoRules::squash($container->dn)), $this->protectedOus(), true)) {
            throw new RuntimeException('"'.$container->name.'" is needed by the domain or by DMS and is not '.$verb.' from DMS.');
        }

        return $container;
    }

    private static function ouName(string $name): string
    {
        $name = SambaToolCommands::name($name);
        if (preg_match('/[,+"\\\\<>;=#]/', $name) === 1) {
            throw new RuntimeException('OU names cannot contain , + " \\ < > ; = #');
        }

        return $name;
    }

    /** Moves a computer account to an OU (or back to the default Computers container). Domain controllers are never moved. */
    public function moveComputer(string $computer, string $targetDn, ?int $actor): GpoChange
    {
        $this->requireManagement();
        $base = $this->availability->baseDn();
        $computer = strtoupper(trim($computer));
        $current = $this->reader->computerContainers(true)[$computer] ?? throw new RuntimeException('That computer account was not found in the directory.');
        if (GpoRules::isDomainControllersOu($current, $base)) {
            throw new RuntimeException($computer.' is a domain controller. DMS never moves domain controllers.');
        }
        $default = 'CN=Computers,'.$base;
        $target = strcasecmp(GpoRules::squash($targetDn), GpoRules::squash($default)) === 0 ? $default : ($this->reader->container($targetDn, true)?->dn ?? throw new RuntimeException('That target OU was not found in the directory.'));
        if (GpoRules::isDomainControllersOu($target, $base) || GpoRules::isDomainRoot($target, $base)) {
            throw new RuntimeException('Computers are moved into an OU or the Computers container, not into '.$target.'.');
        }
        if (strcasecmp(GpoRules::squash($current), GpoRules::squash($target)) === 0) {
            throw new RuntimeException($computer.' is already there.');
        }

        return $this->record('computer_move', 'container', null, $target, $computer, $actor, fn () => ['computer' => $computer, 'from' => $current], function (GpoChange $change) use ($computer, $target, $base) {
            $this->runner->run($this->availability->target(), $command = SambaToolCommands::computerMove($computer, $target, $base));
            $change->command = $command->summary();

            return ['computer' => $computer, 'to' => $this->reader->computerContainers(true)[$computer] ?? $target];
        });
    }

    /**
     * Deletes the computer account of a PC that left the domain ("Remove from DMS and the domain"). Domain controllers are never
     * deleted. Returns null when the account is not in the directory (already gone): there is nothing to delete.
     */
    public function deleteComputer(string $computer, ?int $actor): ?GpoChange
    {
        $this->requireManagement();
        $base = $this->availability->baseDn();
        $computer = strtoupper(trim($computer));
        $current = $this->reader->computerContainers(true)[$computer] ?? null;
        if ($current === null) {
            return null;
        }
        if (GpoRules::isDomainControllersOu($current, $base)) {
            throw new RuntimeException($computer.' is a domain controller. DMS never deletes domain controllers.');
        }

        return $this->record('computer_delete', 'container', null, $current, $computer, $actor, fn () => ['computer' => $computer, 'from' => $current], function (GpoChange $change) use ($computer) {
            $this->runner->run($this->availability->target(), $command = SambaToolCommands::computerDelete($computer));
            $change->command = $command->summary();

            return ['computer' => $computer, 'deleted' => true];
        });
    }

    /** @return list<string> lower-case squashed DNs of OUs that are never deleted, renamed or moved */
    public function protectedOus(): array
    {
        $base = $this->availability->baseDn();
        $managed = trim((string) $this->availability->context()?->config('managed_ou'));

        return array_values(array_filter(array_map(fn ($dn) => strtolower(GpoRules::squash($dn)), [
            'OU=Domain Controllers,'.$base, 'OU=DMS Service Accounts,'.$base, $managed,
        ])));
    }

    /** Reads the registry settings of a GPO from the domain controller and refreshes DMS's copy. @return list<GpoRegistryEntry> */
    /**
     * Copies a GPO: a new, unlinked GPO with the source's registry settings (the ones DMS can edit). Security settings, scripts,
     * software installation and other non-registry parts are not copied (DMS does not write them); the result says how many
     * read-only settings were left out.
     *
     * @return array{create:GpoChange,settings:?GpoChange,copied:int,skipped:int}
     */
    public function copy(string $sourceGuid, string $newName, ?int $actor): array
    {
        $this->requireManagement();
        $source = $this->reader->gpo(GpoRules::normalizeGuid($sourceGuid) ?? $sourceGuid, true) ?? throw new RuntimeException('That GPO was not found in the directory.');
        $entries = $this->show($source->guid);
        $editable = array_values(array_filter($entries, fn (GpoRegistryEntry $e) => ! $e->readOnly()));
        if (count($editable) > (int) config('gpo.max_entries', 500)) {
            throw new RuntimeException('That GPO holds more settings than DMS edits ('.(int) config('gpo.max_entries', 500).'), so it cannot be copied here.');
        }
        $create = $this->create($newName, $actor);
        $newGuid = (string) $create->gpo_guid;
        $settings = null;
        if ($editable !== [] && $newGuid !== '') {
            $version = $this->reader->gpo($newGuid, true)?->versionNumber ?? 0;
            $settings = $this->applySettings($newGuid, $editable, $version, $actor);
        }

        return ['create' => $create, 'settings' => $settings, 'copied' => count($editable), 'skipped' => count($entries) - count($editable)];
    }

    public function readSettings(string $guid): array
    {
        $this->requireManagement();
        $gpo = $this->reader->gpo($guid, true) ?? throw new RuntimeException('That GPO was not found in the directory.');
        $entries = $this->show($gpo->guid);
        $this->storeSettings($gpo->guid, array_map(fn (GpoRegistryEntry $e) => $e->toArray(), $entries), $gpo->versionNumber, 'show');

        return $entries;
    }

    /**
     * Makes the GPO's editable registry settings equal to $desired: settings no longer wanted are removed, new or changed ones
     * are loaded (merged, never a full replace). Read-only settings (other types, ** markers) are left untouched. Refused when
     * the GPO changed since the editor was opened (its versionNumber is not $baseVersion).
     *
     * @param  list<GpoRegistryEntry>  $desired
     */
    public function applySettings(string $guid, array $desired, int $baseVersion, ?int $actor): GpoChange
    {
        $gpo = $this->editableGpo($guid);
        if ($gpo->versionNumber !== $baseVersion) {
            throw new RuntimeException('This GPO was changed since you opened it (for example in GPMC). Reload the page and make your change again.');
        }
        if (count($desired) > (int) config('gpo.max_entries', 500)) {
            throw new RuntimeException('A GPO can hold at most '.(int) config('gpo.max_entries', 500).' settings through DMS.');
        }

        return $this->record('settings', 'gpo', $gpo->guid, null, $gpo->name, $actor, fn () => ['settings' => array_map(fn ($e) => $e->toArray(), $this->show($gpo->guid))], function (GpoChange $change) use ($gpo, $desired) {
            $current = [];
            foreach ($this->show($gpo->guid) as $entry) {
                if (! $entry->readOnly()) {
                    $current[$entry->key()] = $entry;
                }
            }
            $wanted = [];
            foreach ($desired as $entry) {
                $wanted[$entry->key()] = $entry;
            }
            $remove = array_values(array_map(fn ($e) => $e->toArray(), array_diff_key($current, $wanted)));
            $load = [];
            foreach ($wanted as $key => $entry) {
                if (! isset($current[$key]) || ! $current[$key]->sameValue($entry)) {
                    $load[] = $entry->toArray();
                }
            }
            $commands = [];
            if ($remove !== []) {
                $this->runner->run($this->availability->target(), $c = SambaToolCommands::remove($gpo->guid, $remove));
                $commands[] = $c->summary();
            }
            if ($load !== []) {
                $this->runner->run($this->availability->target(), $c = SambaToolCommands::load($gpo->guid, $load));
                $commands[] = $c->summary();
            }
            $change->command = $commands;
            $after = array_map(fn ($e) => $e->toArray(), $this->show($gpo->guid));
            $this->storeSettings($gpo->guid, $after, $this->reader->gpo($gpo->guid, true)?->versionNumber ?? 0, 'written');

            return ['settings' => $after, 'removed' => count($remove), 'loaded' => count($load)];
        });
    }

    /** @return list<array<string,mixed>> */
    public function cachedEntries(string $guid): array
    {
        return (array) (GpoSettingsCache::query()->where('gpo_guid', GpoRules::normalizeGuid($guid))->value('entries') ?? []);
    }

    public function requireManagement(): void
    {
        $capability = $this->availability->management();
        if (! $capability->available) {
            throw new GpoUnavailableException($capability->message);
        }
    }

    /**
     * samba-tool gpo del; a GPO a failed create left without a name is invisible to samba-tool ("does not exist"), so that one
     * is removed from the directory directly (its SYSVOL folder then holds nothing that applies).
     */
    private function removeGpo(GpoRecord $gpo): void
    {
        try {
            $this->runner->run($this->availability->target(), SambaToolCommands::delete($gpo->guid));
        } catch (Throwable $e) {
            if ($gpo->name !== $gpo->guid) {
                throw $e;
            }
            $this->writer->deleteIncompleteGpo($gpo->dn);
        }
    }

    /** @return list<GpoRegistryEntry> */
    /** @return list<GpoRegistryEntry> the GPO's registry settings, read now */
    public function show(string $guid): array
    {
        $result = $this->runner->run($this->availability->target(), SambaToolCommands::show($guid));

        return GpoShowParser::parse($result->stdout)['entries'];
    }

    private function storeSettings(string $guid, array $entries, int $version, string $source): void
    {
        $instance = $this->availability->instance();
        if ($instance === null) {
            return;
        }
        GpoSettingsCache::query()->updateOrCreate(
            ['connector_instance_id' => $instance->id, 'gpo_guid' => $guid],
            ['entries' => array_values($entries), 'entries_sha256' => hash('sha256', (string) json_encode($entries)), 'version_number' => $version, 'source' => $source, 'read_at' => now()],
        );
    }

    public function editableGpo(string $guid): GpoRecord
    {
        $this->requireManagement();
        $gpo = $this->reader->gpo($guid, true) ?? throw new RuntimeException('That GPO was not found in the directory.');
        if ($gpo->isProtected()) {
            throw new RuntimeException('"'.$gpo->name.'" is built into the domain. DMS shows it but does not change it.');
        }

        return $gpo;
    }

    /** @return array{0:GpoContainer,1:GpoRecord} */
    private function linkTarget(string $dn, string $guid, bool $confirmSensitive): array
    {
        $this->requireManagement();
        $container = $this->reader->container($dn, true) ?? throw new RuntimeException('That container was not found in the directory.');
        $gpo = $this->reader->gpo($guid, true) ?? throw new RuntimeException('That GPO was not found in the directory.');
        $base = $this->availability->baseDn();
        if (! $confirmSensitive && (GpoRules::isDomainRoot($container->dn, $base) || GpoRules::isDomainControllersOu($container->dn, $base))) {
            throw new RuntimeException('Links on the whole domain or on the Domain Controllers OU affect every computer or every domain controller. Tick the confirmation to go ahead.');
        }

        return [$container, $gpo];
    }

    /** @param list<GpLink> $links */
    private function rewriteLinks(string $action, GpoContainer $container, GpoRecord $gpo, array $links, ?int $actor): GpoChange
    {
        return $this->record($action, 'container', $gpo->guid, $container->dn, $gpo->name, $actor, fn () => ['gplink' => $container->gpLink], function () use ($container, $links) {
            $new = GpLinkParser::encode($links);
            if ($new !== $container->gpLink) {
                $this->writer->replace($container->dn, 'gPLink', $container->gpLink, $new);
            }

            return ['gplink' => $this->reader->container($container->dn, true)?->gpLink];
        });
    }

    /** One recorded change (lock, history row, audit); also used by GpoFilters and GpoTransfer. */
    public function record(string $action, string $targetType, ?string $guid, ?string $dn, ?string $name, ?int $actor, Closure $before, Closure $run): GpoChange
    {
        $this->requireManagement();
        $instance = $this->availability->instance() ?? throw new GpoUnavailableException(GpoCapability::unavailable(GpoCapability::MODULE_OFF)->message);
        $lock = Cache::lock('gpo-write:'.$instance->id, 180);
        if (! $lock->block(5)) {
            throw new RuntimeException('Another Group Policy change is running. Try again in a moment.');
        }
        $started = hrtime(true);
        try {
            $change = GpoChange::query()->create([
                'connector_instance_id' => $instance->id, 'target_type' => $targetType, 'gpo_guid' => $guid, 'container_dn' => $dn,
                'gpo_name' => $name, 'action' => $action, 'status' => GpoChange::STATUS_PENDING, 'actor_user_id' => $actor,
            ]);
            try {
                $change->before = self::cap($before());
                $change->save();
                $after = $run($change);
                $change->after = self::cap($after);
                $change->status = GpoChange::STATUS_SUCCEEDED;
            } catch (Throwable $e) {
                $change->status = GpoChange::STATUS_FAILED;
                $change->error = mb_substr($this->connectors->scrub($instance, $e->getMessage()), 0, 2000);
            }
            $change->duration_ms = (int) round((hrtime(true) - $started) / 1e6);
            $change->finished_at = now();
            $change->save();
            $this->reader->forget();
            $this->audit->log('gpo.'.$action, $targetType === 'gpo' ? 'gpo' : 'gpo_container', (string) ($change->gpo_guid ?? $dn ?? $change->id), null, [
                'change_id' => $change->id, 'status' => $change->status, 'name' => $name, 'container' => $dn, 'error' => $change->error,
            ], $actor);
        } finally {
            $lock->release();
        }
        if ($change->status === GpoChange::STATUS_FAILED) {
            throw new RuntimeException((string) $change->error);
        }

        return $change;
    }

    /** History JSON is capped (a GPO can hold hundreds of settings). */
    private static function cap(?array $value): ?array
    {
        if ($value === null) {
            return null;
        }

        return strlen((string) json_encode($value)) > 262144 ? ['truncated' => true, 'size' => strlen((string) json_encode($value))] : $value;
    }
}
