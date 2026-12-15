<?php

declare(strict_types=1);

namespace AegisGuard\Bot\Config;

/**
 * Master Feature Registry uniting 300+ Telegram Group & Channel Helper capabilities
 * synthesized from top open-source GroupHelper, Rose, GroupButler, TeleGuard, and ChannelGuard ecosystems.
 */
final class FeatureRegistry
{
    /**
     * Returns all 15 feature categories with 20 features each = 300 structured features.
     *
     * @return array<string, array{icon: string, title_key: string, features: array<string, array{default: bool, lock?: string, cmd?: string, admin_only?: bool}>}>
     */
    public static function all(): array
    {
        return [
            'anti_spam' => [
                'icon' => '🛡️',
                'title_key' => 'cat_anti_spam',
                'features' => [
                    'anti_link' => ['default' => true, 'lock' => 'links', 'cmd' => 'lock links'],
                    'anti_invite_link' => ['default' => true, 'lock' => 'invites', 'cmd' => 'lock invites'],
                    'anti_telegram_link' => ['default' => true, 'lock' => 'tg_links', 'cmd' => 'lock tg_links'],
                    'anti_tg_channel_link' => ['default' => true, 'lock' => 'tg_channel_links', 'cmd' => 'lock channel_links'],
                    'anti_shortener' => ['default' => true, 'lock' => 'shorteners', 'cmd' => 'lock shorteners'],
                    'anti_ip_link' => ['default' => true, 'lock' => 'ip_links', 'cmd' => 'lock ip_links'],
                    'anti_obfuscated_url' => ['default' => true, 'lock' => 'obfuscated_urls'],
                    'anti_punycode_domain' => ['default' => true, 'lock' => 'punycode'],
                    'anti_markdown_link' => ['default' => true, 'lock' => 'md_links'],
                    'anti_button_url_spam' => ['default' => true, 'lock' => 'button_urls'],
                    'anti_crypto_scam' => ['default' => true, 'lock' => 'crypto_scam'],
                    'anti_phishing_domain' => ['default' => true, 'lock' => 'phishing'],
                    'anti_username_mention' => ['default' => false, 'lock' => 'mentions', 'cmd' => 'lock mentions'],
                    'anti_bot_mention' => ['default' => true, 'lock' => 'bot_mentions'],
                    'anti_channel_mention' => ['default' => false, 'lock' => 'channel_mentions'],
                    'anti_hashtag_spam' => ['default' => false, 'lock' => 'hashtags', 'cmd' => 'lock hashtags'],
                    'anti_email_address' => ['default' => false, 'lock' => 'emails', 'cmd' => 'lock emails'],
                    'anti_phone_number' => ['default' => false, 'lock' => 'phones', 'cmd' => 'lock phones'],
                    'anti_zalgo_text' => ['default' => true, 'lock' => 'zalgo'],
                    'anti_rtl_override' => ['default' => true, 'lock' => 'rtl_override'],
                    'anti_repeated_chars' => ['default' => true, 'lock' => 'spam_repeat'],
                ],
            ],
            'media_locks' => [
                'icon' => '🔒',
                'title_key' => 'cat_media_locks',
                'features' => [
                    'lock_photo' => ['default' => false, 'lock' => 'photo', 'cmd' => 'lock photo'],
                    'lock_video' => ['default' => false, 'lock' => 'video', 'cmd' => 'lock video'],
                    'lock_audio' => ['default' => false, 'lock' => 'audio', 'cmd' => 'lock audio'],
                    'lock_voice' => ['default' => false, 'lock' => 'voice', 'cmd' => 'lock voice'],
                    'lock_video_note' => ['default' => false, 'lock' => 'video_note', 'cmd' => 'lock video_note'],
                    'lock_document' => ['default' => false, 'lock' => 'document', 'cmd' => 'lock document'],
                    'lock_apk_exe' => ['default' => true, 'lock' => 'executables', 'cmd' => 'lock executables'],
                    'lock_archive' => ['default' => false, 'lock' => 'archives', 'cmd' => 'lock archives'],
                    'lock_sticker' => ['default' => false, 'lock' => 'sticker', 'cmd' => 'lock sticker'],
                    'lock_animated_sticker' => ['default' => false, 'lock' => 'animated_sticker'],
                    'lock_premium_sticker' => ['default' => false, 'lock' => 'premium_sticker'],
                    'lock_custom_emoji' => ['default' => false, 'lock' => 'custom_emoji'],
                    'lock_gif' => ['default' => false, 'lock' => 'gif', 'cmd' => 'lock gif'],
                    'lock_poll' => ['default' => false, 'lock' => 'poll', 'cmd' => 'lock poll'],
                    'lock_quiz' => ['default' => false, 'lock' => 'quiz', 'cmd' => 'lock quiz'],
                    'lock_location' => ['default' => false, 'lock' => 'location', 'cmd' => 'lock location'],
                    'lock_contact' => ['default' => false, 'lock' => 'contact', 'cmd' => 'lock contact'],
                    'lock_game' => ['default' => true, 'lock' => 'game', 'cmd' => 'lock game'],
                    'lock_dice' => ['default' => false, 'lock' => 'dice', 'cmd' => 'lock dice'],
                    'lock_story' => ['default' => false, 'lock' => 'story', 'cmd' => 'lock story'],
                ],
            ],
            'forward_source_locks' => [
                'icon' => '🔁',
                'title_key' => 'cat_forward_locks',
                'features' => [
                    'lock_forward_all' => ['default' => false, 'lock' => 'forward', 'cmd' => 'lock forward'],
                    'lock_forward_channel' => ['default' => true, 'lock' => 'forward_channel', 'cmd' => 'lock forward_channel'],
                    'lock_forward_user' => ['default' => false, 'lock' => 'forward_user'],
                    'lock_forward_bot' => ['default' => true, 'lock' => 'forward_bot'],
                    'lock_forward_hidden' => ['default' => false, 'lock' => 'forward_hidden'],
                    'lock_via_bot' => ['default' => true, 'lock' => 'inline_bot', 'cmd' => 'lock inline'],
                    'lock_external_reply' => ['default' => false, 'lock' => 'external_reply'],
                    'lock_quote_spam' => ['default' => false, 'lock' => 'quote_spam'],
                    'lock_bot_add' => ['default' => true, 'lock' => 'bots', 'cmd' => 'lock bots'],
                    'lock_anon_channel_sender' => ['default' => true, 'lock' => 'anon_channel'],
                    'lock_spoiler_media' => ['default' => false, 'lock' => 'spoiler'],
                    'lock_paid_media' => ['default' => true, 'lock' => 'paid_media'],
                    'lock_giveaway' => ['default' => true, 'lock' => 'giveaway'],
                    'lock_boost_request' => ['default' => false, 'lock' => 'boost_request'],
                    'lock_web_app_button' => ['default' => true, 'lock' => 'webapp'],
                    'lock_reply_keyboard' => ['default' => false, 'lock' => 'reply_markup'],
                    'lock_caption_links' => ['default' => true, 'lock' => 'caption_links'],
                    'lock_media_without_caption' => ['default' => false, 'lock' => 'require_caption'],
                    'lock_all_text' => ['default' => false, 'lock' => 'text', 'cmd' => 'lock text'],
                    'lock_all_messages' => ['default' => false, 'lock' => 'all', 'cmd' => 'lock all'],
                ],
            ],
            'flood_raid_defense' => [
                'icon' => '🚨',
                'title_key' => 'cat_flood_raid',
                'features' => [
                    'anti_flood_enabled' => ['default' => true, 'cmd' => 'antiflood'],
                    'anti_flood_auto_mute' => ['default' => true],
                    'anti_flood_auto_ban' => ['default' => false],
                    'anti_flood_delete_burst' => ['default' => true],
                    'anti_flood_media_group' => ['default' => false],
                    'anti_flood_sticker_burst' => ['default' => true],
                    'anti_raid_enabled' => ['default' => true, 'cmd' => 'antiraid'],
                    'anti_raid_auto_lockdown' => ['default' => true],
                    'anti_raid_auto_kick' => ['default' => true],
                    'anti_raid_revoke_invite' => ['default' => false],
                    'anti_raid_alert_admins' => ['default' => true],
                    'newcomer_media_cooldown' => ['default' => false],
                    'newcomer_link_cooldown' => ['default' => true],
                    'newcomer_forward_cooldown' => ['default' => true],
                    'slow_mode_auto_trigger' => ['default' => false, 'cmd' => 'slowmode'],
                    'night_mode_schedule' => ['default' => false, 'cmd' => 'nightmode'],
                    'night_mode_media_only' => ['default' => false],
                    'night_mode_announce' => ['default' => true],
                    'emergency_lockdown_mode' => ['default' => false, 'cmd' => 'lockdown'],
                    'anti_clone_impersonator' => ['default' => true],
                ],
            ],
            'captcha_verification' => [
                'icon' => '🧩',
                'title_key' => 'cat_captcha',
                'features' => [
                    'captcha_gate_enabled' => ['default' => false, 'cmd' => 'captcha'],
                    'captcha_mode_button' => ['default' => true],
                    'captcha_mode_math' => ['default' => false],
                    'captcha_mode_emoji' => ['default' => false],
                    'captcha_mode_rules' => ['default' => false],
                    'captcha_mode_quiz' => ['default' => false],
                    'captcha_join_request' => ['default' => false],
                    'captcha_restrict_until_pass' => ['default' => true],
                    'captcha_auto_kick_timeout' => ['default' => true],
                    'captcha_auto_ban_repeat_fail' => ['default' => false],
                    'captcha_delete_join_msg' => ['default' => true],
                    'captcha_delete_prompt_after' => ['default' => true],
                    'captcha_max_attempts_3' => ['default' => true],
                    'captcha_welcome_after_pass' => ['default' => true],
                    'captcha_suspicious_name_check' => ['default' => true],
                    'captcha_no_username_check' => ['default' => false],
                    'captcha_rtl_name_check' => ['default' => false],
                    'captcha_bot_name_trap' => ['default' => true],
                    'captcha_manual_admin_verify' => ['default' => true],
                    'captcha_whitelist_returning' => ['default' => true],
                ],
            ],
            'moderation_actions' => [
                'icon' => '⚖️',
                'title_key' => 'cat_moderation',
                'features' => [
                    'cmd_ban_unban' => ['default' => true, 'cmd' => 'ban'],
                    'cmd_temp_ban' => ['default' => true, 'cmd' => 'tban'],
                    'cmd_silent_ban' => ['default' => true, 'cmd' => 'sban'],
                    'cmd_delete_ban' => ['default' => true, 'cmd' => 'dban'],
                    'cmd_kick_user' => ['default' => true, 'cmd' => 'kick'],
                    'cmd_softban' => ['default' => true, 'cmd' => 'softban'],
                    'cmd_mute_unmute' => ['default' => true, 'cmd' => 'mute'],
                    'cmd_temp_mute' => ['default' => true, 'cmd' => 'tmute'],
                    'cmd_silent_mute' => ['default' => true, 'cmd' => 'smute'],
                    'cmd_delete_mute' => ['default' => true, 'cmd' => 'dmute'],
                    'cmd_purge_messages' => ['default' => true, 'cmd' => 'purge'],
                    'cmd_purge_from_reply' => ['default' => true, 'cmd' => 'purgefrom'],
                    'cmd_delete_single' => ['default' => true, 'cmd' => 'del'],
                    'cmd_zombies_clean' => ['default' => true, 'cmd' => 'zombies'],
                    'cmd_ban_by_username' => ['default' => true],
                    'cmd_ban_by_id' => ['default' => true],
                    'auto_unban_expired' => ['default' => true],
                    'auto_unmute_expired' => ['default' => true],
                    'protect_admins_from_mod' => ['default' => true],
                    'mod_action_log_channel' => ['default' => true],
                ],
            ],
            'warning_system' => [
                'icon' => '⚠️',
                'title_key' => 'cat_warnings',
                'features' => [
                    'warn_system_enabled' => ['default' => true, 'cmd' => 'warn'],
                    'warn_silent_mode' => ['default' => true, 'cmd' => 'swarn'],
                    'warn_delete_mode' => ['default' => true, 'cmd' => 'dwarn'],
                    'warn_inline_remove_btn' => ['default' => true],
                    'warn_inline_ban_btn' => ['default' => true],
                    'warn_auto_action_ban' => ['default' => false],
                    'warn_auto_action_mute' => ['default' => true],
                    'warn_auto_action_kick' => ['default' => false],
                    'warn_auto_action_tban' => ['default' => false],
                    'warn_auto_action_tmute' => ['default' => false],
                    'warn_auto_action_softban' => ['default' => false],
                    'warn_reset_after_punish' => ['default' => true],
                    'warn_reason_required' => ['default' => false],
                    'warn_notify_user_pm' => ['default' => false],
                    'warn_history_check' => ['default' => true, 'cmd' => 'warns'],
                    'warn_remove_last' => ['default' => true, 'cmd' => 'unwarn'],
                    'warn_reset_all' => ['default' => true, 'cmd' => 'resetwarns'],
                    'warn_custom_limit' => ['default' => true, 'cmd' => 'setwarnlimit'],
                    'warn_decay_over_time' => ['default' => false],
                    'warn_log_to_audit' => ['default' => true],
                ],
            ],
            'channel_guard' => [
                'icon' => '📡',
                'title_key' => 'cat_channel_guard',
                'features' => [
                    'channel_guard_enabled' => ['default' => true],
                    'channel_auto_footer' => ['default' => false],
                    'channel_author_signature' => ['default' => false],
                    'channel_anti_duplicate_media' => ['default' => true],
                    'channel_anti_stolen_photo' => ['default' => true],
                    'channel_anti_external_forward' => ['default' => true],
                    'channel_anti_unauth_edit' => ['default' => true],
                    'channel_protected_content' => ['default' => false],
                    'channel_auto_delete_timer' => ['default' => false],
                    'channel_post_link_strip' => ['default' => false],
                    'channel_force_subscribe' => ['default' => false, 'cmd' => 'forcejoin'],
                    'channel_force_sub_multi' => ['default' => false],
                    'channel_force_sub_mute' => ['default' => true],
                    'channel_force_sub_btn' => ['default' => true],
                    'channel_linked_auto_pin' => ['default' => false],
                    'channel_linked_anti_comment_spam' => ['default' => true],
                    'channel_linked_first_comment' => ['default' => false],
                    'channel_post_button_append' => ['default' => false],
                    'channel_post_hashtag_append' => ['default' => false],
                    'channel_admin_alert_on_edit' => ['default' => true],
                    'channel_owner_security_alerts' => ['default' => true],
                ],
            ],
            'welcome_onboarding' => [
                'icon' => '👋',
                'title_key' => 'cat_welcome',
                'features' => [
                    'welcome_enabled' => ['default' => false, 'cmd' => 'welcome'],
                    'welcome_custom_text' => ['default' => true, 'cmd' => 'setwelcome'],
                    'welcome_media_support' => ['default' => true],
                    'welcome_inline_buttons' => ['default' => true],
                    'welcome_rules_button' => ['default' => true],
                    'welcome_delete_previous' => ['default' => true],
                    'welcome_auto_delete_timer' => ['default' => false],
                    'welcome_mention_user' => ['default' => true],
                    'welcome_group_vars' => ['default' => true],
                    'goodbye_enabled' => ['default' => false, 'cmd' => 'goodbye'],
                    'goodbye_custom_text' => ['default' => false, 'cmd' => 'setgoodbye'],
                    'clean_join_service_msg' => ['default' => true],
                    'clean_leave_service_msg' => ['default' => true],
                    'clean_pin_service_msg' => ['default' => false],
                    'clean_title_service_msg' => ['default' => false],
                    'clean_photo_service_msg' => ['default' => false],
                    'rules_display_command' => ['default' => true, 'cmd' => 'rules'],
                    'rules_send_in_private' => ['default' => false],
                    'about_group_command' => ['default' => true, 'cmd' => 'about'],
                    'welcome_multi_join_batch' => ['default' => true],
                ],
            ],
            'filters_notes_automation' => [
                'icon' => '⚡',
                'title_key' => 'cat_automation',
                'features' => [
                    'custom_filters_enabled' => ['default' => true, 'cmd' => 'filter'],
                    'filter_regex_support' => ['default' => true],
                    'filter_exact_match' => ['default' => true],
                    'filter_media_reply' => ['default' => true],
                    'filter_inline_buttons' => ['default' => true],
                    'filter_admin_only_mode' => ['default' => false],
                    'hashtag_extra_triggers' => ['default' => true, 'cmd' => 'extra'],
                    'notes_system_enabled' => ['default' => true, 'cmd' => 'note'],
                    'notes_hashtag_get' => ['default' => true],
                    'notes_private_delivery' => ['default' => false],
                    'notes_buttons_support' => ['default' => true],
                    'blocklist_words_enabled' => ['default' => true, 'cmd' => 'blocklist'],
                    'blocklist_regex_enabled' => ['default' => true],
                    'blocklist_action_delete' => ['default' => true],
                    'blocklist_action_warn' => ['default' => false],
                    'blocklist_action_mute' => ['default' => false],
                    'blocklist_action_ban' => ['default' => false],
                    'scheduled_broadcasts' => ['default' => false],
                    'clean_bot_commands' => ['default' => false],
                    'auto_delete_bot_replies' => ['default' => false],
                ],
            ],
            'federations_global' => [
                'icon' => '🌐',
                'title_key' => 'cat_federations',
                'features' => [
                    'fed_create_delete' => ['default' => true, 'cmd' => 'newfed'],
                    'fed_join_leave' => ['default' => true, 'cmd' => 'joinfed'],
                    'fed_promote_demote' => ['default' => true, 'cmd' => 'fpromote'],
                    'fed_ban_unban' => ['default' => true, 'cmd' => 'fban'],
                    'fed_auto_enforce_join' => ['default' => true],
                    'fed_auto_enforce_msg' => ['default' => true],
                    'fed_quiet_mode' => ['default' => false],
                    'fed_reason_log' => ['default' => true],
                    'fed_ban_sync_lookup' => ['default' => true, 'cmd' => 'fbanlist'],
                    'fed_stat_lookup' => ['default' => true, 'cmd' => 'fedstat'],
                    'fed_info_viewer' => ['default' => true, 'cmd' => 'fedinfo'],
                    'fed_admins_list' => ['default' => true, 'cmd' => 'fedadmins'],
                    'fed_log_channel' => ['default' => true],
                    'global_ban_enforce' => ['default' => true, 'cmd' => 'gban'],
                    'global_sudo_admins' => ['default' => true],
                    'global_bot_stats' => ['default' => true],
                    'global_broadcast' => ['default' => true],
                    'cross_group_report_sync' => ['default' => false],
                    'anti_spammer_network' => ['default' => true],
                    'fed_sub_sync' => ['default' => true],
                ],
            ],
            'roles_permissions' => [
                'icon' => '👑',
                'title_key' => 'cat_roles',
                'features' => [
                    'role_owner_hierarchy' => ['default' => true],
                    'role_sudo_hierarchy' => ['default' => true],
                    'role_creator_sync' => ['default' => true],
                    'role_telegram_admin_sync' => ['default' => true],
                    'role_local_moderator' => ['default' => true, 'cmd' => 'mod'],
                    'role_vip_whitelist' => ['default' => true, 'cmd' => 'vip'],
                    'role_admin_promote' => ['default' => true, 'cmd' => 'promote'],
                    'role_admin_demote' => ['default' => true, 'cmd' => 'demote'],
                    'role_custom_admin_title' => ['default' => true, 'cmd' => 'title'],
                    'role_modlist_command' => ['default' => true, 'cmd' => 'modlist'],
                    'role_adminlist_command' => ['default' => true, 'cmd' => 'admins'],
                    'role_anon_admin_support' => ['default' => true],
                    'role_linked_channel_admin' => ['default' => true],
                    'perm_allowlist_domains' => ['default' => true, 'cmd' => 'allowdomain'],
                    'perm_allowlist_channels' => ['default' => true, 'cmd' => 'allowchannel'],
                    'perm_allowlist_bots' => ['default' => true, 'cmd' => 'allowbot'],
                    'perm_command_disable' => ['default' => true, 'cmd' => 'disable'],
                    'perm_command_enable' => ['default' => true, 'cmd' => 'enable'],
                    'perm_admin_only_commands' => ['default' => false],
                    'perm_admin_panel_pm_connect' => ['default' => true, 'cmd' => 'connect'],
                    'mandatory_admin_registration' => ['default' => true],
                    'admin_assignment_enabled' => ['default' => true, 'cmd' => 'assignadmin'],
                    'admin_timed_msg_lock' => ['default' => true, 'cmd' => 'adminmute'],
                    'anti_admin_deletion_guard' => ['default' => true],
                    'anti_unauth_admin_promote' => ['default' => true],
                    'anti_admin_nuke_shield' => ['default' => true],
                    'lock_admin_promote_right' => ['default' => true],
                ],
            ],
            'engagement_community' => [
                'icon' => '🏆',
                'title_key' => 'cat_community',
                'features' => [
                    'reputation_karma_system' => ['default' => true],
                    'reputation_plus_trigger' => ['default' => true],
                    'reputation_minus_trigger' => ['default' => true],
                    'reputation_leaderboard' => ['default' => true, 'cmd' => 'toprep'],
                    'xp_leveling_system' => ['default' => true],
                    'xp_level_up_announce' => ['default' => false],
                    'xp_leaderboard' => ['default' => true, 'cmd' => 'top'],
                    'afk_status_system' => ['default' => true, 'cmd' => 'afk'],
                    'afk_mention_auto_reply' => ['default' => true],
                    'user_report_admin_cmd' => ['default' => true, 'cmd' => 'report'],
                    'at_admin_mention_alert' => ['default' => true],
                    'ticket_queue_system' => ['default' => true, 'cmd' => 'tickets'],
                    'ticket_inline_resolve' => ['default' => true],
                    'poll_creator_cmd' => ['default' => true, 'cmd' => 'poll'],
                    'pin_message_cmd' => ['default' => true, 'cmd' => 'pin'],
                    'unpin_message_cmd' => ['default' => true, 'cmd' => 'unpin'],
                    'unpin_all_cmd' => ['default' => true, 'cmd' => 'unpinall'],
                    'invite_link_cmd' => ['default' => true, 'cmd' => 'link'],
                    'revoke_invite_link_cmd' => ['default' => true, 'cmd' => 'revokelink'],
                    'staff_call_anti_abuse' => ['default' => true],
                    'auto_interaction_enabled' => ['default' => false],
                    'auto_interact_greetings' => ['default' => true],
                    'auto_interact_rules_assist' => ['default' => true],
                    'auto_interact_thanks' => ['default' => true],
                ],
            ],
            'content_quality_ai_guard' => [
                'icon' => '🧠',
                'title_key' => 'cat_content_guard',
                'features' => [
                    'profanity_filter_en' => ['default' => true],
                    'profanity_filter_ar' => ['default' => true],
                    'profanity_filter_multi' => ['default' => true],
                    'profanity_leetspeak_guard' => ['default' => true],
                    'open_chat_shield_mode' => ['default' => false],
                    'max_message_length_guard' => ['default' => true],
                    'anti_all_caps_spam' => ['default' => false],
                    'anti_emoji_flood' => ['default' => false],
                    'anti_newline_bomb' => ['default' => true],
                    'anti_invisible_char_spam' => ['default' => true],
                    'anti_arabic_spam_mode' => ['default' => false],
                    'anti_cyrillic_spam_mode' => ['default' => false],
                    'anti_cjk_spam_mode' => ['default' => false],
                    'anti_latin_only_mode' => ['default' => false],
                    'anti_arabic_only_mode' => ['default' => false],
                    'anti_edit_link_bypass' => ['default' => true],
                    'anti_edit_blacklist_bypass' => ['default' => true],
                    'anti_join_left_spam' => ['default' => true],
                    'anti_bio_link_spam' => ['default' => false],
                    'anti_username_promo' => ['default' => false],
                    'min_account_age_heuristic' => ['default' => false],
                    'suspicious_forward_score' => ['default' => true],
                ],
            ],
            'admin_panel_utilities' => [
                'icon' => '⚙️',
                'title_key' => 'cat_utilities',
                'features' => [
                    'inline_admin_panel' => ['default' => true, 'cmd' => 'admin'],
                    'transparent_button_menus' => ['default' => true],
                    'pm_settings_bridge' => ['default' => true, 'cmd' => 'connect'],
                    'multi_lang_8_packs' => ['default' => true, 'cmd' => 'lang'],
                    'rtl_ltr_auto_formatting' => ['default' => true],
                    'user_info_lookup' => ['default' => true, 'cmd' => 'info'],
                    'chat_id_lookup' => ['default' => true, 'cmd' => 'id'],
                    'chat_stats_dashboard' => ['default' => true, 'cmd' => 'stats'],
                    'audit_log_viewer' => ['default' => true, 'cmd' => 'audit'],
                    'anti_file_upload_guard' => ['default' => true],
                    'domain_privacy_mask' => ['default' => true],
                    'gdpr_forget_me' => ['default' => true, 'cmd' => 'forget'],
                    'bot_ping_latency' => ['default' => true, 'cmd' => 'ping'],
                    'bot_status_health' => ['default' => true, 'cmd' => 'status'],
                    'features_catalog_cmd' => ['default' => true, 'cmd' => 'features'],
                    'quick_preset_strict' => ['default' => false],
                    'quick_preset_balanced' => ['default' => true],
                    'quick_preset_relaxed' => ['default' => false],
                    'webhook_secret_verify' => ['default' => true],
                    'rate_limit_backoff_429' => ['default' => true],
                ],
            ],
        ];
    }

