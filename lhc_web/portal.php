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
$_SESSION['last_seen'] = time();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$error = '';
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
<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>vipv123chat — Поддержка</title><style>
:root{color-scheme:light dark;font:16px system-ui,sans-serif}body{margin:0;min-height:100dvh;display:grid;place-items:center;background:Canvas;color:CanvasText}main{width:min(680px,calc(100% - 40px));box-sizing:border-box;padding:28px;border:1px solid #8885;border-radius:18px}h1{font-size:24px;margin:0 0 8px}p{line-height:1.5}label{display:block;margin:16px 0}input,button{box-sizing:border-box;width:100%;padding:12px;font:inherit;border-radius:8px;border:1px solid #8887}input{display:block;margin-top:6px}button{background:#2563eb;color:white;cursor:pointer;border:0}small{opacity:.75}.error{color:#d14b45}.history{display:flex;flex-direction:column;gap:10px;max-height:55dvh;overflow:auto;padding:12px 0}.bubble{padding:12px;border-radius:12px;background:#8882;max-width:85%;white-space:pre-wrap;overflow-wrap:anywhere}.mine{align-self:flex-end;background:#2563eb;color:white}.bubble small{display:block}textarea{box-sizing:border-box;width:100%;font:inherit;padding:12px;border-radius:8px;margin:8px 0;resize:vertical}a{color:inherit}
</style></head><body><main><h1>vipv123chat</h1><p>Служба поддержки</p>
<?php if (isset($_SESSION['account_id'])): ?>
<p>Аккаунт: <strong><?=esc($_SESSION['login'])?></strong> · <a href="/portal.php">Обновить переписку</a></p>
<?php if ($error !== ''): ?><p class="error" role="alert"><?=esc($error)?></p><?php endif; ?>
<div class="history">
<?php if (!$history): ?><p>Напишите нам. Ответ появится здесь.</p><?php endif; ?>
<?php foreach ($history as $m): ?><div class="bubble <?=((int)$m['user_id']===0?'mine':'')?>"><?=esc((string)$m['msg'])?><small><?=((int)$m['user_id']===0?'Вы':'Поддержка')?> · <?=esc(date('d.m H:i',(int)$m['time']))?></small></div><?php endforeach; ?>
</div>
<small>Последние 200 текстовых сообщений. Для получения новых нажмите «Обновить переписку».</small>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="send"><textarea name="message" rows="3" maxlength="500" required placeholder="Написать сообщение"></textarea><button>Отправить</button></form>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="logout"><button>Выйти</button></form>
<?php else: ?>
<?php if ($error !== ''): ?><p class="error" role="alert"><?=esc($error)?></p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="login"><label>Логин<input name="login" autocomplete="username" required maxlength="64"></label><label>Пароль<input name="password" type="password" autocomplete="current-password" required maxlength="72"></label><button>Войти</button></form>
<p><small>Доступ не зависит от срока подписки VPN.</small></p>
<?php endif; ?></main></body></html>
