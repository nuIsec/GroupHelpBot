import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';

const ROOT = process.cwd();

function collectFiles(dir: string, ext: string): string[] {
  const results: string[] = [];
  for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      results.push(...collectFiles(full, ext));
    } else if (entry.name.endsWith(ext)) {
      results.push(full);
    }
  }
  return results;
}

function scanPhpStructure(source: string): {
  braceBalance: number;
  parenBalance: number;
  bracketBalance: number;
  unterminatedString: boolean;
} {
  let i = 0;
  const n = source.length;
  let braceBalance = 0;
  let parenBalance = 0;
  let bracketBalance = 0;
  let inSingle = false;
  let inDouble = false;
  let inLineComment = false;
  let inBlockComment = false;

  while (i < n) {
    const ch = source[i];
    const next = i + 1 < n ? source[i + 1] : '';

    if (inLineComment) {
      if (ch === '\n') inLineComment = false;
      i++;
      continue;
    }
    if (inBlockComment) {
      if (ch === '*' && next === '/') {
        inBlockComment = false;
        i += 2;
        continue;
      }
      i++;
      continue;
    }
    if (inSingle) {
      if (ch === '\\') {
        i += 2;
        continue;
      }
      if (ch === "'") inSingle = false;
      i++;
      continue;
    }
    if (inDouble) {
      if (ch === '\\') {
        i += 2;
        continue;
      }
      if (ch === '"') inDouble = false;
      i++;
      continue;
    }

    if (ch === '/' && next === '/') {
      inLineComment = true;
      i += 2;
      continue;
    }
    if (ch === '#') {
      inLineComment = true;
      i++;
      continue;
    }
    if (ch === '/' && next === '*') {
      inBlockComment = true;
      i += 2;
      continue;
    }
    if (ch === "'") {
      inSingle = true;
      i++;
      continue;
    }
    if (ch === '"') {
      inDouble = true;
      i++;
      continue;
    }

    if (ch === '{') braceBalance++;
    else if (ch === '}') braceBalance--;
    else if (ch === '(') parenBalance++;
    else if (ch === ')') parenBalance--;
    else if (ch === '[') bracketBalance++;
    else if (ch === ']') bracketBalance--;

    i++;
  }

  return {
    braceBalance,
    parenBalance,
    bracketBalance,
    unterminatedString: inSingle || inDouble,
  };
}

function parsePhpFlatMap(filePath: string): Record<string, string> {
  const src = fs.readFileSync(filePath, 'utf8');
  const map: Record<string, string> = {};
  const re = /^\s*'([a-z0-9_]+)'\s*=>\s*'((?:\\.|[^'\\])*)'/gm;
  let m: RegExpExecArray | null;
  while ((m = re.exec(src)) !== null) {
    map[m[1]] = m[2].replace(/\\'/g, "'").replace(/\\\\/g, '\\');
  }
  return map;
}

function parsePhpLocaleKeys(filePath: string): Set<string> {
  const src = fs.readFileSync(filePath, 'utf8');
  const keys = new Set<string>();
  const re = /^\s*'([a-z0-9_]+)'\s*=>/gm;
  let m: RegExpExecArray | null;
  while ((m = re.exec(src)) !== null) {
    keys.add(m[1]);
  }
  return keys;
}

