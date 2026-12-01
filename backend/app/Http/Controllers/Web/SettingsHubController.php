<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Support\Navigation\NavContext;
use App\Support\Navigation\SettingsCatalog;
use Illuminate\Contracts\View\View;

/**
 * The one page that lists every settings screen of every module (App\Support\Navigation\SettingsCatalog). Read only: it
 * links to the existing pages and shows only the ones the signed-in user may open.
 */
class SettingsHubController extends Controller
{
    public function index(): View
    {
        return view('admin.settings-hub', [
            'categories' => SettingsCatalog::visible(NavContext::forRequest()),
        ]);
    }
}
