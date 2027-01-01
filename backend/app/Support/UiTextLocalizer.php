<?php

namespace App\Support;

/**
 * Translates the rendered admin HTML into the user's language with the phrase dictionaries in lang/{locale}/runtime.php and
 * lang/{locale}/runtime/*.php (English phrase => translation). Per text node it tries, in order:
 *  1. the whole text (whitespace collapsed, entities decoded);
 *  2. the whole text with every number replaced by "#" (translations put the numbers back with #1, #2, ... or # in order);
 *  3. the longest dictionary phrases at word boundaries, left to right, so a phrase never matches inside a longer word.
 * Code, preformatted text, form fields and scripts are never translated. Placeholder, title, aria-label, alt and the message of an
 * inline confirm('...') are translated like text.
 */
class UiTextLocalizer
{
    /** Elements whose content is never translated (commands, tokens, user input, scripts). */
    private const PROTECTED_ELEMENTS = 'script|style|pre|code|textarea|kbd|samp';

    /**
     * Also never translated: any element with translate="no" (the HTML attribute for names and other data), such as an OU or GPO
     * name. Its content must not contain an element of the same name.
     */
    private const NO_TRANSLATE = '/<([a-z][a-z0-9-]*)\b[^>]*\stranslate=(["\'])no\2[^>]*>.*?<\/\1>/is';

    /**
     * Data that is never translated, wherever it stands in a text: e-mail addresses, URLs, Windows and Unix paths and host or file
     * names (user@example.test, https://dms.local/x, C:\Temp\a.msi, /admin/docs, dc01.lab.local). Matched at a given offset (\G).
     */
    private const DATA_TOKEN = '#\G(?:[\w.+-]+@[\w-]+(?:\.[\w-]+)+|(?:https?|ftp|ldaps?|smb)://\S+|[A-Za-z]:\\\\\S+|\\\\\\\\[\w.$-]+(?:\\\\\S*)?|/(?:[\w.~-]+/)+[\w.~-]*|[A-Za-z0-9][A-Za-z0-9-]*(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}(?![\w-]))#';

    /** @var array<string, array{exact:array<string,string>,numbered:array<string,string>,index:array<string,list<string>>,stamp:string}> */
    private static array $compiled = [];

    /** @var array<string,string>|null a dictionary that replaces the files (tests) */
    private static ?array $fake = null;

    private const EN_MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    /**
     * Short month names per locale, in the order of EN_MONTHS. Date labels ("Dec 29", "Dec 29 14:00: 3 successful, 0 failed")
     * are collected from the pages on the day they were written, so the dictionary only holds the months seen then; compile()
     * derives the other eleven from each of them (field report: on 1 January every chart label was English in Turkish).
     */
    private const LOCALE_MONTHS = [
        'tr' => ['Oca', 'Şub', 'Mar', 'Nis', 'May', 'Haz', 'Tem', 'Ağu', 'Eyl', 'Eki', 'Kas', 'Ara'],
    ];

    /** Tests: use this dictionary instead of lang/{locale}/runtime*.php (null restores the files). */
    public static function fake(?array $map): void
    {
        self::$fake = $map;
        self::$compiled = [];
    }

