<?php

namespace App\Services\GroupPolicy;

use App\Models\GroupPolicy\GpoCatalogEntry;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Administrative Templates (ADMX with its ADML language file) into the GPO editor's settings list. Every policy that writes a
 * registry value DMS can write becomes a catalog entry: the policy's own value (Enabled / Disabled) and each of its options
 * (check box, number, text, drop-down list). A policy for both Computer and User gives one entry for each. List and multi-line
 * text options (REG_MULTI_SZ, several values) are skipped and counted. Settings already in the list are not added twice.
 *
 * The files are parsed as data only: no network access, no external entities, at most MAX_BYTES each and MAX_ENTRIES entries
 * per template. Entries remember their template (source "admx:<file name>") so a template can be removed again as a whole.
 * The ADMX files are not copied to the domain's central store; the Windows Group Policy editor (GPMC) needs them there only
 * to show the settings by name.
 */
class AdmxImporter
{
    public const MAX_BYTES = 8 * 1024 * 1024;

    public const MAX_ENTRIES = 2500;

    private const NS = 'http://schemas.microsoft.com/GroupPolicy/2006/07/PolicyDefinitions';

    /**
     * @return array{entries:list<array<string,mixed>>,policies:int,skipped:int}
     */
    public static function parse(string $admx, ?string $adml): array
    {
        $doc = self::load($admx, 'ADMX');
        $strings = [];
        $presentations = null;
        if ($adml !== null && trim($adml) !== '') {
            $res = self::load($adml, 'ADML');
            $rx = new DOMXPath($res);
            $rx->registerNamespace('p', self::NS);
            foreach ($rx->query('//p:stringTable/p:string') as $s) {
                $strings[$s->getAttribute('id')] = trim((string) $s->textContent);
            }
            $presentations = $rx;
        }
        $text = function (string $ref) use ($strings): string {
            return preg_match('/^\$\(string\.([^)]+)\)$/', $ref, $m) === 1 ? ($strings[$m[1]] ?? $m[1]) : $ref;
        };

        $x = new DOMXPath($doc);
        $x->registerNamespace('p', self::NS);
        $categories = [];
        foreach ($x->query('//p:categories/p:category') as $c) {
            $parent = $x->query('p:parentCategory', $c)->item(0);
            $categories[$c->getAttribute('name')] = ['label' => $text($c->getAttribute('displayName')), 'parent' => $parent instanceof DOMElement ? $parent->getAttribute('ref') : null];
        }
        $path = function (?string $ref) use ($categories): string {
            $parts = [];
            for ($i = 0; $ref !== null && $i < 8; $i++) {
                $ref = str_contains($ref, ':') ? substr($ref, strpos($ref, ':') + 1) : $ref;
                if (! isset($categories[$ref])) {
                    break;
                }
                array_unshift($parts, $categories[$ref]['label']);
                $ref = $categories[$ref]['parent'];
            }

            return implode(' / ', $parts);
        };

        $entries = [];
        $skipped = 0;
        $policies = 0;
        foreach ($x->query('//p:policies/p:policy') as $policy) {
            $policies++;
            $classes = match (strtolower($policy->getAttribute('class'))) {
                'machine' => ['MACHINE'], 'user' => ['USER'], 'both' => ['MACHINE', 'USER'], default => [],
            };
            $key = $policy->getAttribute('key');
            $label = mb_substr($text($policy->getAttribute('displayName')) ?: $policy->getAttribute('name'), 0, 150);
            $help = mb_substr(preg_replace('/\s+/', ' ', $text($policy->getAttribute('explainText'))) ?? '', 0, 480);
            $parent = $x->query('p:parentCategory', $policy)->item(0);
            $group = $path($parent instanceof DOMElement ? $parent->getAttribute('ref') : null);
            $defs = [];

            if ($policy->getAttribute('valueName') !== '') {
                $on = self::value($x, $policy, 'p:enabledValue') ?? ['REG_DWORD', '1'];
                $off = self::value($x, $policy, 'p:disabledValue');
                $type = $on[0];
                $options = [$on[1] => 'Enabled'];
                if ($off !== null && $off[0] === $type && $off[1] !== $on[1]) {
                    $options[$off[1]] = 'Disabled';
                }
                $defs[] = [$key, $policy->getAttribute('valueName'), $type, $options, null, $label];
            }
            foreach ($x->query('p:elements/*', $policy) as $el) {
                $valueName = $el->getAttribute('valueName');
                $elKey = $el->getAttribute('key') ?: $key;
                $elLabel = $label.': '.self::presentationLabel($presentations, $policy->getAttribute('presentation'), $el->getAttribute('id'));
                switch ($el->localName) {
                    case 'boolean':
                        $t = self::value($x, $el, 'p:trueValue') ?? ['REG_DWORD', '1'];
                        $f = self::value($x, $el, 'p:falseValue') ?? ['REG_DWORD', '0'];
                        $defs[] = [$elKey, $valueName, $t[0], $t[0] === $f[0] && $t[1] !== $f[1] ? [$t[1] => 'On', $f[1] => 'Off'] : [$t[1] => 'On'], null, $elLabel];
                        break;
                    case 'decimal':
                    case 'longDecimal':
                        $asText = strtolower($el->getAttribute('storeAsText')) === 'true';
                        $max = $el->getAttribute('maxValue') !== '' ? (int) $el->getAttribute('maxValue') : ($el->localName === 'decimal' ? 9999 : PHP_INT_MAX);
                        $defs[] = [$elKey, $valueName, $asText ? 'REG_SZ' : ($el->localName === 'decimal' ? 'REG_DWORD' : 'REG_QWORD'), null, $asText ? null : [max(0, (int) $el->getAttribute('minValue')), $max], $elLabel];
                        break;
                    case 'text':
                        $defs[] = [$elKey, $valueName, strtolower($el->getAttribute('expandable')) === 'true' ? 'REG_EXPAND_SZ' : 'REG_SZ', null, null, $elLabel];
                        break;
                    case 'enum':
                        $options = [];
                        $type = null;
                        foreach ($x->query('p:item', $el) as $item) {
                            $v = self::value($x, $item, 'p:value');
                            if ($v !== null && ($type === null || $type === $v[0])) {
                                $type = $v[0];
                                $options[$v[1]] = mb_substr($text($item->getAttribute('displayName')), 0, 120) ?: $v[1];
                            }
                        }
                        if ($type !== null && $options !== []) {
                            $defs[] = [$elKey, $valueName, $type, array_slice($options, 0, 50, true), null, $elLabel];
                        } else {
                            $skipped++;
                        }
                        break;
                    default:
                        $skipped++; // list, multiText: several values or REG_MULTI_SZ
                }
            }
            if ($defs === [] && $policy->getAttribute('valueName') === '') {
                $skipped++;
            }
            foreach ($classes as $class) {
                foreach ($defs as [$k, $v, $type, $options, $range, $l]) {
                    if ($k === '' || $v === '') {
                        $skipped++;

                        continue;
                    }
                    $entries[] = ['label' => mb_substr($l, 0, 160), 'help' => $help !== '' ? $help : null, 'class' => $class, 'keyname' => $k, 'valuename' => $v,
                        'type' => $type, 'options' => $options, 'range_min' => $range[0] ?? null, 'range_max' => $range[1] ?? null, 'category' => mb_substr($group, 0, 300)];
                }
            }
        }

        return ['entries' => $entries, 'policies' => $policies, 'skipped' => $skipped];
    }

