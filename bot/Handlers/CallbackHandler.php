<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Handlers;

use AegisGuard\Bot\Config\FeatureRegistry;
use AegisGuard\Bot\Database\Connection;
use AegisGuard\Bot\I18n\Translator;
use AegisGuard\Bot\Security\InputValidator;
use AegisGuard\Bot\Security\PermissionService;
use AegisGuard\Bot\Services\AdminRestrictionService;
use AegisGuard\Bot\Services\AutoInteractionService;
use AegisGuard\Bot\Services\CaptchaService;
use AegisGuard\Bot\Services\ChannelGuardService;
use AegisGuard\Bot\Services\ChatSettingsService;
use AegisGuard\Bot\Services\ModerationService;
use AegisGuard\Bot\Telegram\ApiClient;
use AegisGuard\Bot\Telegram\Update;

/**
 * Dispatches all Transparent Inline Button (callback_query) interactions
 * with pure 8-language responses, role checks, and photo-message safe handling.
 */
final class CallbackHandler
{
    public function __construct(
        private readonly ApiClient $api,
        private readonly ChatSettingsService $settings,
        private readonly PermissionService $permissions,
        private readonly ModerationService $moderation,
        private readonly CaptchaService $captcha,
        private readonly ChannelGuardService $channelGuard,
        private readonly AdminRestrictionService $adminRestrict,
        private readonly AdminPanelHandler $adminPanel,
        private readonly Translator $i18n,
        private readonly ?AutoInteractionService $autoInteraction = null
    ) {
    }

