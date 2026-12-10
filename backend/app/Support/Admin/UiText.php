<?php

namespace App\Support\Admin;

use App\Support\UiTextLocalizer;

/**
 * Turkish (or any page language) text for an attribute the page translator does not reach: the placeholder of a textarea sits
 * inside a protected element, so its opening tag is left as written. Views call UiText::t('English text') there.
 */
final class UiText
{
    public static function t(string $english): string
    {
        return app(UiTextLocalizer::class)->translatePlain($english, app()->getLocale())['text'];
    }
}