test('All PHP files have valid opening tags, balanced delimiters, and valid PSR-4 imports', () => {
  const phpFiles = [
    ...collectFiles(path.join(ROOT, 'bot'), '.php'),
    ...collectFiles(path.join(ROOT, 'locales'), '.php'),
    path.join(ROOT, 'autoload.php'),
    path.join(ROOT, 'webhook.php'),
    path.join(ROOT, 'migrate.php'),
    path.join(ROOT, 'poll.php'),
    path.join(ROOT, 'cli.php'),
  ];

  assert.ok(phpFiles.length >= 29, `Expected >=29 PHP files, found ${phpFiles.length}`);

  for (const file of phpFiles) {
    const src = fs.readFileSync(file, 'utf8');
    const rel = path.relative(ROOT, file);
    assert.ok(src.startsWith('<?php'), `${rel} must start with <?php`);

    const scan = scanPhpStructure(src);
    assert.equal(scan.unterminatedString, false, `${rel} has an unterminated string`);
    assert.equal(scan.braceBalance, 0, `${rel} has unbalanced curly braces (${scan.braceBalance})`);
    assert.equal(scan.parenBalance, 0, `${rel} has unbalanced parentheses (${scan.parenBalance})`);
    assert.equal(scan.bracketBalance, 0, `${rel} has unbalanced brackets (${scan.bracketBalance})`);

    if (rel.startsWith('bot' + path.sep)) {
      const expectedSubDir = path.dirname(rel.slice(4));
      const expectedNs = expectedSubDir === '.'
        ? 'AegisGuard\\Bot'
        : 'AegisGuard\\Bot\\' + expectedSubDir.replaceAll(path.sep, '\\');
      assert.ok(
        src.includes(`namespace ${expectedNs};`),
        `${rel} missing expected namespace ${expectedNs}`
      );
    }

    const useRe = /^use\s+(AegisGuard\\Bot\\[A-Za-z0-9_\\]+);/gm;
    let m: RegExpExecArray | null;
    while ((m = useRe.exec(src)) !== null) {
      const fqcn = m[1];
      const targetRel = 'bot/' + fqcn.replace('AegisGuard\\Bot\\', '').replaceAll('\\', '/') + '.php';
      assert.ok(fs.existsSync(path.join(ROOT, targetRel)), `${rel} imports missing class ${fqcn} (${targetRel})`);
    }
  }
});

