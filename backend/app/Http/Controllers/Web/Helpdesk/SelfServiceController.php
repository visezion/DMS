<?php

namespace App\Http\Controllers\Web\Helpdesk;

use App\Http\Controllers\Controller;
use App\Services\Assets\Settings;
use App\Services\Helpdesk\TicketService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Token-protected request form (no end-user login exists in DMS). Security properties:
 * - the token lives in the URL; only its hash is stored, and rotating it kills the old link;
 * - a wrong token, a disabled form and a missing form all answer with the same 404;
 * - rate limited per IP (route throttle), hidden honeypot field, minimum fill time of about 2 seconds that answers "please send again" (no CAPTCHA, no third party);
 * - the answer is identical whether the e-mail address is in the directory or not, and never contains a ticket number,
 *   so the form cannot be used to enumerate people or tickets.
 */
class SelfServiceController extends Controller
{
    /** A person needs about this long after the form was shown; faster is a script. Kept short so a quick human is never refused. */
    private const MIN_SECONDS = 2;

    public function show(string $token): \Illuminate\Http\Response
    {
        $this->authorise($token);

        return $this->noLeak(view('helpdesk.request', ['token' => $token, 'stamp' => Crypt::encryptString((string) time()), 'done' => session('helpdesk_received') === true]));
    }

    public function submit(Request $request, TicketService $tickets, string $token): RedirectResponse
    {
        $this->authorise($token);
        $v = $request->validate([
            'name' => ['required', 'string', 'max:190'], 'email' => ['required', 'email:rfc', 'max:255'],
            'subject' => ['required', 'string', 'max:255'], 'description' => ['required', 'string', 'max:5000'],
        ], [], $this->fieldNames());

        if (trim((string) $request->input('website', '')) !== '') {
            // The hidden field is filled by a script only: quietly show the same answer and create nothing.
            Log::info('helpdesk self-service submission dropped (honeypot)', ['ip' => $request->ip()]);
        } elseif (! $this->slowEnough((string) $request->input('stamp', ''))) {
            // Never a fake thank-you for a request that is not kept: ask the person to send it again (what they typed stays).
            Log::info('helpdesk self-service submission refused (sent too fast or form expired)', ['ip' => $request->ip()]);

            return redirect()->route('helpdesk.request', ['token' => $token])->withInput($request->only(['name', 'email', 'subject', 'description']))->withErrors(['form' => 'Your request was not sent. Please send it again.']);
        } else {
            $tickets->create([
                'subject' => $v['subject'], 'description' => $v['description'], 'type' => 'request', 'priority' => 'medium',
                'requester_name' => $v['name'], 'requester_email' => $v['email'], 'category' => 'Self-service',
            ], null, 'self_service');
        }

        return redirect()->route('helpdesk.request', ['token' => $token])->with('helpdesk_received', true);
    }

    /**
     * The field names as the form labels them, in the page language, so an error does not say "ad alanı" next to an English label.
     *
     * @return array<string,string>
     */
    private function fieldNames(): array
    {
        $localizer = app(\App\Support\UiTextLocalizer::class);
        $locale = app()->getLocale();

        return array_map(
            fn (string $label): string => $localizer->translatePlain($label, $locale)['text'],
            ['name' => 'Your name', 'email' => 'Your e-mail address', 'subject' => 'Subject', 'description' => 'Problem description']
        );
    }

    private function authorise(string $token): void
    {
        $ss = Settings::get('helpdesk.self_service', ['enabled' => false, 'token_hash' => null]);
        $ok = (bool) $ss['enabled'] && is_string($ss['token_hash']) && hash_equals($ss['token_hash'], hash('sha256', $token));
        abort_unless($ok, 404);
    }

    private function slowEnough(string $stamp): bool
    {
        try {
            $t = (int) Crypt::decryptString($stamp);
        } catch (\Throwable) {
            return false;
        }

        return (time() - $t) >= self::MIN_SECONDS && (time() - $t) < 86400;
    }

    private function noLeak(View $view): \Illuminate\Http\Response
    {
        return response($view)->withHeaders(['Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'no-store', 'X-Frame-Options' => 'DENY']);
    }
}
