<?php

namespace App\Services\Helpdesk;

use App\Models\Helpdesk\Ticket;
use App\Support\UiTextLocalizer;

/**
 * Ticket history lines are stored as English sentences with the names inside them. To show them in the user's language the
 * sentence is matched against its template ("Status changed from {0} to {1}.") and the template and the words of the template
 * (a status, a priority, a type) are translated; names, titles and notes the user typed are kept as they are. A line that no
 * template matches is returned as null and the page translates it as a whole text, as every other fixed sentence.
 */
final class EventText
{
    /**
     * Template key => [regex, parameter kinds]. A kind "t" is a word to translate, "r" is data to keep.
     * A trailing ": note" or "." is handled by the regexes through the optional last group.
     *
     * @var list<array{0:string,1:string,2:string}>
     */
    private const TEMPLATES = [
        ['Ticket created ({0}, {1} priority, via {2}).', '/^Ticket created \((.+?), (\S+) priority, via (.+)\)\.$/su', 'ttt'],
        ['Priority changed from {0} to {1}. SLA due times were recalculated.', '/^Priority changed from (\S+) to (\S+)\. SLA due times were recalculated\.$/su', 'tt'],
        ['Assigned to team {0}.', '/^Assigned to team (.+)\.$/su', 'r'],
        ['Assigned to {0} ({1}).', '/^Assigned to (.+) \(([^()]+)\)\.$/su', 'rr'],
        ['Assigned to {0}.', '/^Assigned to (.+)\.$/su', 'r'],
        ['Knowledge base article linked: {0}.', '/^Knowledge base article linked: (.+)\.$/su', 'r'],
        ['Knowledge base article unlinked: {0}.', '/^Knowledge base article unlinked: (.+)\.$/su', 'r'],
        ['Attachment added: {0}.', '/^Attachment added: (.+)\.$/su', 'r'],
        ['Change approved by {0}.', '/^Change approved by (.+?)(?:\.|(?=: ))/su', 'r'],
        ['Change rejected by {0}.', '/^Change rejected by (.+?)(?:\.|(?=: ))/su', 'r'],
        ['AI draft reviewed and published by {0}.', '/^AI draft reviewed and published by (.+)\.$/su', 'r'],
        ['Status changed from {0} to {1}.', '/^Status changed from (.+?) to (.+?)(?:\.|(?=: ))/su', 'tt'],
    ];

    /** The English history line with the source named as the ticket header names it ("source: Opened by staff", not "via admin"). */
    public static function readable(string $summary): string
    {
        if ((string) app()->getLocale() !== 'en' && (string) app()->getLocale() !== '') {
            return $summary;
        }

        return preg_replace_callback('/, via (admin|self_service|event)\)\./', fn (array $m) => ', source: '.Ticket::sourceLabel($m[1]).').', $summary) ?? $summary;
    }

    /** The line in the current language, or null when the page should translate the stored text as it is. */
    public static function localize(string $summary, ?string $locale = null): ?string
    {
        $locale ??= (string) app()->getLocale();
        if ($locale === 'en' || $locale === '') {
            return null;
        }
        $loc = new UiTextLocalizer;

        foreach (self::TEMPLATES as [$key, $regex, $kinds]) {
            if (! preg_match($regex, $summary, $m)) {
                continue;
            }
            $template = $loc->translatePlain($key, $locale);
            if ($template['untranslated'] !== '' || $template['text'] === $key) {
                return null;
            }
            $rest = substr($summary, strlen($m[0]));
            if ($rest !== '' && ! str_starts_with($rest, ': ')) {
                return null; // the name held a full stop: the page translates the stored text as it is
            }
            $text = $template['text'];
            $map = [];
            foreach (str_split($kinds) as $i => $kind) {
                $value = (string) ($m[$i + 1] ?? '');
                if ($kind === 't') {
                    // A status or a source is a key of the ticket, not free text: it gets the word the pages use.
                    if (str_starts_with($key, 'Status changed')) {
                        $status = array_search($value, Ticket::STATUSES, true);
                        if ($status !== false) {
                            $label = $loc->translatePlain(Ticket::statusLabel((string) $status), $locale);
                            $map['{'.$i.'}'] = $label['untranslated'] === '' ? $label['text'] : Ticket::statusLabel((string) $status);

                            continue;
                        }
                    }
                    if (str_starts_with($key, 'Ticket created') && $i === 2 && isset(Ticket::SOURCES[$value])) {
                        $value = Ticket::SOURCES[$value];
                    }
                    $word = $loc->translatePlain($value, $locale);
                    $value = $word['untranslated'] === '' ? $word['text'] : $value;
                }
                $map['{'.$i.'}'] = $value;
            }
            $text = strtr($text, $map);
            // The note a person typed after a status change or a decision stays as written.
            if ($rest !== '') {
                $text = rtrim($text, '.').$rest;
            }

            return $text;
        }

        return null;
    }
}
