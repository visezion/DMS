<?php

namespace App\Http\Controllers\Api\V1\Protection;

use App\Exceptions\ProtectionException;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * Shared behaviour of the Workstation Protection REST API: input validation that fails with the module's
 * error envelope ({"message","code":"validation_failed","errors"}) and a uniform pagination envelope
 * ({"data":[...],"meta":{current_page,per_page,total,last_page,from,to}}).
 */
abstract class ProtectionApiController extends Controller
{
    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $rules
     * @return array<string,mixed> validated data
     */
    protected function validated(array $input, array $rules, array $messages = []): array
    {
        $input = $this->booleanWords($input, $rules);
        $validator = Validator::make($input, $rules, $messages);
        if ($validator->fails()) {
            throw ProtectionException::validation($validator->errors()->toArray());
        }

        return $validator->validated();
    }

    /**
     * Laravel's `boolean` rule accepts true/false/1/0/"1"/"0" but not the strings "true"/"false", which is what a
     * query string (`?enabled=true`) carries. Fields that are validated as booleans therefore accept those two words.
     *
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $rules
     * @return array<string,mixed>
     */
    private function booleanWords(array $input, array $rules): array
    {
        foreach ($rules as $field => $fieldRules) {
            $list = is_array($fieldRules) ? $fieldRules : explode('|', (string) $fieldRules);
            if (! in_array('boolean', $list, true) || ! Arr::has($input, $field)) {
                continue;
            }

            $value = Arr::get($input, $field);
            if (is_string($value) && in_array(strtolower(trim($value)), ['true', 'false'], true)) {
                Arr::set($input, $field, strtolower(trim($value)) === 'true');
            }
        }

        return $input;
    }

    /**
     * Standard list query parameters.
     *
     * @return array{page:int,per_page:int}
     */
    protected function paging(Request $request, int $defaultPerPage = 25): array
    {
        $data = $this->validated($request->query(), [
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return ['page' => (int) ($data['page'] ?? 1), 'per_page' => (int) ($data['per_page'] ?? $defaultPerPage)];
    }

    protected function paginated(LengthAwarePaginator $paginator): JsonResponse
    {
        return response()->json([
            'data' => array_values($paginator->items()),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw ProtectionException::forbidden();
        }

        return $user;
    }

    /**
     * Requires the permission for actions whose slug depends on the request (the route middleware only
     * handles a fixed slug). Mirrors RequirePermission: inactive users are refused.
     */
    protected function requirePermission(Request $request, string $permission): User
    {
        $user = $this->actor($request);
        if (! (bool) $user->is_active || ! $user->hasPermission($permission)) {
            throw ProtectionException::forbidden('You need the '.$permission.' permission for this action.');
        }

        return $user;
    }
}
