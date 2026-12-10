<?php

namespace App\Support;

use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * The validator of the admin pages. It only changes how a field is named in a message: a field that has no entry in
 * lang/{locale}/validation.php ("attributes") but a dotted name such as "sla.low.response_minutes" is named after its last part
 * ("response minutes", or the listed name of that part) instead of the raw dotted key. Everything else is Laravel's own behaviour.
 */
class FriendlyValidator extends Validator
{
    public function getDisplayableAttribute($attribute)
    {
        $name = parent::getDisplayableAttribute($attribute);
        $default = str_replace('_', ' ', Str::snake((string) $attribute));
        if ($name !== $default || ! str_contains((string) $attribute, '.')) {
            return $name;
        }

        $last = (string) Str::afterLast((string) $attribute, '.');
        if ($last === '*' || ctype_digit($last)) {
            return $name;
        }
        $listed = $this->getAttributeFromTranslations($last);

        return is_string($listed) && $listed !== '' ? $listed : str_replace('_', ' ', Str::snake($last));
    }
}