test('FeatureRegistry contains 315 distinct features across 15 categories and valid title keys', () => {
  const registrySrc = fs.readFileSync(path.join(ROOT, 'bot/Config/FeatureRegistry.php'), 'utf8');
  const enKeys = parsePhpLocaleKeys(path.join(ROOT, 'locales/en.php'));

  const titleKeyRe = /'title_key'\s*=>\s*'([a-z0-9_]+)'/g;
  const titleKeys: string[] = [];
  let tm: RegExpExecArray | null;
  while ((tm = titleKeyRe.exec(registrySrc)) !== null) {
    titleKeys.push(tm[1]);
    assert.ok(enKeys.has(tm[1]), `Missing locale key ${tm[1]} in en.php`);
  }
  assert.equal(titleKeys.length, 15, `Expected 15 categories, found ${titleKeys.length}`);

  const featureKeyRe = /^\s{20}'([a-z0-9_]+)'\s*=>\s*\['default'\s*=>/gm;
  const featureKeys: string[] = [];
  let fm: RegExpExecArray | null;
  while ((fm = featureKeyRe.exec(registrySrc)) !== null) {
    featureKeys.push(fm[1]);
  }
  assert.equal(featureKeys.length, 315, `Expected 315 features, found ${featureKeys.length}`);
  assert.equal(new Set(featureKeys).size, 315, 'Feature keys must all be unique');

  // Ensure every section feature in AdminPanelHandler exists in FeatureRegistry
  const panelSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/AdminPanelHandler.php'), 'utf8');
  const secMatch = panelSrc.match(/public const SECTIONS\s*=\s*\[(.*?)\];/s);
  assert.ok(secMatch, 'AdminPanelHandler must define SECTIONS');
  const secFeatRe = /^\s{16}'([a-z0-9_]+)',/gm;
  let sf: RegExpExecArray | null;
  let secFeatCount = 0;
  while ((sf = secFeatRe.exec(secMatch[1])) !== null) {
    secFeatCount++;
    assert.ok(registrySrc.includes(`'${sf[1]}' =>`), `Section references unknown feature ${sf[1]}`);
  }
  assert.ok(secFeatCount >= 40, `Expected >=40 features across sections, found ${secFeatCount}`);
});

test('All 8 language packs and 315 feature labels have 100% parity and zero leaked English ASCII words in non-Latin packs', () => {
  const langs = ['en', 'ar', 'zh', 'ru', 'es', 'ko', 'id', 'tr'];
  const nonLatin = new Set(['ar', 'zh', 'ru', 'ko']);
  const enKeys = parsePhpLocaleKeys(path.join(ROOT, 'locales/en.php'));
  assert.ok(enKeys.size >= 200, `Expected >=200 English locale keys, got ${enKeys.size}`);

  for (const lang of langs) {
    const file = path.join(ROOT, `locales/${lang}.php`);
    assert.ok(fs.existsSync(file), `Missing locale file locales/${lang}.php`);
    const keys = parsePhpLocaleKeys(file);
    for (const k of enKeys) {
      assert.ok(keys.has(k), `Locale ${lang}.php is missing key '${k}'`);
    }

    if (nonLatin.has(lang)) {
      const flat = parsePhpFlatMap(file);
      for (const [k, v] of Object.entries(flat)) {
        const stripped = v
          .replace(/<[^>]+>/g, ' ')
          .replace(/\{[a-z0-9_]+\}/gi, ' ')
          .replace(/\/[a-z0-9_]+/gi, ' ')
          .replace(/\\n/g, ' ');
        const ascii = stripped.match(/[A-Za-z]+/g);
        assert.equal(ascii, null, `Non-Latin locale ${lang}.php key '${k}' leaked ASCII word(s): ${ascii?.join(', ')}`);
      }
    }
  }

  const featuresSrc = fs.readFileSync(path.join(ROOT, 'locales/features.php'), 'utf8');
  for (const lang of langs) {
    const matches = featuresSrc.match(new RegExp(`'${lang}'\\s*=>\\s*'((?:\\\\.|[^'\\\\])*)'`, 'g')) ?? [];
    assert.equal(matches.length, 315, `locales/features.php expected 315 entries for '${lang}', found ${matches.length}`);
    if (nonLatin.has(lang)) {
      for (const line of matches) {
        const val = line.replace(new RegExp(`^'${lang}'\\s*=>\\s*'`), '').slice(0, -1);
        const ascii = val.match(/[A-Za-z]+/g);
        assert.equal(ascii, null, `locales/features.php '${lang}' leaked ASCII word(s): ${ascii?.join(', ')} in ${val}`);
      }
    }
  }
});

test('Role separation, /start bot icon + username + language button, and Back buttons across all sections', () => {
  const panelSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/AdminPanelHandler.php'), 'utf8');
  const cmdSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/CommandHandler.php'), 'utf8');
  const msgSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/MessageHandler.php'), 'utf8');
  const cbSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/CallbackHandler.php'), 'utf8');

  // /start checks username, bot icon, language button, and role-separated panel button
  assert.ok(panelSrc.includes('sendPhoto('), 'renderStartScreen must support sending Bot Icon photo above buttons');
  assert.ok(panelSrc.includes("$from['username']"), 'renderStartScreen must inspect user @username');
  assert.ok(panelSrc.includes("btn_admin_panel") && panelSrc.includes("btn_my_panel"), 'Must separate Admin Panel vs My Control Panel');
  assert.ok(panelSrc.includes('$this->permissions->isSudo($userId)'), 'Admin Panel button must be gated by isSudo');
  assert.ok(panelSrc.includes('usr:lang:'), '/start must include a Language switch button');

  // MessageHandler detects Telegram user language_code on private messages
  assert.ok(msgSrc.includes('detectUserLanguage('), 'MessageHandler must detect user Telegram language_code');

  // /admin command and botcfg:* callbacks strictly require Bot Administrator (isSudo)
  const adminCaseStart = cmdSrc.indexOf("case 'admin':");
  const adminCaseEnd = cmdSrc.indexOf("case 'mypanel':");
  assert.ok(adminCaseStart > 0 && adminCaseEnd > adminCaseStart, 'Could not locate /admin command block');
  const adminCaseBlock = cmdSrc.slice(adminCaseStart, adminCaseEnd);
  assert.ok(adminCaseBlock.includes('isSudo($userId)'), '/admin command must check isSudo($userId)');
  assert.ok(adminCaseBlock.includes('err_bot_admin_only'), '/admin must inform non-bot-admins it is only for Bot Administrator');
  assert.ok(cbSrc.includes('function handleBotConfigCallback') && cbSrc.includes('isSudo($clickerId)'), 'botcfg:* must strictly check isSudo');

  // Every submenu render* method in AdminPanelHandler includes btn_back
  const submenus = [
    'renderMandatoryRegistrationScreen',
    'renderMainMenu',
    'renderSectionMenu',
    'renderAdminRestrictionMenu',
    'renderAdminRegistrationMenu',
    'renderBlockUnblockMenu',
    'showManagedChatSelector',
    'renderBotSettingsMenu',
    'renderBotDefaultLangMenu',
    'renderUserControlPanel',
    'renderUserManagedChats',
    'renderUserLanguageMenu',
    'renderCategoryIndex',
    'renderLanguageMenu',
    'renderCaptchaMenu',
    'renderWarningsMenu',
    'renderChannelGuardMenu',
    'renderAutoInteractionMenu',
    'renderPresetsMenu',
    'renderStatsAndAudit',
  ];
  for (const fn of submenus) {
    const start = panelSrc.indexOf(`function ${fn}(`);
    assert.ok(start > 0, `Missing method ${fn}`);
    const nextFn = panelSrc.indexOf('function ', start + 20);
    const slice = nextFn > start ? panelSrc.slice(start, nextFn) : panelSrc.slice(start);
    assert.ok(slice.includes("'btn_back'"), `${fn} must include a Back button underneath`);
  }
});

test('Channel & Group Anti-Admin Deletion, Restore, and Admin Nuke Protection are wired', () => {
  const guardSrc = fs.readFileSync(path.join(ROOT, 'bot/Services/ChannelGuardService.php'), 'utf8');
  const msgSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/MessageHandler.php'), 'utf8');

  assert.ok(msgSrc.includes('handleChatMemberSecurity('), 'MessageHandler must dispatch chat_member updates to ChannelGuardService::handleChatMemberSecurity');
  assert.ok(msgSrc.includes('syncChatAdminsToSnapshots('), 'MessageHandler must snapshot chat admins when bot becomes admin');
  assert.ok(guardSrc.includes('anti_admin_deletion'), 'ChannelGuardService must enforce anti_admin_deletion');
  assert.ok(guardSrc.includes('promoteChatMemberWithRights('), 'ChannelGuardService must restore admin rights via promoteChatMemberWithRights');
  assert.ok(guardSrc.includes('createChatInviteLink('), 'ChannelGuardService must generate single-use invite link to restore removed channel admins');
  assert.ok(guardSrc.includes('admin_snapshots'), 'ChannelGuardService must persist admin snapshots in admin_snapshots');
});

test('MySQL schema defines all 33 tables including admin_snapshots, auto_interactions, and pending_group_notices without chat_backups', () => {
  const schemaSrc = fs.readFileSync(path.join(ROOT, 'database/schema.sql'), 'utf8');
  const tables = new Set<string>();
  const tableRe = /CREATE TABLE IF NOT EXISTS `([a-z0-9_]+)`/g;
  let m: RegExpExecArray | null;
  while ((m = tableRe.exec(schemaSrc)) !== null) {
    tables.add(m[1]);
  }

  const requiredTables = [
    'chats', 'chat_settings', 'chat_locks', 'chat_allowlist', 'force_channels',
    'users', 'chat_members', 'admin_connections', 'admin_registrations', 'admin_restrictions',
    'admin_snapshots', 'auto_interactions', 'pending_group_notices',
    'warnings', 'moderation_actions', 'global_bans', 'filters', 'blacklists', 'notes',
    'welcomes', 'captcha_challenges', 'federations', 'fed_chats', 'fed_admins', 'fed_bans',
    'channel_guards', 'channel_media_hashes', 'flood_counters', 'raid_events',
    'scheduled_messages', 'tickets', 'audit_logs', 'bot_state',
  ];

  for (const t of requiredTables) {
    assert.ok(tables.has(t), `database/schema.sql missing table '${t}'`);
  }
  assert.equal(tables.has('chat_backups'), false, 'database/schema.sql must not contain chat_backups');
});

test('.env, webhook.php, and migrate.php configure automatic webhook & DB setup safely', () => {
  const envExample = fs.readFileSync(path.join(ROOT, '.env.example'), 'utf8');
  const envFile = fs.readFileSync(path.join(ROOT, '.env'), 'utf8');
  const webhookSrc = fs.readFileSync(path.join(ROOT, 'webhook.php'), 'utf8');
  const migrateSrc = fs.readFileSync(path.join(ROOT, 'migrate.php'), 'utf8');

  const requiredVars = [
    'BOT_TOKEN', 'BOT_USERNAME', 'BOT_OWNER_ID', 'WEBHOOK_URL', 'WEBHOOK_SECRET',
    'AUTO_SETUP_WEBHOOK', 'REQUIRE_ADMIN_REGISTRATION',
    'DEFAULT_LANG', 'SUPPORTED_LANGS', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD',
  ];

  for (const v of requiredVars) {
    assert.ok(envExample.includes(`${v}=`), `.env.example missing ${v}`);
    assert.ok(envFile.includes(`${v}=`), `.env missing ${v}`);
  }
  assert.ok(!envExample.includes('VITE_'), '.env.example must not leak private keys via VITE_');

  const cliSrc = fs.readFileSync(path.join(ROOT, 'cli.php'), 'utf8');
  assert.ok(webhookSrc.includes('setWebhook('), 'webhook.php must automatically call setWebhook');
  assert.ok(webhookSrc.includes('BotCommands::syncAll('), 'webhook.php must automatically sync commands on webhook setup');
  assert.ok(webhookSrc.includes('getMyCommands('), 'webhook.php must verify commands are registered even if webhook already exists');
  assert.ok(cliSrc.includes('BotCommands::syncAll('), 'cli.php set-webhook must automatically sync commands');
  assert.ok(webhookSrc.includes('HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'), 'webhook.php must verify secret token');
  assert.ok(migrateSrc.includes('Migrator::migrate('), 'migrate.php must invoke Migrator::migrate');
});

test('All callback routes in AdminPanelHandler (adm:*, usr:*, botcfg:*) are handled by CallbackHandler and <= 64 bytes', () => {
  const cbSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/CallbackHandler.php'), 'utf8');
  const panelSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/AdminPanelHandler.php'), 'utf8');

  for (const ns of ['adm', 'usr', 'botcfg']) {
    const emitted = new Set<string>();
    const re = new RegExp(`'callback_data'\\s*=>\\s*"?${ns}:([a-z_]+)`, 'g');
    let m: RegExpExecArray | null;
    while ((m = re.exec(panelSrc)) !== null) {
      emitted.add(m[1]);
    }
    for (const action of emitted) {
      assert.ok(
        cbSrc.includes(`case '${action}':`) || cbSrc.includes(`$action === '${action}'`),
        `AdminPanelHandler emits ${ns}:${action}, which is not handled in CallbackHandler`
      );
    }
  }

  const sampleChatId = '-10012345678901';
  const worstCases = [
    `adm:mtog:${sampleChatId}:314`,
    `adm:sec:${sampleChatId}:profanity`,
    `adm:stog:${sampleChatId}:profanity:314`,
    `adm:tog:${sampleChatId}:14:9:19`,
    `adm:catall:${sampleChatId}:14:1:9`,
    `adm:arex:${sampleChatId}:9999999999:604800`,
    `adm:uact:${sampleChatId}:unmute:9999999999`,
    `adm:chntog:${sampleChatId}:anti_unauthorized_edit`,
    `usr:setlang:${sampleChatId}:ar`,
    `botcfg:setlang:ar`,
    `cap:ans:${sampleChatId}:9999999999:pass`,
  ];
  for (const data of worstCases) {
    assert.ok(Buffer.byteLength(data, 'utf8') <= 64, `callback_data exceeds 64 bytes: ${data}`);
  }
});

test('Security policy: zero backup features, zero file uploads, and zero hosting domain disclosure', () => {
  assert.equal(fs.existsSync(path.join(ROOT, 'bot/Services/BackupService.php')), false, 'BackupService.php must not exist');

  const phpFiles = [
    ...collectFiles(path.join(ROOT, 'bot'), '.php'),
    ...collectFiles(path.join(ROOT, 'locales'), '.php'),
    path.join(ROOT, 'webhook.php'),
    path.join(ROOT, 'migrate.php'),
    path.join(ROOT, 'cli.php'),
    path.join(ROOT, 'poll.php'),
  ];

  for (const file of phpFiles) {
    const src = fs.readFileSync(file, 'utf8');
    const rel = path.relative(ROOT, file);
    assert.equal(src.includes('$_FILES'), false, `${rel} must not handle $_FILES uploads`);
    assert.equal(src.includes('move_uploaded_file'), false, `${rel} must not move uploaded files`);
    assert.equal(src.includes('BackupService'), false, `${rel} must not reference BackupService`);
    assert.equal(src.includes('btn_backup_export'), false, `${rel} must not contain btn_backup_export`);
    assert.equal(src.includes('backup_created'), false, `${rel} must not contain backup_created`);
    assert.equal(src.includes('adm:backup:'), false, `${rel} must not emit adm:backup callback`);
  }

  const webhookSrc = fs.readFileSync(path.join(ROOT, 'webhook.php'), 'utf8');
  assert.equal(webhookSrc.includes("'webhook_url'"), false, 'webhook.php must never disclose webhook_url in responses');

  const cmdSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/CommandHandler.php'), 'utf8');
  assert.equal(cmdSrc.includes("case 'export':"), false, 'CommandHandler must not implement /export');
  assert.equal(cmdSrc.includes("case 'import':"), false, 'CommandHandler must not implement /import');
});

test('BotCommands defines valid Telegram commands (/start, /mypanel, /admin, etc.) for default and admin scopes', () => {
  const botCmdsSrc = fs.readFileSync(path.join(ROOT, 'bot/Config/BotCommands.php'), 'utf8');
  const cmdRe = /\['command'\s*=>\s*'([a-z0-9_]+)',\s*'description'\s*=>\s*'([^']+)'\]/g;
  const cmds: Array<{ command: string; description: string }> = [];
  let m: RegExpExecArray | null;
  while ((m = cmdRe.exec(botCmdsSrc)) !== null) {
    cmds.push({ command: m[1], description: m[2] });
  }

  assert.ok(cmds.length >= 25, `Expected >= 25 command entries across scopes, got ${cmds.length}`);
  const names = new Set(cmds.map((c) => c.command));
  for (const required of ['start', 'mypanel', 'admin', 'help', 'lang', 'regadmin', 'assignadmin', 'adminmute', 'block', 'unblock', 'locks', 'captcha', 'forcejoin', 'addinteract', 'interacts', 'delinteract', 'setbotname', 'setbotlang', 'setboticon']) {
    assert.ok(names.has(required), `BotCommands missing required command /${required}`);
  }
  for (const c of cmds) {
    assert.match(c.command, /^[a-z0-9_]{1,32}$/, `Invalid Telegram command name: ${c.command}`);
    assert.ok(c.description.length >= 3 && c.description.length <= 256, `Invalid description length for /${c.command}`);
    assert.notEqual(c.command, 'export');
    assert.notEqual(c.command, 'import');
  }
  assert.ok(botCmdsSrc.includes('all_chat_administrators'), 'BotCommands must register admin command scope too');
});

