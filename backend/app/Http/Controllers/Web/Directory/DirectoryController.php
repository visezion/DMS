<?php

namespace App\Http\Controllers\Web\Directory;

use App\Http\Controllers\Controller;
use App\Services\Identity\DirectoryException;
use App\Services\Identity\DirectoryRuleException;
use Closure;
use Illuminate\Http\RedirectResponse;

/**
 * Shared behaviour of the Directory pages: plain-language errors from DirectoryException instead of an error page.
 */
abstract class DirectoryController extends Controller
{
    protected function attempt(Closure $action, string $success, ?string $redirectTo = null): RedirectResponse
    {
        try {
            $action();
        } catch (DirectoryRuleException $e) {
            return back()->withErrors(['rule' => $e->getMessage()])->withInput();
        } catch (DirectoryException $e) {
            return back()->withErrors(['directory' => $e->getMessage()])->withInput();
        }

        return ($redirectTo ? redirect($redirectTo) : back())->with('status', $success);
    }
}