    /**
     * Adds the template's settings to the list (replacing an earlier import of the same file).
     *
     * @return array{added:int,duplicates:int,skipped:int,invalid:int}
     */
    public function import(string $fileName, string $admx, ?string $adml, ?int $actor): array
    {
        $source = 'admx:'.mb_strtolower(mb_substr(basename($fileName), 0, 100));
        $parsed = self::parse($admx, $adml);
        if (count($parsed['entries']) > self::MAX_ENTRIES) {
            throw new InvalidArgumentException('This template has more than '.self::MAX_ENTRIES.' settings. Import a smaller template.');
        }
        // One transaction: the template is replaced as a whole or not at all.
        return DB::transaction(function () use ($source, $parsed, $actor) {
            GpoCatalogEntry::query()->where('source', $source)->delete();
            $existing = [];
            foreach (GpoSettingsCatalog::withCustom() as $def) {
                $existing[$def['class'].'|'.strtolower($def['keyname']).'|'.strtolower($def['valuename'])] = true;
            }
            $added = $duplicates = $invalid = 0;
            foreach ($parsed['entries'] as $e) {
                try {
                    $samples = is_array($e['options']) ? array_keys($e['options']) : [$e['range_min'] ?? ($e['type'] === 'REG_DWORD' || $e['type'] === 'REG_QWORD' ? 0 : 'x')];
                    foreach ($samples as $sample) {
                        $valid = GpoEntryValidator::validate(['class' => $e['class'], 'keyname' => $e['keyname'], 'valuename' => $e['valuename'], 'type' => $e['type'], 'data' => (string) $sample]);
                    }
                } catch (InvalidArgumentException) {
                    $invalid++;

                    continue;
                }
                if (isset($existing[$valid->key()])) {
                    $duplicates++;

                    continue;
                }
                $existing[$valid->key()] = true;
                GpoCatalogEntry::query()->create([
                    'label' => $e['label'], 'help' => $e['help'], 'class' => $valid->class, 'keyname' => $valid->keyname, 'valuename' => $valid->valuename,
                    'type' => $valid->type, 'options' => is_array($e['options']) ? array_map('strval', $e['options']) : null,
                    'range_min' => $e['range_min'], 'range_max' => $e['range_max'], 'source' => $source, 'category' => $e['category'] !== '' ? $e['category'] : null,
                    'created_by' => $actor, 'updated_by' => $actor,
                ]);
                $added++;
            }

            return ['added' => $added, 'duplicates' => $duplicates, 'skipped' => $parsed['skipped'], 'invalid' => $invalid];
        });
    }