    public function translateHtml(string $html, string $locale): string
    {
        $dict = $this->dictionary($locale);
        if ($dict === null) {
            return $html;
        }

        // Inline scripts: a string literal that is exactly a known phrase of several words (a status or error message shown by the
        // script) is translated; nothing else in a script is touched.
        $html = preg_replace_callback('/(<script\b(?![^>]*\bsrc=)[^>]*>)(.*?)(<\/script>)/is', function (array $m) use ($dict): string {
            $js = preg_replace_callback('/([\'"])((?:\\\\.|(?!\1)[^\\\\\r\n])*)\1/', function (array $l) use ($dict): string {
                $plain = stripcslashes($l[2]);
                if (! str_contains($plain, ' ') || ! preg_match('/[A-Za-z]{2}/', $plain)) {
                    return $l[0];
                }
                $translated = $this->translateWhole($plain, $dict);

                return $translated === null ? $l[0] : $l[1].addcslashes($translated, $l[1]."\\\n\r").$l[1];
            }, $m[2]) ?? $m[2];

            return $m[1].$js.$m[3];
        }, $html) ?? $html;

        $protected = [];
        $keep = function (array $m) use (&$protected): string {
            // A tag-like token: the text on each side of a code element is translated as its own text, like around any other tag.
            $token = '<dms-keep-'.count($protected).'>';
            $protected[$token] = $m[0];

            return $token;
        };
        $html = preg_replace_callback('/<('.self::PROTECTED_ELEMENTS.')\b([^>]*>)(.*?<\/\1>)/is', function (array $m) use ($keep, $dict): string {
            // A textarea keeps its content, but its placeholder, title and aria-label are translated like any other tag's.
            if (strtolower($m[1]) === 'textarea' && ! preg_match('/translate=["\']?no/i', $m[2])) {
                $m[0] = $this->translateTag('<'.$m[1].$m[2], $dict).$m[3];
            }

            return $keep($m);
        }, $html) ?? $html;
        $html = preg_replace_callback(self::NO_TRANSLATE, $keep, $html) ?? $html;

        $segments = preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (! is_array($segments)) {
            return self::restore($html, $protected);
        }
        foreach ($segments as $i => $segment) {
            if ($segment === '') {
                continue;
            }
            $segments[$i] = str_starts_with($segment, '<') ? $this->translateTag($segment, $dict) : $this->translateHtmlText($segment, $dict);
        }

        return self::restore(implode('', $segments), $protected);
    }

    /**
     * Puts the protected elements back. A protected element can itself hold a token (code inside a translate="no" block, such as
     * rendered Markdown), so the tokens are restored until none is left; a single strtr() left "<dms-keep-139>" in the page.
     *
     * @param  array<string,string>  $protected
     */
    private static function restore(string $html, array $protected): string
    {
        for ($pass = 0; $pass < 10 && $protected !== [] && str_contains($html, '<dms-keep-'); $pass++) {
            $html = strtr($html, $protected);
        }

        return $html;
    }

    /**
     * The translation of one plain-text phrase (used by the coverage command and tests). Returns the text and the parts no phrase covered.
     *
     * @return array{text:string,untranslated:string}
     */
    public function translatePlain(string $text, string $locale): array
    {
        $dict = $this->dictionary($locale);
        if ($dict === null) {
            return ['text' => $text, 'untranslated' => $text];
        }

        return $this->translateCore($text, $dict);
    }

