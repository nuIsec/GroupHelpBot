<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Security;

/**
 * Multilingual Semantic Natural-Language Moderation Library.
 *
 * Automatically understands plain-language moderation words & duration phrases
 * sent by group admins/moderators without slash commands across all 8 supported languages:
 * English, Arabic, Chinese, Russian, Spanish, Korean, Indonesian, and Turkish.
 *
 * Examples:
 * - "mute", "mute for an hour", "mute 2h", "اسكت", "كتم لمدة ساعتين", "禁言 1小时", "мут на час"
 * - "block", "ban", "حظر", "بلوك", "封禁", "бан", "banear", "차단", "blokir", "yasakla"
 * - "unblock", "unban", "فك الحظر", "فك البلوك", "解封", "разблокировать", "차단 해제"
 * - "remove", "kick", "طرد", "اطرد", "إزالة", "踢出", "выгнать", "expulsar", "강퇴"
 * - "warn", "unwarn", "delete", "pin", "unpin"
 */
final class IntentModerationLibrary
{
    /**
     * Exact & multi-word semantic lexicon grouped by canonical moderation intent.
     *
     * @var array<string, list<string>>
     */
    private const INTENT_PHRASES = [
        'unmute' => [
            // English
            'unmute', 'unsilence', 'unrestrict', 'remove mute', 'lift mute', 'allow speak', 'allow talk', 'let speak',
            // Arabic
            'فك الكتم', 'فك كتم', 'الغاء الكتم', 'الغي الكتم', 'رفع الكتم', 'ارفع الكتم', 'فك التقييد', 'الغاء التقييد',
            'رفع التقييد', 'فك الاسكات', 'تكلم', 'اتكلم', 'سماح بالكلام', 'فك كتمه', 'ارفع كتمه',
            // Chinese
            '解除禁言', '取消禁言', '恢复发言', '解禁',
            // Russian
            'размут', 'размутить', 'снять мут', 'убрать мут', 'разрешить писать',
            // Spanish
            'desilenciar', 'desmutear', 'quitar silencio', 'quitar mute',
            // Korean
            '음소거 해제', '음소거해제', '채팅금지 해제', '언뮤트',
            // Indonesian
            'buka suara', 'lepas bisu', 'suarakan', 'unmute',
            // Turkish
            'susturmayi kaldir', 'susturmayı kaldır', 'sesini ac', 'sesini aç', 'konusabilir', 'konuşabilir',
        ],
        'unban' => [
            // English
            'unban', 'unblock', 'lift ban', 'remove ban', 'remove block', 'unblacklist', 'pardon', 'allow back',
            // Arabic
            'فك الحظر', 'فك حظر', 'الغاء الحظر', 'الغي الحظر', 'رفع الحظر', 'ارفع الحظر', 'فتح الحظر',
            'فك البلوك', 'فك بلوك', 'الغاء البلوك', 'الغي البلوك', 'رفع البلوك', 'ازالة الحظر', 'سامحه',
            // Chinese
            '解封', '解除封禁', '取消拉黑', '解除屏蔽', '取消封禁',
            // Russian
            'разбан', 'разбанить', 'разблокировать', 'снять бан', 'снять блок', 'убрать бан',
            // Spanish
            'desbanear', 'desbloquear', 'quitar bloqueo', 'quitar baneo',
            // Korean
            '차단 해제', '차단해제', '블록 해제', '언밴',
            // Indonesian
            'buka blokir', 'lepas blokir', 'buka ban', 'unblok',
            // Turkish
            'yasagi kaldir', 'yasağı kaldır', 'engeli kaldir', 'engeli kaldır', 'bani kaldir', 'banı kaldır',
        ],
        'unwarn' => [
            // English
            'unwarn', 'remove warn', 'remove warning', 'clear warn', 'clear warns', 'reset warns', 'reset warnings',
            // Arabic
            'ازالة تحذير', 'حذف تحذير', 'الغاء التحذير', 'الغي التحذير', 'فك التحذير', 'رفع التحذير',
            'مسح التحذيرات', 'تصفير التحذيرات', 'ازالة انذار', 'الغاء الانذار',
            // Chinese
            '取消警告', '清除警告', '撤销警告',
            // Russian
            'снять варн', 'убрать варн', 'убрать предупреждение', 'сбросить варны',
            // Spanish
            'quitar advertencia', 'borrar advertencias',
            // Korean
            '경고 취소', '경고 해제', '경고 초기화',
            // Indonesian
            'hapus peringatan', 'reset peringatan', 'unwarn',
            // Turkish
            'uyariyi kaldir', 'uyarıyı kaldır', 'uyarilari sifirla', 'uyarıları sıfırla',
        ],
        'unpin' => [
            'unpin', 'unpin message', 'remove pin',
            'الغاء التثبيت', 'الغي التثبيت', 'فك التثبيت', 'ازالة التثبيت',
            '取消置顶', 'открепить', 'desfijar', '고정 해제', 'lepas sematan', 'sabitlemeyi kaldir', 'sabitlemeyi kaldır',
        ],
        'mute' => [
            // English
            'mute', 'silence', 'shutup', 'shut up', 'quiet', 'gag', 'restrict', 'tmute', 'timeout', 'hush',
            'silence him', 'silence her', 'mute him', 'mute her', 'mute user',
            // Arabic
            'كتم', 'اكتم', 'اكتمه', 'اكتمها', 'كتمه', 'اسكت', 'اسكته', 'سكت', 'سكته', 'اصمت', 'صمت',
            'تقييد', 'قيد', 'قيده', 'قيدها', 'تكميم', 'اسكات', 'منع الكلام', 'منع الكتابة', 'اخرس',
            // Chinese
            '禁言', '闭嘴', '静音', '限制发言', '禁止发言',
            // Russian
            'мут', 'муть', 'замутить', 'заткнуть', 'молчать', 'тишина', 'ограничить',
            // Spanish
            'silenciar', 'silencio', 'callar', 'mutear', 'restringir',
            // Korean
            '음소거', '채팅금지', '뮤트', '조용히', '입막기',
            // Indonesian
            'bisukan', 'diam', 'senyap', 'bungkam',
            // Turkish
            'sustur', 'sus', 'sessize al', 'kisitla', 'kısıtla',
        ],
        'ban' => [
            // English
            'ban', 'block', 'blacklist', 'permaban', 'perma ban', 'banish', 'ban him', 'ban her', 'block him', 'block her', 'block user', 'ban user',
            // Arabic
            'حظر', 'احظر', 'احظره', 'احظرها', 'حظره', 'بلوك', 'بلكه', 'حجب', 'احجب', 'منع', 'باند', 'طرد نهائي', 'تصفية',
            // Chinese
            '封禁', '拉黑', '屏蔽', '永久封禁', '封号',
            // Russian
            'бан', 'забанить', 'блок', 'заблокировать', 'в бан', 'черный список',
            // Spanish
            'banear', 'bloquear', 'prohibir', 'vetar',
            // Korean
            '차단', '영구차단', '밴', '블랙리스트',
            // Indonesian
            'blokir', 'cekal', 'blok', 'banned',
            // Turkish
            'yasakla', 'engelle', 'banla', 'kara liste',
        ],
        'kick' => [
            // English
            'kick', 'remove', 'boot', 'expel', 'evict', 'throw out', 'kick out', 'remove user', 'kick user', 'kick him', 'remove him',
            // Arabic
            'طرد', 'اطرد', 'اطرده', 'اطردها', 'طرده', 'ازالة', 'ازل', 'ازله', 'شيل', 'شيله', 'اخرج', 'اخرجه', 'ابعاد', 'كيك',
            // Chinese
            '踢出', '踢', '移除', '请出', '驱逐',
            // Russian
            'кик', 'кикнуть', 'выгнать', 'исключить', 'убрать',
            // Spanish
            'expulsar', 'echar', 'sacar', 'patear',
            // Korean
            '강퇴', '추방', '내보내기', '킥',
            // Indonesian
            'keluarkan', 'tendang', 'usir', 'hapus anggota',
            // Turkish
            'at', 'cikar', 'çıkar', 'kov',
        ],
        'warn' => [
            // English
            'warn', 'warning', 'strike', 'caution', 'warn user', 'warn him',
            // Arabic
            'تحذير', 'حذر', 'حذره', 'حذرها', 'انذار', 'انذر', 'انذره', 'تنبيه', 'نبه',
            // Chinese
            '警告', '记过',
            // Russian
            'варн', 'предупреждение', 'предупредить',
            // Spanish
            'advertir', 'advertencia', 'avisar',
            // Korean
            '경고', '주의',
            // Indonesian
            'peringatkan', 'peringatan', 'tegur',
            // Turkish
            'uyar', 'uyari', 'uyarı', 'ikaz',
        ],
        'delete' => [
            // English
            'del', 'delete', 'erase', 'remove message', 'delete message', 'delete this', 'remove msg',
            // Arabic
            'حذف', 'احذف', 'احذفه', 'امسح', 'امسحه', 'مسح', 'شيل الرسالة', 'احذف الرسالة',
            // Chinese
            '删除', '删掉', '撤回',
            // Russian
            'удалить', 'удали', 'стереть',
            // Spanish
            'eliminar', 'borrar',
            // Korean
            '삭제', '지워', '메시지 삭제',
            // Indonesian
            'hapus', 'buang', 'hapus pesan',
            // Turkish
            'sil', 'mesaji sil', 'mesajı sil',
        ],
        'pin' => [
            'pin', 'pin message', 'pin this',
            'تثبيت', 'ثبت', 'ثبته', 'تثبيت الرسالة',
            '置顶', 'закрепить', 'fijar', '고정', 'sematkan', 'sabitle',
        ],
    ];

