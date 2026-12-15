<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Security;

/**
 * Input validation, HTML escaping for Telegram parse_mode=HTML,
 * duration parsing (10m, 2h, 3d, 1w), regex ReDoS protection, and URL extraction.
 */
final class InputValidator
{
    public static function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function userMention(int $userId, string $displayName): string
    {
        $safeName = trim($displayName) !== '' ? self::escapeHtml($displayName) : (string) $userId;
        return '<a href="tg://user?id=' . $userId . '">' . $safeName . '</a>';
    }

    /**
     * Parses duration tokens like 30s, 10m, 2h, 3d, 1w, perm.
     * Returns seconds (0 means permanent). Null means invalid format.
     */
    public static function parseDuration(string $token): ?int
    {
        $clean = strtolower(trim($token));
        if ($clean === 'perm' || $clean === 'permanent' || $clean === 'forever') {
            return 0;
        }
        if (!preg_match('/^(\d+)(s|m|h|d|w)$/', $clean, $m)) {
            return null;
        }
        $value = (int) $m[1];
        if ($value <= 0) {
            return null;
        }
        $multiplier = match ($m[2]) {
            's' => 1,
            'm' => 60,
            'h' => 3600,
            'd' => 86400,
            'w' => 604800,
            default => 1,
        };
        // Cap at 366 days for Telegram temporary restrictions
        return min($value * $multiplier, 366 * 86400);
    }

