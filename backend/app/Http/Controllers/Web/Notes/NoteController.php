<?php

namespace App\Http\Controllers\Web\Notes;

use App\Http\Controllers\Controller;
use App\Models\AdminNote;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class NoteController extends Controller
{
    public function notes(Request $request): View
    {
        $search = trim((string) $request->query('q', ''));
        $notesQuery = AdminNote::query()->with('author:id,name')->orderByDesc('is_pinned')->latest('updated_at');
        if ($search !== '') {
            $notesQuery->where(function ($q) use ($search) {
                $like = '%'.$search.'%';
                $q->where('title', 'like', $like)->orWhere('body', 'like', $like);
            });
        }

        return view('admin.notes', [
            'notes' => $notesQuery->paginate(20)->withQueryString(),
            'searchQuery' => $search,
            // The whole notebook, whatever the search (the modern notebook shows it as its size).
            'notesTotal' => AdminNote::query()->count(),
        ]);
    }

    /** @return array<string,string> field names in validation messages: "The note title field is required." */
    private function noteLabels(): array
    {
        return ['title' => trans('validation.labels.field_note_title'), 'body' => trans('validation.labels.field_note_body')];
    }

    public function createNote(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $tenantId = app(TenantContext::class)->tenantId();

        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:20000'],
            'is_pinned' => ['nullable', 'boolean'],
        ], [], $this->noteLabels());

        $note = AdminNote::query()->create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantId,
            'user_id' => $request->user()?->id,
            'title' => trim((string) $data['title']),
            'body' => trim((string) $data['body']),
            'is_pinned' => (bool) ($data['is_pinned'] ?? false),
        ]);

        $auditLogger->log('admin_note.create.web', 'admin_note', $note->id, null, $note->toArray(), $request->user()?->id);

        return back()->with('status', 'Note created.');
    }

    public function updateNote(Request $request, string $noteId, AuditLogger $auditLogger): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:180'],
            'body' => ['required', 'string', 'max:20000'],
            'is_pinned' => ['nullable', 'boolean'],
        ], [], $this->noteLabels());

        $note = AdminNote::query()->findOrFail($noteId);
        $before = $note->toArray();
        $note->update([
            'title' => trim((string) $data['title']),
            'body' => trim((string) $data['body']),
            'is_pinned' => (bool) ($data['is_pinned'] ?? false),
        ]);

        $auditLogger->log('admin_note.update.web', 'admin_note', $note->id, $before, $note->fresh()?->toArray(), $request->user()?->id);

        return back()->with('status', 'Note updated.');
    }

    public function deleteNote(Request $request, string $noteId, AuditLogger $auditLogger): RedirectResponse
    {
        $note = AdminNote::query()->findOrFail($noteId);
        $before = $note->toArray();
        $note->delete();

        $auditLogger->log('admin_note.delete.web', 'admin_note', $noteId, $before, null, $request->user()?->id);

        // The list, not "back": back could be the deleted note's own address, whose redirect used up the message.
        return redirect()->route('admin.notes')->with('status', 'Note deleted.');
    }
}
