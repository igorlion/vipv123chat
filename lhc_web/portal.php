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
?>
<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>vipv123chat — Поддержка</title><style>
:root{color-scheme:light dark;font:16px system-ui,sans-serif}body{margin:0;min-height:100dvh;display:grid;place-items:center;background:Canvas;color:CanvasText}main{width:min(420px,calc(100% - 40px));box-sizing:border-box;padding:28px;border:1px solid #8885;border-radius:18px}h1{font-size:24px;margin:0 0 8px}p{line-height:1.5}label{display:block;margin:16px 0}input,button{box-sizing:border-box;width:100%;padding:12px;font:inherit;border-radius:8px;border:1px solid #8887}input{display:block;margin-top:6px}button{background:#2563eb;color:white;cursor:pointer;border:0}small{opacity:.75}.error{color:#d14b45}
</style></head><body><main><h1>vipv123chat</h1><p>Служба поддержки</p>
<?php if (isset($_SESSION['account_id'])): ?>
<p>Ты вошёл как <strong><?=esc($_SESSION['login'])?></strong>.</p><p>Аккаунт подключён. Переписка будет подключена на следующем этапе.</p>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="logout"><button>Выйти</button></form>
<?php else: ?>
<?php if ($error !== ''): ?><p class="error" role="alert"><?=esc($error)?></p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="login"><label>Логин<input name="login" autocomplete="username" required maxlength="64"></label><label>Пароль<input name="password" type="password" autocomplete="current-password" required maxlength="72"></label><button>Войти</button></form>
<p><small>Доступ не зависит от срока подписки VPN.</small></p>
<?php endif; ?></main></body></html>
