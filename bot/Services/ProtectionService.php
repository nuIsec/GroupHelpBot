<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Services;

use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Security\PermissionService;
use AegisGuard\Bot\Security\ProfanityLibrary;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Core Anti-Spam, Anti-Flood, Anti-Raid, Night-Mode & 40+ Content Locks Engine.
 */
final class ProtectionService
{
    private const SHORTENER_DOMAINS = [
        'bit.ly', 'tinyurl.com', 'goo.gl', 't.co', 'ow.ly', 'is.gd', 'buff.ly',
        'cutt.ly', 'rb.gy', 'shorturl.at', 'tiny.cc', 'rebrand.ly', 'clck.ru', 's.id',
    ];

    private const SCAM_KEYWORDS = [
        'airdrop claim', 'free usdt', 'double your btc', 'crypto giveaway', 'seed phrase',
        'verify wallet', 'wallet connect claim', 'guaranteed profit 100%', 'send 1 eth get 2',
        'free nitro', 'steam gift free', 't.me/+',
    ];

    private const DEFAULT_PROFANITY = [
        'fuck', 'bitch', 'asshole', 'shithead', 'motherfucker', 'cunt', 'whore',
        'كسمك', 'شرموط', 'منيوك', 'عرص', 'قحبة', 'ابن الكلب', 'كس امك',
    ];

    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly ModerationService $moderation,
        private readonly Translator $i18n
    ) {
    }

    /**
     * Evaluates incoming group messages against all security layers.
     * Returns true if the message violated a rule and was handled (stop pipeline).
     */
    public function inspectMessage(Update $update): bool
    {
        $msg = $update->message;
        if ($msg === null || !$update->isGroup()) {
            return false;
        }

        $chatId = $update->getChatId();
        $userId = $update->getUserId();
        $messageId = (int) ($msg['message_id'] ?? 0);

        if ($chatId === 0 || $messageId === 0) {
            return false;
        }

        // Clean service messages if configured
        if ($this->handleServiceMessages($chatId, $messageId, $msg)) {
            return true;
        }

        // Exempt admins, anonymous admins, linked channel, and VIPs
        if ($userId > 0 && $this->permissions->isWhitelistedOrExempt($chatId, $userId)) {
            // Even if from.id is Channel_Bot (136817688), it is NOT in isWhitelistedOrExempt so it reaches checks below
            return false;
        }
        if (isset($msg['sender_chat']['id']) && $this->permissions->isAnonymousAdminOrLinkedChannel($chatId, (int) $msg['sender_chat']['id'])) {
            return false;
        }

        // 1. Global Ban / Federation Ban enforcement
        if ($userId > 0 && $this->settings->isFeatureEnabled($chatId, 'global_ban_enforce') && $this->moderation->isGloballyBanned($userId)) {
            $this->api->deleteMessage($chatId, $messageId);
            $this->api->banChatMember($chatId, $userId);
            return true;
        }

        // 2. Emergency Lockdown or Night Mode
        if ($this->settings->isFeatureEnabled($chatId, 'emergency_lockdown_mode') || $this->isNightModeActive($chatId)) {
            $this->api->deleteMessage($chatId, $messageId);
            return true;
        }

        // 3. Anti-Flood sliding window (skip on edits)
        if (!$update->isEdited && $userId > 0 && $this->checkFlood($chatId, $userId, $messageId)) {
            return true;
        }

        // 4. All-message / All-text locks
        $text = $update->getText();
        $entities = $update->getEntities();

        if ($this->settings->isLocked($chatId, 'all')) {
            $this->api->deleteMessage($chatId, $messageId);
            return true;
        }

        // 5. Media & Special Content Locks
        $lockViolation = $this->detectMediaOrForwardLock($chatId, $msg, $text);
        if ($lockViolation !== null) {
            $this->enforceViolation($chatId, $userId, $messageId, $lockViolation);
            return true;
        }

        // 6. Links, Invites, Mentions, Hashtags, Zalgo, RTL, Scam, Phishing, Profanity, Length
        $textViolation = $this->detectTextViolation($chatId, $text, $entities, $msg, $update->isEdited);
        if ($textViolation !== null) {
            $this->enforceViolation($chatId, $userId, $messageId, $textViolation);
            return true;
        }

        // 7. Custom Word/Regex Blacklists (also enforced on edits when anti_edit_blacklist_bypass is ON)
        if ($text !== '' && (!$update->isEdited || $this->settings->isFeatureEnabled($chatId, 'anti_edit_blacklist_bypass'))) {
            if ($this->checkBlacklist($chatId, $userId, $messageId, $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tracks newcomer joins for Anti-Raid burst protection.
     */
    public function trackJoinAndCheckRaid(int $chatId, int $userId): bool
    {
        if (!$this->settings->isFeatureEnabled($chatId, 'anti_raid_enabled')) {
            return false;
        }

        $cfg = $this->settings->getSettings($chatId);
        $threshold = max(3, (int) ($cfg['antiraid_threshold'] ?? 10));
        $windowSec = max(5, (int) ($cfg['antiraid_window_sec'] ?? 30));
        $durationSec = max(60, (int) ($cfg['antiraid_duration_sec'] ?? 1800));
        $now = time();

        $row = Connection::fetchOne('SELECT join_count, window_start, raid_active_until FROM raid_events WHERE chat_id = ?', [$chatId]);
        if ($row !== null && (int) $row['raid_active_until'] > $now) {
            if ($this->settings->isFeatureEnabled($chatId, 'anti_raid_auto_kick')) {
                $this->api->banChatMember($chatId, $userId, $now + 120);
            }
            return true;
        }

        if ($row === null || ($now - (int) $row['window_start']) > $windowSec) {
            Connection::execute(
                'INSERT INTO raid_events (chat_id, join_count, window_start, raid_active_until)
                 VALUES (?, 1, ?, 0)
                 ON DUPLICATE KEY UPDATE join_count = 1, window_start = VALUES(window_start), raid_active_until = 0',
                [$chatId, $now]
            );
            return false;
        }

        $nextCount = ((int) $row['join_count']) + 1;
        if ($nextCount >= $threshold) {
            $until = $now + $durationSec;
            Connection::execute(
                'UPDATE raid_events SET join_count = ?, raid_active_until = ? WHERE chat_id = ?',
                [$nextCount, $until, $chatId]
            );

            if ($this->settings->isFeatureEnabled($chatId, 'anti_raid_auto_lockdown')) {
                $this->settings->setFeature($chatId, 'emergency_lockdown_mode', true);
            }
            if ($this->settings->isFeatureEnabled($chatId, 'anti_raid_revoke_invite')) {
                $this->api->exportChatInviteLink($chatId);
            }
            if ($this->settings->isFeatureEnabled($chatId, 'anti_raid_alert_admins')) {
                $lang = $this->settings->getChatLanguage($chatId);
                $this->api->sendMessage($chatId, $this->i18n->get($lang, 'antiraid_triggered', [
                    'count' => $nextCount,
                    'window' => $windowSec,
                ]));
            }
            if ($this->settings->isFeatureEnabled($chatId, 'anti_raid_auto_kick')) {
                $this->api->banChatMember($chatId, $userId, $now + 120);
            }
            return true;
        }

        Connection::execute('UPDATE raid_events SET join_count = ? WHERE chat_id = ?', [$nextCount, $chatId]);
        return false;
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function handleServiceMessages(int $chatId, int $messageId, array $msg): bool
    {
        if (isset($msg['new_chat_members']) && $this->settings->isFeatureEnabled($chatId, 'clean_join_service_msg')) {
            $this->api->deleteMessage($chatId, $messageId);
            return false; // Allow welcome/captcha handler to process members
        }
        if (isset($msg['left_chat_member']) && $this->settings->isFeatureEnabled($chatId, 'clean_leave_service_msg')) {
            $this->api->deleteMessage($chatId, $messageId);
            return true;
        }
        if (isset($msg['pinned_message']) && $this->settings->isFeatureEnabled($chatId, 'clean_pin_service_msg')) {
            $this->api->deleteMessage($chatId, $messageId);
            return true;
        }
        if (isset($msg['new_chat_title']) && $this->settings->isFeatureEnabled($chatId, 'clean_title_service_msg')) {
            $this->api->deleteMessage($chatId, $messageId);
            return true;
        }
        if ((isset($msg['new_chat_photo']) || isset($msg['delete_chat_photo'])) && $this->settings->isFeatureEnabled($chatId, 'clean_photo_service_msg')) {
            $this->api->deleteMessage($chatId, $messageId);
            return true;
        }
        return false;
    }

    private function checkFlood(int $chatId, int $userId, int $messageId): bool
    {
        if (!$this->settings->isFeatureEnabled($chatId, 'anti_flood_enabled')) {
            return false;
        }

        $cfg = $this->settings->getSettings($chatId);
        $limit = max(2, (int) ($cfg['flood_limit'] ?? 5));
        $windowSec = max(2, (int) ($cfg['flood_window_sec'] ?? 5));
        $floodMode = (string) ($cfg['flood_mode'] ?? 'tmute');
        $floodDuration = max(30, (int) ($cfg['flood_duration_sec'] ?? 600));
        $now = time();

        $row = Connection::fetchOne(
            'SELECT msg_count, window_start FROM flood_counters WHERE chat_id = ? AND user_id = ?',
            [$chatId, $userId]
        );

        if ($row === null || ($now - (int) $row['window_start']) >= $windowSec) {
            Connection::execute(
                'INSERT INTO flood_counters (chat_id, user_id, msg_count, window_start)
                 VALUES (?, ?, 1, ?)
                 ON DUPLICATE KEY UPDATE msg_count = 1, window_start = VALUES(window_start)',
                [$chatId, $userId, $now]
            );
            return false;
        }

        $next = ((int) $row['msg_count']) + 1;
        Connection::execute(
            'UPDATE flood_counters SET msg_count = ? WHERE chat_id = ? AND user_id = ?',
            [$next, $chatId, $userId]
        );

        if ($next <= $limit) {
            return false;
        }

        if ($this->settings->isFeatureEnabled($chatId, 'anti_flood_delete_burst')) {
            $this->api->deleteMessage($chatId, $messageId);
        }

        $reason = 'Anti-Flood';
        match ($floodMode) {
            'ban' => $this->moderation->banUser($chatId, $userId, 0, $reason),
            'tban' => $this->moderation->banUser($chatId, $userId, 0, $reason, $floodDuration),
            'kick' => $this->moderation->kickUser($chatId, $userId, 0, $reason),
            'warn' => $this->moderation->warnUser($chatId, $userId, 0, $reason),
            'mute' => $this->moderation->muteUser($chatId, $userId, 0, $reason),
            default => $this->moderation->muteUser($chatId, $userId, 0, $reason, $floodDuration),
        };

        return true;
    }

    /**
     * @param array<string, mixed> $msg
     */
    private function detectMediaOrForwardLock(int $chatId, array $msg, string $text): ?string
    {
        // Forward checks
        $isForwarded = isset($msg['forward_origin']) || isset($msg['forward_from']) || isset($msg['forward_from_chat']) || isset($msg['forward_sender_name']);
        if ($isForwarded) {
            if ($this->settings->isLocked($chatId, 'forward')) {
                return 'lock_forward';
            }
            $originType = $msg['forward_origin']['type'] ?? '';
            if (($originType === 'channel' || isset($msg['forward_from_chat'])) && $this->settings->isLocked($chatId, 'forward_channel')) {
                $fwdChatId = (int) ($msg['forward_origin']['chat']['id'] ?? $msg['forward_from_chat']['id'] ?? 0);
                if (!$this->isAllowlisted($chatId, 'channel', (string) $fwdChatId)) {
                    return 'lock_forward_channel';
                }
            }
            if (($originType === 'user' || isset($msg['forward_from'])) && $this->settings->isLocked($chatId, 'forward_user')) {
                return 'lock_forward_user';
            }
            if (($originType === 'hidden_user' || isset($msg['forward_sender_name'])) && $this->settings->isLocked($chatId, 'forward_hidden')) {
                return 'lock_forward_hidden';
            }
            if (!empty($msg['forward_from']['is_bot']) && $this->settings->isLocked($chatId, 'forward_bot')) {
                return 'lock_forward_bot';
            }
        }

        if (isset($msg['via_bot']) && $this->settings->isLocked($chatId, 'inline_bot')) {
            $botUsername = strtolower((string) ($msg['via_bot']['username'] ?? ''));
            if (!$this->isAllowlisted($chatId, 'bot', $botUsername)) {
                return 'lock_via_bot';
            }
        }

        if (isset($msg['external_reply']) && $this->settings->isLocked($chatId, 'external_reply')) {
            return 'lock_external_reply';
        }
        if (!empty($msg['quote']) && $this->settings->isLocked($chatId, 'quote_spam')) {
            return 'lock_quote_spam';
        }
        if (isset($msg['sender_chat']) && $this->settings->isLocked($chatId, 'anon_channel')) {
            return 'lock_anon_channel';
        }
        if (!empty($msg['has_media_spoiler']) && $this->settings->isLocked($chatId, 'spoiler')) {
            return 'lock_spoiler';
        }
        if (isset($msg['paid_media']) && $this->settings->isLocked($chatId, 'paid_media')) {
            return 'lock_paid_media';
        }
        if (isset($msg['giveaway']) && $this->settings->isLocked($chatId, 'giveaway')) {
            return 'lock_giveaway';
        }
        if ((isset($msg['boost_added']) || isset($msg['chat_boost'])) && $this->settings->isLocked($chatId, 'boost_request')) {
            return 'lock_boost_request';
        }
        if (isset($msg['story']) && $this->settings->isLocked($chatId, 'story')) {
            return 'lock_story';
        }

        if ($this->settings->isLocked($chatId, 'webapp')) {
            if (isset($msg['web_app_data'])) {
                return 'lock_webapp';
            }
            if (!empty($msg['reply_markup']['inline_keyboard']) && is_array($msg['reply_markup']['inline_keyboard'])) {
                foreach ($msg['reply_markup']['inline_keyboard'] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    foreach ($row as $btn) {
                        if (is_array($btn) && isset($btn['web_app'])) {
                            return 'lock_webapp';
                        }
                    }
                }
            }
        }

        if (isset($msg['reply_markup']) && $this->settings->isLocked($chatId, 'reply_markup')) {
            return 'lock_reply_markup';
        }

        $mediaMap = [
            'photo' => 'photo',
            'video' => 'video',
            'audio' => 'audio',
            'voice' => 'voice',
            'video_note' => 'video_note',
            'animation' => 'gif',
            'location' => 'location',
            'venue' => 'location',
            'contact' => 'contact',
            'game' => 'game',
            'dice' => 'dice',
        ];
        foreach ($mediaMap as $field => $lockKey) {
            if (isset($msg[$field]) && $this->settings->isLocked($chatId, $lockKey)) {
                return "lock_{$lockKey}";
            }
        }

        if (isset($msg['poll'])) {
            if ($this->settings->isLocked($chatId, 'poll')) {
                return 'lock_poll';
            }
            if (($msg['poll']['type'] ?? '') === 'quiz' && $this->settings->isLocked($chatId, 'quiz')) {
                return 'lock_quiz';
            }
        }

        if (isset($msg['sticker'])) {
            if ($this->settings->isLocked($chatId, 'sticker')) {
                return 'lock_sticker';
            }
            if (!empty($msg['sticker']['is_animated']) && $this->settings->isLocked($chatId, 'animated_sticker')) {
                return 'lock_animated_sticker';
            }
            if (!empty($msg['sticker']['premium_animation']) && $this->settings->isLocked($chatId, 'premium_sticker')) {
                return 'lock_premium_sticker';
            }
            $senderId = (int) ($msg['from']['id'] ?? 0);
            if ($senderId > 0 && $this->settings->isFeatureEnabled($chatId, 'anti_flood_sticker_burst')) {
                $key = "stkb_{$chatId}_{$senderId}";
                $raw = $this->settings->getBotState($key, '');
                $now = time();
                $cnt = 1;
                if ($raw !== '' && str_contains($raw, ':')) {
                    [$tsStr, $cntStr] = explode(':', $raw, 2);
                    if (($now - (int) $tsStr) <= 8) {
                        $cnt = ((int) $cntStr) + 1;
                    }
                }
                $this->settings->setBotState($key, "{$now}:{$cnt}");
                if ($cnt >= 4) {
                    return 'anti_flood_sticker_burst';
                }
            }
        }

        if (isset($msg['document'])) {
            if ($this->settings->isLocked($chatId, 'document')) {
                return 'lock_document';
            }
            $fileName = strtolower((string) ($msg['document']['file_name'] ?? ''));
            if ($this->settings->isLocked($chatId, 'executables') && preg_match('/\.(apk|exe|bat|cmd|msi|scr|sh|vbs|ps1|dmg|app)$/i', $fileName)) {
                return 'lock_executables';
            }
            if ($this->settings->isLocked($chatId, 'archives') && preg_match('/\.(zip|rar|7z|tar|gz|iso)$/i', $fileName)) {
                return 'lock_archives';
            }
        }

        // Caption link lock specifically on media captions
        if (isset($msg['caption']) && $this->settings->isLocked($chatId, 'caption_links')) {
            $capEntities = is_array($msg['caption_entities'] ?? null) ? $msg['caption_entities'] : [];
            $capUrls = InputValidator::extractUrls((string) $msg['caption'], $capEntities);
            foreach ($capUrls as $url) {
                $domain = InputValidator::extractDomain($url);
                if ($domain === '' || !$this->isAllowlisted($chatId, 'domain', $domain)) {
                    return 'lock_caption_links';
                }
            }
        }

        // Require caption on media
        $hasMedia = isset($msg['photo']) || isset($msg['video']) || isset($msg['document']);
        if ($hasMedia && trim($text) === '' && $this->settings->isLocked($chatId, 'require_caption')) {
            return 'lock_require_caption';
        }

        if (isset($msg['text']) && !$hasMedia && $this->settings->isLocked($chatId, 'text')) {
            return 'lock_text';
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $entities
     * @param array<string, mixed> $msg
     */
    private function detectTextViolation(int $chatId, string $text, array $entities, array $msg, bool $isEdited = false): ?string
    {
        if ($text === '') {
            return null;
        }

        $cfg = $this->settings->getSettings($chatId);
        $maxLen = (int) ($cfg['max_message_length'] ?? 4096);
        if ($this->settings->isFeatureEnabled($chatId, 'max_message_length_guard') && mb_strlen($text, 'UTF-8') > $maxLen) {
            return 'max_message_length';
        }

        $openShield = $this->settings->isFeatureEnabled($chatId, 'open_chat_shield_mode');
        $checkLinksOnThisMsg = !$isEdited || $this->settings->isFeatureEnabled($chatId, 'anti_edit_link_bypass');

        if ($checkLinksOnThisMsg) {
            // Dedicated Telegram Channel Link Blocker (t.me/channel, t.me/s/channel, t.me/+, tg://)
            if ($this->settings->isLocked($chatId, 'tg_channel_links') || $openShield) {
                $tgLink = ProfanityLibrary::containsTelegramChannelLink($text, $entities);
                if ($tgLink !== null) {
                    $domain = InputValidator::extractDomain($tgLink);
                    if ($domain === '' || !$this->isAllowlisted($chatId, 'domain', $domain)) {
                        return 'anti_tg_channel_link';
                    }
                }
            }

            // URL / Link checks
            $urls = InputValidator::extractUrls($text, $entities);
            if ($urls !== []) {
                foreach ($urls as $url) {
                    $domain = InputValidator::extractDomain($url);
                    if ($domain !== '' && $this->isAllowlisted($chatId, 'domain', $domain)) {
                        continue;
                    }
                    if ($this->settings->isLocked($chatId, 'links') || $openShield) {
                        return 'anti_link';
                    }
                    if ($this->settings->isLocked($chatId, 'invites') && preg_match('/(t\.me\/(\+|joinchat)|chat\.whatsapp\.com|discord\.gg)/i', $url)) {
                        return 'anti_invite_link';
                    }
                    if ($this->settings->isLocked($chatId, 'boost_request') && preg_match('/t\.me\/(?:boost|\?boost)/i', $url)) {
                        return 'lock_boost_request';
                    }
                    if ($this->settings->isLocked($chatId, 'tg_links') && preg_match('/(t\.me|telegram\.me|telegram\.dog|tg:\/\/)/i', $url)) {
                        return 'anti_telegram_link';
                    }
                    if ($this->settings->isLocked($chatId, 'shorteners') && in_array($domain, self::SHORTENER_DOMAINS, true)) {
                        return 'anti_shortener';
                    }
                    if ($this->settings->isLocked($chatId, 'ip_links') && preg_match('/^\d{1,3}(\.\d{1,3}){3}$/', $domain)) {
                        return 'anti_ip_link';
                    }
                    if ($this->settings->isLocked($chatId, 'punycode') && str_contains($domain, 'xn--')) {
                        return 'anti_punycode';
                    }
                    if (
                        $this->settings->isLocked($chatId, 'phishing')
                        && preg_match('/(telegr[a4]m|t[e3]legram|wa11et|metamask|binance|airdrop|verify-login|claim-prize)/i', $domain . ' ' . $url)
                        && !in_array($domain, ['telegram.org', 't.me', 'telegram.me'], true)
                    ) {
                        return 'anti_phishing_domain';
                    }
                }
            }

            // Obfuscated URL e.g. site [dot] com
            if ($this->settings->isLocked($chatId, 'obfuscated_urls') && preg_match('/[a-z0-9-]+\s*(\[\s*dot\s*\]|\(\s*dot\s*\)|\(\.\))\s*[a-z]{2,10}/i', $text)) {
                return 'anti_obfuscated_url';
            }
        }

        // Inline reply_markup web_app or button url spam
        if (!empty($msg['reply_markup']['inline_keyboard'])) {
            if ($this->settings->isLocked($chatId, 'button_urls')) {
                return 'anti_button_url_spam';
            }
        }

        // Entity checks (mentions, hashtags, emails, phones, custom emojis)
        foreach ($entities as $entity) {
            $type = $entity['type'] ?? '';
            if (($type === 'mention' || $type === 'text_mention') && $this->settings->isLocked($chatId, 'mentions')) {
                return 'anti_username_mention';
            }
            if ($type === 'hashtag' && $this->settings->isLocked($chatId, 'hashtags')) {
                return 'anti_hashtag_spam';
            }
            if ($type === 'email' && $this->settings->isLocked($chatId, 'emails')) {
                return 'anti_email_address';
            }
            if ($type === 'phone_number' && $this->settings->isLocked($chatId, 'phones')) {
                return 'anti_phone_number';
            }
            if ($type === 'custom_emoji' && $this->settings->isLocked($chatId, 'custom_emoji')) {
                return 'lock_custom_emoji';
            }
            if ($type === 'text_link' && $this->settings->isLocked($chatId, 'md_links') && $checkLinksOnThisMsg) {
                return 'anti_markdown_link';
            }
        }

        // Channel handle mentions (@channel) not belonging to a known local user or allowlist
        if ($this->settings->isLocked($chatId, 'channel_mentions') && preg_match_all('/@([a-zA-Z0-9_]{4,32})\b/', $text, $hm)) {
            foreach ($hm[1] as $handle) {
                $clean = strtolower($handle);
                if ($this->isAllowlisted($chatId, 'channel', $clean)) {
                    continue;
                }
                $knownUser = Connection::fetchOne('SELECT user_id FROM users WHERE LOWER(username) = ?', [$clean]);
                if ($knownUser === null) {
                    return 'anti_channel_mention';
                }
            }
        }

        // Mentions ending in bot
        if ($this->settings->isLocked($chatId, 'bot_mentions') && preg_match('/@[a-z0-9_]{3,}bot\b/i', $text)) {
            return 'anti_bot_mention';
        }

        // Zalgo combining marks, invisible chars, & RTL overrides
        if ($this->settings->isLocked($chatId, 'zalgo') && preg_match('/\p{Mn}{4,}/u', $text)) {
            return 'anti_zalgo_text';
        }
        if ($this->settings->isLocked($chatId, 'rtl_override') && preg_match('/[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $text)) {
            return 'anti_rtl_override';
        }
        if ($this->settings->isFeatureEnabled($chatId, 'anti_invisible_char_spam') && preg_match('/[\x{200B}-\x{200D}\x{FEFF}\x{2060}\x{180E}\x{034F}]{2,}/u', $text)) {
            return 'anti_invisible_char_spam';
        }
        if ($this->settings->isFeatureEnabled($chatId, 'anti_emoji_flood')) {
            $emojiCount = preg_match_all('/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}]/u', $text);
            if ($emojiCount !== false && $emojiCount > 15) {
                return 'anti_emoji_flood';
            }
        }
        if ($this->settings->isFeatureEnabled($chatId, 'anti_newline_bomb') && substr_count($text, "\n") > 35) {
            return 'anti_newline_bomb';
        }
        if ($this->settings->isLocked($chatId, 'spam_repeat') && preg_match('/(.)\1{14,}/u', $text)) {
            return 'anti_repeated_chars';
        }

        // Crypto / Phishing scam phrases
        if ($this->settings->isLocked($chatId, 'crypto_scam') || $this->settings->isLocked($chatId, 'phishing')) {
            $lower = mb_strtolower($text, 'UTF-8');
            foreach (self::SCAM_KEYWORDS as $kw) {
                if (str_contains($lower, $kw)) {
                    return 'anti_crypto_scam';
                }
            }
        }

        // Multilingual Offensive Language Library (EN, AR, RU, ES, ID, TR, ZH, KO + Leetspeak)
        $checkEn = $this->settings->isFeatureEnabled($chatId, 'profanity_filter_en') || $openShield;
        $checkAr = $this->settings->isFeatureEnabled($chatId, 'profanity_filter_ar') || $openShield;
        $checkMulti = $this->settings->isFeatureEnabled($chatId, 'profanity_filter_multi') || $openShield;
        $checkLeet = $this->settings->isFeatureEnabled($chatId, 'profanity_leetspeak_guard') || $openShield;

        if ($checkEn || $checkAr || $checkMulti) {
            if (ProfanityLibrary::containsOffensiveLanguage($text, $checkEn, $checkAr, $checkMulti, $checkLeet) !== null) {
                return 'profanity_filter';
            }
        }

        // All caps spam
        if ($this->settings->isFeatureEnabled($chatId, 'anti_all_caps_spam') && mb_strlen($text, 'UTF-8') >= 20) {
            $letters = preg_replace('/[^a-zA-Z]/', '', $text) ?? '';
            if (strlen($letters) >= 16 && $letters === strtoupper($letters)) {
                return 'anti_all_caps_spam';
            }
        }

        // Script & spam modes
        if ($this->settings->isFeatureEnabled($chatId, 'anti_arabic_spam_mode')) {
            $arCnt = preg_match_all('/\p{Arabic}/u', $text);
            if ($arCnt !== false && $arCnt >= 5) {
                return 'anti_arabic_spam_mode';
            }
        }
        if ($this->settings->isFeatureEnabled($chatId, 'anti_cyrillic_spam_mode')) {
            $cyCnt = preg_match_all('/\p{Cyrillic}/u', $text);
            if ($cyCnt !== false && $cyCnt >= 5) {
                return 'anti_cyrillic_spam_mode';
            }
        }
        if ($this->settings->isFeatureEnabled($chatId, 'anti_cjk_spam_mode')) {
            $cjkCnt = preg_match_all('/[\p{Han}\p{Hangul}\p{Hiragana}\p{Katakana}]/u', $text);
            if ($cjkCnt !== false && $cjkCnt >= 5) {
                return 'anti_cjk_spam_mode';
            }
        }
        if ($this->settings->isFeatureEnabled($chatId, 'anti_arabic_only_mode') && !preg_match('/\p{Arabic}/u', $text)) {
            return 'arabic_only_mode';
        }
        if ($this->settings->isFeatureEnabled($chatId, 'anti_latin_only_mode') && preg_match('/[\p{Arabic}\p{Cyrillic}\p{Han}\p{Hangul}]/u', $text)) {
            return 'latin_only_mode';
        }

        return null;
    }

    private function checkBlacklist(int $chatId, int $userId, int $messageId, string $text): bool
    {
        if (!$this->settings->isFeatureEnabled($chatId, 'blocklist_words_enabled')) {
            return false;
        }
        $rows = Connection::fetchAll('SELECT pattern, is_regex, action_mode FROM blacklists WHERE chat_id = ?', [$chatId]);
        $lower = mb_strtolower($text, 'UTF-8');

        foreach ($rows as $row) {
            $pattern = (string) $row['pattern'];
            $matched = !empty($row['is_regex'])
                ? ($this->settings->isFeatureEnabled($chatId, 'blocklist_regex_enabled') && InputValidator::matchSafeRegex($pattern, $text))
                : str_contains($lower, mb_strtolower($pattern, 'UTF-8'));

            if ($matched) {
                $this->api->deleteMessage($chatId, $messageId);
                $action = (string) ($row['action_mode'] ?? 'delete');
                if ($action === 'warn') {
                    $this->moderation->warnUser($chatId, $userId, 0, "Blacklisted term: {$pattern}");
                } elseif ($action === 'mute') {
                    $this->moderation->muteUser($chatId, $userId, 0, "Blacklisted term: {$pattern}", 3600);
                } elseif ($action === 'kick') {
                    $this->moderation->kickUser($chatId, $userId, 0, "Blacklisted term: {$pattern}");
                } elseif ($action === 'ban') {
                    $this->moderation->banUser($chatId, $userId, 0, "Blacklisted term: {$pattern}");
                }
                return true;
            }
        }

        return false;
    }

    private function enforceViolation(int $chatId, int $userId, int $messageId, string $reasonKey): void
    {
        $this->api->deleteMessage($chatId, $messageId);

        $lockRow = Connection::fetchOne(
            'SELECT action_mode FROM chat_locks WHERE chat_id = ? AND lock_key = ?',
            [$chatId, str_replace('lock_', '', $reasonKey)]
        );
        $actionMode = (string) ($lockRow['action_mode'] ?? 'delete');

        if ($actionMode === 'warn') {
            $this->moderation->warnUser($chatId, $userId, 0, $reasonKey);
        } elseif ($actionMode === 'mute') {
            $this->moderation->muteUser($chatId, $userId, 0, $reasonKey, 1800);
        } elseif ($actionMode === 'kick') {
            $this->moderation->kickUser($chatId, $userId, 0, $reasonKey);
        } elseif ($actionMode === 'ban') {
            $this->moderation->banUser($chatId, $userId, 0, $reasonKey);
        }
    }

    private function isAllowlisted(int $chatId, string $type, string $value): bool
    {
        if ($value === '') {
            return false;
        }
        $row = Connection::fetchOne(
            'SELECT id FROM chat_allowlist WHERE chat_id = ? AND allow_type = ? AND LOWER(allow_value) = LOWER(?)',
            [$chatId, $type, $value]
        );
        return $row !== null;
    }

    private function isNightModeActive(int $chatId): bool
    {
        if (!$this->settings->isFeatureEnabled($chatId, 'night_mode_schedule')) {
            return false;
        }
        $cfg = $this->settings->getSettings($chatId);
        $start = (int) ($cfg['night_start_hour'] ?? 23);
        $end = (int) ($cfg['night_end_hour'] ?? 7);
        $tzName = (string) ($cfg['night_timezone'] ?? 'UTC');

        try {
            $tz = new \DateTimeZone($tzName);
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }
        $hour = (int) (new \DateTimeImmutable('now', $tz))->format('G');

        if ($start > $end) {
            return $hour >= $start || $hour < $end;
        }
        return $hour >= $start && $hour < $end;
    }
}
