<?php

namespace App\Http\Controllers\Web\Helpdesk;

use App\Http\Controllers\Controller;
use App\Models\Helpdesk\KbArticle;
use App\Services\Helpdesk\KbRenderer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Knowledge base: everyone with helpdesk.view reads published articles; kb.manage writes, publishes and deletes. */
class KnowledgeBaseController extends Controller
{
    public function index(Request $request): View
    {
        $manage = (bool) $request->user()->hasPermission('kb.manage');
        $q = trim((string) $request->query('q', ''));
        $articles = KbArticle::query()
            ->when(! $manage, fn ($b) => $b->where('status', 'published'))
            ->when($q !== '', function ($b) use ($q) {
                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $q).'%';
                $b->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('body_markdown', 'like', $like)->orWhere('category', 'like', $like));
            })
            ->orderBy('title')->paginate(30)->withQueryString();

        return view('admin.helpdesk.kb-index', ['articles' => $articles, 'q' => $q, 'manage' => $manage]);
    }

    public function show(Request $request, KbRenderer $renderer, string $slug): View
    {
        $article = KbArticle::query()->where('slug', $slug)->firstOrFail();
        $manage = (bool) $request->user()->hasPermission('kb.manage');
        abort_if($article->status !== 'published' && ! $manage, 404);

        return view('admin.helpdesk.kb-show', ['article' => $article, 'html' => $renderer->render($article->body_markdown), 'manage' => $manage]);
    }

    public function create(): View
    {
        return view('admin.helpdesk.kb-form', ['article' => null]);
    }

    public function edit(string $articleId): View
    {
        return view('admin.helpdesk.kb-form', ['article' => KbArticle::query()->findOrFail($articleId)]);
    }

    public function store(Request $request, KbRenderer $renderer): RedirectResponse
    {
        $v = $this->validated($request);
        $article = KbArticle::query()->create($v + ['slug' => $renderer->slug($v['title']), 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);

        return redirect()->route('admin.helpdesk.kb.show', ['slug' => $article->slug])->with('status', 'Article saved.');
    }

    public function update(Request $request, KbRenderer $renderer, string $articleId): RedirectResponse
    {
        $article = KbArticle::query()->findOrFail($articleId);
        $v = $this->validated($request);
        $article->update($v + ['updated_by' => $request->user()->id]);

        return redirect()->route('admin.helpdesk.kb.show', ['slug' => $article->slug])->with('status', 'Article saved.');
    }

    public function destroy(string $articleId): RedirectResponse
    {
        $article = KbArticle::query()->findOrFail($articleId);
        $article->tickets()->detach();
        $article->delete();

        return redirect()->route('admin.helpdesk.kb')->with('status', 'Article deleted.');
    }

    /** @return array<string,mixed> */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:190'], 'category' => ['nullable', 'string', 'max:120'],
            'body_markdown' => ['required', 'string', 'max:100000'], 'status' => ['required', 'in:draft,published'],
        ]);
    }
}