test('Adaptive full-width buttons, custom channel/group auto-interactions, join privacy, and /start group/channel guard', () => {
  const validatorSrc = fs.readFileSync(path.join(ROOT, 'bot/Security/InputValidator.php'), 'utf8');
  const panelSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/AdminPanelHandler.php'), 'utf8');
  const cbSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/CallbackHandler.php'), 'utf8');
  const cmdSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/CommandHandler.php'), 'utf8');
  const msgSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/MessageHandler.php'), 'utf8');
  const guardSrc = fs.readFileSync(path.join(ROOT, 'bot/Services/ChannelGuardService.php'), 'utf8');
  const aiSrc = fs.readFileSync(path.join(ROOT, 'bot/Services/AutoInteractionService.php'), 'utf8');
  const welcomeSrc = fs.readFileSync(path.join(ROOT, 'bot/Services/WelcomeService.php'), 'utf8');
  const regSrc = fs.readFileSync(path.join(ROOT, 'bot/Config/FeatureRegistry.php'), 'utf8');

  // 1. Adaptive full-width button layout prevents clipping
  assert.ok(validatorSrc.includes('function layoutButtons('), 'InputValidator must implement layoutButtons');
  assert.ok(validatorSrc.includes('function layoutRow('), 'InputValidator must implement layoutRow');
  assert.ok(panelSrc.includes('InputValidator::layoutButtons('), 'AdminPanelHandler must use InputValidator::layoutButtons');
  assert.ok(cbSrc.includes('InputValidator::layoutButtons('), 'CallbackHandler must use InputValidator::layoutButtons');
  assert.ok(cmdSrc.includes('InputValidator::layoutButtons('), 'CommandHandler must use InputValidator::layoutButtons');

  // 2. Custom auto-interaction rules for users, admins, and channel posts
  assert.ok(aiSrc.includes('function processChannelPost('), 'AutoInteractionService must process channel posts');
  assert.ok(aiSrc.includes("'admins'") && aiSrc.includes("'users'") && aiSrc.includes("'all'"), 'AutoInteractionService must support users, admins, and all targets');
  assert.ok(guardSrc.includes('processChannelPost('), 'ChannelGuardService must trigger channel auto-interactions');
  assert.ok(cbSrc.includes("case 'ai':") && cbSrc.includes("case 'aiadd':") && cbSrc.includes("case 'aitog':") && cbSrc.includes("case 'aidel':"), 'CallbackHandler must handle adm:ai* callbacks');

  // 3. Join privacy: welcome disabled by default, bot joins skipped, mention gated
  assert.ok(regSrc.includes("'welcome_enabled' => ['default' => false"), 'welcome_enabled must default to false so joiners are not announced in groups');
  assert.ok(welcomeSrc.includes("!empty($user['is_bot'])") && welcomeSrc.includes("'welcome_mention_user'"), 'WelcomeService must skip bots and respect welcome_mention_user');

  // 4. /start and private commands blocked in groups & channels + auto-deleted notice on PM
  assert.ok(cmdSrc.includes('err_cmd_bot_only') && cmdSrc.includes('pending_group_notices'), 'CommandHandler must block /start in groups, send err_cmd_bot_only, and track pending_group_notices');
  assert.ok(guardSrc.includes('err_cmd_bot_only') && guardSrc.includes('pending_group_notices'), 'ChannelGuardService must block /start in channels, send err_cmd_bot_only, and track pending_group_notices');
  assert.ok(msgSrc.includes('SELECT chat_id, notice_message_id FROM pending_group_notices WHERE user_id = ?') && msgSrc.includes('DELETE FROM pending_group_notices WHERE user_id = ?'), 'MessageHandler must delete pending group/channel notices when user messages bot in private');
});

