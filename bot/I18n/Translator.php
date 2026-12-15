<?php

declare(strict_types=1);

namespace AegisGuard\Bot\I18n;

use AegisGuard\Bot\Config\Env;

/**
 * 8-Language Localization Engine (en default + ar, zh, ru, es, ko, id, tr)
 * with placeholder interpolation and automatic fallback to English.
 */
final class Translator
{
    public const LANGUAGES = [
        'en' => ['name' => 'English', 'flag' => '🇬🇧', 'rtl' => false],
        'ar' => ['name' => 'العربية', 'flag' => '🇸🇦', 'rtl' => true],
        'zh' => ['name' => '中文', 'flag' => '🇨🇳', 'rtl' => false],
        'ru' => ['name' => 'Русский', 'flag' => '🇷🇺', 'rtl' => false],
        'es' => ['name' => 'Español', 'flag' => '🇪🇸', 'rtl' => false],
        'ko' => ['name' => '한국어', 'flag' => '🇰🇷', 'rtl' => false],
        'id' => ['name' => 'Bahasa Indonesia', 'flag' => '🇮🇩', 'rtl' => false],
        'tr' => ['name' => 'Türkçe', 'flag' => '🇹🇷', 'rtl' => false],
    ];

    /** @var array<string, array<string, string>> */
    private array $packs = [];
    private readonly string $localesDir;
    private readonly string $defaultLang;

    public function __construct(?string $localesDir = null)
    {
        $this->localesDir = $localesDir ?? dirname(__DIR__, 2) . '/locales';
        $default = Env::get('DEFAULT_LANG', 'en');
        $this->defaultLang = isset(self::LANGUAGES[$default]) ? $default : 'en';
    }

    /**
     * @param array<string, string|int|float> $vars
     */
    public function get(string $lang, string $key, array $vars = []): string
    {
        $resolvedLang = isset(self::LANGUAGES[$lang]) ? $lang : $this->defaultLang;
        $pack = $this->loadPack($resolvedLang);
        $fallback = $this->loadPack($this->defaultLang);

        $template = $pack[$key] ?? $fallback[$key] ?? $key;
        if ($vars === []) {
            return $template;
        }

        $replacements = [];
        foreach ($vars as $k => $v) {
            $replacements['{' . $k . '}'] = (string) $v;
        }
        return strtr($template, $replacements);
    }

    public function isRtl(string $lang): bool
    {
        return self::LANGUAGES[$lang]['rtl'] ?? false;
    }

    public function normalizeLang(string $lang): string
    {
        $short = strtolower(substr(trim($lang), 0, 2));
        return isset(self::LANGUAGES[$short]) ? $short : $this->defaultLang;
    }

    /**
     * @return array<string, string>
     */
    private function loadPack(string $lang): array
    {
        if (isset($this->packs[$lang])) {
            return $this->packs[$lang];
        }

        $file = $this->localesDir . '/' . $lang . '.php';
        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                $this->packs[$lang] = $loaded;
                return $loaded;
            }
        }

        $this->packs[$lang] = [];
        return [];
    }
}
