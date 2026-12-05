<?php

namespace App\Services\Packages;

use Illuminate\Http\Request;

/**
 * Raised when a package version cannot be turned into an install payload (missing artifact,
 * unsupported type, unreachable download host, missing SHA-256, ...). The message is user-facing.
 */
class PackagePayloadException extends \RuntimeException
{
    /**
     * Uncaught in a web action: go back to the form with the message (JSON clients get 422).
     */
    public function render(Request $request)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage()], 422);
        }

        return back()->withErrors(['package_deploy' => $this->getMessage()])->withInput();
    }
}