test('Button persistence fixes, runtime cache clearing, full protections, non-admin command deletion, and IntentModerationLibrary', () => {
  const connSrc = fs.readFileSync(path.join(ROOT, 'bot/Database/Connection.php'), 'utf8');
  const migratorSrc = fs.readFileSync(path.join(ROOT, 'bot/Database/Migrator.php'), 'utf8');
  const webhookSrc = fs.readFileSync(path.join(ROOT, 'webhook.php'), 'utf8');
  const appSrc = fs.readFileSync(path.join(ROOT, 'bot/BotApplication.php'), 'utf8');
  const settingsSrc = fs.readFileSync(path.join(ROOT, 'bot/Services/ChatSettingsService.php'), 'utf8');
  const protSrc = fs.readFileSync(path.join(ROOT, 'bot/Services/ProtectionService.php'), 'utf8');
  const cmdSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/CommandHandler.php'), 'utf8');
  const guardSrc = fs.readFileSync(path.join(ROOT, 'bot/Services/ChannelGuardService.php'), 'utf8');
  const msgSrc = fs.readFileSync(path.join(ROOT, 'bot/Handlers/MessageHandler.php'), 'utf8');
  const intentSrc = fs.readFileSync(path.join(ROOT, 'bot/Security/IntentModerationLibrary.php'), 'utf8');

  // Persistence & webhook safety
  assert.ok(connSrc.includes('function lastInsertId('), 'Connection must implement lastInsertId()');
  assert.ok(migratorSrc.includes('function ensureSchema('), 'Migrator must implement ensureSchema()');
  assert.ok(webhookSrc.includes('ignore_user_abort(true)'), 'webhook.php must set ignore_user_abort(true)');
  assert.ok(webhookSrc.includes("Env::getBool('FAST_WEBHOOK_RESPONSE', false)"), 'webhook.php must default FAST_WEBHOOK_RESPONSE to false so DB commits before HTTP response closes');
  assert.ok(appSrc.includes('clearRuntimeCaches()') && appSrc.includes('clearCache()'), 'BotApplication must clear runtime caches per update');
  assert.ok(settingsSrc.includes('syncLockRow(') && settingsSrc.includes('channelGuardFeatureToColumnMap()'), 'ChatSettingsService must sync locks & channel_guards cleanly');

  // Protection completeness
  for (const key of ['quote_spam', 'boost_request', 'webapp', 'reply_markup', 'caption_links', 'phishing', 'channel_mentions', 'anti_emoji_flood', 'anti_invisible_char_spam', 'anti_flood_sticker_burst', 'anti_edit_link_bypass']) {
    assert.ok(protSrc.includes(`'${key}'`), `ProtectionService must enforce '${key}'`);
  }

  // Non-admin / non-moderator command deletion in groups and channels
  assert.ok(cmdSrc.includes('$isGroupAdminOrMod') && cmdSrc.includes('!$isGroupAdminOrMod'), 'CommandHandler must delete all commands from non-admin/non-moderator members in groups');
  assert.ok(guardSrc.includes('!$this->permissions->isChatAdmin($channelId, $senderId)'), 'ChannelGuardService must delete all non-admin commands in channels');
  assert.ok(msgSrc.includes('$update->isEdited') && msgSrc.includes("str_starts_with($editedText, '/')"), 'MessageHandler must delete edited slash commands from non-admins');

  // Natural-language IntentModerationLibrary across languages & wiring
  assert.ok(msgSrc.includes('IntentModerationLibrary::parse(') && msgSrc.includes('handleNaturalModeration('), 'MessageHandler must invoke IntentModerationLibrary for group admin/moderator replies');
  for (const intent of ['mute', 'unmute', 'ban', 'unban', 'kick', 'warn', 'unwarn', 'delete', 'pin', 'unpin']) {
    assert.ok(intentSrc.includes(`'${intent}' =>`), `IntentModerationLibrary must define intent '${intent}'`);
  }
  for (const phrase of ['mute', 'block', 'remove', 'unblock', 'اسكت', 'حظر', 'فك الحظر', 'طرد', '禁言', 'мут', '음소거', 'bisukan', 'sustur']) {
    assert.ok(intentSrc.includes(`'${phrase}'`), `IntentModerationLibrary must recognize '${phrase}'`);
  }
});
