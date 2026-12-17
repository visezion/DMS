<?php

namespace App\Http\Controllers\Web\Docs;

use App\Http\Controllers\Controller;
use App\Support\Docs\TutorialVideos;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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
        return view('admin.docs', $data + ['docsTranslated' => $translated, 'tutorials' => TutorialVideos::bySection()]);
    }

    /**
     * Streams one tutorial video. Only catalog ids are accepted, so a name can never point outside the tutorials folder.
     * The file response answers Range requests (206), which browsers use to seek and to start playing before the end.
     */
    public function video(string $video): BinaryFileResponse
    {
        $path = TutorialVideos::path($video);
        abort_if($path === null, 404);

        return response()->file($path, [
            'Content-Type' => 'video/mp4',
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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
