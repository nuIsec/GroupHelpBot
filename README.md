# AegisGuard — PHP 8.1+ & MySQL Telegram Group & Channel Protection Bot

AegisGuard is a modular, production-grade **PHP 8.1+ & MySQL** Telegram Group & Channel Protection Bot (running **strictly inside Telegram with zero website UI**), unifying the strongest group & channel protection capabilities into one unified engine with **315 features**, **100% pure 8-language localization**, **Bot Icon + dynamic Bot Name on `/start`**, **strict role separation between Bot Administrator and regular users**, **Channel & Group Anti-Admin-Deletion with Auto-Restore**, **sectioned transparent menus with Back buttons**, and **automatic webhook registration via `webhook.php`**.

---

## Key Features

- **Full-Width Adaptive Buttons (Zero Text Clipping)**: `InputValidator::layoutButtons()` automatically measures UTF-8 visual width across all 8 languages and expands any longer button label onto its own full-width row (width of 2 buttons) so button text is never truncated.
- **Role-Separated `/start`, Bot Settings & Sectioned Menus**:
  - Discovers the user's `@username` and Telegram `language_code` in private chat (`ar`, `zh`, `ru`, `es`, `ko`, `id`, `tr`, fallback to configurable Default Language).
  - **Private-Only Execution for `/start` & Bot Commands**: If any user runs `/start` (or `/admin`, `/mypanel`, `/panel`, `/settings`, etc.) inside a **group or channel**, the bot deletes the command, sends a clean notice (`"These commands cannot be executed here. Contact me to execute them within the bot."`) without exposing usernames, and deletes that notice automatically the moment the user sends their first message inside private chat with the bot.
  - **Bot Icon & Name**: Displays the configured Bot Icon above `/start`, dynamic `Welcome to {bot_name}`, **Admin Panel** (Bot Administrator only), and **My Control Panel** (users).
  - **Organized Section Menus + Back Button**: Focused sections with a **`🔙 Back`** button underneath every menu.

### 2. Channel & Group Protection, Custom Auto-Interactions & Privacy
- **Custom Channel & Group Auto-Interactions (`auto_interactions`)**: Admins can create custom automatic interaction rules via inline buttons (`🤖 Auto-Interaction Rules` under Channel Guard / Auto-Interaction & Welcome) or commands (`/addinteract`, `/interacts`, `/delinteract`) targeting **regular users**, **admins / channel posts**, or **everyone**.
- **Join Identity Protection**: Default welcomes are disabled (`welcome_enabled = false`), join/leave service messages are cleaned, bots/duplicate events are filtered, and member mentions follow `welcome_mention_user` so user names/accounts do not leak into groups on join.
- **Anti-Admin Deletion & Auto-Restore (`ChannelGuardService`)**: Continuously snapshots administrator rights (`admin_snapshots`). If an appointed admin removes or demotes another admin in a **channel or group**, the bot strips & bans the offending admin and automatically restores the deleted admin (direct re-promotion if still in chat, or automatic single-use invite link via PM + auto-promotion on rejoin).
- **Anti-Unauthorized Promote & Admin Nuke Shield**: Blocks non-creator admins from promoting unauthorized admins and revokes admins attempting mass ban/kick raids.
- **Channel Content & Force-Subscribe**: Anti-duplicate/stolen media hash detection (`file_unique_id`), anti-external forward, auto-footer watermark (`/setfooter`), and `/forcejoin @channel`.
- **Mandatory Admin Registration & Timed Admin Restrictions**: Optional admin registration gate (`/regadmin`, `/assignadmin`, `/revokeadmin`) and timed admin message lock (`/adminmute @admin 6h|3d`, `/adminunmute @admin`).
- **Open Chat, Offensive Language & Link Protection**: Multilingual profanity & leetspeak library (`ProfanityLibrary`), Telegram channel/invite link blocking, 40+ media/file locks, 6-mode CAPTCHA, Anti-Flood, Anti-Raid, Night Mode, Federations (`/newfed`, `/joinfed`, `/fban`), and strict hosting isolation (zero backups, zero file uploads, zero domain disclosure).

### 3. 8 Built-In Languages (`locales/`)
English (`en`), Arabic (`ar`), Chinese (`zh`), Russian (`ru`), Spanish (`es`), Korean (`ko`), Indonesian (`id`), and Turkish (`tr`) — 100% pure across all UI screens and 315 features (`locales/features.php`).

---

## Setup & Running Instructions

### Step 1: Configure `.env`
Edit `.env` (or copy `.env.example` to `.env`):

```env
BOT_TOKEN="123456789:AAF_your_telegram_bot_token"
BOT_USERNAME="YourBotUsername"
BOT_OWNER_ID="123456789"
WEBHOOK_URL="https://yourdomain.com/webhook.php"
WEBHOOK_SECRET="choose_a_strong_random_secret"
AUTO_SETUP_WEBHOOK="true"
REQUIRE_ADMIN_REGISTRATION="true"
DEFAULT_LANG="en"

DB_HOST="127.0.0.1"
DB_PORT="3306"
DB_DATABASE="aegisguard_bot"
DB_USERNAME="root"
DB_PASSWORD="your_mysql_password"
```