    /**
     * @return array<string, bool>
     */
    public static function defaultFeatureMap(): array
    {
        $map = [];
        foreach (self::all() as $category) {
            foreach ($category['features'] as $featureKey => $meta) {
                $map[$featureKey] = (bool) $meta['default'];
            }
        }
        return $map;
    }

    public static function countTotal(): int
    {
        $total = 0;
        foreach (self::all() as $category) {
            $total += count($category['features']);
        }
        return $total;
    }

    /**
     * @return array<string, string> Map of lock_key => feature_key
     */
    public static function lockKeyToFeatureMap(): array
    {
        $map = [];
        foreach (self::all() as $category) {
            foreach ($category['features'] as $featureKey => $meta) {
                if (isset($meta['lock'])) {
                    $map[$meta['lock']] = $featureKey;
                }
            }
        }
        return $map;
    }

    public static function exists(string $featureKey): bool
    {
        foreach (self::all() as $category) {
            if (isset($category['features'][$featureKey])) {
                return true;
            }
        }
        return false;
    }

    public static function findLockKeyForFeature(string $featureKey): ?string
    {
        foreach (self::all() as $category) {
            if (isset($category['features'][$featureKey]['lock'])) {
                return $category['features'][$featureKey]['lock'];
            }
        }
        return null;
    }

