<?php

namespace App\Http\Controllers\Web\Docs;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class DocsController extends Controller
{
    public function docs(): View
    {
        return view('admin.docs', [
            'functionsGuide' => $this->readDocFile(base_path('docs/FUNCTIONS_GUIDE.md')),
            'operationsRunbook' => $this->readDocFile(base_path('docs/runbooks/operations.md')),
            'architectureDoc' => $this->readDocFile(base_path('docs/architecture/architecture.md')),
            'docsPolicy' => $this->readDocFile(base_path('docs/DOCS_MAINTENANCE_POLICY.md')),
        ]);
    }

    /** The old Getting started page is now the "Getting started" section of the docs page; the address stays for bookmarks and links. */
    public function gettingStarted(): RedirectResponse
    {
        return redirect()->to(route('admin.docs').'#quick-start');
    }

    private function readDocFile(string $path): string
    {
        if (! is_file($path)) {
            return 'Document file not found: '.$path;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            return 'Unable to read document file: '.$path;
        }

        return $contents;
    }
}