    /** @return array<string,int> template source => number of settings */
    public static function templates(): array
    {
        return GpoCatalogEntry::query()->where('source', 'like', 'admx:%')->selectRaw('source, count(*) as n')->groupBy('source')->pluck('n', 'source')->map(fn ($n) => (int) $n)->all();
    }

    private static function load(string $xml, string $what): DOMDocument
    {
        if (strlen($xml) > self::MAX_BYTES) {
            throw new InvalidArgumentException('The '.$what.' file is larger than '.(self::MAX_BYTES / 1048576).' MB.');
        }
        // Some Windows templates are UTF-16 with a byte order mark (and say encoding="unicode", which libxml does not know).
        if (str_starts_with($xml, "\xFF\xFE") || str_starts_with($xml, "\xFE\xFF")) {
            $xml = (string) mb_convert_encoding(substr($xml, 2), 'UTF-8', str_starts_with($xml, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE');
            $xml = (string) preg_replace('/^(<\?xml[^>]*encoding=)(["\'])[^"\']*\2/', '$1"UTF-8"', $xml, 1);
        } elseif (str_starts_with($xml, "\xEF\xBB\xBF")) {
            $xml = substr($xml, 3);
        }
        if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('The '.$what.' file contains a document type declaration, which templates never need.');
        }
        $doc = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $root = $doc->documentElement?->localName;
        if (! $ok || ($what === 'ADMX' && $root !== 'policyDefinitions') || ($what === 'ADML' && $root !== 'policyDefinitionResources')) {
            throw new InvalidArgumentException('This is not a valid '.$what.' file.');
        }
        if ((string) $doc->documentElement->namespaceURI === '') {
            // Older templates (for example Search.admx) leave out the namespace: give the root the standard one and read it again.
            return self::load((string) preg_replace('/<('.$root.')\b/', '<$1 xmlns="'.self::NS.'"', $xml, 1), $what);
        }

        return $doc;
    }

    /** The value inside <enabledValue>, <trueValue>, <value> …: [type, value]. */
    private static function value(DOMXPath $x, DOMElement $parent, string $path): ?array
    {
        $holder = $x->query($path, $parent)->item(0);
        if (! $holder instanceof DOMElement) {
            return null;
        }
        $decimal = $x->query('p:decimal', $holder)->item(0);
        if ($decimal instanceof DOMElement) {
            return ['REG_DWORD', (string) (int) $decimal->getAttribute('value')];
        }
        $long = $x->query('p:longDecimal', $holder)->item(0);
        if ($long instanceof DOMElement) {
            return ['REG_QWORD', (string) (int) $long->getAttribute('value')];
        }
        $string = $x->query('p:string', $holder)->item(0);

        return $string instanceof DOMElement ? ['REG_SZ', (string) $string->textContent] : null;
    }

    private static function presentationLabel(?DOMXPath $x, string $presentation, string $refId): string
    {
        if ($x !== null && preg_match('/^\$\(presentation\.([^)]+)\)$/', $presentation, $m) === 1 && $refId !== '') {
            foreach ($x->query('//p:presentationTable/p:presentation[@id="'.str_replace('"', '', $m[1]).'"]/*[@refId="'.str_replace('"', '', $refId).'"]') as $node) {
                $label = $x->query('p:label', $node)->item(0);
                $text = trim(preg_replace('/\s+/', ' ', (string) ($label?->textContent ?? $node->textContent)) ?? '');
                if ($text !== '') {
                    return rtrim($text, ':');
                }
            }
        }

        return $refId;
    }
}
