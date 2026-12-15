<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Handlers;

use AegisGuard\Bot\Config\Env;
use AegisGuard\Bot\Config\FeatureRegistry;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Security\PermissionService;
use AegisGuard\Bot\Services\AdminRestrictionService;
use AegisGuard\Bot\Services\ChannelGuardService;
use AegisGuard\Bot\Services\ChatSettingsService;
use AegisGuard\Bot\Telegram\ApiClient;

/**
 * Interactive Transparent Inline Button /admin Panel.
 * Features:
 * - Mandatory Admin Registration Gate & Administrator Assignment
 * - 50-Button Unified Dashboard (25 rows x 2 columns) with instant ON/OFF toggles
 * - Timed Admin Message Restriction Manager (hours/days) & User Block/Unblock controls
 * - Full 310+ Features Hub, 8 Languages, CAPTCHA, Warnings, Channel Guard & Audit Logs
 */
final class AdminPanelHandler
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly ChannelGuardService $channelGuard,
        private readonly AdminRestrictionService $adminRestrict,
        private readonly Translator $i18n
    ) {
    }

    public function openPanel(int $currentChatId, int $userId, bool $isPrivate, ?int $targetChatId = null, ?int $editMessageId = null): void
    {
        if ($isPrivate && $targetChatId === null) {
            $conn = Connection::fetchOne('SELECT connected_chat_id FROM admin_connections WHERE user_id = ?', [$userId]);
            if ($conn !== null) {
                $targetChatId = (int) $conn['connected_chat_id'];
            }
        }

        if ($isPrivate && ($targetChatId === null || $targetChatId === 0)) {
            $this->showManagedChatSelector($currentChatId, $userId, $editMessageId);
            return;
        }

        $chatId = $targetChatId ?? $currentChatId;
        if (!$this->permissions->isChatAdmin($chatId, $userId)) {
            $lang = $this->settings->getChatLanguage($chatId);
            $this->api->sendMessage($currentChatId, $this->i18n->get($lang, 'err_admin_only'));
            return;
        }

        // Enforce Mandatory Admin Registration before entering Admin Panel
        if ($this->adminRestrict->requiresRegistration($chatId) && !$this->adminRestrict->isAdminRegistered($chatId, $userId)) {
            $this->renderMandatoryRegistrationScreen($currentChatId, $chatId, $userId, $editMessageId);
            return;
        }

        if ($isPrivate) {
            Connection::execute(
                'INSERT INTO admin_connections (user_id, connected_chat_id, active_menu) VALUES (?, ?, "main")
                 ON DUPLICATE KEY UPDATE connected_chat_id = VALUES(connected_chat_id), active_menu = "main"',
                [$userId, $chatId]
            );
        }

        $this->renderMainMenu($currentChatId, $chatId, $editMessageId);
    }

    public function renderMandatoryRegistrationScreen(int $displayChatId, int $targetChatId, int $userId, ?int $editMessageId = null): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $chat = Connection::fetchOne('SELECT title FROM chats WHERE chat_id = ?', [$targetChatId]);
        $title = InputValidator::escapeHtml((string) ($chat['title'] ?? (string) $targetChatId));

        $text = $this->i18n->get($lang, 'admin_reg_required', [
            'chat' => $title,
            'chat_id' => $targetChatId,
            'user_id' => $userId,
        ]);

        $keyboard = [
            [['text' => '📝 ' . $this->i18n->get($lang, 'btn_complete_registration'), 'callback_data' => "adm:regself:{$targetChatId}"]],
            [['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close']],
        ];

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    /**
     * Renders the 50-Button Professional Transparent Admin Control Center (25 rows x 2 columns).
     * Every single button performs a distinct function; toggles flip ON/OFF immediately on tap.
     */
    public function renderMainMenu(int $displayChatId, int $targetChatId, ?int $editMessageId = null): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $chat = Connection::fetchOne('SELECT title, type FROM chats WHERE chat_id = ?', [$targetChatId]);
        $title = InputValidator::escapeHtml((string) ($chat['title'] ?? (string) $targetChatId));
        $cfg = $this->settings->getSettings($targetChatId);
        $features = $cfg['features'];
        $enabledCount = count(array_filter($features));
        $totalCount = FeatureRegistry::countTotal();

        $text = $this->i18n->get($lang, 'admin_panel_header', [
            'chat' => $title,
            'chat_id' => $targetChatId,
            'enabled' => $enabledCount,
            'total' => $totalCount,
            'lang' => Translator::LANGUAGES[$lang]['flag'] . ' ' . Translator::LANGUAGES[$lang]['name'],
        ]);

        $t = function (string $featureKey, string $label) use ($targetChatId, $features): array {
            $icon = !empty($features[$featureKey]) ? '✅ ' : '❌ ';
            $gIdx = FeatureRegistry::globalFeatureIndex($featureKey);
            return [
                'text' => $icon . $label,
                'callback_data' => "adm:mtog:{$targetChatId}:{$gIdx}",
            ];
        };

        // 25 rows x 2 columns = 50 distinct transparent buttons
        $keyboard = [
            // Section 1: Offensive Language, Links & Channel Links
            [$t('profanity_filter_multi', 'Block Profanity'), $t('profanity_leetspeak_guard', 'Block Obfuscated')],
            [$t('anti_link', 'Block All Links'), $t('anti_tg_channel_link', 'Block TG Channels')],
            [$t('anti_invite_link', 'Block Invites'), $t('anti_shortener', 'Block Shorteners')],
            [$t('anti_crypto_scam', 'Block Scams'), $t('anti_phishing_domain', 'Block Phishing')],
            [$t('anti_username_mention', 'Block @Mentions'), $t('anti_bot_mention', 'Block Bot Tags')],
            // Section 2: Open Chat & Media Locks
            [$t('open_chat_shield_mode', 'Open Chat Shield'), $t('lock_forward_all', 'Block Forwards')],
            [$t('lock_forward_channel', 'Block Chn Fwds'), $t('lock_via_bot', 'Block Inline Bots')],
            [$t('lock_photo', 'Block Photos'), $t('lock_video', 'Block Videos')],
            [$t('lock_sticker', 'Block Stickers'), $t('lock_gif', 'Block GIFs')],
            [$t('lock_voice', 'Block Voice'), $t('lock_video_note', 'Block VideoMsg')],
            [$t('lock_document', 'Block Files'), $t('lock_apk_exe', 'Block APK/EXE')],
            [$t('lock_poll', 'Block Polls'), $t('lock_contact', 'Block Contacts')],
            // Section 3: Raid, Flood, Lockdown, Night Mode, Bots & Edit Bypass
            [$t('anti_flood_enabled', 'Anti-Flood'), $t('anti_raid_enabled', 'Anti-Raid')],
            [$t('emergency_lockdown_mode', 'Lockdown Mode'), $t('night_mode_schedule', 'Night Mode')],
            [$t('lock_bot_add', 'Block New Bots'), $t('anti_edit_link_bypass', 'Anti-Edit Bypass')],
            [$t('anti_zalgo_text', 'Zalgo/RTL Guard'), $t('anti_all_caps_spam', 'Anti-Caps Spam')],
            // Section 4: Automatic Interaction, Onboarding & Gatekeeping
            [$t('auto_interaction_enabled', 'Auto Interaction'), $t('auto_interact_greetings', 'Auto Greetings')],
            [$t('welcome_enabled', 'Welcome Msg'), $t('goodbye_enabled', 'Goodbye Msg')],
            [$t('clean_join_service_msg', 'Clean Joins'), $t('clean_leave_service_msg', 'Clean Leaves')],
            [$t('captcha_gate_enabled', 'CAPTCHA Gate'), $t('channel_force_subscribe', 'Force Subscribe')],
            // Section 5: Governance, Admin Restrictions, Block/Unblock & Management Modules (10 buttons)
            [
                ['text' => '🔇 Admin Mute (Hrs/Days)', 'callback_data' => "adm:admrest:{$targetChatId}"],
                ['text' => '👮 Admin Reg & Assign', 'callback_data' => "adm:admreg:{$targetChatId}"],
            ],
            [
                ['text' => '🚫 Block / Unblock', 'callback_data' => "adm:blkmenu:{$targetChatId}"],
                ['text' => '⚠️ ' . $this->i18n->get($lang, 'btn_warnings'), 'callback_data' => "adm:warns:{$targetChatId}"],
            ],
            [
                ['text' => '🧩 ' . $this->i18n->get($lang, 'btn_captcha'), 'callback_data' => "adm:captcha:{$targetChatId}"],
                ['text' => '📡 ' . $this->i18n->get($lang, 'btn_channel_guard'), 'callback_data' => "adm:channel:{$targetChatId}"],
            ],
            [
                ['text' => '🌐 ' . $this->i18n->get($lang, 'btn_language'), 'callback_data' => "adm:lang:{$targetChatId}"],
                ['text' => '⚡ ' . $this->i18n->get($lang, 'btn_presets'), 'callback_data' => "adm:presets:{$targetChatId}"],
            ],
            [
                ['text' => '🛡️ ' . $this->i18n->get($lang, 'btn_features_hub'), 'callback_data' => "adm:cats:{$targetChatId}:0"],
                ['text' => '📊 ' . $this->i18n->get($lang, 'btn_stats_audit'), 'callback_data' => "adm:stats:{$targetChatId}"],
            ],
        ];

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderAdminRestrictionMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $restricted = $this->adminRestrict->listRestrictedAdmins($targetChatId);
        $adminsRes = $this->api->getChatAdministrators($targetChatId);
        $admins = $adminsRes['result'] ?? [];

        $lines = [
            "🔇 <b>Administrator Timed Message Restriction</b>",
            "Prevent any administrator from sending messages for X hours or X days.\n",
            "<b>Currently Restricted Admins (" . count($restricted) . "):</b>",
        ];
        foreach ($restricted as $r) {
            $name = InputValidator::escapeHtml((string) ($r['first_name'] ?: $r['user_id']));
            $lines[] = "• {$name} (<code>{$r['user_id']}</code>) — until <code>{$r['expires_at']}</code>";
        }
        $lines[] = "\n<i>Commands:</i> <code>/adminmute @user 6h</code>, <code>/adminmute @user 3d</code>, <code>/adminunmute @user</code>";

        $keyboard = [];
        foreach (array_slice($admins, 0, 8) as $adm) {
            $u = $adm['user'] ?? [];
            $uid = (int) ($u['id'] ?? 0);
            if ($uid === 0 || !empty($u['is_bot']) || ($adm['status'] ?? '') === 'creator') {
                continue;
            }
            $name = mb_substr((string) ($u['first_name'] ?? $uid), 0, 14, 'UTF-8');
            $isRest = $this->adminRestrict->isAdminMessageRestricted($targetChatId, $uid);
            if ($isRest) {
                $keyboard[] = [
                    ['text' => "🔊 Unrestrict {$name}", 'callback_data' => "adm:arex:{$targetChatId}:{$uid}:0"],
                ];
            } else {
                $keyboard[] = [
                    ['text' => "🔇 {$name} 2h", 'callback_data' => "adm:arex:{$targetChatId}:{$uid}:7200"],
                    ['text' => "🔇 {$name} 1d", 'callback_data' => "adm:arex:{$targetChatId}:{$uid}:86400"],
                    ['text' => "🔇 {$name} 7d", 'callback_data' => "adm:arex:{$targetChatId}:{$uid}:604800"],
                ];
            }
        }

        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]];
        $this->renderOrEdit($displayChatId, $editMessageId, implode("\n", $lines), $keyboard);
    }

    public function renderAdminRegistrationMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $regRequired = $this->settings->isFeatureEnabled($targetChatId, 'mandatory_admin_registration');
        $registered = $this->adminRestrict->listRegisteredAdmins($targetChatId);

        $lines = [
            "👮 <b>Mandatory Admin Registration & Assignment</b>",
            "• Mandatory Registration: <b>" . ($regRequired ? 'ON' : 'OFF') . "</b>",
            "• Registered Admins: <b>" . count($registered) . "</b>\n",
        ];
        foreach (array_slice($registered, 0, 12) as $r) {
            $name = InputValidator::escapeHtml((string) ($r['first_name'] ?: $r['user_id']));
            $lines[] = "• {$name} (<code>{$r['user_id']}</code>) — <b>{$r['role_label']}</b>";
        }
        $lines[] = "\n<i>Commands:</i> <code>/assignadmin @user</code>, <code>/revokeadmin @user</code>";

        $keyboard = [
            [['text' => ($regRequired ? '✅ ' : '❌ ') . 'Mandatory Registration Gate', 'callback_data' => "adm:regtog:{$targetChatId}"]],
        ];
        foreach (array_slice($registered, 0, 6) as $r) {
            $uid = (int) $r['user_id'];
            $name = mb_substr((string) ($r['first_name'] ?: $uid), 0, 18, 'UTF-8');
            $keyboard[] = [
                ['text' => "❌ Revoke {$name}", 'callback_data' => "adm:regrev:{$targetChatId}:{$uid}"],
            ];
        }
        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]];

        $this->renderOrEdit($displayChatId, $editMessageId, implode("\n", $lines), $keyboard);
    }

    public function renderBlockUnblockMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $blocked = Connection::fetchAll(
            "SELECT m.user_id, m.action_type, m.reason, u.first_name
             FROM moderation_actions m
             LEFT JOIN users u ON u.user_id = m.user_id
             WHERE m.chat_id = ? AND m.is_active = 1 AND m.action_type IN ('ban', 'tban', 'mute', 'tmute')
             ORDER BY m.id DESC LIMIT 10",
            [$targetChatId]
        );

        $lines = [
            "🚫 <b>Block & Unblock Control Center</b>",
            "Active Bans & Mutes in this chat: <b>" . count($blocked) . "</b>\n",
            "<i>Commands:</i> <code>/block @user</code>, <code>/unblock @user</code>, <code>/ban</code>, <code>/unban</code>, <code>/mute</code>, <code>/unmute</code>",
        ];

        $keyboard = [];
        foreach ($blocked as $row) {
            $uid = (int) $row['user_id'];
            $name = mb_substr((string) ($row['first_name'] ?: $uid), 0, 16, 'UTF-8');
            $type = (string) $row['action_type'];
            $cbAction = in_array($type, ['ban', 'tban'], true) ? 'unban' : 'unmute';
            $keyboard[] = [
                ['text' => "🔓 Unblock {$name} ({$type})", 'callback_data' => "adm:uact:{$targetChatId}:{$cbAction}:{$uid}"],
            ];
        }
        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]];

        $this->renderOrEdit($displayChatId, $editMessageId, implode("\n", $lines), $keyboard);
    }

    public function showManagedChatSelector(int $displayChatId, int $userId, ?int $editMessageId = null): void
    {
        $lang = $this->settings->getChatLanguage($userId);
        $chats = $this->permissions->getManagedChatsForUser($userId);

        if ($chats === []) {
            $this->renderOrEdit($displayChatId, $editMessageId, $this->i18n->get($lang, 'admin_no_chats'), []);
            return;
        }

        $keyboard = [];
        foreach (array_slice($chats, 0, 12) as $ch) {
            $icon = ($ch['type'] ?? '') === 'channel' ? '📡' : '👥';
            $label = $icon . ' ' . mb_substr((string) ($ch['title'] ?: $ch['chat_id']), 0, 32, 'UTF-8');
            $keyboard[] = [
                ['text' => $label, 'callback_data' => 'adm:main:' . $ch['chat_id']],
            ];
        }
        $keyboard[] = [['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close']];

        $this->renderOrEdit($displayChatId, $editMessageId, $this->i18n->get($lang, 'admin_select_chat'), $keyboard);
    }

    public function renderCategoryIndex(int $displayChatId, int $targetChatId, int $page, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $all = FeatureRegistry::all();
        $keys = array_keys($all);
        $perPage = 8;
        $totalPages = max(1, (int) ceil(count($keys) / $perPage));
        $page = max(0, min($page, $totalPages - 1));
        $slice = array_slice($keys, $page * $perPage, $perPage);

        $cfg = $this->settings->getSettings($targetChatId);
        $keyboard = [];
        $row = [];

        foreach ($slice as $catKey) {
            $cat = $all[$catKey];
            $enabledInCat = 0;
            $totalInCat = count($cat['features']);
            foreach ($cat['features'] as $fk => $_) {
                if (!empty($cfg['features'][$fk])) {
                    $enabledInCat++;
                }
            }
            $catIdx = FeatureRegistry::categoryIndex($catKey);
            $label = $cat['icon'] . ' ' . $this->i18n->get($lang, $cat['title_key']) . " ({$enabledInCat}/{$totalInCat})";
            $row[] = ['text' => $label, 'callback_data' => "adm:cat:{$targetChatId}:{$catIdx}:0"];
            if (count($row) === 2) {
                $keyboard[] = $row;
                $row = [];
            }
        }
        if ($row !== []) {
            $keyboard[] = $row;
        }

        $nav = [];
        if ($page > 0) {
            $nav[] = ['text' => '⬅️', 'callback_data' => "adm:cats:{$targetChatId}:" . ($page - 1)];
        }
        $nav[] = ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"];
        if ($page < $totalPages - 1) {
            $nav[] = ['text' => '➡️', 'callback_data' => "adm:cats:{$targetChatId}:" . ($page + 1)];
        }
        $keyboard[] = $nav;

        $text = $this->i18n->get($lang, 'admin_categories_title', [
            'total' => FeatureRegistry::countTotal(),
            'page' => $page + 1,
            'pages' => $totalPages,
        ]);

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderCategoryFeatures(int $displayChatId, int $targetChatId, string $catKey, int $page, int $editMessageId): void
    {
        $all = FeatureRegistry::all();
        $catKey = FeatureRegistry::categoryKeyByIndex($catKey);
        if (!isset($all[$catKey])) {
            $this->renderCategoryIndex($displayChatId, $targetChatId, 0, $editMessageId);
            return;
        }
        $catIdx = FeatureRegistry::categoryIndex($catKey);
        $lang = $this->settings->getChatLanguage($targetChatId);
        $cat = $all[$catKey];
        $features = $cat['features'];
        $keys = array_keys($features);
        $perPage = 10;
        $totalPages = max(1, (int) ceil(count($keys) / $perPage));
        $page = max(0, min($page, $totalPages - 1));
        $slice = array_slice($keys, $page * $perPage, $perPage);

        $cfg = $this->settings->getSettings($targetChatId);
        $keyboard = [];
        $row = [];

        foreach ($slice as $fk) {
            $on = !empty($cfg['features'][$fk]);
            $icon = $on ? '✅' : '❌';
            $niceName = ucwords(str_replace('_', ' ', $fk));
            $featIdx = FeatureRegistry::featureIndex($catKey, $fk);
            $row[] = ['text' => "{$icon} {$niceName}", 'callback_data' => "adm:tog:{$targetChatId}:{$catIdx}:{$page}:{$featIdx}"];
            if (count($row) === 2) {
                $keyboard[] = $row;
                $row = [];
            }
        }
        if ($row !== []) {
            $keyboard[] = $row;
        }

        $keyboard[] = [
            ['text' => '✅ ' . $this->i18n->get($lang, 'btn_enable_all'), 'callback_data' => "adm:catall:{$targetChatId}:{$catIdx}:1:{$page}"],
            ['text' => '❌ ' . $this->i18n->get($lang, 'btn_disable_all'), 'callback_data' => "adm:catall:{$targetChatId}:{$catIdx}:0:{$page}"],
        ];

        $nav = [];
        if ($page > 0) {
            $nav[] = ['text' => '⬅️', 'callback_data' => "adm:cat:{$targetChatId}:{$catIdx}:" . ($page - 1)];
        }
        $nav[] = ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_categories'), 'callback_data' => "adm:cats:{$targetChatId}:0"];
        if ($page < $totalPages - 1) {
            $nav[] = ['text' => '➡️', 'callback_data' => "adm:cat:{$targetChatId}:{$catIdx}:" . ($page + 1)];
        }
        $keyboard[] = $nav;

        $displayPage = $page + 1;
        $text = $cat['icon'] . ' <b>' . $this->i18n->get($lang, $cat['title_key']) . "</b> ({$displayPage}/{$totalPages})\n"
            . $this->i18n->get($lang, 'admin_toggle_hint');

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderLanguageMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $currentLang = $this->settings->getChatLanguage($targetChatId);
        $keyboard = [];
        $row = [];

        foreach (Translator::LANGUAGES as $code => $meta) {
            $check = $code === $currentLang ? '✅ ' : '';
            $row[] = ['text' => $check . $meta['flag'] . ' ' . $meta['name'], 'callback_data' => "adm:setlang:{$targetChatId}:{$code}"];
            if (count($row) === 2) {
                $keyboard[] = $row;
                $row = [];
            }
        }
        if ($row !== []) {
            $keyboard[] = $row;
        }
        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($currentLang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]];

        $text = $this->i18n->get($currentLang, 'admin_choose_language');
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderCaptchaMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $cfg = $this->settings->getSettings($targetChatId);
        $enabled = !empty($cfg['features']['captcha_gate_enabled']);
        $mode = (string) ($cfg['captcha_mode'] ?? 'button');
        $timeout = (int) ($cfg['captcha_timeout_sec'] ?? 120);

        $modes = ['button', 'math', 'emoji', 'rules', 'quiz', 'join_request'];
        $modeRow1 = [];
        $modeRow2 = [];
        foreach ($modes as $idx => $m) {
            $btn = ['text' => ($mode === $m ? '✅ ' : '') . ucfirst(str_replace('_', ' ', $m)), 'callback_data' => "adm:capmode:{$targetChatId}:{$m}"];
            if ($idx < 3) {
                $modeRow1[] = $btn;
            } else {
                $modeRow2[] = $btn;
            }
        }

        $keyboard = [
            [['text' => ($enabled ? '✅ ' : '❌ ') . 'CAPTCHA Gate', 'callback_data' => "adm:captog:{$targetChatId}"]],
            $modeRow1,
            $modeRow2,
            [
                ['text' => ($timeout === 60 ? '✅ ' : '') . '60s', 'callback_data' => "adm:captime:{$targetChatId}:60"],
                ['text' => ($timeout === 120 ? '✅ ' : '') . '120s', 'callback_data' => "adm:captime:{$targetChatId}:120"],
                ['text' => ($timeout === 300 ? '✅ ' : '') . '300s', 'callback_data' => "adm:captime:{$targetChatId}:300"],
            ],
            [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]],
        ];

        $text = "🧩 <b>CAPTCHA Verification</b>\n• Status: <b>" . ($enabled ? 'ON' : 'OFF') . "</b>\n• Mode: <b>{$mode}</b>\n• Timeout: <b>{$timeout}s</b>";
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderWarningsMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $cfg = $this->settings->getSettings($targetChatId);
        $limit = (int) ($cfg['warn_limit'] ?? 3);
        $mode = (string) ($cfg['warn_mode'] ?? 'mute');

        $keyboard = [
            [
                ['text' => ($limit === 2 ? '✅ ' : '') . '2 Warns', 'callback_data' => "adm:warnlim:{$targetChatId}:2"],
                ['text' => ($limit === 3 ? '✅ ' : '') . '3 Warns', 'callback_data' => "adm:warnlim:{$targetChatId}:3"],
                ['text' => ($limit === 5 ? '✅ ' : '') . '5 Warns', 'callback_data' => "adm:warnlim:{$targetChatId}:5"],
            ],
            [
                ['text' => ($mode === 'mute' ? '✅ ' : '') . 'Mute', 'callback_data' => "adm:warnmode:{$targetChatId}:mute"],
                ['text' => ($mode === 'tmute' ? '✅ ' : '') . 'TempMute', 'callback_data' => "adm:warnmode:{$targetChatId}:tmute"],
                ['text' => ($mode === 'kick' ? '✅ ' : '') . 'Kick', 'callback_data' => "adm:warnmode:{$targetChatId}:kick"],
            ],
            [
                ['text' => ($mode === 'ban' ? '✅ ' : '') . 'Ban', 'callback_data' => "adm:warnmode:{$targetChatId}:ban"],
                ['text' => ($mode === 'tban' ? '✅ ' : '') . 'TempBan', 'callback_data' => "adm:warnmode:{$targetChatId}:tban"],
                ['text' => ($mode === 'softban' ? '✅ ' : '') . 'Softban', 'callback_data' => "adm:warnmode:{$targetChatId}:softban"],
            ],
            [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]],
        ];

        $text = "⚠️ <b>Warning System</b>\n• Limit: <b>{$limit}</b>\n• Action: <b>{$mode}</b>";
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderChannelGuardMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $guard = $this->channelGuard->getOrCreateGuard($targetChatId);

        $flags = [
            'anti_duplicate_media' => 'Anti-Duplicate Media',
            'anti_external_forward' => 'Anti-External Forward',
            'auto_footer_enabled' => 'Auto Footer',
            'anti_unauthorized_edit' => 'Edit Alert Guard',
            'auto_sign_author' => 'Author Signature',
            'protected_content' => 'Protected Content',
        ];

        $keyboard = [];
        $row = [];
        foreach ($flags as $col => $label) {
            $on = !empty($guard[$col]);
            $row[] = ['text' => ($on ? '✅ ' : '❌ ') . $label, 'callback_data' => "adm:chntog:{$targetChatId}:{$col}"];
            if (count($row) === 2) {
                $keyboard[] = $row;
                $row = [];
            }
        }
        if ($row !== []) {
            $keyboard[] = $row;
        }
        $keyboard[] = [
            ['text' => '📋 ' . $this->i18n->get($lang, 'btn_more_channel_features'), 'callback_data' => "adm:cat:{$targetChatId}:7:0"],
            ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"],
        ];

        $text = "📡 <b>Channel & Linked-Chat Protection</b>\nChat ID: <code>{$targetChatId}</code>";
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderPresetsMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $keyboard = [
            [['text' => '🛡️ Strict Fortress (Max Protection)', 'callback_data' => "adm:preset:{$targetChatId}:strict"]],
            [['text' => '⚖️ Balanced Community (Recommended)', 'callback_data' => "adm:preset:{$targetChatId}:balanced"]],
            [['text' => '🌿 Relaxed Open Chat (Scam & Malware Only)', 'callback_data' => "adm:preset:{$targetChatId}:relaxed"]],
            [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]],
        ];
        $this->renderOrEdit($displayChatId, $editMessageId, $this->i18n->get($lang, 'admin_presets_desc'), $keyboard);
    }

    public function renderStatsAndAudit(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $members = Connection::fetchOne('SELECT COUNT(*) AS cnt FROM chat_members WHERE chat_id = ?', [$targetChatId]);
        $warns = Connection::fetchOne('SELECT COUNT(*) AS cnt FROM warnings WHERE chat_id = ? AND is_active = 1', [$targetChatId]);
        $bans = Connection::fetchOne("SELECT COUNT(*) AS cnt FROM moderation_actions WHERE chat_id = ? AND action_type IN ('ban','tban') AND is_active = 1", [$targetChatId]);
        $logs = $this->settings->getRecentAuditLogs($targetChatId, 5);

        $logLines = [];
        foreach ($logs as $l) {
            $logLines[] = "• <code>{$l['created_at']}</code> — <b>" . InputValidator::escapeHtml((string) $l['event_type']) . "</b> (by <code>{$l['actor_id']}</code>)";
        }
        $logBlock = $logLines !== [] ? implode("\n", $logLines) : '• No recent events';

        $text = "📊 <b>Group Analytics & Audit Log</b>\n"
            . "• Tracked Members: <b>" . ($members['cnt'] ?? 0) . "</b>\n"
            . "• Active Warnings: <b>" . ($warns['cnt'] ?? 0) . "</b>\n"
            . "• Active Bans: <b>" . ($bans['cnt'] ?? 0) . "</b>\n\n"
            . "<b>Recent Admin Events:</b>\n{$logBlock}";

        $keyboard = [
            [
                ['text' => '⚡ ' . $this->i18n->get($lang, 'btn_presets'), 'callback_data' => "adm:presets:{$targetChatId}"],
                ['text' => '🔄 ' . $this->i18n->get($lang, 'btn_switch_chat'), 'callback_data' => 'adm:select_chat'],
            ],
            [
                ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"],
                ['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close'],
            ],
        ];
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    /**
     * @param list<list<array<string, mixed>>> $keyboard
     */
    private function renderOrEdit(int $chatId, ?int $messageId, string $text, array $keyboard): void
    {
        if ($messageId !== null && $messageId > 0) {
            $res = $this->api->editMessageText($chatId, $messageId, $text, $keyboard);
            if (!empty($res['ok'])) {
                return;
            }
        }
        $this->api->sendMessage($chatId, $text, $keyboard !== [] ? $keyboard : null);
    }
}
