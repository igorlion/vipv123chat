<?php
declare(strict_types=1);

// Local development prototype. No public registration or chat access yet.
function portalDb(): PDO {
    $config = require __DIR__ . '/settings/settings.ini.php';
    $db = $config['settings']['db'];
    return new PDO(
        'mysql:host=' . $db['host'] . ';port=' . ($db['port'] ?? 3306) . ';dbname=' . $db['database'] . ';charset=utf8mb4',
        $db['user'], $db['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
    );
}
function esc(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
// Portal conversations are linked by authenticated account ID, never a browser-supplied chat ID.
function portalChatDb() {
    require_once __DIR__ . '/lib/vendor/autoload.php';
    require_once __DIR__ . '/ezcomponents/Base/src/base.php';
    spl_autoload_register(['ezcBase','autoload'], true, false);
    erLhcoreClassSystem::init();
    ezcBaseInit::setCallback('ezcInitDatabaseInstance','erLhcoreClassLazyDatabaseConfiguration');
    $db = ezcDbInstance::get();
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_portal_chats (
        account_id BIGINT UNSIGNED NOT NULL,
        chat_id BIGINT UNSIGNED NOT NULL UNIQUE,
        PRIMARY KEY(account_id,chat_id)
    ) ENGINE=InnoDB");
    return $db;
}
function portalSend(int $accountId, string $message): void {
    $db = portalChatDb();
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT login FROM vipv_portal_accounts WHERE id=? FOR UPDATE');
        $q->execute([$accountId]);
        $account = $q->fetch(PDO::FETCH_ASSOC);
        if (!$account) throw new RuntimeException('Account unavailable');
        $q = $db->prepare('SELECT chat_id FROM vipv_portal_chats WHERE account_id=? ORDER BY chat_id DESC LIMIT 1');
        $q->execute([$accountId]);
        $id = $q->fetchColumn();
        $chat = $id ? erLhcoreClassModelChat::fetchAndLock((int)$id) : false;
        if (!is_object($chat) || !in_array((int)$chat->status,[0,1],true) || (int)$chat->status_sub !== 0) {
            $dep = erLhcoreClassModelDepartament::findOne(['filter'=>['disabled'=>0,'hidden'=>0],'sort'=>'sort_priority ASC, name ASC']);
            if (!is_object($dep)) throw new RuntimeException('No support department');
            $chat = new erLhcoreClassModelChat();
            $chat->nick = 'Portal: ' . $account['login'];
            $chat->dep_id = $dep->id;
            $chat->hash = bin2hex(random_bytes(20));
            $chat->time = $chat->pnd_time = time();
            $chat->lsync = time();
            $chat->setIP();
            $chat->saveThis();
            $q = $db->prepare('INSERT INTO vipv_portal_chats(account_id,chat_id) VALUES (?,?)');
            $q->execute([$accountId,$chat->id]);
        }
        $msg = new erLhcoreClassModelmsg();
        $msg->msg = str_replace(['[',']'],['［','］'],$message);
        $msg->chat_id = $chat->id;
        $msg->user_id = 0;
        $msg->time = time();
        $msg->del_st = erLhcoreClassModelmsg::STATUS_SENT;
        erLhcoreClassChat::getSession()->save($msg);
        $chat->last_user_msg_time = $chat->lsync = $msg->time;
        $chat->last_msg_id = max((int)$chat->last_msg_id,(int)$msg->id);
        $chat->has_unread_messages = 1;
        $chat->unanswered_chat = (int)$chat->status === 0 ? 1 : 0;
        $chat->updateThis(['update'=>['last_user_msg_time','lsync','last_msg_id','has_unread_messages','unanswered_chat']]);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
function portalHistory(int $accountId): array {
    $db = portalChatDb();
    $q = $db->prepare('SELECT m.id,m.msg,m.user_id,m.time FROM lh_msg m INNER JOIN vipv_portal_chats p ON p.chat_id=m.chat_id WHERE p.account_id=? AND m.user_id>=0 ORDER BY m.id DESC LIMIT 200');
    $q->execute([$accountId]);
    return array_reverse($q->fetchAll(PDO::FETCH_ASSOC));
}

if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') !== 'create-user' || !preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D', $argv[2] ?? '')) {
        fwrite(STDERR, "Usage: php portal.php create-user LOGIN (password on stdin)\n");
        exit(1);
    }
    $password = rtrim((string) fgets(STDIN), "\r\n");
    if (strlen($password) < 12 || strlen($password) > 72) {
        fwrite(STDERR, "Password must be 12-72 bytes.\n");
        exit(1);
    }
    $db = portalDb();
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_portal_accounts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        login VARCHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
        locked_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB");
    $stmt = $db->prepare('INSERT INTO vipv_portal_accounts (login,password_hash) VALUES (?,?)');
    $stmt->execute([$argv[2], password_hash($password, PASSWORD_DEFAULT)]);
    echo "Account created.\n";
    exit;
}
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
ini_set('session.use_strict_mode', '1');
session_name('VIPVPORTAL');
session_set_cookie_params(['lifetime'=>0,'path'=>'/portal.php','httponly'=>true,'secure'=>!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off','samesite'=>'Strict']);
session_start();
if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > 43200) {
    $_SESSION = [];
    session_regenerate_id(true);
}
if (!isset($_GET['history'])) $_SESSION['last_seen'] = time();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$error = '';
$nonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (isset($_GET['history']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!isset($_SESSION['account_id'])) { http_response_code(401); echo '{}'; exit; }
    $accountId = (int)$_SESSION['account_id'];
    session_write_close();
    try { echo json_encode(['messages'=>portalHistory($accountId)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE); }
    catch (Throwable $e) { http_response_code(503); echo '{}'; }
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        http_response_code(403); exit('Invalid request');
    }
    if (($_POST['action'] ?? '') === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: /portal.php', true, 303); exit;
    }
    if (($_POST['action'] ?? '') === 'send') {
        if (!isset($_SESSION['account_id'])) { http_response_code(403); exit; }
        $message = is_string($_POST['message'] ?? null) ? trim($_POST['message']) : '';
        try {
            if ($message === '' || mb_strlen($message) > 500) throw new DomainException('Invalid message');
            portalSend((int)$_SESSION['account_id'], $message);
            header('Location: /portal.php', true, 303); exit;
        } catch (Throwable $e) {
            error_log('vipv portal send: ' . get_class($e));
            $error = 'Не удалось отправить сообщение. Проверь длину текста и повтори попытку.';
        }
    } else {
    $login = is_string($_POST['login'] ?? null) ? trim($_POST['login']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    try {
        if (!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D', $login) || strlen($password) > 72) {
            throw new DomainException('Invalid credentials');
        }
        $db = portalDb();
        $db->beginTransaction();
        $stmt = $db->prepare('SELECT * FROM vipv_portal_accounts WHERE login=? FOR UPDATE');
        $stmt->execute([$login]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $valid = password_verify($password, $row ? $row['password_hash'] : '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        if ($row && (int)$row['locked_until'] <= time() && $valid) {
            $stmt = $db->prepare('UPDATE vipv_portal_accounts SET failed_attempts=0,locked_until=0 WHERE id=?');
            $stmt->execute([$row['id']]);
            $db->commit();
            session_regenerate_id(true);
            $_SESSION = ['account_id'=>(int)$row['id'],'login'=>$row['login'],'csrf'=>bin2hex(random_bytes(32)),'last_seen'=>time()];
            header('Location: /portal.php', true, 303); exit;
        }
        if ($row && (int)$row['locked_until'] <= time()) {
            $attempts = (int)$row['locked_until'] > 0 ? 1 : (int)$row['failed_attempts'] + 1;
            $stmt = $db->prepare('UPDATE vipv_portal_accounts SET failed_attempts=?,locked_until=? WHERE id=?');
            $stmt->execute([$attempts,$attempts >= 5 ? time()+300 : 0,$row['id']]);
        }
        $db->commit();
        $error = 'Неверный логин или пароль. Повтори попытку позже.';
    } catch (DomainException $e) {
        $error = 'Неверный логин или пароль.';
    } catch (Throwable $e) {
        if (isset($db) && $db->inTransaction()) $db->rollBack();
        error_log('vipv portal login error: ' . get_class($e));
        $error = 'Вход временно недоступен.';
    }
    }
}
$history = [];
if (isset($_SESSION['account_id'])) {
    try { $history = portalHistory((int)$_SESSION['account_id']); }
    catch (Throwable $e) { error_log('vipv portal history: ' . get_class($e)); $error = 'История временно недоступна.'; }
}
?>
<!doctype html>
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>vipv123chat — Поддержка</title>
<style>
:root{color-scheme:light dark;--bg:#edf2f7;--panel:#fff;--text:#172235;--muted:#64748b;--line:#dbe3ee;--bubble:#fff;--accent:#2563eb;font:16px system-ui,sans-serif}
@media(prefers-color-scheme:dark){:root:not([data-theme]){color-scheme:dark;--bg:#111827;--panel:#1b2433;--text:#e7edf7;--muted:#a4b1c4;--line:#344054;--bubble:#273449}}
:root[data-theme=dark]{color-scheme:dark;--bg:#111827;--panel:#1b2433;--text:#e7edf7;--muted:#a4b1c4;--line:#344054;--bubble:#273449}
:root[data-theme=light]{color-scheme:light}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);min-height:100dvh}button,input,textarea,select{font:inherit}button{cursor:pointer;border:0;border-radius:10px;padding:12px 16px;background:var(--accent);color:#fff}button:disabled{opacity:.5}input,textarea,select{border:1px solid var(--line);background:var(--panel);color:var(--text);border-radius:10px;padding:12px}small,.muted{color:var(--muted)}.error{color:#e05b60;padding:8px 16px;margin:0}.login{max-width:420px;margin:10vh auto 0;padding:28px;background:var(--panel);border:1px solid var(--line);border-radius:18px;width:calc(100% - 32px)}.login label{display:block;margin:16px 0}.login input,.login button{display:block;width:100%;margin-top:6px}.login h1{margin:0;font-size:24px}
.app{height:100vh;height:100dvh;max-width:980px;margin:auto;display:flex;flex-direction:column;border-inline:1px solid var(--line);overflow:hidden}
.top{display:flex;align-items:center;gap:12px;padding:12px 18px;background:var(--panel);border-bottom:1px solid var(--line)}.avatar{width:42px;height:42px;flex:none;background:var(--accent);color:white;border-radius:50%;display:grid;place-items:center;font-weight:700}.heading{flex:1;min-width:0}.heading strong,.heading small{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.top select{padding:7px;max-width:110px;font-size:13px}.secondary{background:transparent;color:var(--muted);padding:8px;font-size:13px}
.history{flex:1;min-height:0;overflow:auto;display:flex;flex-direction:column;gap:12px;padding:24px clamp(12px,4vw,42px)}.history:before{content:'';flex:1 0 0;min-height:0}.bubble{flex:none;align-self:flex-start;max-width:min(82%,650px);padding:10px 14px;border-radius:16px 16px 16px 4px;background:var(--bubble);overflow-wrap:anywhere;white-space:pre-wrap}.mine{align-self:flex-end;background:var(--accent);color:white;border-radius:16px 16px 4px 16px}.bubble small{display:block;font-size:11px;text-align:right;margin-top:6px}.mine small{color:#dbeafe}.empty{margin:auto;color:var(--muted);text-align:center}
.bottom{background:var(--panel);border-top:1px solid var(--line);padding:10px 16px max(10px,env(safe-area-inset-bottom))}.composer{display:flex;align-items:flex-end;gap:8px}.composer textarea{flex:1;min-width:0;resize:vertical;max-height:130px;min-height:46px}.hint{display:block;font-size:12px;margin:7px 0 0}.status{font-size:12px;color:var(--muted)}
@media(max-width:520px){.top{padding:10px;gap:8px}.avatar{width:34px;height:34px}.top select{max-width:85px}.history{padding:14px 10px}.bottom{padding-inline:10px}.composer button{padding-inline:10px}.hint{display:none}}
</style></head><body>
<?php if (isset($_SESSION['account_id'])): ?>
<main class="app"><header class="top"><div class="avatar" aria-hidden="true">V</div><div class="heading"><strong>vipv123chat</strong><small>Поддержка · <?=esc($_SESSION['login'])?></small><span class="status" id="status" role="status">Загрузка…</span></div>
<button type="button" class="secondary" id="sound" aria-pressed="false">Звук: выкл.</button><select id="theme" aria-label="Тема"><option value="auto">Авто</option><option value="light">Светлая</option><option value="dark">Тёмная</option></select>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="logout"><button class="secondary">Выйти</button></form></header>
<?php if ($error !== ''): ?><p class="error" role="alert"><?=esc($error)?></p><?php endif; ?>
<div class="history" id="history" role="log" aria-label="Переписка">
<?php if (!$history): ?><p class="empty">Напишите нам. Ответ появится здесь.</p><?php endif; ?>
<?php foreach ($history as $m): ?><div class="bubble <?=((int)$m['user_id']===0?'mine':'')?>" data-id="<?=(int)$m['id']?>"><span><?=esc((string)$m['msg'])?></span><small><time data-ts="<?=(int)$m['time']?>"><?=esc(gmdate('d.m H:i',(int)$m['time']))?> UTC</time></small></div><?php endforeach; ?>
</div><footer class="bottom"><form method="post" class="composer" id="composer"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="send"><textarea name="message" id="message" rows="2" maxlength="500" required placeholder="Написать сообщение…" aria-label="Сообщение"><?=esc($error !== '' && isset($message) ? $message : '')?></textarea><button id="send">Отправить</button></form><small class="hint">Enter — отправить · Shift+Enter — новая строка · последние 200 сообщений</small></footer></main>
<script nonce="<?=esc($nonce)?>">
(()=>{'use strict';
const history=document.getElementById('history'), status=document.getElementById('status'), theme=document.getElementById('theme'), input=document.getElementById('message'), form=document.getElementById('composer');
function setTheme(v){if(v==='auto')delete document.documentElement.dataset.theme;else document.documentElement.dataset.theme=v;theme.value=v;try{localStorage.setItem('vipv-theme',v)}catch(e){}}
let pref='auto';try{pref=localStorage.getItem('vipv-theme')||'auto'}catch(e){}setTheme(['auto','light','dark'].includes(pref)?pref:'auto');theme.addEventListener('change',()=>setTheme(theme.value));
const fmt=new Intl.DateTimeFormat('ru-RU',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'});
function time(ts){return fmt.format(new Date(Number(ts)*1000))}
history.querySelectorAll('time[data-ts]').forEach(el=>el.textContent=time(el.dataset.ts));history.scrollTop=history.scrollHeight;
input.addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing&&!e.ctrlKey&&!e.altKey&&!e.metaKey){e.preventDefault();if(input.value.trim())form.requestSubmit()}});
let sending=false;form.addEventListener('submit',e=>{if(sending){e.preventDefault();return}if(!input.value.trim()){e.preventDefault();return}sending=true;document.getElementById('send').disabled=true});
let busy=false,previous=null,latest=0,initialized=false,audio=null,soundEnabled=false;
const sound=document.getElementById('sound');
function soundLabel(){sound.textContent=soundEnabled?'Звук: вкл.':'Звук: выкл.';sound.setAttribute('aria-pressed',String(soundEnabled))}
function tone(){if(!soundEnabled||!audio||audio.state!=='running')return;try{const o=audio.createOscillator(),g=audio.createGain();o.type='sine';o.frequency.setValueAtTime(780,audio.currentTime);g.gain.setValueAtTime(.07,audio.currentTime);g.gain.exponentialRampToValueAtTime(.001,audio.currentTime+.22);o.connect(g);g.connect(audio.destination);o.start();o.stop(audio.currentTime+.24)}catch(e){}}
sound.addEventListener('click',async()=>{if(soundEnabled){soundEnabled=false;soundLabel();return}try{const AC=window.AudioContext||window.webkitAudioContext;if(!AC)throw Error('unsupported');audio=audio||new AC();await audio.resume();soundEnabled=audio.state==='running';soundLabel();tone()}catch(e){sound.textContent='Звук недоступен'}});
for(const el of history.querySelectorAll('[data-id]'))latest=Math.max(latest,Number(el.dataset.id));
function render(rows){if(initialized&&rows.some(m=>Number(m.id)>latest&&Number(m.user_id)>0))tone();for(const m of rows)latest=Math.max(latest,Number(m.id));initialized=true;const signature=JSON.stringify(rows);if(signature===previous)return;previous=signature;const near=history.scrollHeight-history.scrollTop-history.clientHeight<100;const oldTop=history.scrollTop;const frag=document.createDocumentFragment();
if(!rows.length){const p=document.createElement('p');p.className='empty';p.textContent='Напишите нам. Ответ появится здесь.';frag.append(p)}
for(const m of rows){const d=document.createElement('div');d.className='bubble'+(Number(m.user_id)===0?' mine':'');d.dataset.id=m.id;const span=document.createElement('span');span.textContent=m.msg;const small=document.createElement('small');small.textContent=time(m.time);d.append(span,small);frag.append(d)}
history.replaceChildren(frag);history.scrollTop=near?history.scrollHeight:oldTop}
async function poll(){if(busy||document.hidden||sending)return;busy=true;const controller=new AbortController();const timeout=setTimeout(()=>controller.abort(),8000);try{const res=await fetch('/portal.php?history=1',{cache:'no-store',credentials:'same-origin',signal:controller.signal});if(res.status===401){status.textContent='Сессия завершена. Войдите снова.';location.reload();return}if(!res.ok)throw Error('request');const data=await res.json();if(!Array.isArray(data.messages))throw Error('response');render(data.messages);status.textContent='Переписка обновлена'}catch(e){status.textContent='Нет связи. Повторяем…'}finally{clearTimeout(timeout);busy=false}}
poll();setInterval(poll,4000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)poll()});
})();
</script>
<?php else: ?>
<main class="login"><h1>vipv123chat</h1><p>Служба поддержки</p>
<?php if ($error !== ''): ?><p class="error" role="alert"><?=esc($error)?></p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="login"><label>Логин<input name="login" autocomplete="username" required maxlength="64"></label><label>Пароль<input name="password" type="password" autocomplete="current-password" required maxlength="72"></label><button>Войти</button></form><p><small>Доступ не зависит от срока подписки VPN.</small></p></main>
<?php endif; ?></body></html>
