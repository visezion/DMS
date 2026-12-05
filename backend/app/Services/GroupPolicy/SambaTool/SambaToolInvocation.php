<?php

namespace App\Services\GroupPolicy\SambaTool;

/**
 * One validated samba-tool call, built only by SambaToolCommands: "samba-tool <prefix…> <sub> <connection options> <options>
 * -- <positionals>" (prefix "gpo" for Group Policy, "dsacl" for delegation, "domain passwordsettings"). Positional values
 * always follow "--", so a value can never be read as an option. An optional JSON document is written to a file by the runner
 * and passed as --content.
 */
final class SambaToolInvocation
{
    /**
     * @param  list<string>  $options      fixed flags such as --enforce, or option=value pairs built from checked values
     * @param  list<string>  $positionals  GUIDs, DNs and names, already validated
     * @param  list<array<string,mixed>>|null  $content
     * @param  list<string>  $prefix
     */
    public function __construct(
        public readonly string $sub,
        public readonly array $options = [],
        public readonly array $positionals = [],
        public readonly ?array $content = null,
        public readonly ?string $tmpDir = null,
        public readonly array $prefix = ['gpo'],
        // "samba-tool", or "net" (the Samba net tool, next to samba-tool) for offline domain join provisioning.
        public readonly string $program = 'samba-tool',
    ) {
    }

    /** What the history records about the call: the words, never a path or a secret. */
    public function summary(): array
    {
        return array_filter([
            'sub' => $this->prefix === ['gpo'] ? $this->sub : implode(' ', [...$this->prefix, $this->sub]),
            'options' => $this->options,
            'positionals' => $this->positionals,
            'entries' => $this->content === null ? null : count($this->content),
        ], fn ($v) => $v !== null && $v !== []);
    }
}