    public static function categoryIndex(string $catKey): int
    {
        $idx = array_search($catKey, array_keys(self::all()), true);
        return $idx === false ? 0 : (int) $idx;
    }

    public static function categoryKeyByIndex(int|string $indexOrKey): string
    {
        $keys = array_keys(self::all());
        if (is_string($indexOrKey) && !ctype_digit($indexOrKey)) {
            return isset(self::all()[$indexOrKey]) ? $indexOrKey : $keys[0];
        }
        $idx = (int) $indexOrKey;
        return $keys[$idx] ?? $keys[0];
    }

    public static function featureIndex(string $catKey, string $featureKey): int
    {
        $all = self::all();
        if (!isset($all[$catKey])) {
            return 0;
        }
        $idx = array_search($featureKey, array_keys($all[$catKey]['features']), true);
        return $idx === false ? 0 : (int) $idx;
    }

    public static function featureKeyByIndex(string $catKey, int|string $indexOrKey): string
    {
        $all = self::all();
        if (!isset($all[$catKey])) {
            return '';
        }
        if (is_string($indexOrKey) && !ctype_digit($indexOrKey)) {
            return isset($all[$catKey]['features'][$indexOrKey]) ? $indexOrKey : '';
        }
        $keys = array_keys($all[$catKey]['features']);
        return $keys[(int) $indexOrKey] ?? '';
    }

    public static function globalFeatureIndex(string $featureKey): int
    {
        $idx = 0;
        foreach (self::all() as $cat) {
            foreach ($cat['features'] as $fk => $_) {
                if ($fk === $featureKey) {
                    return $idx;
                }
                $idx++;
            }
        }
        return -1;
    }

    public static function featureKeyByGlobalIndex(int|string $indexOrKey): string
    {
        if (is_string($indexOrKey) && !ctype_digit($indexOrKey)) {
            return self::exists($indexOrKey) ? $indexOrKey : '';
        }
        $target = (int) $indexOrKey;
        $idx = 0;
        foreach (self::all() as $cat) {
            foreach ($cat['features'] as $fk => $_) {
                if ($idx === $target) {
                    return $fk;
                }
                $idx++;
            }
        }
        return '';
    }
}
