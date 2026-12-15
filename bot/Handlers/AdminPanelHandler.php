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
use AegisGuard\Bot\Services\AutoInteractionService;
use AegisGuard\Bot\Services\ChannelGuardService;
use AegisGuard\Bot\Services\ChatSettingsService;
use AegisGuard\Bot\Telegram\ApiClient;

/**
 * Interactive Transparent Inline Button Control Center:
 * - Role-aware /start screen (Bot Icon above buttons, Username & Language auto-detection,
 *   Admin Panel button ONLY for Bot Administrator, "My Control Panel" for normal users)
 * - Sectioned Settings Navigation with localized feature buttons and a Back button underneath every menu
 * - Global Bot Settings (Bot Name, Default Language, Bot Icon) restricted strictly to Bot Administrator
 * - 100% pure localized UI across all 8 languages (315 features + every label/toast/header)
 */
final class AdminPanelHandler
{
    /**
     * @var array<string, array{icon: string, title_key: string, features: list<string>}>
     */
    public const SECTIONS = [
        'profanity' => [
            'icon' => '🤬',
            'title_key' => 'sec_profanity',
            'features' => [
                'profanity_filter_en',
                'profanity_filter_ar',
                'profanity_filter_multi',
                'profanity_leetspeak_guard',
                'open_chat_shield_mode',
                'blocklist_words_enabled',
                'anti_edit_blacklist_bypass',
                'anti_all_caps_spam',
                'anti_zalgo_text',
                'anti_rtl_override',
            ],
        ],
        'links' => [
            'icon' => '🔗',
            'title_key' => 'sec_links',
            'features' => [
                'anti_link',
                'anti_tg_channel_link',
                'anti_invite_link',
                'anti_telegram_link',
                'anti_shortener',
                'anti_crypto_scam',
                'anti_phishing_domain',
                'anti_username_mention',
                'anti_bot_mention',
                'anti_edit_link_bypass',
            ],
        ],
        'media' => [
            'icon' => '🎬',
            'title_key' => 'sec_media',
            'features' => [
                'lock_forward_all',
                'lock_forward_channel',
                'lock_via_bot',
                'lock_photo',
                'lock_video',
                'lock_sticker',
                'lock_gif',
                'lock_voice',
                'lock_video_note',
                'lock_document',
                'lock_apk_exe',
                'lock_poll',
                'lock_contact',
                'lock_bot_add',
            ],
        ],
        'flood' => [
            'icon' => '🚨',
            'title_key' => 'sec_flood_captcha',
            'features' => [
                'anti_flood_enabled',
                'anti_raid_enabled',
                'emergency_lockdown_mode',
                'night_mode_schedule',
                'captcha_gate_enabled',
                'channel_force_subscribe',
                'max_message_length_guard',
                'anti_repeated_chars',
            ],
        ],
        'admins' => [
            'icon' => '👮',
            'title_key' => 'sec_admin_security',
            'features' => [
                'anti_admin_deletion_guard',
                'anti_unauth_admin_promote',
                'anti_admin_nuke_shield',
                'lock_admin_promote_right',
                'mandatory_admin_registration',
                'admin_timed_msg_lock',
                'protect_admins_from_mod',
                'lock_anon_channel_sender',
            ],
        ],
        'auto' => [
            'icon' => '🤖',
            'title_key' => 'sec_auto_welcome',
            'features' => [
                'auto_interaction_enabled',
                'auto_interact_greetings',
                'auto_interact_rules_assist',
                'auto_interact_thanks',
                'welcome_enabled',
                'goodbye_enabled',
                'clean_join_service_msg',
                'clean_leave_service_msg',
                'clean_bot_commands',
            ],
        ],
    ];

    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly ChannelGuardService $channelGuard,
        private readonly AdminRestrictionService $adminRestrict,
        private readonly Translator $i18n,
        private readonly ?AutoInteractionService $autoInteraction = null
    ) {
    }

    /**
     * Renders the /start screen with Bot Icon (if enabled), dynamic Bot Name,
     * discovered @username, Language button, and role-separated panel button.
     *
     * @param array<string, mixed> $from
     */
    public function renderStartScreen(
        int $chatId,
        array $from,
        ?int $editMessageId = null,
        bool $fromPhoto = false
    ): void {
        $userId = (int) ($from['id'] ?? $chatId);
        $lang = $this->settings->getChatLanguage($chatId);
        $botDisplayName = $this->settings->getBotDisplayName($lang, $this->i18n);
        $botUsername = ltrim(Env::get('BOT_USERNAME', 'AegisGuardBot'), '@');

        if (!empty($from['username'])) {
            $userDisplay = '@' . InputValidator::escapeHtml(ltrim((string) $from['username'], '@'));
        } else {
            $fullName = trim(((string) ($from['first_name'] ?? '')) . ' ' . ((string) ($from['last_name'] ?? '')));
            $userDisplay = InputValidator::userMention($userId, $fullName !== '' ? $fullName : (string) $userId);
        }

        $text = $this->i18n->get($lang, 'start_welcome', [
            'bot_name' => InputValidator::escapeHtml($botDisplayName),
            'user' => $userDisplay,
            'total' => FeatureRegistry::countTotal(),
            'langs' => count(Translator::LANGUAGES),
        ]);

        $isBotAdmin = $this->permissions->isSudo($userId);
        $panelBtn = $isBotAdmin
            ? ['text' => '⚙️ ' . $this->i18n->get($lang, 'btn_admin_panel'), 'callback_data' => 'adm:select_chat']
            : ['text' => '🎛️ ' . $this->i18n->get($lang, 'btn_my_panel'), 'callback_data' => "usr:panel:{$chatId}"];

        $langLabel = Translator::LANGUAGES[$lang]['flag'] . ' ' . $this->i18n->localizedLanguageName($lang, $lang);

        $keyboard = InputValidator::layoutButtons([
            ['text' => '➕ ' . $this->i18n->get($lang, 'btn_add_to_group'), 'url' => "https://t.me/{$botUsername}?startgroup=true"],
            ['text' => '📡 ' . $this->i18n->get($lang, 'btn_add_to_channel'), 'url' => "https://t.me/{$botUsername}?startchannel=true"],
            $panelBtn,
            ['text' => '🌐 ' . $this->i18n->get($lang, 'btn_change_language', ['lang' => $langLabel]), 'callback_data' => "usr:lang:{$chatId}"],
            ['text' => '📖 ' . $this->i18n->get($lang, 'btn_help'), 'callback_data' => 'help:main'],
        ]);

        $iconFileId = $this->settings->getBotIconFileId($this->api);

        if ($editMessageId !== null && $editMessageId > 0) {
            if ($fromPhoto) {
                $res = $this->api->editMessageCaption($chatId, $editMessageId, $text, $keyboard);
                if (!empty($res['ok'])) {
                    return;
                }
            } elseif ($iconFileId !== null) {
                $this->api->deleteMessage($chatId, $editMessageId);
                $photoRes = $this->api->sendPhoto($chatId, $iconFileId, $text, $keyboard);
                if (!empty($photoRes['ok'])) {
                    return;
                }
            } else {
                $res = $this->api->editMessageText($chatId, $editMessageId, $text, $keyboard);
                if (!empty($res['ok'])) {
                    return;
                }
            }
        }

        if ($iconFileId !== null) {
            $photoRes = $this->api->sendPhoto($chatId, $iconFileId, $text, $keyboard);
            if (!empty($photoRes['ok'])) {
                return;
            }
        }

        $this->api->sendMessage($chatId, $text, $keyboard);
    }

    public function openPanel(
        int $currentChatId,
        int $userId,
        bool $isPrivate,
        ?int $targetChatId = null,
        ?int $editMessageId = null,
        bool $fromPhoto = false
    ): void {
        if ($isPrivate && $targetChatId === null) {
            $conn = Connection::fetchOne('SELECT connected_chat_id FROM admin_connections WHERE user_id = ?', [$userId]);
            if ($conn !== null) {
                $targetChatId = (int) $conn['connected_chat_id'];
            }
        }

        if ($isPrivate && ($targetChatId === null || $targetChatId === 0)) {
            $this->showManagedChatSelector($currentChatId, $userId, $editMessageId, $fromPhoto);
            return;
        }

        $chatId = $targetChatId ?? $currentChatId;
        if (!$this->permissions->isChatAdmin($chatId, $userId)) {
            $lang = $this->settings->getChatLanguage($chatId);
            $this->api->sendMessage($currentChatId, $this->i18n->get($lang, 'err_admin_only'));
            return;
        }

        if ($this->adminRestrict->requiresRegistration($chatId) && !$this->adminRestrict->isAdminRegistered($chatId, $userId)) {
            $this->renderMandatoryRegistrationScreen($currentChatId, $chatId, $userId, $editMessageId, $fromPhoto);
            return;
        }

        if ($isPrivate) {
            Connection::execute(
                'INSERT INTO admin_connections (user_id, connected_chat_id, active_menu) VALUES (?, ?, "main")
                 ON DUPLICATE KEY UPDATE connected_chat_id = VALUES(connected_chat_id), active_menu = "main"',
                [$userId, $chatId]
            );
        }

        $this->renderMainMenu($currentChatId, $chatId, $editMessageId, $userId, $fromPhoto);
    }

    public function renderMandatoryRegistrationScreen(
        int $displayChatId,
        int $targetChatId,
        int $userId,
        ?int $editMessageId = null,
        bool $fromPhoto = false
    ): void {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $chat = Connection::fetchOne('SELECT title FROM chats WHERE chat_id = ?', [$targetChatId]);
        $title = InputValidator::escapeHtml((string) ($chat['title'] ?? (string) $targetChatId));

        $text = $this->i18n->get($lang, 'admin_reg_required', [
            'chat' => $title,
            'chat_id' => $targetChatId,
            'user_id' => $userId,
        ]);

        $keyboard = array_merge(
            [[['text' => '📝 ' . $this->i18n->get($lang, 'btn_complete_registration'), 'callback_data' => "adm:regself:{$targetChatId}"]]],
            InputValidator::layoutRow([
                ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => 'usr:start'],
                ['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close'],
            ])
        );

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard, $fromPhoto);
    }

    /**
     * Renders the clean Sectioned Control Hub.
     * Every section leads to focused, pure-language toggle buttons + Back button underneath.
     */
    public function renderMainMenu(
        int $displayChatId,
        int $targetChatId,
        ?int $editMessageId = null,
        int $viewerId = 0,
        bool $fromPhoto = false
    ): void {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $chat = Connection::fetchOne('SELECT title, type FROM chats WHERE chat_id = ?', [$targetChatId]);
        $title = InputValidator::escapeHtml((string) ($chat['title'] ?? (string) $targetChatId));
        $cfg = $this->settings->getSettings($targetChatId);
        $features = $cfg['features'];
        $enabledCount = count(array_filter($features));
        $totalCount = FeatureRegistry::countTotal();
        $botName = $this->settings->getBotDisplayName($lang, $this->i18n);

        $text = $this->i18n->get($lang, 'admin_panel_header', [
            'bot_name' => InputValidator::escapeHtml($botName),
            'chat' => $title,
            'chat_id' => $targetChatId,
            'enabled' => $enabledCount,
            'total' => $totalCount,
            'lang' => Translator::LANGUAGES[$lang]['flag'] . ' ' . $this->i18n->localizedLanguageName($lang, $lang),
        ]);

        $buttons = [
            ['text' => '🤬 ' . $this->i18n->get($lang, 'sec_profanity'), 'callback_data' => "adm:sec:{$targetChatId}:profanity"],
            ['text' => '🔗 ' . $this->i18n->get($lang, 'sec_links'), 'callback_data' => "adm:sec:{$targetChatId}:links"],
            ['text' => '🎬 ' . $this->i18n->get($lang, 'sec_media'), 'callback_data' => "adm:sec:{$targetChatId}:media"],
            ['text' => '🚨 ' . $this->i18n->get($lang, 'sec_flood_captcha'), 'callback_data' => "adm:sec:{$targetChatId}:flood"],
            ['text' => '👮 ' . $this->i18n->get($lang, 'sec_admin_security'), 'callback_data' => "adm:sec:{$targetChatId}:admins"],
            ['text' => '📡 ' . $this->i18n->get($lang, 'sec_channel_guard'), 'callback_data' => "adm:channel:{$targetChatId}"],
            ['text' => '🤖 ' . $this->i18n->get($lang, 'sec_auto_welcome'), 'callback_data' => "adm:sec:{$targetChatId}:auto"],
            ['text' => '🧩 ' . $this->i18n->get($lang, 'btn_captcha'), 'callback_data' => "adm:captcha:{$targetChatId}"],
            ['text' => '⚠️ ' . $this->i18n->get($lang, 'btn_warnings'), 'callback_data' => "adm:warns:{$targetChatId}"],
            ['text' => '🛡️ ' . $this->i18n->get($lang, 'btn_features_hub', ['total' => $totalCount]), 'callback_data' => "adm:cats:{$targetChatId}:0"],
            ['text' => '🌐 ' . $this->i18n->get($lang, 'btn_language'), 'callback_data' => "adm:lang:{$targetChatId}"],
            ['text' => '⚡ ' . $this->i18n->get($lang, 'btn_presets'), 'callback_data' => "adm:presets:{$targetChatId}"],
            ['text' => '📊 ' . $this->i18n->get($lang, 'btn_stats_audit'), 'callback_data' => "adm:stats:{$targetChatId}"],
            ['text' => '🔄 ' . $this->i18n->get($lang, 'btn_switch_chat'), 'callback_data' => 'adm:select_chat'],
        ];

        if ($viewerId > 0 && $this->permissions->isSudo($viewerId)) {
            $buttons[] = ['text' => '⚙️ ' . $this->i18n->get($lang, 'sec_bot_settings'), 'callback_data' => 'botcfg:menu'];
        }

        $keyboard = array_merge(
            InputValidator::layoutButtons($buttons),
            InputValidator::layoutRow([
                ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => 'usr:start'],
                ['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close'],
            ])
        );

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard, $fromPhoto);
    }

    /**
     * Renders a focused settings section with instant ON/OFF buttons + Back button underneath.
     */
    public function renderSectionMenu(
        int $displayChatId,
        int $targetChatId,
        string $sectionKey,
        int $editMessageId,
        int $viewerId = 0
    ): void {
        if (!isset(self::SECTIONS[$sectionKey])) {
            $this->renderMainMenu($displayChatId, $targetChatId, $editMessageId, $viewerId);
            return;
        }

        $section = self::SECTIONS[$sectionKey];
        $lang = $this->settings->getChatLanguage($targetChatId);
        $chat = Connection::fetchOne('SELECT title FROM chats WHERE chat_id = ?', [$targetChatId]);
        $title = InputValidator::escapeHtml((string) ($chat['title'] ?? (string) $targetChatId));
        $cfg = $this->settings->getSettings($targetChatId);
        $features = $cfg['features'];

        $buttons = [];
        foreach ($section['features'] as $fk) {
            if (!FeatureRegistry::exists($fk)) {
                continue;
            }
            $icon = !empty($features[$fk]) ? '✅ ' : '❌ ';
            $label = $this->i18n->featureLabel($lang, $fk);
            $gIdx = FeatureRegistry::globalFeatureIndex($fk);
            $buttons[] = [
                'text' => $icon . $label,
                'callback_data' => "adm:stog:{$targetChatId}:{$sectionKey}:{$gIdx}",
            ];
        }

        if ($sectionKey === 'admins') {
            $buttons[] = ['text' => '🔇 ' . $this->i18n->get($lang, 'btn_adm_mute_mgr'), 'callback_data' => "adm:admrest:{$targetChatId}"];
            $buttons[] = ['text' => '👮 ' . $this->i18n->get($lang, 'btn_adm_reg_mgr'), 'callback_data' => "adm:admreg:{$targetChatId}"];
            $buttons[] = ['text' => '🚫 ' . $this->i18n->get($lang, 'btn_blk_mgr'), 'callback_data' => "adm:blkmenu:{$targetChatId}"];
        } elseif ($sectionKey === 'flood') {
            $buttons[] = ['text' => '🧩 ' . $this->i18n->get($lang, 'btn_captcha'), 'callback_data' => "adm:captcha:{$targetChatId}"];
            $buttons[] = ['text' => '⚠️ ' . $this->i18n->get($lang, 'btn_warnings'), 'callback_data' => "adm:warns:{$targetChatId}"];
        } elseif ($sectionKey === 'auto') {
            $buttons[] = ['text' => '🤖 ' . $this->i18n->get($lang, 'btn_auto_interact_rules'), 'callback_data' => "adm:ai:{$targetChatId}"];
        }

        $keyboard = InputValidator::layoutButtons($buttons);
        $keyboard[] = [
            ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"],
        ];

        $text = $this->i18n->get($lang, 'admin_section_hint', [
            'icon' => $section['icon'],
            'section' => $this->i18n->get($lang, $section['title_key']),
            'chat' => $title,
            'chat_id' => $targetChatId,
        ]);

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderAdminRestrictionMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $restricted = $this->adminRestrict->listRestrictedAdmins($targetChatId);
        $adminsRes = $this->api->getChatAdministrators($targetChatId);
        $admins = $adminsRes['result'] ?? [];

        $lines = [
            $this->i18n->get($lang, 'adm_rest_title', ['count' => count($restricted)]),
        ];
        foreach ($restricted as $r) {
            $name = InputValidator::escapeHtml((string) ($r['first_name'] ?: $r['user_id']));
            $lines[] = "• {$name} (<code>{$r['user_id']}</code>) — <code>{$r['expires_at']}</code>";
        }
        $lines[] = "\n" . $this->i18n->get($lang, 'adm_rest_cmd_hint');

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
                    ['text' => $this->i18n->get($lang, 'btn_unrestrict_admin', ['name' => $name]), 'callback_data' => "adm:arex:{$targetChatId}:{$uid}:0"],
                ];
            } else {
                foreach (InputValidator::layoutRow([
                    ['text' => $this->i18n->get($lang, 'btn_mute_admin_2h', ['name' => $name]), 'callback_data' => "adm:arex:{$targetChatId}:{$uid}:7200"],
                    ['text' => $this->i18n->get($lang, 'btn_mute_admin_1d', ['name' => $name]), 'callback_data' => "adm:arex:{$targetChatId}:{$uid}:86400"],
                    ['text' => $this->i18n->get($lang, 'btn_mute_admin_7d', ['name' => $name]), 'callback_data' => "adm:arex:{$targetChatId}:{$uid}:604800"],
                ]) as $r) {
                    $keyboard[] = $r;
                }
            }
        }

        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:sec:{$targetChatId}:admins"]];
        $this->renderOrEdit($displayChatId, $editMessageId, implode("\n", $lines), $keyboard);
    }

    public function renderAdminRegistrationMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $regRequired = $this->settings->isFeatureEnabled($targetChatId, 'mandatory_admin_registration');
        $registered = $this->adminRestrict->listRegisteredAdmins($targetChatId);

        $lines = [
            $this->i18n->get($lang, 'adm_reg_title', [
                'status' => $this->i18n->get($lang, $regRequired ? 'status_on' : 'status_off'),
                'count' => count($registered),
            ]),
        ];
        foreach (array_slice($registered, 0, 12) as $r) {
            $name = InputValidator::escapeHtml((string) ($r['first_name'] ?: $r['user_id']));
            $lines[] = "• {$name} (<code>{$r['user_id']}</code>) — <b>{$r['role_label']}</b>";
        }
        $lines[] = "\n" . $this->i18n->get($lang, 'adm_reg_cmd_hint');

        $keyboard = [
            [['text' => ($regRequired ? '✅ ' : '❌ ') . $this->i18n->get($lang, 'btn_reg_gate'), 'callback_data' => "adm:regtog:{$targetChatId}"]],
        ];
        foreach (array_slice($registered, 0, 6) as $r) {
            $uid = (int) $r['user_id'];
            $name = mb_substr((string) ($r['first_name'] ?: $uid), 0, 18, 'UTF-8');
            $keyboard[] = [
                ['text' => $this->i18n->get($lang, 'btn_revoke_admin', ['name' => $name]), 'callback_data' => "adm:regrev:{$targetChatId}:{$uid}"],
            ];
        }
        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:sec:{$targetChatId}:admins"]];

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

        $text = $this->i18n->get($lang, 'blk_title', ['count' => count($blocked)]);

        $keyboard = [];
        foreach ($blocked as $row) {
            $uid = (int) $row['user_id'];
            $name = mb_substr((string) ($row['first_name'] ?: $uid), 0, 16, 'UTF-8');
            $type = (string) $row['action_type'];
            $cbAction = in_array($type, ['ban', 'tban'], true) ? 'unban' : 'unmute';
            $keyboard[] = [
                ['text' => $this->i18n->get($lang, 'btn_unblock_item', ['name' => $name]), 'callback_data' => "adm:uact:{$targetChatId}:{$cbAction}:{$uid}"],
            ];
        }
        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:sec:{$targetChatId}:admins"]];

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function showManagedChatSelector(
        int $displayChatId,
        int $userId,
        ?int $editMessageId = null,
        bool $fromPhoto = false
    ): void {
        $lang = $this->settings->getChatLanguage($displayChatId);
        $isBotAdmin = $this->permissions->isSudo($userId);
        $chats = $this->permissions->getManagedChatsForUser($userId);

        $keyboard = [];
        foreach (array_slice($chats, 0, 12) as $ch) {
            $icon = ($ch['type'] ?? '') === 'channel' ? '📡' : '👥';
            $label = $icon . ' ' . mb_substr((string) ($ch['title'] ?: $ch['chat_id']), 0, 32, 'UTF-8');
            $keyboard[] = [
                ['text' => $label, 'callback_data' => 'adm:main:' . $ch['chat_id']],
            ];
        }

        if ($isBotAdmin) {
            $keyboard[] = [
                ['text' => '⚙️ ' . $this->i18n->get($lang, 'sec_bot_settings'), 'callback_data' => 'botcfg:menu'],
            ];
        }

        $backTarget = $isBotAdmin ? 'usr:start' : "usr:panel:{$displayChatId}";
        foreach (InputValidator::layoutRow([
            ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => $backTarget],
            ['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close'],
        ]) as $r) {
            $keyboard[] = $r;
        }

        $text = $chats === []
            ? $this->i18n->get($lang, 'admin_no_chats')
            : $this->i18n->get($lang, 'admin_select_chat');

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard, $fromPhoto);
    }

    /**
     * Global Bot Settings Panel — strictly reserved for Bot Administrator (isSudo).
     */
    public function renderBotSettingsMenu(int $displayChatId, int $userId, int $editMessageId, bool $fromPhoto = false): void
    {
        $lang = $this->settings->getChatLanguage($displayChatId);
        if (!$this->permissions->isSudo($userId)) {
            $this->renderOrEdit($displayChatId, $editMessageId, $this->i18n->get($lang, 'err_bot_admin_only'), [
                [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => 'usr:start']],
            ], $fromPhoto);
            return;
        }

        $botName = $this->settings->getBotDisplayName($lang, $this->i18n);
        $defaultLangCode = $this->settings->getBotDefaultLanguage();
        $defaultLangLabel = Translator::LANGUAGES[$defaultLangCode]['flag'] . ' ' . $this->i18n->localizedLanguageName($lang, $defaultLangCode);
        $iconEnabled = $this->settings->isBotIconEnabled();
        $iconState = $this->i18n->get($lang, $iconEnabled ? 'status_on' : 'status_off');

        $text = $this->i18n->get($lang, 'bot_settings_title', [
            'bot_name' => InputValidator::escapeHtml($botName),
            'default_lang' => $defaultLangLabel,
            'icon_status' => $iconState,
        ]);

        $keyboard = array_merge(
            InputValidator::layoutButtons([
                ['text' => '✏️ ' . $this->i18n->get($lang, 'btn_bot_name'), 'callback_data' => 'botcfg:name'],
                ['text' => '🌐 ' . $this->i18n->get($lang, 'btn_bot_default_lang'), 'callback_data' => 'botcfg:lang'],
                ['text' => '🖼️ ' . $this->i18n->get($lang, 'btn_bot_icon'), 'callback_data' => 'botcfg:icon'],
                ['text' => '🔄 ' . $this->i18n->get($lang, 'btn_sync_bot_icon'), 'callback_data' => 'botcfg:syncicon'],
                ['text' => ($iconEnabled ? '✅ ' : '❌ ') . $this->i18n->get($lang, 'btn_toggle_bot_icon', ['state' => $iconState]), 'callback_data' => 'botcfg:togicon'],
            ]),
            InputValidator::layoutRow([
                ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => 'adm:select_chat'],
                ['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close'],
            ])
        );

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard, $fromPhoto);
    }

    public function renderBotDefaultLangMenu(int $displayChatId, int $userId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($displayChatId);
        if (!$this->permissions->isSudo($userId)) {
            $this->renderOrEdit($displayChatId, $editMessageId, $this->i18n->get($lang, 'err_bot_admin_only'), [
                [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => 'usr:start']],
            ]);
            return;
        }

        $currentDefault = $this->settings->getBotDefaultLanguage();
        $buttons = [];
        foreach (Translator::LANGUAGES as $code => $meta) {
            $check = $code === $currentDefault ? '✅ ' : '';
            $buttons[] = [
                'text' => $check . $meta['flag'] . ' ' . $this->i18n->localizedLanguageName($lang, $code),
                'callback_data' => "botcfg:setlang:{$code}",
            ];
        }
        $keyboard = InputValidator::layoutButtons($buttons);
        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => 'botcfg:menu']];

        $defaultLabel = Translator::LANGUAGES[$currentDefault]['flag'] . ' ' . $this->i18n->localizedLanguageName($lang, $currentDefault);
        $text = $this->i18n->get($lang, 'bot_default_lang_title', ['default_lang' => $defaultLabel]);
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    /**
     * Renders the non-admin User Control Panel ("My Control Panel").
     *
     * @param array<string, mixed> $from
     */
    public function renderUserControlPanel(
        int $displayChatId,
        int $userId,
        array $from = [],
        ?int $editMessageId = null,
        bool $fromPhoto = false
    ): void {
        $lang = $this->settings->getChatLanguage($displayChatId);
        $managed = $this->permissions->getManagedChatsForUser($userId);

        if (!empty($from['username'])) {
            $userDisplay = '@' . InputValidator::escapeHtml(ltrim((string) $from['username'], '@'));
        } else {
            $fullName = trim(((string) ($from['first_name'] ?? '')) . ' ' . ((string) ($from['last_name'] ?? '')));
            $userDisplay = InputValidator::userMention($userId, $fullName !== '' ? $fullName : (string) $userId);
        }

        $langLabel = Translator::LANGUAGES[$lang]['flag'] . ' ' . $this->i18n->localizedLanguageName($lang, $lang);
        $text = $this->i18n->get($lang, 'user_panel_header', [
            'user' => $userDisplay,
            'user_id' => $userId,
            'lang' => $langLabel,
            'chats_count' => count($managed),
        ]);

        $keyboard = array_merge(
            InputValidator::layoutButtons([
                ['text' => '👥 ' . $this->i18n->get($lang, 'btn_my_groups_channels'), 'callback_data' => 'usr:chats'],
                ['text' => '🌐 ' . $this->i18n->get($lang, 'btn_language'), 'callback_data' => "usr:lang:{$displayChatId}"],
                ['text' => '📖 ' . $this->i18n->get($lang, 'btn_help'), 'callback_data' => 'help:main'],
                ['text' => '🗑️ ' . $this->i18n->get($lang, 'btn_erase_my_cache'), 'callback_data' => 'usr:forget'],
            ]),
            InputValidator::layoutRow([
                ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => 'usr:start'],
                ['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close'],
            ])
        );

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard, $fromPhoto);
    }

    public function renderUserManagedChats(int $displayChatId, int $userId, int $editMessageId, bool $fromPhoto = false): void
    {
        $lang = $this->settings->getChatLanguage($displayChatId);
        $chats = $this->permissions->getManagedChatsForUser($userId);

        $keyboard = [];
        foreach (array_slice($chats, 0, 12) as $ch) {
            $icon = ($ch['type'] ?? '') === 'channel' ? '📡' : '👥';
            $label = $icon . ' ' . mb_substr((string) ($ch['title'] ?: $ch['chat_id']), 0, 32, 'UTF-8');
            $keyboard[] = [['text' => $label, 'callback_data' => 'adm:main:' . $ch['chat_id']]];
        }
        $keyboard[] = [
            ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "usr:panel:{$displayChatId}"],
        ];

        $text = $chats === []
            ? $this->i18n->get($lang, 'user_no_managed_chats')
            : $this->i18n->get($lang, 'user_select_chat');

        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard, $fromPhoto);
    }

    public function renderUserLanguageMenu(int $displayChatId, int $targetChatId, int $editMessageId, bool $fromPhoto = false): void
    {
        $currentLang = $this->settings->getChatLanguage($targetChatId);
        $buttons = [];

        foreach (Translator::LANGUAGES as $code => $meta) {
            $check = $code === $currentLang ? '✅ ' : '';
            $buttons[] = [
                'text' => $check . $meta['flag'] . ' ' . $this->i18n->localizedLanguageName($currentLang, $code),
                'callback_data' => "usr:setlang:{$targetChatId}:{$code}",
            ];
        }
        $keyboard = InputValidator::layoutButtons($buttons);
        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($currentLang, 'btn_back'), 'callback_data' => 'usr:start']];

        $text = $this->i18n->get($currentLang, 'admin_choose_language', [
            'langs' => count(Translator::LANGUAGES),
        ]);

        if ($fromPhoto && $editMessageId > 0) {
            $res = $this->api->editMessageCaption($displayChatId, $editMessageId, $text, $keyboard);
            if (!empty($res['ok'])) {
                return;
            }
        }
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard, $fromPhoto);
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
        $buttons = [];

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
            $buttons[] = ['text' => $label, 'callback_data' => "adm:cat:{$targetChatId}:{$catIdx}:0"];
        }
        $keyboard = InputValidator::layoutButtons($buttons);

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
        $buttons = [];

        foreach ($slice as $fk) {
            $on = !empty($cfg['features'][$fk]);
            $icon = $on ? '✅' : '❌';
            $niceName = $this->i18n->featureLabel($lang, $fk);
            $featIdx = FeatureRegistry::featureIndex($catKey, $fk);
            $buttons[] = ['text' => "{$icon} {$niceName}", 'callback_data' => "adm:tog:{$targetChatId}:{$catIdx}:{$page}:{$featIdx}"];
        }
        $keyboard = InputValidator::layoutButtons($buttons);

        foreach (InputValidator::layoutRow([
            ['text' => '✅ ' . $this->i18n->get($lang, 'btn_enable_all'), 'callback_data' => "adm:catall:{$targetChatId}:{$catIdx}:1:{$page}"],
            ['text' => '❌ ' . $this->i18n->get($lang, 'btn_disable_all'), 'callback_data' => "adm:catall:{$targetChatId}:{$catIdx}:0:{$page}"],
        ]) as $r) {
            $keyboard[] = $r;
        }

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
        $buttons = [];

        foreach (Translator::LANGUAGES as $code => $meta) {
            $check = $code === $currentLang ? '✅ ' : '';
            $buttons[] = [
                'text' => $check . $meta['flag'] . ' ' . $this->i18n->localizedLanguageName($currentLang, $code),
                'callback_data' => "adm:setlang:{$targetChatId}:{$code}",
            ];
        }
        $keyboard = InputValidator::layoutButtons($buttons);
        $keyboard[] = [['text' => '🔙 ' . $this->i18n->get($currentLang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]];

        $text = $this->i18n->get($currentLang, 'admin_choose_language', [
            'langs' => count(Translator::LANGUAGES),
        ]);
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
        $modeButtons = [];
        foreach ($modes as $m) {
            $modeButtons[] = [
                'text' => ($mode === $m ? '✅ ' : '') . $this->i18n->get($lang, 'cap_mode_' . $m),
                'callback_data' => "adm:capmode:{$targetChatId}:{$m}",
            ];
        }

        $keyboard = array_merge(
            [[['text' => ($enabled ? '✅ ' : '❌ ') . $this->i18n->get($lang, 'btn_captcha'), 'callback_data' => "adm:captog:{$targetChatId}"]]],
            InputValidator::layoutButtons($modeButtons),
            InputValidator::layoutRow([
                ['text' => ($timeout === 60 ? '✅ ' : '') . $this->i18n->get($lang, 'cap_sec_fmt', ['sec' => 60]), 'callback_data' => "adm:captime:{$targetChatId}:60"],
                ['text' => ($timeout === 120 ? '✅ ' : '') . $this->i18n->get($lang, 'cap_sec_fmt', ['sec' => 120]), 'callback_data' => "adm:captime:{$targetChatId}:120"],
                ['text' => ($timeout === 300 ? '✅ ' : '') . $this->i18n->get($lang, 'cap_sec_fmt', ['sec' => 300]), 'callback_data' => "adm:captime:{$targetChatId}:300"],
            ]),
            [[['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]]]
        );

        $text = $this->i18n->get($lang, 'cap_title', [
            'status' => $this->i18n->get($lang, $enabled ? 'status_on' : 'status_off'),
            'mode' => $this->i18n->get($lang, 'cap_mode_' . $mode),
            'sec' => $timeout,
        ]);
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderWarningsMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $cfg = $this->settings->getSettings($targetChatId);
        $limit = (int) ($cfg['warn_limit'] ?? 3);
        $mode = (string) ($cfg['warn_mode'] ?? 'mute');

        $keyboard = array_merge(
            InputValidator::layoutRow([
                ['text' => ($limit === 2 ? '✅ ' : '') . $this->i18n->get($lang, 'warn_limit_fmt', ['n' => 2]), 'callback_data' => "adm:warnlim:{$targetChatId}:2"],
                ['text' => ($limit === 3 ? '✅ ' : '') . $this->i18n->get($lang, 'warn_limit_fmt', ['n' => 3]), 'callback_data' => "adm:warnlim:{$targetChatId}:3"],
                ['text' => ($limit === 5 ? '✅ ' : '') . $this->i18n->get($lang, 'warn_limit_fmt', ['n' => 5]), 'callback_data' => "adm:warnlim:{$targetChatId}:5"],
            ]),
            InputValidator::layoutButtons([
                ['text' => ($mode === 'mute' ? '✅ ' : '') . $this->i18n->get($lang, 'warn_mode_mute'), 'callback_data' => "adm:warnmode:{$targetChatId}:mute"],
                ['text' => ($mode === 'tmute' ? '✅ ' : '') . $this->i18n->get($lang, 'warn_mode_tmute'), 'callback_data' => "adm:warnmode:{$targetChatId}:tmute"],
                ['text' => ($mode === 'kick' ? '✅ ' : '') . $this->i18n->get($lang, 'warn_mode_kick'), 'callback_data' => "adm:warnmode:{$targetChatId}:kick"],
                ['text' => ($mode === 'ban' ? '✅ ' : '') . $this->i18n->get($lang, 'warn_mode_ban'), 'callback_data' => "adm:warnmode:{$targetChatId}:ban"],
                ['text' => ($mode === 'tban' ? '✅ ' : '') . $this->i18n->get($lang, 'warn_mode_tban'), 'callback_data' => "adm:warnmode:{$targetChatId}:tban"],
                ['text' => ($mode === 'softban' ? '✅ ' : '') . $this->i18n->get($lang, 'warn_mode_softban'), 'callback_data' => "adm:warnmode:{$targetChatId}:softban"],
            ]),
            [[['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"]]]
        );

        $text = $this->i18n->get($lang, 'warn_title', [
            'limit' => $limit,
            'mode' => $this->i18n->get($lang, 'warn_mode_' . $mode),
        ]);
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderChannelGuardMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $guard = $this->channelGuard->getOrCreateGuard($targetChatId);
        $chat = Connection::fetchOne('SELECT title FROM chats WHERE chat_id = ?', [$targetChatId]);
        $title = InputValidator::escapeHtml((string) ($chat['title'] ?? (string) $targetChatId));

        $cols = [
            'anti_admin_deletion',
            'anti_unauth_promote',
            'anti_admin_nuke',
            'anti_duplicate_media',
            'anti_external_forward',
            'auto_footer_enabled',
            'anti_unauthorized_edit',
            'auto_sign_author',
            'protected_content',
        ];

        $buttons = [];
        foreach ($cols as $col) {
            $on = !empty($guard[$col]);
            $label = $this->i18n->get($lang, 'chn_flag_' . $col);
            $buttons[] = ['text' => ($on ? '✅ ' : '❌ ') . $label, 'callback_data' => "adm:chntog:{$targetChatId}:{$col}"];
        }
        $buttons[] = ['text' => '🤖 ' . $this->i18n->get($lang, 'btn_auto_interact_rules'), 'callback_data' => "adm:ai:{$targetChatId}"];
        $buttons[] = ['text' => '📋 ' . $this->i18n->get($lang, 'btn_more_channel_features'), 'callback_data' => "adm:cat:{$targetChatId}:7:0"];

        $keyboard = InputValidator::layoutButtons($buttons);
        $keyboard[] = [
            ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"],
        ];

        $text = $this->i18n->get($lang, 'chn_guard_title', [
            'chat' => $title,
            'chat_id' => $targetChatId,
        ]);
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    public function renderAutoInteractionMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $rules = $this->autoInteraction !== null ? $this->autoInteraction->listRules($targetChatId) : [];

        $lines = [$this->i18n->get($lang, 'ai_menu_title', ['count' => count($rules)])];
        $keyboard = [
            [['text' => $this->i18n->get($lang, 'btn_ai_add_users'), 'callback_data' => "adm:aiadd:{$targetChatId}:users"]],
            [['text' => $this->i18n->get($lang, 'btn_ai_add_admins'), 'callback_data' => "adm:aiadd:{$targetChatId}:admins"]],
            [['text' => $this->i18n->get($lang, 'btn_ai_add_all'), 'callback_data' => "adm:aiadd:{$targetChatId}:all"]],
        ];

        if ($rules === []) {
            $lines[] = '';
            $lines[] = $this->i18n->get($lang, 'ai_empty');
        } else {
            $lines[] = '';
            foreach (array_slice($rules, 0, 10) as $rule) {
                $rid = (int) $rule['id'];
                $target = (string) ($rule['target_sender'] ?? 'all');
                $targetIcon = match ($target) {
                    'users' => '👤',
                    'admins' => '👮',
                    default => '🌐',
                };
                $statusIcon = !empty($rule['is_active']) ? '✅' : '❌';
                $trig = InputValidator::escapeHtml(mb_substr((string) $rule['trigger_pattern'], 0, 22, 'UTF-8'));
                $replyPrev = InputValidator::escapeHtml(mb_substr((string) $rule['reply_text'], 0, 32, 'UTF-8'));
                $targetText = $this->i18n->get($lang, 'ai_target_' . $target);
                $lines[] = "{$statusIcon} {$targetIcon} <b>#{$rid}</b> (<i>{$targetText}</i>): <code>{$trig}</code> → {$replyPrev}";

                foreach (InputValidator::layoutRow([
                    ['text' => "{$statusIcon} {$targetIcon} #{$rid} " . mb_substr((string) $rule['trigger_pattern'], 0, 16, 'UTF-8'), 'callback_data' => "adm:aitog:{$targetChatId}:{$rid}"],
                    ['text' => "🗑️ #{$rid}", 'callback_data' => "adm:aidel:{$targetChatId}:{$rid}"],
                ]) as $r) {
                    $keyboard[] = $r;
                }
            }
        }

        $keyboard[] = [
            ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:sec:{$targetChatId}:auto"],
        ];

        $this->renderOrEdit($displayChatId, $editMessageId, implode("\n", $lines), $keyboard);
    }

    public function renderPresetsMenu(int $displayChatId, int $targetChatId, int $editMessageId): void
    {
        $lang = $this->settings->getChatLanguage($targetChatId);
        $keyboard = [
            [['text' => $this->i18n->get($lang, 'preset_strict_btn'), 'callback_data' => "adm:preset:{$targetChatId}:strict"]],
            [['text' => $this->i18n->get($lang, 'preset_balanced_btn'), 'callback_data' => "adm:preset:{$targetChatId}:balanced"]],
            [['text' => $this->i18n->get($lang, 'preset_relaxed_btn'), 'callback_data' => "adm:preset:{$targetChatId}:relaxed"]],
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
            $logLines[] = "• <code>{$l['created_at']}</code> — <b>" . InputValidator::escapeHtml((string) $l['event_type']) . "</b> (<code>{$l['actor_id']}</code>)";
        }
        $logBlock = $logLines !== [] ? implode("\n", $logLines) : $this->i18n->get($lang, 'stats_no_events');

        $text = $this->i18n->get($lang, 'stats_title', [
            'members' => (int) ($members['cnt'] ?? 0),
            'warns' => (int) ($warns['cnt'] ?? 0),
            'bans' => (int) ($bans['cnt'] ?? 0),
            'events' => $logBlock,
        ]);

        $keyboard = array_merge(
            InputValidator::layoutButtons([
                ['text' => '⚡ ' . $this->i18n->get($lang, 'btn_presets'), 'callback_data' => "adm:presets:{$targetChatId}"],
                ['text' => '🔄 ' . $this->i18n->get($lang, 'btn_switch_chat'), 'callback_data' => 'adm:select_chat'],
            ]),
            InputValidator::layoutRow([
                ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => "adm:main:{$targetChatId}"],
                ['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close'],
            ])
        );
        $this->renderOrEdit($displayChatId, $editMessageId, $text, $keyboard);
    }

    /**
     * @param list<list<array<string, mixed>>> $keyboard
     */
    private function renderOrEdit(int $chatId, ?int $messageId, string $text, array $keyboard, bool $fromPhoto = false): void
    {
        if ($messageId !== null && $messageId > 0) {
            if ($fromPhoto) {
                $this->api->deleteMessage($chatId, $messageId);
                $this->api->sendMessage($chatId, $text, $keyboard !== [] ? $keyboard : null);
                return;
            }
            $res = $this->api->editMessageText($chatId, $messageId, $text, $keyboard);
            if (!empty($res['ok'])) {
                return;
            }
        }
        $this->api->sendMessage($chatId, $text, $keyboard !== [] ? $keyboard : null);
    }
}
