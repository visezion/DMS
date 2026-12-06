<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A privileged policy action was refused (missing permission, no approval yet, scope too wide, ...).
 * It renders itself: back to the page with the message for the dashboard, a JSON error for API callers.
 */
class PrivilegedExecutionException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode, public readonly int $status = 422)
    {
        parent::__construct($message);
    }

    public function render(Request $request): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => $this->getMessage(), 'code' => $this->errorCode], $this->status);
        }

        return back()->withErrors(['privileged_execution' => $this->getMessage()])->withInput();
    }
}
