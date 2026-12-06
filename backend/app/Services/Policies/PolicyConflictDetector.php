<?php

namespace App\Services\Policies;

use App\Services\GroupPolicy\GpoConflictDetector;

/**
 * Registry values that two DMS policies set differently. When both reach the same PC, the policy with the higher priority wins
 * (agent PolicyPrecedence); with equal priorities the one applied last wins and the drift check on the PC reports the value as a
 * conflict instead of flipping it back. Uses the registry values of active versions (the
 * same reading as the Group Policy conflict check) and the devices each policy reaches now.
 */
class PolicyConflictDetector
{
    public function __construct(private readonly GpoConflictDetector $registry, private readonly PolicyScope $scope)
    {
    }

    /**
     * @return list<array{other_policy_id:string,other_policy_name:string,path:string,name:string,value:string,other_value:string,overlap:int,winner:string}>
     *   winner: 'this', 'other' or 'none' (equal priorities)
     */
    public function forPolicy(string $policyId): array
    {
        $values = $this->registry->dmsValues();
        $mine = array_values(array_filter($values, fn (array $v) => $v['policy_id'] === $policyId));
        if ($mine === []) {
            return [];
        }
        $others = [];
        foreach ($values as $v) {
            if ($v['policy_id'] !== $policyId) {
                $others[$v['sig']['full']][] = $v;
            }
        }
        $priorities = \Illuminate\Support\Facades\DB::table('policies')->pluck('priority', 'id')->map(fn ($p) => $p === null ? 50 : (int) $p);
        $mineP = $priorities[$policyId] ?? 50;
        $out = [];
        $seen = [];
        foreach ($mine as $value) {
            foreach ($others[$value['sig']['full']] ?? [] as $other) {
                if (self::wanted($value) === self::wanted($other)) {
                    continue;
                }
                $key = $other['policy_id'].'|'.$value['sig']['full'];
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = [
                    'other_policy_id' => $other['policy_id'], 'other_policy_name' => $other['policy_name'],
                    'path' => $value['path'], 'name' => $value['name'],
                    'value' => $value['ensure'] === 'absent' ? '(deleted)' : (string) $value['value'],
                    'other_value' => $other['ensure'] === 'absent' ? '(deleted)' : (string) $other['value'],
                    'overlap' => $this->scope->overlap($policyId, $other['policy_id']),
                    'priority' => $mineP,
                    'other_priority' => $otherP = ($priorities[$other['policy_id']] ?? 50),
                    'winner' => $mineP === $otherP ? 'none' : ($mineP > $otherP ? 'this' : 'other'),
                ];
            }
        }
        usort($out, fn ($a, $b) => $b['overlap'] <=> $a['overlap']);

        return $out;
    }

    /** @param array<string,mixed> $value */
    private static function wanted(array $value): string
    {
        return $value['ensure'] === 'absent' ? 'absent' : 'present:'.mb_strtolower(trim((string) $value['value']));
    }
}