### Step 2: Create MySQL Database Tables via `migrate.php`
All 33 tables (`utf8mb4_unicode_ci`) are created automatically by `AegisGuard\Bot\Database\Migrator`:

- **Via CLI:**
  ```bash
  php migrate.php
  # or
  php cli.php migrate
  ```
- **Via HTTPS (`WEBHOOK_SECRET` from `.env`):**
  ```
  https://yourdomain.com/migrate.php?secret=YOUR_WEBHOOK_SECRET
  ```

### Step 3: Automatic Webhook Setup (`webhook.php`)
1. Deploy the project files to your HTTPS PHP 8.1+ server.
2. Open `webhook.php` once in your browser (or visit `?refresh=1` to re-sync commands).
3. `webhook.php` automatically calls Telegram `setWebhook` and `BotCommands::syncAll()` (`/start`, `/mypanel`, `/admin`, `/help`, `/lang`, `/setbotname`, `/setbotlang`, `/setboticon`, etc.) using values from `.env`, without exposing your hosting domain.

### Step 4: Alternative — CLI Long Polling
```bash
php poll.php
```

---

## PHP Developer Documentation

| File / Class | Responsibility |
| --- | --- |
| `autoload.php` | Zero-dependency PSR-4 autoloader for `AegisGuard\Bot\*`. |
| `webhook.php` | Self-configuring webhook entry point (`GET` auto-registers webhook & commands; `POST` verifies secret token). |
| `migrate.php` | Standalone CLI & secret-protected HTTPS database table installer calling `Migrator::migrate()`. |
| `poll.php` | CLI long-polling daemon (`getUpdates`) with MySQL offset persistence. |
| `cli.php` | CLI maintenance tool (`migrate`, `set-webhook`, `delete-webhook`, `sync-commands`, `features-count`, `health`). |
| `bot/BotApplication.php` | Central dependency container & update router (`handleUpdate(array $rawUpdate)`). |
| `bot/Config/BotCommands.php` | Central Telegram Bot API command menu registry (`defaultCommands`, `adminCommands`, `syncAll`). |
| `bot/Config/Env.php` | `.env` loader & typed getters. |
| `bot/Config/FeatureRegistry.php` | Master catalog of 315 features across 15 categories with compact index mappers (`<= 64`-byte callbacks). |
| `bot/I18n/Translator.php` | 8-language translator, `detectUserLanguage()`, `localizedLanguageName()`, and `featureLabel()`. |
| `bot/Services/ChatSettingsService.php` | Per-chat settings, global `bot_state` (`bot_display_name`, `bot_default_lang`, `bot_icon_file_id`), locks & presets. |
| `bot/Services/ChannelGuardService.php` | Channel & group anti-admin-deletion + auto-restore, anti-unauth promote, nuke shield, media hash guard, force-sub. |
| `bot/Services/AdminRestrictionService.php` | Mandatory admin registration & timed admin message locks (hours/days). |
| `bot/Services/ProtectionService.php` | Open Chat Shield, profanity library, link & channel-link locks, 40+ media locks, anti-flood, anti-raid, night mode. |
| `bot/Services/ModerationService.php` | `banUser`, `unbanUser`, `kickUser`, `muteUser`, `unmuteUser`, `warnUser`, `globalBan`, `purgeRange`. |
| `bot/Services/CaptchaService.php` | 6-mode newcomer verification (`challengeNewMember`, `handleVerificationCallback`, `cleanupExpired`). |
| `bot/Services/AutoInteractionService.php` | Custom channel & group auto-interaction rules (`users`, `admins`, `all`) plus greetings, rules assist, and appreciation replies. |
| `bot/Services/AutomationService.php` | Custom filters, `#extra`, `/notes`, blacklists, XP leveling, reputation `++`/`--`, AFK, tickets, scheduled broadcasts. |
| `bot/Services/FederationService.php` | Multi-group trust networks (`createFederation`, `joinFederation`, `fedBan`, `fedUnban`). |
| `bot/Handlers/AdminPanelHandler.php` | Adaptive full-width inline menus, Bot Icon `/start` screen, role-separated panels, custom auto-interaction UI, Bot Settings, Back buttons. |
| `bot/Handlers/CallbackHandler.php` | Routes `adm:*`, `usr:*`, `botcfg:*`, `cap:*`, `mod:*`, `chn:*`, `rule:*`, `help:*` with photo-safe editing. |
| `bot/Handlers/CommandHandler.php` | Dispatches 115+ bot commands, blocks `/start`/private commands inside groups & channels, and saves group notice IDs for cleanup. |
| `bot/Handlers/MessageHandler.php` | Full update pipeline: deletes pending group notices on first PM, language detection, `chat_member` security hooks, join privacy & dedup, and protection. |