    public function handle(Update $update): void
    {
        $cb = $update->callbackQuery;
        if ($cb === null) {
            return;
        }

        $callbackId = (string) ($cb['id'] ?? '');
        $data = (string) ($cb['data'] ?? '');
        $clicker = $cb['from'] ?? [];
        $clickerId = (int) ($clicker['id'] ?? 0);
        $message = $cb['message'] ?? [];
        $displayChatId = (int) ($message['chat']['id'] ?? 0);
        $messageId = (int) ($message['message_id'] ?? 0);
        $isPhoto = !empty($message['photo']);

        if ($clickerId > 0) {
            $this->settings->ensureUser($clicker);
        }

        if ($data === '' || $data === 'noop') {
            $this->api->answerCallbackQuery($callbackId);
            return;
        }

        $parts = explode(':', $data);
        $ns = $parts[0] ?? '';

        if ($ns === 'cap' && ($parts[1] ?? '') === 'ans') {
            $chatId = (int) ($parts[2] ?? 0);
            $targetUserId = (int) ($parts[3] ?? 0);
            $answer = implode(':', array_slice($parts, 4));
            $this->captcha->handleVerificationCallback($callbackId, $chatId, $clickerId, $targetUserId, $answer, $messageId);
            return;
        }

        if ($ns === 'chn' && ($parts[1] ?? '') === 'verify_sub') {
            $chatId = (int) ($parts[2] ?? 0);
            $targetUserId = (int) ($parts[3] ?? 0);
            $lang = $this->settings->getChatLanguage($chatId);
            if ($clickerId !== $targetUserId) {
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'captcha_not_yours'), true);
                return;
            }
            $channels = Connection::fetchAll('SELECT channel_id FROM force_channels WHERE chat_id = ? AND is_active = 1', [$chatId]);
            foreach ($channels as $ch) {
                $res = $this->api->getChatMember((int) $ch['channel_id'], $targetUserId);
                $status = $res['result']['status'] ?? 'left';
                if (!in_array($status, ['creator', 'administrator', 'member', 'restricted'], true)) {
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'force_sub_still_missing'), true);
                    return;
                }
            }
            if ($messageId > 0) {
                $this->api->deleteMessage($displayChatId, $messageId);
            }
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'force_sub_verified'), false);
            return;
        }

        if ($ns === 'rule' && ($parts[1] ?? '') === 'show') {
            $chatId = (int) ($parts[2] ?? 0);
            $lang = $this->settings->getChatLanguage($chatId);
            $row = Connection::fetchOne('SELECT rules_text FROM chats WHERE chat_id = ?', [$chatId]);
            $rules = !empty($row['rules_text']) ? InputValidator::escapeHtml((string) $row['rules_text']) : $this->i18n->get($lang, 'rules_empty');
            $this->api->answerCallbackQuery($callbackId);
            $this->api->sendMessage($displayChatId, "📜 <b>" . $this->i18n->get($lang, 'rules_title') . "</b>\n\n{$rules}");
            return;
        }

        if ($ns === 'mod') {
            $this->handleModerationCallback($callbackId, $parts, $clickerId, $displayChatId, $messageId);
            return;
        }

        if ($ns === 'usr') {
            $this->handleUserCallback($callbackId, $parts, $clicker, $clickerId, $displayChatId, $messageId, $isPhoto);
            return;
        }

        if ($ns === 'botcfg') {
            $this->handleBotConfigCallback($callbackId, $parts, $clickerId, $displayChatId, $messageId, $isPhoto);
            return;
        }

        if ($ns === 'adm') {
            $this->handleAdminCallback($callbackId, $parts, $clickerId, $displayChatId, $messageId, $isPhoto);
            return;
        }

        if ($ns === 'help') {
            $lang = $this->settings->getChatLanguage($displayChatId);
            $section = $parts[1] ?? 'main';
            $this->api->answerCallbackQuery($callbackId);
            $this->sendHelpSection($displayChatId, $messageId, $lang, $section, $isPhoto);
            return;
        }

        $this->api->answerCallbackQuery($callbackId);
    }

    /**
     * @param list<string> $parts
     */
    private function handleModerationCallback(string $callbackId, array $parts, int $clickerId, int $displayChatId, int $messageId): void
    {
        $action = $parts[1] ?? '';
        $chatId = (int) ($parts[2] ?? 0);
        $targetId = (int) ($parts[3] ?? 0);
        $lang = $this->settings->getChatLanguage($chatId);

        if (!$this->permissions->isChatAdmin($chatId, $clickerId)) {
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'err_admin_only'), true);
            return;
        }

        if ($action === 'unwarn') {
            $remaining = $this->moderation->removeLastWarn($chatId, $targetId, $clickerId);
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'toast_warn_removed', ['left' => $remaining]), false);
            $this->api->editMessageText($displayChatId, $messageId, $this->i18n->get($lang, 'msg_warn_removed', [
                'user_id' => $targetId,
                'left' => $remaining,
            ]));
        } elseif ($action === 'ban') {
            $this->moderation->banUser($chatId, $targetId, $clickerId, '');
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'toast_user_banned'), false);
        } elseif ($action === 'unmute') {
            $this->moderation->unmuteUser($chatId, $targetId, $clickerId);
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'toast_user_unmuted'), false);
            $this->api->editMessageText($displayChatId, $messageId, $this->i18n->get($lang, 'msg_user_unmuted', ['user_id' => $targetId]));
        }
    }

    /**
     * @param list<string> $parts
     * @param array<string, mixed> $clicker
     */
    private function handleUserCallback(
        string $callbackId,
        array $parts,
        array $clicker,
        int $clickerId,
        int $displayChatId,
        int $messageId,
        bool $isPhoto
    ): void {
        $action = $parts[1] ?? '';
        $lang = $this->settings->getChatLanguage($displayChatId);

        switch ($action) {
            case 'start':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderStartScreen($displayChatId, $clicker, $messageId, $isPhoto);
                return;

            case 'panel':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderUserControlPanel($displayChatId, $clickerId, $clicker, $messageId, $isPhoto);
                return;

            case 'chats':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderUserManagedChats($displayChatId, $clickerId, $messageId, $isPhoto);
                return;

            case 'lang':
                $targetChatId = (int) ($parts[2] ?? $displayChatId);
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderUserLanguageMenu($displayChatId, $targetChatId, $messageId, $isPhoto);
                return;

            case 'setlang':
                $targetChatId = (int) ($parts[2] ?? $displayChatId);
                $code = $this->i18n->normalizeLang((string) ($parts[3] ?? 'en'));
                $this->settings->setChatLanguage($targetChatId, $code);
                if ($targetChatId !== $clickerId) {
                    $this->settings->setChatLanguage($clickerId, $code);
                }
                $langName = $this->i18n->localizedLanguageName($code, $code);
                $this->api->answerCallbackQuery($callbackId, '🌐 ' . $langName, false);
                $this->adminPanel->renderStartScreen($displayChatId, $clicker, $messageId, $isPhoto);
                return;

            case 'forget':
                Connection::transaction(static function () use ($clickerId): void {
                    Connection::execute('UPDATE users SET username = NULL, first_name = "-", last_name = NULL, afk_reason = NULL WHERE user_id = ?', [$clickerId]);
                    Connection::execute('DELETE FROM admin_connections WHERE user_id = ?', [$clickerId]);
                    Connection::execute('DELETE FROM flood_counters WHERE user_id = ?', [$clickerId]);
                    Connection::execute('DELETE FROM captcha_challenges WHERE user_id = ?', [$clickerId]);
                });
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'user_cache_erased'), true);
                return;

            default:
                $this->api->answerCallbackQuery($callbackId);
                return;
        }
    }

    /**
     * Global Bot Configuration Callbacks — strictly Bot Administrator only.
     *
     * @param list<string> $parts
     */
    private function handleBotConfigCallback(
        string $callbackId,
        array $parts,
        int $clickerId,
        int $displayChatId,
        int $messageId,
        bool $isPhoto
    ): void {
        $lang = $this->settings->getChatLanguage($displayChatId);
        if (!$this->permissions->isSudo($clickerId)) {
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'err_bot_admin_only'), true);
            return;
        }

        $action = $parts[1] ?? 'menu';

        switch ($action) {
            case 'menu':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderBotSettingsMenu($displayChatId, $clickerId, $messageId, $isPhoto);
                return;

            case 'name':
                $this->api->answerCallbackQuery($callbackId);
                Connection::execute(
                    'INSERT INTO admin_connections (user_id, connected_chat_id, active_menu, pending_input_action) VALUES (?, ?, "botcfg", "bot_name")
                     ON DUPLICATE KEY UPDATE active_menu = "botcfg", pending_input_action = "bot_name"',
                    [$clickerId, $displayChatId]
                );
                $this->api->sendMessage($displayChatId, $this->i18n->get($lang, 'bot_name_prompt'));
                return;

            case 'lang':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderBotDefaultLangMenu($displayChatId, $clickerId, $messageId);
                return;

            case 'setlang':
                $code = $this->i18n->normalizeLang((string) ($parts[2] ?? 'en'));
                $this->settings->setBotState('bot_default_lang', $code);
                $langName = $this->i18n->localizedLanguageName($lang, $code);
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'bot_default_lang_updated', ['lang' => $langName]), false);
                $this->adminPanel->renderBotDefaultLangMenu($displayChatId, $clickerId, $messageId);
                return;

            case 'icon':
                $this->api->answerCallbackQuery($callbackId);
                Connection::execute(
                    'INSERT INTO admin_connections (user_id, connected_chat_id, active_menu, pending_input_action) VALUES (?, ?, "botcfg", "bot_icon")
                     ON DUPLICATE KEY UPDATE active_menu = "botcfg", pending_input_action = "bot_icon"',
                    [$clickerId, $displayChatId]
                );
                $this->api->sendMessage($displayChatId, $this->i18n->get($lang, 'bot_icon_prompt'));
                return;

            case 'syncicon':
                $this->settings->setBotState('bot_icon_enabled', '1');
                $fileId = $this->settings->getBotIconFileId($this->api, true);
                if ($fileId !== null) {
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'bot_icon_synced'), true);
                } else {
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'bot_icon_missing'), true);
                }
                $this->adminPanel->renderBotSettingsMenu($displayChatId, $clickerId, $messageId, $isPhoto);
                return;

            case 'togicon':
                $next = !$this->settings->isBotIconEnabled();
                $this->settings->setBotState('bot_icon_enabled', $next ? '1' : '0');
                $stateStr = $this->i18n->get($lang, $next ? 'status_on' : 'status_off');
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'bot_icon_toggled', ['state' => $stateStr]), false);
                $this->adminPanel->renderBotSettingsMenu($displayChatId, $clickerId, $messageId, $isPhoto);
                return;

            default:
                $this->api->answerCallbackQuery($callbackId);
                return;
        }
    }

    /**
     * @param list<string> $parts
     */
    private function handleAdminCallback(
        string $callbackId,
        array $parts,
        int $clickerId,
        int $displayChatId,
        int $messageId,
        bool $isPhoto
    ): void {
        $action = $parts[1] ?? '';

        if ($action === 'close') {
            $this->api->answerCallbackQuery($callbackId);
            if ($messageId > 0) {
                $this->api->deleteMessage($displayChatId, $messageId);
            }
            return;
        }

        if ($action === 'select_chat') {
            $this->api->answerCallbackQuery($callbackId);
            $this->adminPanel->showManagedChatSelector($displayChatId, $clickerId, $messageId, $isPhoto);
            return;
        }

        $targetChatId = (int) ($parts[2] ?? 0);
        $lang = $this->settings->getChatLanguage($targetChatId ?: $displayChatId);

        if ($targetChatId === 0 || !$this->permissions->isChatAdmin($targetChatId, $clickerId)) {
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'err_admin_only'), true);
            return;
        }

        if ($action === 'regself') {
            $role = $this->permissions->isChatCreator($targetChatId, $clickerId) ? 'creator' : 'admin';
            $this->adminRestrict->registerAdmin($targetChatId, $clickerId, $clickerId, $role, '');
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'admin_reg_done'), false);
            $this->adminPanel->renderMainMenu($displayChatId, $targetChatId, $messageId, $clickerId, $isPhoto);
            return;
        }

        if ($this->adminRestrict->requiresRegistration($targetChatId) && !$this->adminRestrict->isAdminRegistered($targetChatId, $clickerId)) {
            $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'admin_reg_toast'), true);
            $this->adminPanel->renderMandatoryRegistrationScreen($displayChatId, $targetChatId, $clickerId, $messageId, $isPhoto);
            return;
        }

        switch ($action) {
            case 'main':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderMainMenu($displayChatId, $targetChatId, $messageId, $clickerId, $isPhoto);
                break;

            case 'sec':
                $this->api->answerCallbackQuery($callbackId);
                $sectionKey = (string) ($parts[3] ?? 'profanity');
                $this->adminPanel->renderSectionMenu($displayChatId, $targetChatId, $sectionKey, $messageId, $clickerId);
                break;

            case 'stog':
                $sectionKey = (string) ($parts[3] ?? 'profanity');
                $featureKey = FeatureRegistry::featureKeyByGlobalIndex((string) ($parts[4] ?? '0'));
                if ($featureKey !== '' && FeatureRegistry::exists($featureKey)) {
                    $next = $this->settings->toggleFeature($targetChatId, $featureKey, $clickerId);
                    $label = $this->i18n->featureLabel($lang, $featureKey);
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, $next ? 'toast_toggled_on' : 'toast_toggled_off', ['name' => $label]), false);
                } else {
                    $this->api->answerCallbackQuery($callbackId);
                }
                $this->adminPanel->renderSectionMenu($displayChatId, $targetChatId, $sectionKey, $messageId, $clickerId);
                break;

            case 'mtog':
                $featureKey = FeatureRegistry::featureKeyByGlobalIndex((string) ($parts[3] ?? '0'));
                if ($featureKey !== '' && FeatureRegistry::exists($featureKey)) {
                    $next = $this->settings->toggleFeature($targetChatId, $featureKey, $clickerId);
                    $label = $this->i18n->featureLabel($lang, $featureKey);
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, $next ? 'toast_toggled_on' : 'toast_toggled_off', ['name' => $label]), false);
                } else {
                    $this->api->answerCallbackQuery($callbackId);
                }
                $this->adminPanel->renderMainMenu($displayChatId, $targetChatId, $messageId, $clickerId, $isPhoto);
                break;

            case 'admrest':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderAdminRestrictionMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'arex':
                $targetAdminId = (int) ($parts[3] ?? 0);
                $durSec = (int) ($parts[4] ?? 0);
                if ($durSec <= 0) {
                    $this->adminRestrict->unrestrictAdminMessages($targetChatId, $targetAdminId, $clickerId);
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'toast_admin_unrestricted'), false);
                } else {
                    $res = $this->adminRestrict->restrictAdminMessages($targetChatId, $targetAdminId, $durSec, $clickerId, '');
                    $toast = !empty($res['ok']) ? $this->i18n->get($lang, 'toast_admin_restricted') : $this->i18n->get($lang, 'err_cannot_restrict_creator');
                    $this->api->answerCallbackQuery($callbackId, $toast, empty($res['ok']));
                }
                $this->adminPanel->renderAdminRestrictionMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'admreg':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderAdminRegistrationMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'regtog':
                $next = $this->settings->toggleFeature($targetChatId, 'mandatory_admin_registration', $clickerId);
                $state = $this->i18n->get($lang, $next ? 'status_on' : 'status_off');
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'toast_reg_toggled', ['state' => $state]), false);
                $this->adminPanel->renderAdminRegistrationMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'regrev':
                $targetAdminId = (int) ($parts[3] ?? 0);
                if (!$this->permissions->isChatCreator($targetChatId, $clickerId) && !$this->permissions->isSudo($clickerId)) {
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'err_creator_only'), true);
                    return;
                }
                $this->adminRestrict->revokeAssignedAdmin($targetChatId, $targetAdminId, $clickerId);
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'toast_admin_revoked'), false);
                $this->adminPanel->renderAdminRegistrationMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'blkmenu':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderBlockUnblockMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'uact':
                $subAct = (string) ($parts[3] ?? 'unban');
                $targetUid = (int) ($parts[4] ?? 0);
                if ($subAct === 'unban') {
                    $this->moderation->unbanUser($targetChatId, $targetUid, $clickerId, true);
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'toast_unbanned'), false);
                } else {
                    $this->moderation->unmuteUser($targetChatId, $targetUid, $clickerId, true);
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'toast_unmuted'), false);
                }
                $this->adminPanel->renderBlockUnblockMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'cats':
                $this->api->answerCallbackQuery($callbackId);
                $page = (int) ($parts[3] ?? 0);
                $this->adminPanel->renderCategoryIndex($displayChatId, $targetChatId, $page, $messageId);
                break;

            case 'cat':
                $this->api->answerCallbackQuery($callbackId);
                $catKey = FeatureRegistry::categoryKeyByIndex((string) ($parts[3] ?? '0'));
                $page = (int) ($parts[4] ?? 0);
                $this->adminPanel->renderCategoryFeatures($displayChatId, $targetChatId, $catKey, $page, $messageId);
                break;

            case 'tog':
                $catKey = FeatureRegistry::categoryKeyByIndex((string) ($parts[3] ?? '0'));
                $page = (int) ($parts[4] ?? 0);
                $featureKey = FeatureRegistry::featureKeyByIndex($catKey, (string) ($parts[5] ?? '0'));
                if ($featureKey !== '' && FeatureRegistry::exists($featureKey)) {
                    $next = $this->settings->toggleFeature($targetChatId, $featureKey, $clickerId);
                    $label = $this->i18n->featureLabel($lang, $featureKey);
                    $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, $next ? 'toast_toggled_on' : 'toast_toggled_off', ['name' => $label]), false);
                } else {
                    $this->api->answerCallbackQuery($callbackId);
                }
                $this->adminPanel->renderCategoryFeatures($displayChatId, $targetChatId, $catKey, $page, $messageId);
                break;

            case 'catall':
                $this->api->answerCallbackQuery($callbackId);
                $catKey = FeatureRegistry::categoryKeyByIndex((string) ($parts[3] ?? '0'));
                $enable = ((int) ($parts[4] ?? 1)) === 1;
                $page = (int) ($parts[5] ?? 0);
                $all = FeatureRegistry::all();
                if (isset($all[$catKey])) {
                    foreach ($all[$catKey]['features'] as $fk => $_) {
                        $this->settings->setFeature($targetChatId, $fk, $enable, $clickerId);
                    }
                }
                $this->adminPanel->renderCategoryFeatures($displayChatId, $targetChatId, $catKey, $page, $messageId);
                break;

            case 'lang':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderLanguageMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'setlang':
                $code = $this->i18n->normalizeLang((string) ($parts[3] ?? 'en'));
                $this->settings->setChatLanguage($targetChatId, $code);
                $this->settings->logAudit($targetChatId, $clickerId, 'lang_changed', ['lang' => $code]);
                $this->api->answerCallbackQuery($callbackId, '🌐 ' . $this->i18n->localizedLanguageName($code, $code), false);
                $this->adminPanel->renderLanguageMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'captcha':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderCaptchaMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'captog':
                $this->api->answerCallbackQuery($callbackId);
                $this->settings->toggleFeature($targetChatId, 'captcha_gate_enabled', $clickerId);
                $this->adminPanel->renderCaptchaMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'capmode':
                $this->api->answerCallbackQuery($callbackId);
                $mode = (string) ($parts[3] ?? 'button');
                if (in_array($mode, ['button', 'math', 'emoji', 'rules', 'quiz', 'join_request'], true)) {
                    $this->settings->updateSettingColumn($targetChatId, 'captcha_mode', $mode);
                }
                $this->adminPanel->renderCaptchaMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'captime':
                $this->api->answerCallbackQuery($callbackId);
                $sec = max(30, min(600, (int) ($parts[3] ?? 120)));
                $this->settings->updateSettingColumn($targetChatId, 'captcha_timeout_sec', $sec);
                $this->adminPanel->renderCaptchaMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'warns':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderWarningsMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'warnlim':
                $this->api->answerCallbackQuery($callbackId);
                $lim = max(1, min(15, (int) ($parts[3] ?? 3)));
                $this->settings->updateSettingColumn($targetChatId, 'warn_limit', $lim);
                $this->adminPanel->renderWarningsMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'warnmode':
                $this->api->answerCallbackQuery($callbackId);
                $mode = (string) ($parts[3] ?? 'mute');
                if (in_array($mode, ['ban', 'kick', 'mute', 'tmute', 'tban', 'softban'], true)) {
                    $this->settings->updateSettingColumn($targetChatId, 'warn_mode', $mode);
                }
                $this->adminPanel->renderWarningsMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'channel':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderChannelGuardMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'chntog':
                $this->api->answerCallbackQuery($callbackId);
                $col = (string) ($parts[3] ?? '');
                $this->channelGuard->toggleGuardFlag($targetChatId, $col);
                $this->adminPanel->renderChannelGuardMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'ai':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderAutoInteractionMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'aiadd':
                $targetSender = (string) ($parts[3] ?? 'all');
                if (!in_array($targetSender, ['users', 'admins', 'all'], true)) {
                    $targetSender = 'all';
                }
                $this->api->answerCallbackQuery($callbackId);
                $pendingKey = "ai_add:{$targetChatId}:{$targetSender}";
                Connection::execute(
                    'INSERT INTO admin_connections (user_id, connected_chat_id, active_menu, pending_input_action) VALUES (?, ?, "ai", ?)
                     ON DUPLICATE KEY UPDATE connected_chat_id = VALUES(connected_chat_id), active_menu = "ai", pending_input_action = VALUES(pending_input_action)',
                    [$clickerId, $targetChatId, $pendingKey]
                );
                $this->api->sendMessage($displayChatId, $this->i18n->get($lang, 'ai_add_prompt'));
                break;

            case 'aitog':
                $ruleId = (int) ($parts[3] ?? 0);
                if ($this->autoInteraction !== null && $ruleId > 0) {
                    $this->autoInteraction->toggleRule($targetChatId, $ruleId);
                }
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'ai_rule_toggled'), false);
                $this->adminPanel->renderAutoInteractionMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'aidel':
                $ruleId = (int) ($parts[3] ?? 0);
                if ($this->autoInteraction !== null && $ruleId > 0) {
                    $this->autoInteraction->deleteRule($targetChatId, $ruleId);
                }
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'ai_rule_deleted'), false);
                $this->adminPanel->renderAutoInteractionMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'presets':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderPresetsMenu($displayChatId, $targetChatId, $messageId);
                break;

            case 'preset':
                $preset = (string) ($parts[3] ?? 'balanced');
                if (in_array($preset, ['strict', 'balanced', 'relaxed'], true)) {
                    $this->settings->applySecurityPreset($targetChatId, $preset, $clickerId);
                }
                $this->api->answerCallbackQuery($callbackId, $this->i18n->get($lang, 'toast_preset_applied'), false);
                $this->adminPanel->renderMainMenu($displayChatId, $targetChatId, $messageId, $clickerId, $isPhoto);
                break;

            case 'stats':
                $this->api->answerCallbackQuery($callbackId);
                $this->adminPanel->renderStatsAndAudit($displayChatId, $targetChatId, $messageId);
                break;
        }
    }

    private function sendHelpSection(int $chatId, int $messageId, string $lang, string $section, bool $isPhoto = false): void
    {
        $text = match ($section) {
            'mod' => $this->i18n->get($lang, 'help_mod'),
            'locks' => $this->i18n->get($lang, 'help_locks'),
            'channel' => $this->i18n->get($lang, 'help_channel'),
            'fed' => $this->i18n->get($lang, 'help_fed'),
            default => $this->i18n->get($lang, 'help_overview', ['total' => FeatureRegistry::countTotal()]),
        };

        $keyboard = array_merge(
            InputValidator::layoutButtons([
                ['text' => '⚖️ ' . $this->i18n->get($lang, 'help_btn_mod'), 'callback_data' => 'help:mod'],
                ['text' => '🔒 ' . $this->i18n->get($lang, 'help_btn_locks'), 'callback_data' => 'help:locks'],
                ['text' => '📡 ' . $this->i18n->get($lang, 'help_btn_channel'), 'callback_data' => 'help:channel'],
                ['text' => '🌐 ' . $this->i18n->get($lang, 'help_btn_fed'), 'callback_data' => 'help:fed'],
            ]),
            InputValidator::layoutRow([
                ['text' => '🔙 ' . $this->i18n->get($lang, 'btn_back'), 'callback_data' => 'usr:start'],
                ['text' => '✖️ ' . $this->i18n->get($lang, 'btn_close'), 'callback_data' => 'adm:close'],
            ])
        );

        if ($isPhoto && $messageId > 0) {
            $this->api->deleteMessage($chatId, $messageId);
            $this->api->sendMessage($chatId, $text, $keyboard);
            return;
        }

        $this->api->editMessageText($chatId, $messageId, $text, $keyboard);
    }
}
