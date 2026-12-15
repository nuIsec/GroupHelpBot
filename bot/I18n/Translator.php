<?php

declare(strict_types=1);

namespace AegisGuard\Bot\I18n;

use AegisGuard\Bot\Config\Env;

/**
 * 8-Language Localization Engine (en, ar, zh, ru, es, ko, id, tr)
 * with Telegram client language detection, localized feature labels,
 * and automatic fallback to configured default language or English.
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
    /** @var array<string, array<string, string>>|null */
    private ?array $featureLabels = null;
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
        $fallback = $this->loadPack('en');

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

    /**
     * Detects the user's Telegram client language_code.
     * Supports codes like "ar", "ar-EG", "zh-hans", "in" (Indonesian), etc.
     * Falls back to $fallbackLang (or 'en') if unknown or unsupported.
     */
    public function detectUserLanguage(?string $telegramLangCode, ?string $fallbackLang = null): string
    {
        $fallback = ($fallbackLang !== null && isset(self::LANGUAGES[$fallbackLang]))
            ? $fallbackLang
            : $this->defaultLang;

        if ($telegramLangCode === null || trim($telegramLangCode) === '') {
            return $fallback;
        }

        $norm = strtolower(trim($telegramLangCode));
        $base = explode('-', explode('_', $norm)[0])[0];
        if ($base === 'in') {
            $base = 'id';
        }

        return isset(self::LANGUAGES[$base]) ? $base : $fallback;
    }

    public function localizedLanguageName(string $uiLang, string $targetLangCode): string
    {
        $key = 'lang_name_' . $targetLangCode;
        $translated = $this->get($uiLang, $key);
        if ($translated !== $key) {
            return $translated;
        }
        return self::LANGUAGES[$targetLangCode]['name'] ?? $targetLangCode;
    }

    public function featureLabel(string $lang, string $featureKey): string
    {
        $resolvedLang = isset(self::LANGUAGES[$lang]) ? $lang : $this->defaultLang;
        $labels = $this->loadFeatureLabels();
        if (isset($labels[$featureKey][$resolvedLang])) {
            return $labels[$featureKey][$resolvedLang];
        }
        if (isset($labels[$featureKey]['en'])) {
            return $labels[$featureKey]['en'];
        }
        return ucwords(str_replace('_', ' ', $featureKey));
    }

    public function isRtl(string $lang): bool
    {
        return self::LANGUAGES[$lang]['rtl'] ?? false;
    }

    public function normalizeLang(string $lang, ?string $fallbackLang = null): string
    {
        return $this->detectUserLanguage($lang, $fallbackLang);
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

    /**
     * @return array<string, array<string, string>>
     */
    private function loadFeatureLabels(): array
    {
        if ($this->featureLabels !== null) {
            return $this->featureLabels;
        }

        $file = $this->localesDir . '/features.php';
        if (is_file($file)) {
            $loaded = require $file;
            if (is_array($loaded)) {
                $this->featureLabels = $loaded;
                return $loaded;
            }
        }

        $this->featureLabels = [];
        return [];
    }
}
