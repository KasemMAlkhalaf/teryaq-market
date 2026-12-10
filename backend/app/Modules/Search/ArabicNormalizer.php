<?php

namespace App\Modules\Search;

/**
 * Makes Arabic text comparable the way people actually type it: with or
 * without hamza and diacritics, ة or ه at the end, ى or ي, Arabic-Indic or
 * Western digits, stretched letters (ـ).
 *
 *   "هاتِفٌ ذكيّ إلكترونيّة" -> "هاتف ذكي الكترونيه"
 *
 * Used on both sides: when products are indexed and on every query, so
 * "الكترونيات" finds "إلكترونيات". Latin text is lower-cased.
 */
final class ArabicNormalizer
{
    private const MAP = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
        'ى' => 'ي', 'ئ' => 'ي', 'ؤ' => 'و', 'ة' => 'ه',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        '،' => ',', '؛' => ';', '؟' => '?',
    ];

    public static function normalize(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }
        // Diacritics (fatha... sukun, superscript alef) and tatweel.
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $text) ?? $text;
        $text = strtr($text, self::MAP);
        $text = mb_strtolower($text);

        return trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
    }
}