    /**
     * Phrases of a rendered English page that would stay (partly) English in this locale: every text node and translated attribute
     * whose uncovered part still holds a word. Product names, acronyms and the given extra words do not count.
     *
     * @param  list<string>  $ignoreWords
     * @return list<string>
     */
    public function untranslated(string $html, string $locale, array $ignoreWords = []): array
    {
        $dict = $this->dictionary($locale) ?? ['exact' => [], 'numbered' => [], 'index' => [], 'stamp' => ''];
        // Code splits the text exactly as in translateHtml(): each side is its own text.
        // A textarea keeps its opening tag (placeholder, title, aria-label are translated); its content stays untouched.
        $html = (string) preg_replace_callback('/<('.self::PROTECTED_ELEMENTS.')\b([^>]*>).*?<\/\1>/is', fn (array $m): string => strtolower($m[1]) === 'textarea' && ! preg_match('/translate=["\']?no/i', $m[2]) ? '<'.$m[1].$m[2].'<dms-keep>' : '<dms-keep>', $html);
        $html = (string) preg_replace(self::NO_TRANSLATE, '<dms-keep>', $html);
        $texts = [];
        foreach (preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $segment) {
            if (str_starts_with($segment, '<')) {
                if (preg_match_all('/\b(?:placeholder|title|aria-label|alt)=(?:"([^"]*)"|\'([^\']*)\')/i', $segment, $m, PREG_SET_ORDER)) {
                    foreach ($m as $a) {
                        $texts[] = $a[1] !== '' ? $a[1] : ($a[2] ?? '');
                    }
                }
                if (preg_match_all("/confirm\\('((?:[^'\\\\]|\\\\.)*)'\\)/", $segment, $c)) {
                    array_push($texts, ...array_map('stripslashes', $c[1]));
                }
            } else {
                $texts[] = $segment;
            }
        }
        $ignore = array_flip(array_map('strtolower', $ignoreWords));
        $missing = [];
        foreach ($texts as $text) {
            $plain = trim(html_entity_decode((string) preg_replace('/\s+/u', ' ', $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($plain === '' || ! preg_match('/[A-Za-z]{2}/', $plain)) {
                continue;
            }
            if (self::holdsWord($this->translateCore($plain, $dict)['untranslated'], $ignore)) {
                $missing[$plain] = true;
            }
        }

        return array_keys($missing);
    }

    /** Phrases translated only when they are the whole text of a node (see compile()). */
    private const WHOLE_ONLY = [
        'a' => 1, 'an' => 1, 'the' => 1, 'of' => 1, 'to' => 1, 'in' => 1, 'on' => 1, 'at' => 1, 'by' => 1, 'for' => 1, 'and' => 1, 'or' => 1,
        'with' => 1, 'from' => 1, 'as' => 1, 'is' => 1, 'are' => 1, 'be' => 1, 'it' => 1, 'its' => 1, 'this' => 1, 'that' => 1, 'if' => 1,
        'then' => 1, 'than' => 1, 'not' => 1, 'no' => 1, 'yes' => 1, 'all' => 1, 'any' => 1, 'each' => 1, 'per' => 1, 'via' => 1, 'into' => 1,
        'click' => 1, 'press' => 1, 'open' => 1, 'see' => 1, 'use' => 1, 'run' => 1, 'go to' => 1, 'start in' => 1, 'move to' => 1,
        'put pcs in' => 1, 'type' => 1, 'choose' => 1, 'select' => 1, 'set' => 1, 'add' => 1, 'new' => 1, 'more' => 1, 'less' => 1,
    ];

    /** Product and technical names that are written the same in every language. */
    public const UNTRANSLATED_WORDS = [
        'Windows', 'WinPE', 'BitLocker', 'Samba', 'Microsoft', 'VMware', 'Hyper-V', 'Intel', 'Linux', 'Ubuntu', 'Docker', 'PowerShell',
        'sysprep', 'wimlib', 'wimlib-imagex', 'nginx', 'Laravel', 'Pester', 'Lucide', 'Chrome', 'Edge', 'Firefox', 'Brave', 'Wi-Fi',
        'NVMe', 'amd64', 'arm64', 'x64', 'x86', 'dmsfreeze', 'djoin', 'bcdboot', 'diskpart', 'robocopy', 'gpupdate', 'gpresult',
        'OpenLDAP', 'LDAPS', 'Kerberos', 'SetupComplete', 'install.wim', 'boot.wim', 'boot.sdi', 'iPXE', 'GitHub', 'OpenAI', 'Ollama',
        'Faronics', 'DMSAgent', 'DmsFreeze', 'Gmail', 'Outlook', 'Slack', 'OneDrive',
    ];

    /** @return list<string> every phrase the dictionaries of this locale define */
    public function phrases(string $locale): array
    {
        $dict = $this->dictionary($locale);

        return $dict === null ? [] : array_keys($dict['exact'] + $dict['numbered']);
    }

    private function translateTag(string $tag, array $dict): string
    {
        if (str_starts_with($tag, '</') || str_starts_with($tag, '<!')) {
            return $tag;
        }

        $tag = preg_replace_callback('/\b(placeholder|title|aria-label|alt)=("([^"]*)"|\'([^\']*)\')/i', function (array $m) use ($dict): string {
            $quote = $m[2][0];
            $value = $m[3] !== '' ? $m[3] : ($m[4] ?? '');
            $translated = $this->translateHtmlText($value, $dict);

            return $m[1].'='.$quote.($quote === '"' ? str_replace('"', '&quot;', $translated) : str_replace("'", '&#039;', $translated)).$quote;
        }, $tag) ?? $tag;

        // onsubmit="return confirm('...')": the message is a JavaScript string inside an attribute.
        return preg_replace_callback("/confirm\\('((?:[^'\\\\]|\\\\.)*)'\\)/", function (array $m) use ($dict): string {
            $plain = html_entity_decode(stripslashes($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $translated = $this->translateCore($plain, $dict)['text'];
            if ($translated === $plain) {
                return $m[0];
            }

            // The confirm dialog of the admin layout reads this text straight from the attribute (no JavaScript unescaping), so a
            // backslash before an apostrophe showed up as "PC\'lere". The typographic apostrophe needs no escaping anywhere.
            $translated = str_replace(["'", '\\'], ["\u{2019}", '/'], $translated);

            return "confirm('".htmlspecialchars($translated, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false)."')";
        }, $tag) ?? $tag;
    }

    /** A text node as it appears in HTML (entities, line breaks): unchanged when nothing matches. */
    private function translateHtmlText(string $segment, array $dict): string
    {
        if (trim($segment) === '' || ! preg_match('/\p{L}/u', $segment)) {
            return $segment;
        }
        preg_match('/^(\s*)(.*?)(\s*)$/su', $segment, $parts);
        $plain = html_entity_decode((string) preg_replace('/\s+/u', ' ', $parts[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $translated = $this->translateCore($plain, $dict)['text'];
        if ($translated === $plain) {
            return $segment;
        }

        return $parts[1].htmlspecialchars($translated, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false).$parts[3];
    }

    /** @return array{text:string,untranslated:string} */
    private function translateCore(string $text, array $dict): array
    {
        if (isset($dict['exact'][$text])) {
            return ['text' => $dict['exact'][$text], 'untranslated' => ''];
        }

        $numbers = [];
        $template = preg_replace_callback('/\d+(?:[.,:]\d+)*/', function (array $m) use (&$numbers): string {
            $numbers[] = $m[0];

            return '#';
        }, $text);
        if (isset($dict['numbered'][$template])) {
            // Also a literal "#" in the text (for example the column header "#"), with no numbers to put back.
            return ['text' => self::fillNumbers($dict['numbered'][$template], $numbers), 'untranslated' => ''];
        }

        // The help panel title "About <page title>": the page title is often an admin-entered name (a policy, a group), so the
        // word and the title are translated apart and the title keeps whatever it is when no phrase covers it (the title is
        // reported where it is the page heading).
        if (str_starts_with($text, 'About ') && isset($dict['exact']['About'])) {
            $rest = $this->translateCore(substr($text, 6), $dict);

            return ['text' => $dict['exact']['About'].' '.$rest['text'], 'untranslated' => ''];
        }

        // A message that quotes a name ("The user name "jdoe" is already in use."): the quoted text is data, so the dictionary holds
        // the sentence with "#" for it and the translation puts the name back unchanged (numbers and names in order).
        if (str_contains($text, '"')) {
            $values = [];
            $quoted = preg_replace_callback('/"([^"\r\n]{1,200})"|\d+(?:[.,:]\d+)*/u', function (array $m) use (&$values): string {
                $values[] = ($m[0][0] ?? '') === '"' ? $m[1] : $m[0];

                return ($m[0][0] ?? '') === '"' ? '"#"' : '#';
            }, $text);
            if (is_string($quoted) && $quoted !== $template && isset($dict['numbered'][$quoted])) {
                return ['text' => self::fillNumbers($dict['numbered'][$quoted], $values), 'untranslated' => ''];
            }
        }

        // A package label "<name> latest": the version word is translated and the name is data that stays as typed, so every package
        // reads the same ("7-Zip en son", "Notepad++ en son").
        if (isset($dict['exact']['latest']) && preg_match('/^(\S.*\S) latest$/u', $text, $lm)) {
            $name = $this->translateCore($lm[1], $dict);
            if ($name['text'] === $lm[1]) {
                return ['text' => $lm[1].' '.$dict['exact']['latest'], 'untranslated' => ''];
            }
        }

        // Several sentences in one text (a form error that lists every invalid field): each sentence is translated whole, and the
        // result is used only when every sentence is covered, so one known sentence never half-translates another.
        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        if ($sentences !== false && count($sentences) > 1 && ! str_contains($text, "
")) {
            $joined = [];
            foreach ($sentences as $sentence) {
                $one = $this->translateCore($sentence, $dict);
                if ($one['untranslated'] !== '' || $one['text'] === $sentence) {
                    $joined = [];
                    break;
                }
                $joined[] = $one['text'];
            }
            if ($joined !== []) {
                return ['text' => implode(' ', $joined), 'untranslated' => ''];
            }
        }

        $result = $this->translateFragments($text, $dict);
        // "<interface phrase> - <Name>" (a policy named after what it does and the group it targets): the part after the last " - "
        // is data when it is made of capitalised words that no phrase covers as a whole ("QA Group"), so only the front is translated.
        if (preg_match('/^(.*?)(\s[-–—]\s)(\p{Lu}[\p{L}\d+]*(?:\s+\p{Lu}[\p{L}\d+]*)*)$/u', $text, $tail) && $tail[1] !== '' && ! isset($dict['exact'][$tail[3]])) {
            // The tail stays exactly as typed; only the part in front of it is translated (whole or not at all).
            $head = $this->translateCore($tail[1], $dict);

            return ['text' => $head['text'].$tail[2].$tail[3], 'untranslated' => $head['untranslated']];
        }
        // An all-capitalised name that holds a product name the dictionary keeps as it is ("Notepad++ Team", a package publisher):
        // the other words are part of the name, not interface words.
        if ($result['identity'] && $result['text'] !== $text && ! preg_match('/\b\p{Ll}\p{L}+\b/u', $text)) {
            return ['text' => $text, 'untranslated' => ''];
        }
        // Admin-entered names look like "QA Group" or "Lab Devices": capitalised words, no sentence in them. When such a text is only
        // partly covered (a known word next to an acronym or a name that is no word of ours), it is data, not an interface phrase:
        // replacing the known word changed the admin's own name ("QA Group" -> "QA Grup"). Sentences always hold a lowercase word.
        // Texts the dictionary covers completely are left to the rules below; names that match a whole phrase need translate="no".
        // The same when what no phrase covers is only names and acronyms ("QA support ticket A" is a ticket subject, not an interface
        // sentence: replacing "support ticket" changed the user's own words).
        // A sentence that ends with a full stop ("REF-PC will seal its agent ...") is interface text around a name and is still translated.
        if (self::holdsDataWord($result['untranslated']) && preg_match('/\b\p{Lu}/u', $result['untranslated'])
            && (! preg_match('/\b\p{Ll}\p{L}+\b/u', $text) || (! preg_match('/\b\p{Ll}\p{L}+\b/u', $result['untranslated']) && ! preg_match('/[.!?:]\s*$/u', $text)))) {
            return $this->translateSegments($text, $dict) ?? ['text' => $text, 'untranslated' => $text];
        }
        // Translated whole or not at all: replacing only the known phrases of a sentence gave half-Turkish texts ("Taşı to Open",
        // "Cihaz and asset") and translated words inside names ("Sandbox Admin" -> "Sandbox Yönetim"). The coverage check still
        // reports the uncovered part.
        if (self::holdsWord($result['untranslated'], [])) {
            return $this->translateSegments($text, $dict) ?? ['text' => $text, 'untranslated' => $result['untranslated']];
        }

        return $result;
    }

    /**
     * A text made of parts joined by " · ", " | ", " - ", " — " or ": " (a page title and the organisation name, a label and a value):
     * each part is translated whole or left as it is. Null when the text has no such separator.
     *
     * @return array{text:string,untranslated:string}|null
     */
    private function translateSegments(string $text, array $dict): ?array
    {
        $parts = preg_split('/(\s+[·|—–-]\s+|:\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false || count($parts) < 3) {
            return null;
        }
        $out = '';
        $left = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $out .= $part;

                continue;
            }
            // A label before ": " is often in the dictionary with its colon ("Last error:").
            $separator = $parts[$i + 1] ?? '';
            if (str_starts_with($separator, ':') && isset($dict['exact'][$part.':'])) {
                $out .= rtrim($dict['exact'][$part.':'], ':');

                continue;
            }
            $segment = $part === '' ? ['text' => '', 'untranslated' => ''] : $this->translateCore($part, $dict);
            $out .= $segment['text'];
            $left .= ' '.$segment['untranslated'];
        }

        return ['text' => $out, 'untranslated' => trim($left)];
    }

    /**
     * Whether uncovered text still holds a word that needs a translation: not an e-mail address or ID, not a word with Turkish
     * letters, not an acronym or single letter, not a product name.
     *
     * @param  array<string,int>  $ignore  extra lower-case words to leave alone
     */
    private static function holdsWord(string $left, array $ignore): bool
    {
        // E-mail addresses, IDs and host names are data, not words.
        $left = (string) preg_replace('/\S+@\S+|[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', ' ', $left);
        preg_match_all('/\p{L}[\p{L}\'-]*\p{L}|\p{L}/u', $left, $w);
        static $products = null;
        $products ??= array_flip(array_map('strtolower', self::UNTRANSLATED_WORDS));
        foreach ($w[0] as $word) {
            if (preg_match('/[^\x00-\x7F]/', $word)) {
                continue; // a word with Turkish letters is Turkish already
            }
            // Acronyms (DMS, PC, WIM) and single letters stay as they are in every language.
            if (strlen($word) > 1 && strtoupper($word) !== $word && ! isset($products[strtolower($word)]) && ! isset($ignore[strtolower($word)])) {
                return true;
            }
        }

        return false;
    }

    /** Acronyms the interface itself uses next to words ("DMS Devices", "PC Groups"): not a sign of an admin-entered name. */
    private const UI_ACRONYMS = [
        'DMS', 'PC', 'PCS', 'GPO', 'GPOS', 'OU', 'OUS', 'IP', 'MAC', 'DNS', 'DHCP', 'VLAN', 'SNMP', 'USB', 'UWF', 'LAPS', 'MFA', 'SSH',
        'API', 'URL', 'CSV', 'PDF', 'WIM', 'ISO', 'VHDX', 'SMB', 'LDAP', 'TLS', 'SSL', 'NTP', 'UEFI', 'BIOS', 'CPU', 'RAM', 'GB', 'MB',
        'ID', 'SLA', 'QR', 'AD', 'SID', 'UTC', 'JSON', 'RDP', 'VNC', 'SSD', 'NIC', 'OS', 'UI', 'PXE', 'MSI', 'EXE', 'CIDR', 'WSUS', 'DC',
        'DCS', 'CUPS', 'PAPERCUT', 'SIEM', 'KMS', 'MDM', 'RMM', 'IT', 'CA', 'PKI', 'VPN', 'HTTP', 'HTTPS', 'TCP', 'UDP', 'ICMP', 'LAN',
        'SMTP', 'IMAP', 'POP', 'SMS', 'HTML', 'XML', 'YAML', 'FTP', 'SFTP', 'SAML', 'OIDC', 'SSO', 'TOTP', 'RADIUS', 'NAS', 'WOL', 'ACL',
        'CSR', 'PEM', 'AES', 'RSA', 'SHA', 'MSIX', 'APPX', 'ADMX', 'ADML', 'UNC', 'RPC', 'WMI', 'SQL', 'CLI', 'SDK', 'SID', 'FQDN',
    ];

    /**
     * Whether the part no phrase covered holds a word that is neither a product name nor an acronym the interface uses: a name such
     * as "QA" or "Notepad++" typed by the admin.
     */
    private static function holdsDataWord(string $left): bool
    {
        static $known = null;
        $known ??= array_flip(array_merge(self::UI_ACRONYMS, array_map('strtoupper', self::UNTRANSLATED_WORDS)));
        preg_match_all('/\p{L}[\p{L}\d]*/u', $left, $w);
        foreach ($w[0] as $word) {
            if (! isset($known[strtoupper($word)])) {
                return true;
            }
        }

        return false;
    }

    /** The translation of the whole text (exact or with numbers), never of fragments; null when there is none. */
    private function translateWhole(string $text, array $dict): ?string
    {
        if (isset($dict['exact'][$text])) {
            return $dict['exact'][$text];
        }
        $numbers = [];
        $template = preg_replace_callback('/\d+(?:[.,:]\d+)*/', function (array $m) use (&$numbers): string {
            $numbers[] = $m[0];

            return '#';
        }, $text);

        return $numbers !== [] && isset($dict['numbered'][$template]) ? self::fillNumbers($dict['numbered'][$template], $numbers) : null;
    }

    /** @param  list<string>  $numbers */
    private static function fillNumbers(string $translation, array $numbers): string
    {
        $translation = preg_replace_callback('/#(\d+)/', fn (array $m) => $numbers[(int) $m[1] - 1] ?? $m[0], $translation) ?? $translation;
        $next = 0;

        return preg_replace_callback('/#(?!\d)/', function () use ($numbers, &$next): string {
            return $numbers[$next++] ?? '#';
        }, $translation) ?? $translation;
    }

    /** @return array{text:string,untranslated:string} longest phrases at word boundaries, left to right */
    private function translateFragments(string $text, array $dict): array
    {
        $out = '';
        $left = '';
        $identity = false;
        static $knownWords = null;
        $knownWords ??= array_flip(array_merge(self::UI_ACRONYMS, array_map('strtoupper', self::UNTRANSLATED_WORDS)));
        $length = strlen($text);
        $hasData = preg_match('~[@./\\\\]~', $text) === 1;
        $i = 0;
        while ($i < $length) {
            $atWordStart = $i === 0 || ! self::isWordByte($text, $i - 1);
            if ($atWordStart && $hasData && preg_match(self::DATA_TOKEN, $text, $dm, 0, $i) === 1 && ! isset($dict['exact'][$dm[0]])) {
                // An address, URL, path or host name is data: copied as it is, never translated inside.
                $out .= $dm[0];
                $i += strlen($dm[0]);

                continue;
            }
            if ($atWordStart) {
                $key = self::firstToken($text, $i);
                foreach ($dict['index'][$key] ?? [] as $phrase) {
                    $n = strlen($phrase);
                    if (substr_compare($text, $phrase, $i, $n) === 0 && ($i + $n >= $length || ! self::isWordByte($text, $i + $n) || ! self::isWordByte($phrase, $n - 1))) {
                        $out .= $dict['exact'][$phrase];
                        $identity = $identity || ($dict['exact'][$phrase] === $phrase && ! isset($knownWords[strtoupper($phrase)]));
                        $i += $n;
                        continue 2;
                    }
                }
            }
            // No phrase here: copy up to the next word start.
            $start = $i;
            $i++;
            while ($i < $length && (self::isWordByte($text, $i) && self::isWordByte($text, $i - 1))) {
                $i++;
            }
            $chunk = substr($text, $start, $i - $start);
            $out .= $chunk;
            $left .= $chunk;
        }

        return ['text' => $out, 'untranslated' => $left, 'identity' => $identity];
    }

    /** The first word of the text at this position (the index key), or its first character when it does not start with a letter. */
    private static function firstToken(string $text, int $at): string
    {
        if (! self::isWordByte($text, $at)) {
            return mb_substr(substr($text, $at, 4), 0, 1, 'UTF-8');
        }
        $end = $at;
        $length = strlen($text);
        while ($end < $length && self::isWordByte($text, $end)) {
            $end++;
        }

        return substr($text, $at, $end - $at);
    }

    /** Letters, digits, underscore and every byte of a multibyte (UTF-8) character count as word characters. */
    private static function isWordByte(string $text, int $at): bool
    {
        $c = ord($text[$at]);

        return $c >= 0x80 || ($c >= 0x30 && $c <= 0x39) || ($c >= 0x41 && $c <= 0x5A) || ($c >= 0x61 && $c <= 0x7A) || $c === 0x5F;
    }

    /** @return array{exact:array<string,string>,numbered:array<string,string>,index:array<string,list<string>>,stamp:string}|null */
    private function dictionary(string $locale): ?array
    {
        $locale = LocaleManager::normalize($locale);
        if ($locale === 'en') {
            return null;
        }
        if (self::$fake !== null) {
            return self::$compiled[$locale] ??= $this->compile(self::$fake, 'fake', $locale);
        }
        $files = array_values(array_filter(array_merge(
            [lang_path($locale.DIRECTORY_SEPARATOR.'runtime.php')],
            glob(lang_path($locale.DIRECTORY_SEPARATOR.'runtime'.DIRECTORY_SEPARATOR.'*.php')) ?: [],
        ), 'is_file'));
        if ($files === []) {
            return null;
        }
        $stamp = implode('|', array_map(fn (string $f) => $f.':'.filemtime($f), $files));
        if ((self::$compiled[$locale]['stamp'] ?? null) === $stamp) {
            return self::$compiled[$locale];
        }

        $map = [];
        foreach ($files as $file) {
            $entries = require $file;
            if (is_array($entries)) {
                $map = array_merge($map, array_filter($entries, fn ($v, $k) => is_string($k) && is_string($v) && $k !== '' && $v !== '', ARRAY_FILTER_USE_BOTH));
            }
        }

        return self::$compiled[$locale] = $this->compile($map, $stamp, $locale);
    }

    /**
     * For every numbered phrase with a short month name next to a number ("Dec #") whose translation holds the same month in
     * this locale, the same phrase for each other month. Phrases already in the dictionary are never replaced.
     *
     * @param  array<string,string>  $numbered
     * @return array<string,string>
     */
    private static function withAllMonths(array $numbered, string $locale): array
    {
        $local = self::LOCALE_MONTHS[$locale] ?? null;
        if ($local === null) {
            return $numbered;
        }
        $derived = [];
        foreach ($numbered as $phrase => $translation) {
            foreach (self::EN_MONTHS as $i => $month) {
                $pattern = '/\b'.$month.'(?= #)/';
                $localPattern = '/(?<!\p{L})'.preg_quote($local[$i], '/').'(?!\p{L})/u';
                if (! preg_match($pattern, $phrase) || ! preg_match($localPattern, $translation)) {
                    continue;
                }
                foreach (self::EN_MONTHS as $j => $other) {
                    if ($j === $i) {
                        continue;
                    }
                    $derived[(string) preg_replace($pattern, $other, $phrase)] ??= (string) preg_replace($localPattern, $local[$j], $translation);
                }
            }
        }

        return $numbered + $derived;
    }

    /** @return array{exact:array<string,string>,numbered:array<string,string>,index:array<string,list<string>>,stamp:string} */
    private function compile(array $map, string $stamp, string $locale = ''): array
    {
        $exact = [];
        $numbered = [];
        $index = [];
        foreach ($map as $phrase => $translation) {
            $phrase = (string) preg_replace('/\s+/u', ' ', trim((string) $phrase));
            if ($phrase === '') {
                continue;
            }
            if (str_contains($phrase, '#')) {
                $numbered[$phrase] = $translation;

                continue;
            }
            $exact[$phrase] = $translation;
            // Short function words and lone verbs ("The", "of", "Click") are only translated as a whole text, never inside a longer one,
            // where they would break a sentence that is partly covered by other phrases.
            if (! isset(self::WHOLE_ONLY[strtolower(rtrim($phrase, ' .:,'))])) {
                $index[self::firstToken($phrase, 0)][] = $phrase;
            }
        }
        foreach ($index as $key => $phrases) {
            usort($phrases, fn (string $a, string $b) => strlen($b) <=> strlen($a));
            $index[$key] = $phrases;
        }

        $numbered = self::withAllMonths($numbered, $locale);

        return ['exact' => $exact, 'numbered' => $numbered, 'index' => $index, 'stamp' => $stamp];
    }
}
