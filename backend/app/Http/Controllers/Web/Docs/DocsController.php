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
            'functionsGuide' => $this->readDocFile('FUNCTIONS_GUIDE.md'),
            'operationsRunbook' => $this->readDocFile('runbooks/operations.md'),
            'architectureDoc' => $this->readDocFile('architecture/architecture.md'),
            'docsPolicy' => $this->readDocFile('DOCS_MAINTENANCE_POLICY.md'),
        ]);
    }

    /** The old Getting started page is now the "Getting started" section of the docs page; the address stays for bookmarks and links. */
    public function gettingStarted(): RedirectResponse
    {
        return redirect()->to(route('admin.docs').'#quick-start');
    }

    /** The docs live in the repository's docs folder, next to the backend (the Docker image copies it to the same place). */
    private function readDocFile(string $relative): string
    {
        $path = dirname(base_path()).DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.$relative;
        if (! is_file($path)) {
            return 'Document file not found: docs/'.$relative;
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            return 'Unable to read document file: '.$path;
        }

        return $contents;
    }
}