    /**
     * Filler words stripped around the intent & duration tokens.
     *
     * @var list<string>
     */
    private const FILLER_WORDS = [
        // EN
        'for', 'please', 'pls', 'plz', 'now', 'immediately', 'this', 'the', 'user', 'member', 'person', 'him', 'her', 'them', 'quickly', 'right',
        // AR
        'لمدة', 'لمده', 'من', 'فضلك', 'لو', 'سمحت', 'رجاء', 'هذا', 'العضو', 'المستخدم', 'الشخص', 'الرسالة', 'فورا', 'الآن', 'الان', 'بسرعة', 'على', 'في',
        // ES
        'por', 'favor', 'para', 'este', 'usuario', 'ahora',
        // RU
        'пожалуйста', 'на', 'этого', 'пользователя', 'сейчас',
        // TR
        'lütfen', 'lutfen', 'şimdi', 'simdi', 'bu', 'üyeyi', 'uyeyi',
        // ID
        'tolong', 'selama', 'sekarang', 'pengguna', 'ini',
    ];

    /**
     * Parses a plain-language moderation message (especially a reply to another user).
     *
     * @return array{action: string, duration_sec: int, target_token: string|null, reason: string}|null
     */
    public static function parse(string $rawText, bool $hasReply): ?array
    {
        $trimmed = trim($rawText);
        if ($trimmed === '' || str_starts_with($trimmed, '/')) {
            return null;
        }
        if (mb_strlen($trimmed, 'UTF-8') > 120) {
            return null;
        }

        // Normalize Arabic variants, punctuation, and lowercase
        $normalized = self::normalizeText($trimmed);

        // Extract optional @username or numeric user_id if no reply is present (or even with reply)
        $targetToken = null;
        if (preg_match('/(?:^|\s)(@[a-zA-Z0-9_]{4,32}|\b\d{5,15}\b)(?=\s|$)/u', $trimmed, $tm)) {
            $targetToken = $tm[1];
            $normalized = trim((string) preg_replace('/' . preg_quote(self::normalizeText($targetToken), '/') . '/u', ' ', $normalized, 1));
        }

        // Require either a replied message or an explicit @username / user ID target
        if (!$hasReply && $targetToken === null) {
            return null;
        }

        // Extract natural-language duration across all 8 languages
        [$durationSec, $withoutDuration] = self::extractDuration($normalized);

        // Strip trailing/leading punctuation and common filler words
        $candidate = self::stripFillers($withoutDuration);
        if ($candidate === '') {
            return null;
        }

        // Match longest intent phrase first (so "unblock"/"فك الحظر" wins over "block"/"حظر")
        foreach (self::INTENT_PHRASES as $action => $phrases) {
            foreach ($phrases as $phrase) {
                $normPhrase = self::normalizeText($phrase);
                if ($candidate === $normPhrase) {
                    return [
                        'action' => $action,
                        'duration_sec' => $durationSec,
                        'target_token' => $targetToken,
                        'reason' => '',
                    ];
                }
            }
        }

        // Fallback: phrase starts with known action keyword + short trailing reason (e.g. "mute 1h spam", "حظر نشر روابط")
        $words = preg_split('/\s+/u', $candidate) ?: [];
        if ($words !== [] && count($words) <= 6) {
            // Try 2-word head first (e.g., "فك الحظر", "shut up", "remove warn")
            if (count($words) >= 2) {
                $two = $words[0] . ' ' . $words[1];
                foreach (self::INTENT_PHRASES as $action => $phrases) {
                    foreach ($phrases as $phrase) {
                        if ($two === self::normalizeText($phrase)) {
                            $reason = trim(implode(' ', array_slice($words, 2)));
                            return [
                                'action' => $action,
                                'duration_sec' => $durationSec,
                                'target_token' => $targetToken,
                                'reason' => $reason,
                            ];
                        }
                    }
                }
            }

            // Single-word head (e.g. "mute spam", "kick troll", "حظر سبام")
            $head = $words[0];
            foreach (self::INTENT_PHRASES as $action => $phrases) {
                foreach ($phrases as $phrase) {
                    if ($head === self::normalizeText($phrase)) {
                        $reason = trim(implode(' ', array_slice($words, 1)));
                        return [
                            'action' => $action,
                            'duration_sec' => $durationSec,
                            'target_token' => $targetToken,
                            'reason' => $reason,
                        ];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Extracts natural-language duration (e.g., "for an hour", "2 hours", "30m", "ساعة", "لمدة ساعتين", "1시간", "1小时").
     *
     * @return array{0: int, 1: string} [seconds, remainingText]
     */
    public static function extractDuration(string $normalized): array
    {
        $text = ' ' . $normalized . ' ';

        // 1. Half / quarter hour special phrases
        $specials = [
            '/(?:\bfor\s+)?\bhalf\s+(?:an\s+)?hour\b/iu' => 1800,
            '/(?:لمده\s+|لمدة\s+)?نصف\s+ساعه/iu' => 1800,
            '/(?:لمده\s+|لمدة\s+)?نص\s+ساعه/iu' => 1800,
            '/(?:لمده\s+|لمدة\s+)?ربع\s+ساعه/iu' => 900,
            '/半小时|半個小時/u' => 1800,
            '/반시간|30분/u' => 1800,
            '/setengah jam/iu' => 1800,
            '/yarim saat|yarım saat/iu' => 1800,
        ];
        foreach ($specials as $pattern => $sec) {
            if (preg_match($pattern, $text)) {
                $cleaned = trim((string) preg_replace($pattern, ' ', $text, 1));
                return [$sec, $cleaned];
            }
        }

        // 2. Compact token: 30s, 10m, 2h, 3d, 1w
        if (preg_match('/(?<!\p{L})(\d+)\s*(s|m|h|d|w)(?!\p{L})/iu', $text, $m)) {
            $sec = InputValidator::parseDuration($m[1] . strtolower($m[2])) ?? 0;
            if ($sec > 0) {
                $cleaned = trim((string) preg_replace('/' . preg_quote($m[0], '/') . '/u', ' ', $text, 1));
                return [$sec, $cleaned];
            }
        }

        // 3. Arabic duals & singulars (ساعة، ساعتين، دقيقة، دقيقتين، يوم، يومين، أسبوع، أسبوعين)
        $arabicDuals = [
            '/(?:لمده\s+|لمدة\s+|ل\s*)?ساعتين/iu' => 7200,
            '/(?:لمده\s+|لمدة\s+|ل\s*)?دقيقتين/iu' => 120,
            '/(?:لمده\s+|لمدة\s+|ل\s*)?يومين/iu' => 172800,
            '/(?:لمده\s+|لمدة\s+|ل\s*)?اسبوعين/iu' => 1209600,
            '/(?:لمده\s+|لمدة\s+|ل\s*)?(?:واحد\s+|وحده\s+)?ساعه/iu' => 3600,
            '/(?:لمده\s+|لمدة\s+|ل\s*)?دقيقه/iu' => 60,
            '/(?:لمده\s+|لمدة\s+|ل\s*)?يوم(?:\s+واحد)?/iu' => 86400,
            '/(?:لمده\s+|لمدة\s+|ل\s*)?اسبوع(?:\s+واحد)?/iu' => 604800,
        ];
        foreach ($arabicDuals as $pattern => $sec) {
            if (preg_match($pattern, $text, $m)) {
                $cleaned = trim((string) preg_replace($pattern, ' ', $text, 1));
                return [$sec, $cleaned];
            }
        }

        // 4. Number + unit words across all 8 languages (supports "1 hour", "2 hours", "an hour", "a day", "5 ساعات", "30 минут", "1小时", "2시간", "1 jam", "2 saat")
        $unitMap = [
            'sec|secs|second|seconds|ثانيه|ثانية|ثواني|ثوان|секунд|секунду|секунды|segundo|segundos|detik|saniye|초|秒' => 1,
            'min|mins|minute|minutes|دقيقه|دقيقة|دقائق|دقايق|минут|минуту|минуты|minuto|minutos|menit|dakika|분|分钟|分' => 60,
            'hr|hrs|hour|hours|ساعه|ساعة|ساعات|час|часа|часов|hora|horas|jam|saat|시간|小时|小時' => 3600,
            'day|days|يوم|ايام|يومين|день|дня|дней|сутки|dia|dias|hari|gün|gun|일|하루|天|日' => 86400,
            'wk|wks|week|weeks|اسبوع|اسابيع|неделю|недели|недель|semana|semanas|minggu|hafta|주|周|星期' => 604800,
        ];

        $wordNumbers = '(\d+|a|an|one|two|three|four|five|six|ten|un|una|uno|한|두|세|一|两|兩|se|bir)';
        foreach ($unitMap as $unitsRegex => $multiplier) {
            $pattern = '/(?<!\p{L})(?:for\s+|на\s+|por\s+|selama\s+|لمده\s+|لمدة\s+)?' . $wordNumbers . '\s*(' . $unitsRegex . ')(?!\p{L})/iu';
            if (preg_match($pattern, $text, $m)) {
                $qty = self::parseNumberWord(strtolower($m[1]));
                $sec = min(366 * 86400, max(1, $qty) * $multiplier);
                $cleaned = trim((string) preg_replace($pattern, ' ', $text, 1));
                return [$sec, $cleaned];
            }
        }

        // 5. Bare singular English/Russian/Turkish/Indonesian/Korean/Chinese unit ("for hour", "hour", "час", "день", "hari", "saat", "jam", "하루")
        $bareUnits = [
            '/(?:\bfor\s+)?\b(?:an?\s+)?hour\b/iu' => 3600,
            '/(?:\bfor\s+)?\b(?:a\s+)?minute\b/iu' => 60,
            '/(?:\bfor\s+)?\b(?:a\s+)?day\b/iu' => 86400,
            '/(?:\bfor\s+)?\b(?:a\s+)?week\b/iu' => 604800,
            '/(?:^|\s)(?:на\s+)?час(?=\s|$)/iu' => 3600,
            '/(?:^|\s)(?:на\s+)?день(?=\s|$)/iu' => 86400,
            '/(?:^|\s)sejam(?=\s|$)/iu' => 3600,
            '/(?:^|\s)sehari(?=\s|$)/iu' => 86400,
            '/(?:^|\s)seminggu(?=\s|$)/iu' => 604800,
            '/(?:^|\s)하루(?=\s|$)/u' => 86400,
        ];
        foreach ($bareUnits as $pattern => $sec) {
            if (preg_match($pattern, $text)) {
                $cleaned = trim((string) preg_replace($pattern, ' ', $text, 1));
                return [$sec, $cleaned];
            }
        }

        return [0, trim($text)];
    }

    private static function parseNumberWord(string $token): int
    {
        if (is_numeric($token)) {
            return (int) $token;
        }
        return match ($token) {
            'a', 'an', 'one', 'un', 'una', 'uno', '한', '一', 'se', 'bir' => 1,
            'two', '두', '两', '兩' => 2,
            'three', '세' => 3,
            'four' => 4,
            'five' => 5,
            'six' => 6,
            'ten' => 10,
            default => 1,
        };
    }

    private static function normalizeText(string $text): string
    {
        $lower = mb_strtolower($text, 'UTF-8');
        // Strip Arabic diacritics & tatweel
        $lower = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $lower);
        $lower = strtr($lower, [
            'أ' => 'ا',
            'إ' => 'ا',
            'آ' => 'ا',
            'ة' => 'ه',
            'ى' => 'ي',
        ]);
        // Replace punctuation separators with spaces
        $lower = (string) preg_replace('/[.,!?;:،؛؟\-_~]+/u', ' ', $lower);
        return trim((string) preg_replace('/\s+/u', ' ', $lower));
    }

    private static function stripFillers(string $text): string
    {
        $tokens = preg_split('/\s+/u', trim($text)) ?: [];
        $kept = [];
        foreach ($tokens as $tok) {
            if ($tok === '' || in_array($tok, self::FILLER_WORDS, true)) {
                continue;
            }
            $kept[] = $tok;
        }
        return trim(implode(' ', $kept));
    }
}
