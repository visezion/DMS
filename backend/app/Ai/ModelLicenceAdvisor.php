<?php

namespace App\Ai;

/**
 * Guidance, not legal advice: what the licence of a model name usually means, taken from docs/strategy/research/08-licence-verification.md.
 * DMS ships NO model weights; the administrator downloads the model they choose, so the licence is theirs to read. Only names that match a
 * checked family get a green/amber/red label; everything else is "unknown" and the page says to read the licence.
 */
final class ModelLicenceAdvisor
{
    /** @return array{level:string,family:string,licence:string,note:string} */
    public static function classify(?string $model): array
    {
        $name = strtolower(trim((string) $model));
        if ($name === '') {
            return self::row('unknown', 'No model', '-', 'No model name is set.');
        }

        // Order matters: the most specific, most restrictive patterns first.
        if (preg_match('/qwen\s*2\.?5.*(?<![0-9])3b(?![0-9a-z])/', $name) === 1) {
            return self::row('red', 'Qwen2.5 3B', 'Qwen Research licence', 'Research use only. Do not use it in production or for a business. Qwen2.5 7B or 14B (Apache-2.0) are the allowed sizes.');
        }
        if (preg_match('/qwen\s*2\.?5.*(?<![0-9])72b/', $name) === 1) {
            return self::row('amber', 'Qwen2.5 72B', 'Qwen licence', 'Free below 100 million monthly users; above that you must ask Alibaba for a licence. Keep the licence notice.');
        }
        if (preg_match('/qwen\s*2\.?5.*(?<![0-9])(0\.5|1\.5|7|14|32)b/', $name) === 1) {
            return self::row('green', 'Qwen2.5', 'Apache-2.0', 'Apache-2.0: free for commercial use. (Only the 7B and 14B sizes were checked; confirm the size you pull.)');
        }
        if (preg_match('/qwen\s*-?3/', $name) === 1) {
            return self::row('green', 'Qwen3', 'Apache-2.0', 'Apache-2.0 for the 8B and 32B sizes that were checked. Confirm the size you pull.');
        }
        if (str_contains($name, 'qwen')) {
            return self::row('unknown', 'Qwen', 'Depends on the size', 'Qwen sizes have different licences (Apache-2.0, Qwen Research, Qwen). Check the model card of this size.');
        }
        if (preg_match('/ministral/', $name) === 1) {
            return self::row('red', 'Ministral', 'Mistral Research Licence', 'Research use only. Use an Apache-2.0 Mistral model instead (Mistral 7B Instruct, Mistral Nemo, Mistral Small).');
        }
        if (preg_match('/mistral|mixtral/', $name) === 1) {
            return self::row('green', 'Mistral', 'Apache-2.0', 'Apache-2.0 for Mistral 7B Instruct, Nemo, Small and Mixtral 8x7B. Ministral is research-only: check the exact name.');
        }
        if (preg_match('/phi[-_ ]?[34]/', $name) === 1) {
            return self::row('green', 'Phi', 'MIT', 'MIT licence: free for commercial use.');
        }
        if (str_contains($name, 'llama')) {
            return self::row('amber', 'Llama', 'Llama Community Licence', 'Free for most uses, with terms: show "Built with Llama" if you distribute it, an Acceptable Use Policy applies, and companies above 700 million monthly users need Meta\'s permission.');
        }
        if (str_contains($name, 'gemma')) {
            return self::row('amber', 'Gemma', 'Gemma Terms of Use', 'Allowed with the Gemma Terms and Prohibited Use Policy, which must be passed on to anyone you give the model to.');
        }
        if (preg_match('/^gpt-|^o[134](-|$)|chatgpt/', $name) === 1) {
            return self::row('unknown', 'OpenAI service', 'Provider terms', 'A hosted service: data leaves your network and is covered by the provider\'s terms, not an open model licence.');
        }

        return self::row('unknown', 'Unrecognised model', 'Unknown', 'DMS does not recognise this model name. Read the licence on its model card before using it.');
    }

    /** @return array{level:string,family:string,licence:string,note:string} */
    private static function row(string $level, string $family, string $licence, string $note): array
    {
        return ['level' => $level, 'family' => $family, 'licence' => $licence, 'note' => $note];
    }
}
