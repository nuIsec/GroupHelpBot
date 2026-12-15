<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Security;

/**
 * Multilingual Offensive Language, Slur, Leetspeak & Telegram Channel Link Detection Library.
 * Supports English, Arabic (with diacritic & Alef/Teh-Marbuta normalization),
 * Russian, Spanish, Indonesian, Turkish, Chinese, and Korean.
 */
final class ProfanityLibrary
{
    /** @var list<string> */
    private const ENGLISH_OFFENSIVE = [
        'fuck', 'fucker', 'fucking', 'motherfucker', 'bitch', 'bitches', 'asshole',
        'bastard', 'dick', 'dickhead', 'cock', 'cocksucker', 'cunt', 'whore', 'slut',
        'retard', 'faggot', 'nigger', 'nigga', 'shit', 'bullshit', 'shithead',
        'dumbass', 'jackass', 'pussy', 'wanker', 'twat', 'porn', 'xxx',
        'sexvideo', 'nudes', 'onlyfans',
    ];

    /** @var list<string> */
    private const ARABIC_OFFENSIVE = [
        'كسمك', 'كس امك', 'شرموط', 'شرموطه', 'منيوك', 'عرص', 'قحبه',
        'ابن الكلب', 'بنت الكلب', 'ابن الشرموطه', 'خول', 'متناك', 'طيز', 'زبي',
        'انيك', 'تنيك', 'ينيك', 'يا كلب', 'يا حيوان', 'يا حمار', 'كلب ابن كلب',
        'ديوث', 'مخنث', 'عاهره', 'فاجره', 'لوطي', 'لعنه الله', 'يلعن', 'سكس', 'اباحي',
    ];

    /** @var list<string> */
    private const MULTILINGUAL_OFFENSIVE = [
        // Russian
        'блядь', 'блять', 'сука', 'пиздец', 'хуй', 'ебать', 'нахуй', 'мудак', 'пидор', 'гандон',
        // Spanish
        'puta', 'puto', 'mierda', 'cabron', 'pendejo', 'gilipollas', 'maricon', 'hijo de puta',
        // Indonesian
        'anjing', 'bangsat', 'kontol', 'memek', 'ngentot', 'bajingan', 'tolol', 'goblog',
        // Turkish
        'orospu', 'siktir', 'amk', 'piç', 'yarak', 'göt', 'sikim', 'kahpe',
        // Chinese
        '操你妈', '傻逼', '草泥马', '滚蛋', '婊子', '妈逼',
        // Korean
        '씨발', '시발', '병신', '개새끼', '좆', '미친놈', '존나',
    ];

    /**
     * Normalizes text to catch leetspeak (f*ck, sh1t, @ss) and Arabic letter variants.
     */
    public static function normalize(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');

        // Strip Arabic tashkeel/diacritics & tatweel
        $lower = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $lower);
        // Normalize Alef, Teh Marbuta, Alef Maksura
        $lower = strtr($lower, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);

        // De-obfuscate common leetspeak characters
        $deLeet = strtr($lower, [
            '0' => 'o',
            '1' => 'i',
            '3' => 'e',
            '4' => 'a',
            '5' => 's',
            '7' => 't',
            '@' => 'a',
            '$' => 's',
            '!' => 'i',
        ]);

        // Remove zero-width & separator obfuscation inside words (e.g., f.u.c.k, f-u-c-k)
        $collapsed = (string) preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $deLeet);
        return $collapsed;
    }

    public static function containsOffensiveLanguage(string $text, bool $checkEnglish = true, bool $checkArabic = true, bool $checkMulti = true, bool $checkObfuscated = true): ?string
    {
        if (trim($text) === '') {
            return null;
        }

        $normalized = $checkObfuscated ? self::normalize($text) : mb_strtolower($text, 'UTF-8');
        $stripped = $checkObfuscated ? (string) preg_replace('/[*_.\-~|]+/u', '', $normalized) : $normalized;

        if ($checkEnglish) {
            foreach (self::ENGLISH_OFFENSIVE as $term) {
                $pattern = '/(?:^|\P{L})' . preg_quote($term, '/') . '(?:\P{L}|$)/u';
                if (preg_match($pattern, $normalized) === 1 || ($checkObfuscated && preg_match($pattern, $stripped) === 1)) {
                    return $term;
                }
            }
        }

        if ($checkArabic) {
            foreach (self::ARABIC_OFFENSIVE as $term) {
                $normTerm = self::normalize($term);
                // Allow optional Arabic prefixes (و، ف، ب، ك، ل، ال، يا) before Arabic offensive words
                $arPattern = '/(?:^|\P{L})(?:ال|و|ف|ب|ل|ك|يا)?' . preg_quote($normTerm, '/') . '(?:\P{L}|$)/u';
                if (preg_match($arPattern, $normalized) === 1 || ($checkObfuscated && preg_match($arPattern, $stripped) === 1)) {
                    return $term;
                }
            }
        }

        if ($checkMulti) {
            foreach (self::MULTILINGUAL_OFFENSIVE as $term) {
                $pattern = '/(?:^|\P{L})' . preg_quote($term, '/') . '(?:\P{L}|$)/u';
                if (preg_match($pattern, $normalized) === 1 || ($checkObfuscated && preg_match($pattern, $stripped) === 1)) {
                    return $term;
                }
                if (preg_match('/[\p{Han}\p{Hangul}]/u', $term) && str_contains($normalized, $term)) {
                    return $term;
                }
            }
        }

        return null;
    }

    /**
     * Detects Telegram channel links, invite links, t.me/s/ previews, and @channel promos.
     *
     * @param list<array<string, mixed>> $entities
     */
    public static function containsTelegramChannelLink(string $text, array $entities = []): ?string
    {
        if (preg_match('/(?:https?:\/\/)?(?:t\.me|telegram\.me|telegram\.dog)\/(?:s\/|\+|joinchat\/|[a-zA-Z0-9_]{4,}(?:\/\d+)?)/i', $text, $m)) {
            return $m[0];
        }

        if (preg_match('/tg:\/\/(?:resolve\?domain=|join\?invite=)[^\s]+/i', $text, $m)) {
            return $m[0];
        }

        foreach ($entities as $entity) {
            $type = $entity['type'] ?? '';
            if ($type === 'text_link' && !empty($entity['url'])) {
                $url = (string) $entity['url'];
                if (preg_match('/(?:t\.me|telegram\.me|telegram\.dog|tg:\/\/)/i', $url)) {
                    return $url;
                }
            }
        }

        return null;
    }
}