    public static function formatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return 'permanent';
        }
        if ($seconds % 604800 === 0) {
            return ($seconds / 604800) . 'w';
        }
        if ($seconds % 86400 === 0) {
            return ($seconds / 86400) . 'd';
        }
        if ($seconds % 3600 === 0) {
            return ($seconds / 3600) . 'h';
        }
        if ($seconds % 60 === 0) {
            return ($seconds / 60) . 'm';
        }
        return $seconds . 's';
    }

    /**
     * Validates user-supplied regex safely to avoid catastrophic backtracking or invalid syntax.
     */
    public static function isSafeRegex(string $pattern): bool
    {
        if (strlen($pattern) > 180 || trim($pattern) === '') {
            return false;
        }
        // Reject nested quantifiers that commonly cause ReDoS
        if (preg_match('/(\+|\*|\{\d+,\})\s*\)\s*(\+|\*|\{)/', $pattern)) {
            return false;
        }
        $wrapped = '#' . str_replace('#', '\\#', $pattern) . '#iu';
        return @preg_match($wrapped, '') !== false;
    }

    public static function matchSafeRegex(string $pattern, string $subject): bool
    {
        if (!self::isSafeRegex($pattern)) {
            return false;
        }
        $wrapped = '#' . str_replace('#', '\\#', $pattern) . '#iu';
        return @preg_match($wrapped, $subject) === 1;
    }

    /**
     * Extract normalized domains from text + Telegram entities.
     *
     * @param array<int, array<string, mixed>> $entities
     * @return list<string>
     */
    public static function extractUrls(string $text, array $entities = []): array
    {
        $urls = [];

        if (preg_match_all('/(?:https?:\/\/|tg:\/\/|www\.)[^\s<>"\'\)]+/i', $text, $matches)) {
            foreach ($matches[0] as $match) {
                $urls[] = $match;
            }
        }

        // Catch obfuscated links like domain [dot] com or t.me/foo without http
        if (preg_match_all('/\b(?:t\.me|telegram\.me|telegram\.dog|bit\.ly|tinyurl\.com|goo\.gl|cutt\.ly|rb\.gy|is\.gd|youtu\.be|wa\.me|discord\.gg)\/[^\s]+/i', $text, $shortMatches)) {
            foreach ($shortMatches[0] as $match) {
                $urls[] = $match;
            }
        }

        foreach ($entities as $entity) {
            $type = $entity['type'] ?? '';
            if ($type === 'text_link' && !empty($entity['url'])) {
                $urls[] = (string) $entity['url'];
            } elseif ($type === 'url' && isset($entity['offset'], $entity['length'])) {
                $slice = mb_substr($text, (int) $entity['offset'], (int) $entity['length'], 'UTF-8');
                if ($slice !== '') {
                    $urls[] = $slice;
                }
            }
        }

        return array_values(array_unique($urls));
    }

    public static function extractDomain(string $url): string
    {
        $normalized = preg_match('/^https?:\/\//i', $url) ? $url : 'https://' . ltrim($url, '/');
        $host = parse_url($normalized, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }
        $host = strtolower($host);
        if (str_starts_with($host, 'www.')) {
            $host = substr($host, 4);
        }
        return $host;
    }

    /**
     * Parses inline button syntax: [[Button Text | https://example.com]] or [[Btn1 | url1]] [[Btn2 | url2]]
     *
     * @return array{clean_text: string, keyboard: list<list<array{text: string, url?: string, callback_data?: string}>>}
     */
    public static function parseButtonMarkup(string $rawText): array
    {
        $rows = [];
        $lines = preg_split('/\R/', $rawText) ?: [];
        $keptLines = [];

        foreach ($lines as $line) {
            if (preg_match_all('/\[\[\s*([^|\]]+?)\s*\|\s*([^\]]+?)\s*\]\]/', $line, $matches, PREG_SET_ORDER)) {
                $row = [];
                foreach ($matches as $m) {
                    $label = trim($m[1]);
                    $target = trim($m[2]);
                    if ($label === '' || $target === '') {
                        continue;
                    }
                    if (preg_match('/^(https?:\/\/|tg:\/\/)/i', $target)) {
                        $row[] = ['text' => $label, 'url' => $target];
                    } else {
                        $row[] = ['text' => $label, 'callback_data' => substr($target, 0, 64)];
                    }
                }
                if ($row !== []) {
                    $rows[] = $row;
                }
                $stripped = trim((string) preg_replace('/\[\[\s*[^|\]]+?\s*\|\s*[^\]]+?\s*\]\]/', '', $line));
                if ($stripped !== '') {
                    $keptLines[] = $stripped;
                }
            } else {
                $keptLines[] = $line;
            }
        }

        return [
            'clean_text' => trim(implode("\n", $keptLines)),
            'keyboard' => $rows,
        ];
    }

    /**
     * Estimates visual column width of a button label (CJK/Hangul/Emoji count ~2 cols, Arabic ~1.15 cols).
     */
    public static function displayWidth(string $text): float
    {
        $chars = preg_split('//u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false || $chars === []) {
            return 0.0;
        }
        $width = 0.0;
        foreach ($chars as $ch) {
            $cp = self::utf8Ord($ch);
            if ($cp >= 0x1F000 || ($cp >= 0x2600 && $cp <= 0x27BF)) {
                $width += 2.1;
            } elseif (
                ($cp >= 0x1100 && $cp <= 0x11FF)
                || ($cp >= 0x2E80 && $cp <= 0x9FFF)
                || ($cp >= 0xAC00 && $cp <= 0xD7AF)
                || ($cp >= 0xF900 && $cp <= 0xFAFF)
            ) {
                $width += 1.9;
            } elseif (($cp >= 0x0590 && $cp <= 0x06FF) || ($cp >= 0xFB50 && $cp <= 0xFEFF)) {
                $width += 1.15;
            } elseif ($cp >= 0x41 && $cp <= 0x5A) {
                $width += 1.1;
            } else {
                $width += 1.0;
            }
        }
        return $width;
    }

    /**
     * Adaptive inline keyboard builder:
     * Only pairs two short buttons when both fit comfortably side-by-side without clipping.
     * Any longer button expands automatically to its own full-width row (width of two buttons).
     *
     * @param list<array<string, mixed>> $buttons
     * @return list<list<array<string, mixed>>>
     */
    public static function layoutButtons(array $buttons, float $maxPairWeight = 13.0): array
    {
        $rows = [];
        $pending = null;
        $pendingWeight = 0.0;

        foreach ($buttons as $btn) {
            $w = self::displayWidth((string) ($btn['text'] ?? ''));
            if ($w > $maxPairWeight) {
                if ($pending !== null) {
                    $rows[] = [$pending];
                    $pending = null;
                    $pendingWeight = 0.0;
                }
                $rows[] = [$btn];
                continue;
            }

            if ($pending === null) {
                $pending = $btn;
                $pendingWeight = $w;
            } elseif (($pendingWeight + $w) <= ($maxPairWeight * 2.0)) {
                $rows[] = [$pending, $btn];
                $pending = null;
                $pendingWeight = 0.0;
            } else {
                $rows[] = [$pending];
                $pending = $btn;
                $pendingWeight = $w;
            }
        }

        if ($pending !== null) {
            $rows[] = [$pending];
        }

        return $rows;
    }

    /**
     * Packs an explicit row of buttons (e.g., nav/utility buttons), wrapping onto full-width rows if too wide.
     *
     * @param list<array<string, mixed>> $rowButtons
     * @return list<list<array<string, mixed>>>
     */
    public static function layoutRow(array $rowButtons, float $maxRowWeight = 26.0): array
    {
        if ($rowButtons === []) {
            return [];
        }
        $total = 0.0;
        foreach ($rowButtons as $btn) {
            $total += self::displayWidth((string) ($btn['text'] ?? '')) + 1.5;
        }
        if ($total <= $maxRowWeight) {
            return [$rowButtons];
        }
        return self::layoutButtons($rowButtons, $maxRowWeight / 2.0);
    }

    private static function utf8Ord(string $ch): int
    {
        $bytes = unpack('C*', $ch);
        if (!is_array($bytes) || $bytes === []) {
            return 0;
        }
        $b1 = $bytes[1];
        if ($b1 < 0x80) {
            return $b1;
        }
        if (($b1 & 0xE0) === 0xC0 && isset($bytes[2])) {
            return (($b1 & 0x1F) << 6) | ($bytes[2] & 0x3F);
        }
        if (($b1 & 0xF0) === 0xE0 && isset($bytes[3])) {
            return (($b1 & 0x0F) << 12) | (($bytes[2] & 0x3F) << 6) | ($bytes[3] & 0x3F);
        }
        if (($b1 & 0xF8) === 0xF0 && isset($bytes[4])) {
            return (($b1 & 0x07) << 18) | (($bytes[2] & 0x3F) << 12) | (($bytes[3] & 0x3F) << 6) | ($bytes[4] & 0x3F);
        }
        return 0;
    }
}
