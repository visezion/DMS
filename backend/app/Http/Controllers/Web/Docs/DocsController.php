<?php

namespace App\Http\Controllers\Web\Docs;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class DocsController extends Controller
{
    public function docs(): View
    {
        $docs = [
            'functionsGuide' => 'FUNCTIONS_GUIDE.md',
            'operationsRunbook' => 'runbooks/operations.md',
            'architectureDoc' => 'architecture/architecture.md',
            'docsPolicy' => 'DOCS_MAINTENANCE_POLICY.md',
        ];

        $data = [];
        $translated = [];
        foreach ($docs as $key => $relative) {
            $localized = $this->localizedDocFile($relative);
            $data[$key] = $localized['text'];
            $translated[$key] = $localized['translated'];
        }

        // $docsTranslated[key] is true when a hand-written Turkish copy (<name>.tr.md) was loaded for this page.
        return view('admin.docs', $data + ['docsTranslated' => $translated]);
    }

    /** The old Getting started page is now the "Getting started" section of the docs page; the address stays for bookmarks and links. */
    public function gettingStarted(): RedirectResponse
    {
        return redirect()->to(route('admin.docs').'#quick-start');
    }

    /**
     * A Turkish page uses the hand-written Turkish copy next to the English document (operations.md -> operations.tr.md)
     * when it exists; otherwise the English file is read as before.
     *
     * @return array{text: string, translated: bool}
     */
    private function localizedDocFile(string $relative): array
    {
        if (app()->getLocale() === 'tr') {
            $turkish = preg_replace('/\.md$/', '.tr.md', $relative);
            if ($turkish !== null && is_file($this->docPath($turkish))) {
                $contents = file_get_contents($this->docPath($turkish));
                if ($contents !== false) {
                    return ['text' => $contents, 'translated' => true];
                }
            }
        }

        return ['text' => $this->readDocFile($relative), 'translated' => false];
    }

    private function docPath(string $relative): string
    {
        return dirname(base_path()).DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.$relative;
    }

    /** The docs live in the repository's docs folder, next to the backend (the Docker image copies it to the same place). */
    private function readDocFile(string $relative): string
    {
        $path = $this->docPath($relative);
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
