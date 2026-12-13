<?php

declare(strict_types=1);

namespace App\Services\Printing;

use App\Support\UiTextLocalizer;

/**
 * Field names for validation messages of the Printing forms. Laravel names a field by its raw key ("ticket" is "Talep" in
 * Turkish: a helpdesk ticket), so the printing validators pass these labels as the attribute names instead
 * ("The PrintTicket file field is required." / "PrintTicket dosyası alanı zorunludur."). The English text is the dictionary key
 * (lang/tr/runtime/printing-fixes.php).
 */
final class PrintingFieldLabels
{
    /**
     * @param  array<string,string>  $fields  field key => English label
     * @return array<string,string> field key => label in the language of the page
     */
    public static function translate(array $fields): array
    {
        $localizer = app(UiTextLocalizer::class);
        $locale = app()->getLocale();
        $out = [];
        foreach ($fields as $key => $text) {
            $out[$key] = $localizer->translatePlain($text, $locale)['text'];
        }

        return $out;
    }
}
