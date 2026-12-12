<?php
declare(strict_types=1);

// Private support accounts and rate-limited first-contact registration.
require_once __DIR__.'/lib/vipv/accounts.php';
require_once __DIR__.'/lib/vipv/attachments.php';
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
function portalSend(int $accountId, string $message, ?array $upload = null): void {
    $db = portalChatDb();
    $storedPath = null;
    $telegramReady=false;
    try{require_once __DIR__.'/lib/vipv/telegram-support.php';vipvTelegramSchema($db);$telegramReady=true;}catch(Throwable $e){error_log('vipv Telegram schema unavailable');}
    $db->beginTransaction();
    try {
        $q = $db->prepare('SELECT login,disabled,auth_version FROM vipv_portal_accounts WHERE id=? FOR UPDATE');
        $q->execute([$accountId]);
        $account = $q->fetch(PDO::FETCH_ASSOC);
        if (!$account || (int)$account['disabled'] !== 0 || (int)$account['auth_version'] !== (int)($_SESSION['auth_version'] ?? 0)) throw new RuntimeException('Account unavailable');
        $q = $db->prepare('SELECT p.chat_id FROM vipv_portal_chats p JOIN lh_chat c ON c.id=p.chat_id WHERE p.account_id=? AND c.status IN (0,1) AND c.status_sub NOT IN (2,3,5,6,9) ORDER BY p.chat_id DESC LIMIT 1');
        $q->execute([$accountId]);
        $id = $q->fetchColumn();
        $chat = $id ? erLhcoreClassModelChat::fetchAndLock((int)$id) : false;
        if (!is_object($chat) || !in_array((int)$chat->status,[0,1],true) || in_array((int)$chat->status_sub,[2,3,5,6,9],true)) {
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
        if ($upload !== null) {
            // Store only decoded/re-encoded raster images. No original filename or executable content.
            $dir = 'var/storage/vipv/' . (int)$chat->id . '/';
            if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('Storage unavailable');
            $name = bin2hex(random_bytes(24)) . '.bin';
            $storedPath = $dir . $name;
            $jpeg = $upload['type'] === IMAGETYPE_JPEG;
            if (!($jpeg ? imagejpeg($upload['image'], $storedPath, 85) : imagepng($upload['image'], $storedPath, 6))) throw new RuntimeException('Write failed');
            clearstatcache(true,$storedPath);
            if (filesize($storedPath) > 24*1024*1024) throw new RuntimeException('Image too large');
            $file = new erLhcoreClassModelChatFile();
            $file->name = $name;
            $file->upload_name = $jpeg ? 'screenshot.jpg' : 'screenshot.png';
            $file->type = $jpeg ? 'image/jpeg' : 'image/png';
            $file->extension = $jpeg ? 'jpg' : 'png';
            $file->file_path = $dir;
            $file->size = filesize($storedPath);
            $file->width = imagesx($upload['image']);
            $file->height = imagesy($upload['image']);
            $file->date = time();
            $file->chat_id = $chat->id;
            $file->user_id = 0;
            $file->saveThis();
            $msg->msg .= ($msg->msg !== '' ? "\n" : '') . '[file=' . $file->id . '_' . $file->security_hash . ']';
        }
        $msg->chat_id = $chat->id;
        $msg->user_id = 0;
        $msg->time = time();
        $msg->del_st = erLhcoreClassModelmsg::STATUS_SENT;
        erLhcoreClassChat::getSession()->save($msg);
        $previousUserMessageTime = (int)$chat->last_user_msg_time;
        $chat->last_user_msg_time = $chat->lsync = $msg->time;
        $chat->last_msg_id = max((int)$chat->last_msg_id,(int)$msg->id);
        $chat->has_unread_messages = 1;
        $chat->unanswered_chat = (int)$chat->status === 0 ? 1 : 0;
        $chat->updateThis(['update'=>['last_user_msg_time','lsync','last_msg_id','has_unread_messages','unanswered_chat']]);
        if($telegramReady){try{vipvTelegramEnqueue($db,(int)$msg->id,$accountId);}catch(Throwable $e){error_log('vipv Telegram enqueue unavailable');}}
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        if ($storedPath !== null && is_file($storedPath)) unlink($storedPath);
        throw $e;
    }
    // The message is already committed. Notification errors must not report a failed send.
    $dispatcher = erLhcoreClassChatEventDispatcher::getInstance();
    try {
        if ($previousUserMessageTime < time() - 5) {
            $dispatcher->dispatch('chat.unread_chat', ['chat' => &$chat]);
        }
    } catch (Throwable $e) {
        error_log('vipv unread event: ' . get_class($e));
    }
    try {
        $args = ['chat' => &$chat, 'msg' => &$msg];
        if (isset($file)) $args['files'] = [$file];
        $dispatcher->dispatch('chat.addmsguser', $args);
    } catch (Throwable $e) {
        error_log('vipv message event: ' . get_class($e));
    }
    try {
        $dispatcher->executeFinishRequest();
    } catch (Throwable $e) {
        error_log('vipv finish event: ' . get_class($e));
    }
}
// Only local raster files belonging to the exact conversation are eligible.
function portalHistory(int $accountId): array {
    $db = portalChatDb();
    $q = $db->prepare('SELECT m.id,m.msg,m.user_id,m.time,m.chat_id,m.name_support FROM lh_msg m INNER JOIN vipv_portal_chats p ON p.chat_id=m.chat_id WHERE p.account_id=? AND m.user_id>=0 AND (COALESCE(m.meta_msg,\'\')=\'\' OR CASE WHEN JSON_VALID(m.meta_msg) THEN JSON_EXTRACT(m.meta_msg,\'$.content.whisper\') IS NULL ELSE 0 END) ORDER BY m.id DESC LIMIT 200');
    $q->execute([$accountId]);
    $rows = array_reverse($q->fetchAll(PDO::FETCH_ASSOC));
    foreach ($rows as &$row) {
        $row['image'] = null;
        if (preg_match('/\[file=(\d+)_([a-f0-9]{32})(?:_img)?\]/', $row['msg'], $m)) {
            try {
                $file = erLhcoreClassModelChatFile::fetch((int)$m[1]);
                if (is_object($file) && (int)$file->chat_id === (int)$row['chat_id'] && (int)$file->user_id === (int)$row['user_id'] && hash_equals($file->security_hash,$m[2]) && portalImagePath($file) !== null) {
                    $row['image'] = (int)$file->id;
                    $row['msg'] = str_replace($m[0],'',$row['msg']);
                }
            } catch (Throwable $e) { /* Missing attachment must not break history. */ }
        }
        unset($row['chat_id']);
    }
    unset($row);
    return $rows;
}

if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') !== 'create-user' || !preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D', $argv[2] ?? '')) {
        fwrite(STDERR, "Usage: php portal.php create-user LOGIN (password on stdin)\n");
        exit(1);
    }
    $password = rtrim((string) fgets(STDIN), "\r\n");
    if (!preg_match('/\A(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}\z/D',$password)) {
        fwrite(STDERR, "Пароль: 8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов.\n");
        exit(1);
    }
    portalAccountCreate(portalDb(),$argv[2],$password);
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
ini_set('session.gc_maxlifetime', '2592000');
session_start();
function portalSessionCookie(int $expires): void {
    $params=session_get_cookie_params();
    setcookie(session_name(),session_id(),['expires'=>$expires,'path'=>$params['path'],'secure'=>$params['secure'],'httponly'=>true,'samesite'=>'Strict']);
}
$rememberedLogin=is_string($_COOKIE['VIPVLOGIN']??null)&&preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D',$_COOKIE['VIPVLOGIN'])?$_COOKIE['VIPVLOGIN']:'';

if (isset($_SESSION['last_seen']) && (isset($_SESSION['remember_until']) ? time() >= (int)$_SESSION['remember_until'] : time() - $_SESSION['last_seen'] > 43200)) {
    $_SESSION = [];
    session_regenerate_id(true);
}
// Every request checks current account state, including history and attachments.
if (isset($_SESSION['account_id'])) {
    try {
        $check = portalDb()->prepare('SELECT disabled,auth_version FROM vipv_portal_accounts WHERE id=?');
        $check->execute([(int)$_SESSION['account_id']]);
        $state = $check->fetch(PDO::FETCH_ASSOC);
        if (!$state || (int)$state['disabled'] !== 0 || (int)$state['auth_version'] !== (int)($_SESSION['auth_version'] ?? 0)) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
    } catch (Throwable $e) {
        http_response_code(503); exit('Сервис временно недоступен.');
    }
}
if (!isset($_GET['history'])) $_SESSION['last_seen'] = time();
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$error = '';
$entryMode=($_GET['start']??'')==='1'?'start':(($_GET['email']??'')==='1'?'email':(($_GET['login']??'')==='1'?'login':'welcome'));
require_once __DIR__.'/lib/vipv/email-auth.php';
$emailPage=isset($_SESSION['account_id'])&&($_GET['email']??'')==='1';
$emailReady=false;$linkedEmail='';$emailConfig=null;$emailDb=null;
if($emailPage||$entryMode==='email'||(!isset($_SESSION['account_id'])&&$entryMode==='login')){
    try{
        $emailDb=portalDb();
        $emailConfig=vipvMailConfig($emailDb);
        $emailReady=!empty($emailConfig['tested_at'])&&!empty($emailConfig['smtp_secret']);
        if($emailPage||$entryMode==='email'){
            vipvEmailSchema($emailDb);
            if($emailPage)$linkedEmail=vipvEmailCurrent($emailDb,(int)$_SESSION['account_id']);
        }
    }catch(Throwable $e){$emailReady=false;error_log('vipv email setup: '.get_class($e));}
}
if(!isset($_SESSION['account_id'])&&$entryMode==='start')$_SESSION['contact_started']??=time();
$nonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; worker-src 'self'; manifest-src 'self'; connect-src 'self'; img-src 'self' blob:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
if (isset($_GET['image']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    if (!isset($_SESSION['account_id']) || !is_string($_GET['image']) || !ctype_digit($_GET['image'])) { http_response_code(404); exit; }
    $accountId = (int)$_SESSION['account_id'];
    session_write_close();
    try {
        $db = portalChatDb();
        $q = $db->prepare('SELECT f.id FROM lh_chat_file f JOIN vipv_portal_chats p ON p.chat_id=f.chat_id WHERE p.account_id=? AND f.id=? AND f.user_id>=0 AND f.tmp=0');
        $q->execute([$accountId,(int)$_GET['image']]);
        if (!$q->fetchColumn()) { http_response_code(404); exit; }
        $file = erLhcoreClassModelChatFile::fetch((int)$_GET['image']);
        $path = portalImagePath($file);
        if ($path === null) { http_response_code(404); exit; }
        // Require a published message from the file owner, not just an uploaded file.
        $token = '[file='.$file->id.'_'.$file->security_hash;
        $q = $db->prepare('SELECT m.id FROM lh_msg m WHERE m.chat_id=? AND m.user_id=? AND (LOCATE(?,m.msg)>0 OR LOCATE(?,m.msg)>0) AND (COALESCE(m.meta_msg,\'\')=\'\' OR CASE WHEN JSON_VALID(m.meta_msg) THEN JSON_EXTRACT(m.meta_msg,\'$.content.whisper\') IS NULL ELSE 0 END) LIMIT 1');
        $q->execute([(int)$file->chat_id,(int)$file->user_id,$token.']',$token.'_img]']);
        if (!$q->fetchColumn()) { http_response_code(404); exit; }
        $info = @getimagesize($path);
        if (!$info || ($info['mime'] ?? '') !== $file->type) { http_response_code(404); exit; }
        header('Content-Type: '.$file->type);
        header('Content-Disposition: inline; filename="screenshot.'.($file->type==='image/png'?'png':'jpg').'"');
        header('Content-Length: '.filesize($path));
        readfile($path);
    } catch (Throwable $e) { http_response_code(404); }
    exit;
}
if (isset($_GET['history']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!isset($_SESSION['account_id'])) { http_response_code(401); echo '{}'; exit; }
    $accountId = (int)$_SESSION['account_id'];
    session_write_close();
    try { echo json_encode(['messages'=>portalHistory($accountId)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE); }
    catch (Throwable $e) { error_log('vipv portal history: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine()); http_response_code(503); echo '{}'; }
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $portalAjax = ($_SERVER['HTTP_X_PORTAL_REQUEST'] ?? '') === '1';
    if ($portalAjax) {
        $rawFile = $_FILES['screenshot'] ?? null;
        error_log('vipv upload request: action_send='.(int)(($_POST['action'] ?? '')==='send')
            .' session='.(int)isset($_SESSION['account_id'])
            .' csrf_present='.(int)isset($_POST['csrf'])
            .' multipart='.(int)str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''),'multipart/form-data')
            .' length='.(int)($_SERVER['CONTENT_LENGTH'] ?? 0)
            .' file_error='.(int)($rawFile['error'] ?? -1)
            .' file_size='.(int)($rawFile['size'] ?? 0));
        if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>24*1024*1024 || ($_POST['action'] ?? '')!=='send') {
            http_response_code((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>24*1024*1024 ? 413 : 400);
            header('Content-Type: application/json; charset=UTF-8');
            echo json_encode(['ok'=>false,'error'=>'Сервер не получил корректный запрос отправки. Проверьте размер изображения и повторите.'],JSON_UNESCAPED_UNICODE);exit;
        }
    }
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals($_SESSION['csrf'], $_POST['csrf'])) {
        http_response_code(403); exit('Invalid request');
    }
    if (($_POST['action'] ?? '') === 'delete-attachment') {
        header('Content-Type: application/json; charset=UTF-8');
        if (!isset($_SESSION['account_id'])) {http_response_code(403);echo '{"ok":false}';exit;}
        $message=filter_var($_POST['message_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $file=filter_var($_POST['file_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$message||!$file){http_response_code(400);echo '{"ok":false}';exit;}
        try{$clean=vipvDeleteAttachment(portalDb(),(int)$_SESSION['account_id'],$message,$file,true,(int)$_SESSION['auth_version']);echo json_encode(['ok'=>true,'cleanup'=>$clean]);}
        catch(DomainException $ex){http_response_code(403);echo '{"ok":false}';}
        catch(Throwable $ex){error_log('vipv delete attachment: '.get_class($ex));http_response_code(503);echo '{"ok":false}';}
        exit;
    }
    if (in_array($_POST['action']??'',['email-request','email-verify'],true)) {
        $purpose=isset($_SESSION['account_id'])?'link':'login';
        $emailPage=$purpose==='link';$entryMode='email';
        try{
            if(!$emailReady||!$emailDb||!$emailConfig)throw new DomainException('Вход по email временно недоступен.');
            $_SESSION['email_binding']??=bin2hex(random_bytes(32));
            $binding=$_SESSION['email_binding'];
            $pending=$_SESSION['email_pending']??[];
            if($_POST['action']==='email-request'){
                $address=vipvEmailNormalize($_POST['email_address']??null);
                if(time()-(int)($_SESSION['email_last_request']??0)<60)throw new DomainException('Повторная отправка доступна через 60 секунд.');
                if($purpose==='link'){
                    // Require existing password before adding a new authentication method.
                    $old=is_string($_POST['current_password']??null)?$_POST['current_password']:'';
                    $q=$emailDb->prepare('SELECT password_hash,disabled,auth_version,failed_attempts,locked_until FROM vipv_portal_accounts WHERE id=? FOR UPDATE');
                    $emailDb->beginTransaction();$q->execute([(int)$_SESSION['account_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
                    if(!$row||(int)$row['disabled']!==0||(int)$row['auth_version']!==(int)$_SESSION['auth_version']||(int)$row['locked_until']>time())throw new DomainException('Повторите вход позже.');
                    if(strlen($old)>72||!password_verify($old,$row['password_hash'])){
                        $attempts=(int)$row['locked_until']>0?1:(int)$row['failed_attempts']+1;
                        $q=$emailDb->prepare('UPDATE vipv_portal_accounts SET failed_attempts=?,locked_until=? WHERE id=?');
                        $q->execute([$attempts,$attempts>=5?time()+300:0,(int)$_SESSION['account_id']]);$emailDb->commit();
                        throw new DomainException('Неверный текущий пароль.');
                    }
                    $emailDb->commit();
                }
                $_SESSION['email_last_request']=time();
                $_SESSION['email_pending']=vipvEmailRequest($emailDb,$emailConfig,$purpose,$address,$binding,(int)($_SESSION['account_id']??0),(int)($_SESSION['auth_version']??0),(string)($pending['id']??''));
                header('Location: /portal.php?email=1',true,303);exit;
            }
            $code=is_string($_POST['email_code']??null)?trim($_POST['email_code']):'';
            if(!preg_match('/^[0-9]{6}$/D',$code)||($pending['purpose']??'')!==$purpose)throw new DomainException('Введите шестизначный код из письма.');
            $user=vipvEmailVerify($emailDb,(string)$pending['id'],$binding,$purpose,$code,(int)($_SESSION['account_id']??0),(int)($_SESSION['auth_version']??0));
            unset($_SESSION['email_pending']);
            if($purpose==='link'){
                $_SESSION['email_notice']='Почта подтверждена. Теперь можно входить по коду.';
                header('Location: /portal.php?email=1',true,303);exit;
            }
            session_regenerate_id(true);
            $_SESSION=['account_id'=>(int)$user['id'],'login'=>$user['login'],'auth_version'=>(int)$user['auth_version'],'csrf'=>bin2hex(random_bytes(32)),'last_seen'=>time(),'remember_until'=>time()+2592000];
            portalSessionCookie($_SESSION['remember_until']);
            setcookie('VIPVLOGIN',$user['login'],['expires'=>$_SESSION['remember_until'],'path'=>'/portal.php','secure'=>session_get_cookie_params()['secure'],'httponly'=>true,'samesite'=>'Strict']);
            header('Location: /portal.php',true,303);exit;
        }catch(Throwable $e){
            if($emailDb&&$emailDb->inTransaction())$emailDb->rollBack();
            $error=$e instanceof DomainException?$e->getMessage():'Не удалось обработать запрос. Повторите позже.';
            if(!($e instanceof DomainException))error_log('vipv email auth: '.get_class($e));
        }
    } elseif (($_POST['action'] ?? '') === 'first-contact') {
        $entryMode='start';
        if(isset($_SESSION['account_id'])){header('Location: /portal.php',true,303);exit;}
        $db=null;
        try{
            $name=is_string($_POST['contact_name']??null)?trim($_POST['contact_name']):'';
            $message=is_string($_POST['message']??null)?trim($_POST['message']):'';
            if(!mb_check_encoding($name,'UTF-8')||mb_strlen($name)<1||mb_strlen($name)>60||preg_match('/[\x00-\x1f\x7f]/',$name))throw new DomainException('Укажите имя (до 60 символов).');
            if(!mb_check_encoding($message,'UTF-8')||mb_strlen($message)<5||mb_strlen($message)>420)throw new DomainException('Опишите проблему: от 5 до 420 символов.');
            $password=is_string($_POST['contact_password']??null)?$_POST['contact_password']:'';
            if(!preg_match('/\A(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}\z/D',$password))throw new DomainException('Пароль: минимум 8 латинских букв и цифр, включая заглавную букву и цифру.');
            if(!empty($_POST['website'])||time()-(int)($_SESSION['contact_started']??time())<3)throw new DomainException('Повторите отправку через несколько секунд.');
            if(time()-(int)($_SESSION['last_contact_attempt']??0)<30)throw new DomainException('Повторите попытку через 30 секунд.');
            $_SESSION['last_contact_attempt']=time();
            $db=portalDb();
            // The direct peer is intentional: never trust unverified forwarding headers.
            $peer=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'unknown'));
            $db->exec("CREATE TABLE IF NOT EXISTS vipv_contact_rate (peer CHAR(64) CHARACTER SET ascii PRIMARY KEY,bucket BIGINT UNSIGNED NOT NULL,attempts INT UNSIGNED NOT NULL) ENGINE=InnoDB");
            $db->exec("CREATE TABLE IF NOT EXISTS vipv_portal_account_details (account_id BIGINT UNSIGNED PRIMARY KEY,display_name VARCHAR(120) NOT NULL DEFAULT '',notes TEXT NOT NULL,rw_panel VARCHAR(64) NOT NULL DEFAULT '',rw_user_uuid VARCHAR(36) CHARACTER SET ascii NOT NULL DEFAULT '',CONSTRAINT vipv_details_account_fk FOREIGN KEY(account_id) REFERENCES vipv_portal_accounts(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $bucket=intdiv(time(),600);
            $db->beginTransaction();
            $q=$db->prepare('INSERT INTO vipv_contact_rate(peer,bucket,attempts) VALUES (?,?,1) ON DUPLICATE KEY UPDATE attempts=IF(bucket=VALUES(bucket),attempts+1,1),bucket=VALUES(bucket)');
            $q->execute([$peer,$bucket]);
            $q=$db->prepare('SELECT attempts FROM vipv_contact_rate WHERE peer=?');$q->execute([$peer]);$attempts=(int)$q->fetchColumn();
            $db->commit();
            if($attempts>15)throw new DomainException('Слишком много новых обращений. Повторите через несколько минут.');
            $db->prepare('DELETE FROM vipv_contact_rate WHERE bucket<?')->execute([$bucket-144]);
            // Generated independent credentials; no identity or subscription privileges are inherited.
            $base=strtr(mb_strtolower($name,'UTF-8'),[
                'а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'yo','ж'=>'zh','з'=>'z','и'=>'i','й'=>'y','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'h','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'sch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya'
            ]);
            $base=trim(substr(preg_replace('/[^a-z0-9]+/','-',$base),0,24),'-');
            if($base==='')$base='client';
            $db->beginTransaction();
            $q=$db->prepare('INSERT INTO vipv_portal_accounts(login,password_hash) VALUES (?,?)');
            $q->execute(['guest-'.bin2hex(random_bytes(16)),portalAccountPassword($password)]);
            $accountId=(int)$db->lastInsertId();
            // The account number is unique; retry if a manually created login already uses it.
            $q=$db->prepare('UPDATE vipv_portal_accounts SET login=? WHERE id=?');
            for($attempt=0;$attempt<10;$attempt++){
                $login=$base.$accountId.($attempt?'-'.random_int(100,999):'');
                try{$q->execute([$login,$accountId]);break;}
                catch(PDOException $ex){if((int)($ex->errorInfo[1]??0)!==1062||$attempt===9)throw $ex;}
            }
            $q=$db->prepare("INSERT INTO vipv_portal_account_details(account_id,display_name,notes,rw_panel,rw_user_uuid) VALUES (?,?,'','','')");
            $q->execute([$accountId,$name]);$db->commit();
            session_regenerate_id(true);
            $_SESSION=['account_id'=>$accountId,'login'=>$login,'auth_version'=>0,'csrf'=>bin2hex(random_bytes(32)),'last_seen'=>time(),'remember_until'=>time()+2592000,'new_contact_password'=>$password];
            portalSessionCookie($_SESSION['remember_until']);
            setcookie('VIPVLOGIN',$login,['expires'=>$_SESSION['remember_until'],'path'=>'/portal.php','secure'=>session_get_cookie_params()['secure'],'httponly'=>true,'samesite'=>'Strict']);
            try{portalSend($accountId,'Имя: '.$name."\n\n".$message);}
            catch(Throwable $ex){$_SESSION['contact_draft']='Имя: '.$name."\n\n".$message;error_log('vipv first contact send: '.get_class($ex));}
            header('Location: /portal.php',true,303);exit;
        }catch(Throwable $ex){
            if($db&&$db->inTransaction())$db->rollBack();
            $error=$ex instanceof DomainException?$ex->getMessage():'Не удалось создать обращение. Повторите попытку позже.';
            if(!($ex instanceof DomainException))error_log('vipv first contact: '.get_class($ex));
        }
    } elseif (($_POST['action'] ?? '') === 'change-password') {
        if (!isset($_SESSION['account_id'])) {http_response_code(403);exit;}
        $db=null;
        try {
            $old=is_string($_POST['current_password']??null)?$_POST['current_password']:'';
            $new=is_string($_POST['new_password']??null)?$_POST['new_password']:'';
            if ($new!==($_POST['confirm_password']??null)) throw new DomainException('Новые пароли не совпадают.');
            $hash=portalAccountPassword($new);
            $db=portalDb();$db->beginTransaction();
            $q=$db->prepare('SELECT password_hash,disabled,auth_version,failed_attempts,locked_until FROM vipv_portal_accounts WHERE id=? FOR UPDATE');
            $q->execute([(int)$_SESSION['account_id']]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if (!$row||(int)$row['disabled']!==0||(int)$row['auth_version']!==(int)$_SESSION['auth_version']) throw new DomainException('Войдите повторно.');
            if ((int)$row['locked_until']>time()) throw new DomainException('Повторите попытку через несколько минут.');
            if (strlen($old)>72||!password_verify($old,$row['password_hash'])) {
                $attempts=(int)$row['locked_until']>0?1:(int)$row['failed_attempts']+1;
                $q=$db->prepare('UPDATE vipv_portal_accounts SET failed_attempts=?,locked_until=? WHERE id=?');
                $q->execute([$attempts,$attempts>=5?time()+300:0,(int)$_SESSION['account_id']]);$db->commit();
                throw new DomainException('Текущий пароль неверен.');
            }
            $q=$db->prepare('UPDATE vipv_portal_accounts SET password_hash=?,auth_version=auth_version+1,failed_attempts=0,locked_until=0 WHERE id=?');
            $q->execute([$hash,(int)$_SESSION['account_id']]);$db->commit();
            $_SESSION['auth_version']=(int)$row['auth_version']+1;
            session_regenerate_id(true);$_SESSION['csrf']=bin2hex(random_bytes(32));
            if(isset($_SESSION['remember_until']))portalSessionCookie((int)$_SESSION['remember_until']);
            $_SESSION['password_changed']=true;
            header('Location: /portal.php?settings=1',true,303);exit;
        } catch(Throwable $ex) {
            if($db&&$db->inTransaction())$db->rollBack();
            $error=$ex instanceof DomainException?$ex->getMessage():'Не удалось сменить пароль.';
            if(!($ex instanceof DomainException))error_log('vipv password change: '.get_class($ex));
            $_GET['settings']='1';
        }
    } elseif (($_POST['action'] ?? '') === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        portalSessionCookie(0);
        header('Location: /portal.php', true, 303); exit;
    }
    elseif (($_POST['action'] ?? '') === 'send') {
        $ajax = ($_SERVER['HTTP_X_PORTAL_REQUEST'] ?? '') === '1';
        if (!isset($_SESSION['account_id'])) { http_response_code(403); exit; }
        $message = is_string($_POST['message'] ?? null) ? trim($_POST['message']) : '';
        try {
            $upload = null;
            $raw = $_FILES['screenshot'] ?? null;
            if ($raw && $raw['error'] !== UPLOAD_ERR_NO_FILE) {
                if (in_array($raw['error'],[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true) || $raw['size'] > 20*1024*1024) throw new DomainException('Изображение превышает 20 МБ.');
                if ($raw['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($raw['tmp_name'])) throw new DomainException('Загрузка файла не завершилась.');
                $info = @getimagesize($raw['tmp_name']);
                if (!$info || !in_array($info[2],[IMAGETYPE_PNG,IMAGETYPE_JPEG],true)) throw new DomainException('Поддерживаются PNG и JPEG.');
                if ($info[0]*$info[1] > 40000000 || max($info[0],$info[1]) > 12000) throw new DomainException('Слишком большое разрешение изображения (максимум 40 Мп).');
                $image = $info[2] === IMAGETYPE_PNG ? @imagecreatefrompng($raw['tmp_name']) : @imagecreatefromjpeg($raw['tmp_name']);
                if (!$image) throw new DomainException('Не удалось прочитать изображение.');
                $ratio = min(1, 1920 / max(imagesx($image),imagesy($image)));
                if ($ratio < 1) {
                    $scaled = imagescale($image,max(1,(int)round(imagesx($image)*$ratio)),max(1,(int)round(imagesy($image)*$ratio)),IMG_BILINEAR_FIXED);
                    if (!$scaled) throw new RuntimeException('Resize failed');
                    imagedestroy($image);
                    $image = $scaled;
                }
                $upload = ['image'=>$image,'type'=>$info[2]];
            }
            if (($message === '' && $upload === null) || mb_strlen($message) > 500) throw new DomainException('Введите сообщение до 500 символов или прикрепите изображение.');
            portalSend((int)$_SESSION['account_id'], $message, $upload);
            unset($_SESSION['contact_draft']);
            if ($ajax) {
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok'=>true]); exit;
            }
            header('Location: /portal.php', true, 303); exit;
        } catch (Throwable $e) {
            error_log('vipv portal send: ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
            $error = $e instanceof DomainException ? $e->getMessage() : 'Не удалось сохранить сообщение или изображение. Повторите попытку.';
            if ($ajax) {
                http_response_code($e instanceof DomainException ? 422 : 500);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok'=>false,'error'=>$error],JSON_INVALID_UTF8_SUBSTITUTE); exit;
            }
        }
    } else {
    $entryMode='login';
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
        if ($row && (int)$row['disabled'] === 0 && (int)$row['locked_until'] <= time() && $valid) {
            $stmt = $db->prepare('UPDATE vipv_portal_accounts SET failed_attempts=0,locked_until=0 WHERE id=?');
            $stmt->execute([$row['id']]);
            $db->commit();
            session_regenerate_id(true);
            $_SESSION = ['account_id'=>(int)$row['id'],'login'=>$row['login'],'auth_version'=>(int)$row['auth_version'],'csrf'=>bin2hex(random_bytes(32)),'last_seen'=>time()];
            $remember=($_POST['remember_me']??'')==='1';
            if($remember)$_SESSION['remember_until']=time()+2592000;
            portalSessionCookie($remember?$_SESSION['remember_until']:0);
            setcookie('VIPVLOGIN',$remember?$row['login']:'',['expires'=>$remember?time()+2592000:time()-3600,'path'=>'/portal.php','secure'=>session_get_cookie_params()['secure'],'httponly'=>true,'samesite'=>'Strict']);
            header('Location: /portal.php', true, 303); exit;
        }
        if ($row && (int)$row['disabled'] === 0 && (int)$row['locked_until'] <= time()) {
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
<html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>VIPV123 — Служба поддержки</title><link rel="manifest" href="/vipv-client.webmanifest"><link rel="apple-touch-icon" href="/vipv-icon.php?size=192"><meta name="theme-color" content="#2563eb"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="Поддержка">
<style>
:root{color-scheme:light dark;--bg:#edf2f7;--panel:#fff;--text:#172235;--muted:#64748b;--line:#dbe3ee;--bubble:#fff;--accent:#2563eb;font:16px system-ui,sans-serif}
@media(prefers-color-scheme:dark){:root:not([data-theme]){color-scheme:dark;--bg:#111827;--panel:#1b2433;--text:#e7edf7;--muted:#a4b1c4;--line:#344054;--bubble:#273449}}
:root[data-theme=dark]{color-scheme:dark;--bg:#111827;--panel:#1b2433;--text:#e7edf7;--muted:#a4b1c4;--line:#344054;--bubble:#273449}
:root[data-theme=light]{color-scheme:light}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);min-height:100dvh}button,input,textarea,select{font:inherit}button{cursor:pointer;border:0;border-radius:10px;padding:12px 16px;background:var(--accent);color:#fff}button:disabled{opacity:.5}input,textarea,select{border:1px solid var(--line);background:var(--panel);color:var(--text);border-radius:10px;padding:12px}small,.muted{color:var(--muted)}.error{color:#e05b60;padding:8px 16px;margin:0}.login{max-width:420px;margin:10vh auto 0;padding:28px;background:var(--panel);border:1px solid var(--line);border-radius:18px;width:calc(100% - 32px)}.login label{display:block;margin:16px 0}.login input,.login button{display:block;width:100%;margin-top:6px}.login h1{margin:0;font-size:24px}
.app{height:100vh;height:100dvh;max-width:980px;margin:auto;display:flex;flex-direction:column;border-inline:1px solid var(--line);overflow:hidden}
.top{padding-top:env(safe-area-inset-top);display:flex;align-items:center;gap:12px;padding:calc(12px + env(safe-area-inset-top)) 18px 12px;background:var(--panel);border-bottom:1px solid var(--line)}.avatar{width:42px;height:42px;flex:none;background:var(--accent);color:white;border-radius:50%;display:grid;place-items:center;font-weight:700}.heading{flex:1;min-width:0}.heading strong,.heading small{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.top select{padding:7px;max-width:110px;font-size:13px}.secondary{background:transparent;color:var(--muted);padding:8px;font-size:13px}
.history{flex:1;min-height:0;overflow:auto;display:flex;flex-direction:column;gap:12px;padding:24px clamp(12px,4vw,42px)}.history:before{content:'';flex:1 0 0;min-height:0}.bubble{flex:none;align-self:flex-start;max-width:min(82%,650px);padding:10px 14px;border-radius:16px 16px 16px 4px;background:var(--bubble);overflow-wrap:anywhere;white-space:pre-wrap}.mine{align-self:flex-end;background:var(--accent);color:white;border-radius:16px 16px 4px 16px}.bubble img{display:block;max-width:100%;max-height:320px;object-fit:contain;border-radius:8px;margin-top:6px}.attach{display:flex;align-items:center;gap:6px;font-size:13px;margin-bottom:8px}.attach input{max-width:100%;font-size:12px;padding:5px}.bubble small{display:block;font-size:11px;text-align:right;margin-top:6px}.mine small{color:#dbeafe}.empty{margin:auto;color:var(--muted);text-align:center}
.bottom{background:var(--panel);border-top:1px solid var(--line);padding:10px 16px max(10px,env(safe-area-inset-bottom))}.composer{display:flex;align-items:flex-end;gap:8px}.composer textarea{flex:1;min-width:0;resize:vertical;max-height:130px;min-height:46px}.hint{display:block;font-size:12px;margin:7px 0 0}.status{font-size:12px;color:var(--muted)}
@media(max-width:520px){.top{padding:calc(10px + env(safe-area-inset-top)) 10px 10px;gap:8px;flex-wrap:wrap}.heading{min-width:100px}.avatar{width:34px;height:34px}.top select{max-width:85px}.history{padding:14px 10px}.bottom{padding-inline:10px}.composer button{padding-inline:10px}.hint{display:none}}

:root{--bg:#eef3fc;--panel:#fff;--text:#172139;--muted:#68778f;--line:#e0e7f1;--bubble:#edf0f5;--out:#dce9ff;--accent:#1765ed;--shadow:0 12px 40px #294d8d12;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",system-ui,sans-serif}
@media(prefers-color-scheme:dark){:root:not([data-theme]){--bg:#111827;--panel:#1b2535;--text:#e6edf8;--muted:#a1b0c5;--line:#303d50;--bubble:#29364a;--out:#284779;--shadow:none}}
:root[data-theme=dark]{--bg:#111827;--panel:#1b2535;--text:#e6edf8;--muted:#a1b0c5;--line:#303d50;--bubble:#29364a;--out:#284779;--shadow:none}
body{background:radial-gradient(ellipse at bottom left,#477ae51a,transparent 55%),var(--bg)}
.app{max-width:none;border:0;display:grid;grid-template-columns:260px minmax(0,1fr);grid-template-rows:auto minmax(0,1fr);gap:20px;padding:0 24px 24px}
.top{grid-column:1/-1;margin:0 -24px;padding:calc(12px + env(safe-area-inset-top)) 24px 12px;min-height:72px;box-shadow:0 2px 12px #294d8d08}
.top .avatar{border-radius:15px;background:var(--accent)}
.heading strong{font-size:21px;letter-spacing:-.7px}
.top .secondary,.top select{border:1px solid var(--line);border-radius:9px;color:var(--text);background:var(--panel);padding:9px 12px;text-decoration:none;white-space:nowrap}
.top form{margin:0}
.client-rail{min-width:0;align-self:start;background:var(--panel);border:1px solid var(--line);border-radius:18px;padding:16px;box-shadow:var(--shadow)}
.client-profile,.support-head{display:flex;align-items:center;gap:12px}
.client-profile strong,.client-profile small,.support-head strong,.support-head small{display:block}
.client-profile .avatar,.support-head .avatar{background:var(--out);color:var(--text);border-radius:50%}
.client-profile{padding-bottom:16px;border-bottom:1px solid var(--line)}
.rail-link{margin:14px 0;background:var(--out);padding:13px;border-radius:11px;display:block;font-weight:650;color:var(--text);text-decoration:none}
.support-note{padding:20px 12px;text-align:center;border:1px solid var(--line);border-radius:14px}
.support-note .avatar{margin:0 auto 12px;background:var(--out);color:var(--accent)}
.support-note p{font-size:13px;color:var(--muted);margin:8px 0 0}
.client-chat{min-width:0;min-height:0;display:flex;flex-direction:column;border:1px solid var(--line);border-radius:18px;background:var(--panel);overflow:hidden;box-shadow:var(--shadow)}
.support-head{padding:16px 22px;border-bottom:1px solid var(--line)}
.support-head strong{font-size:17px}
.history{background:var(--panel);padding:24px clamp(14px,3vw,46px);gap:13px}
.bubble{max-width:min(78%,760px);background:var(--bubble);border-radius:15px;padding:10px 15px}
.mine{background:var(--out);color:var(--text);border-radius:15px}
.mine small{color:var(--muted)}
.bottom{padding:14px 18px max(14px,env(safe-area-inset-bottom))}
.composer textarea{background:var(--bg);resize:none;min-height:48px;padding:12px 14px;border-radius:12px}
.icon-action{width:46px;height:46px;flex:none;display:grid;place-items:center;border-radius:12px;padding:0}
.attach.icon-action{position:relative;margin:0;border:1px solid var(--line);background:var(--panel);color:var(--muted);cursor:pointer}
.attach.icon-action:focus-within{outline:2px solid var(--accent)}
.attach.icon-action input{position:absolute;inset:0;opacity:0;width:100%;height:100%;cursor:pointer}
.attachment-name{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--muted);font-size:12px;margin:0 0 6px}
.attachment-name:empty{display:none}
.login{box-shadow:var(--shadow);border-radius:22px;padding:32px}
@media(max-width:780px){.app{display:flex;gap:0;padding:0}.top{margin:0;padding:calc(9px + env(safe-area-inset-top)) 10px 9px;gap:6px;flex-wrap:wrap}.top .secondary,.top select{font-size:12px;padding:7px}.heading strong{font-size:17px}.client-rail{display:none}.client-chat{flex:1;border:0;border-radius:0;box-shadow:none}.support-head{padding:10px 14px}.history{padding:14px 12px}.bubble{max-width:88%}.bottom{padding-inline:10px}.icon-action{width:42px;height:46px}}
.login .remember-choice{display:flex;align-items:center;gap:9px;font-size:14px;cursor:pointer}.login .remember-choice input{width:17px;height:17px;margin:0;accent-color:var(--accent)}
.top .top-icon{display:grid;place-items:center;width:38px;height:38px;padding:0;flex:none}.top .top-icon[aria-pressed=true]{background:var(--out);color:var(--text)}.top .top-icon[data-pending=true]{border-color:#d99b36}.theme-switch{display:flex;border:1px solid var(--line);border-radius:10px;padding:3px;gap:2px}.theme-switch button{background:transparent;color:var(--text);font-size:12px;padding:7px 9px;border-radius:7px}.theme-switch button[aria-pressed=true]{background:var(--out);font-weight:650}.heading .status:empty{display:none}.history{gap:8px;padding-block:16px}.bubble{padding:8px 12px}.bubble small{margin-top:3px}.bubble img{max-height:280px;cursor:zoom-in}.date-divider{align-self:center;border-radius:20px;background:var(--bg);color:var(--muted);padding:3px 11px;font-size:12px;margin:8px 0}.app>.error{grid-column:1/-1;position:fixed;z-index:3;top:76px;left:50%;transform:translateX(-50%);background:var(--panel);border:1px solid var(--line);border-radius:10px;max-width:90vw}#image-viewer{border:1px solid var(--line);border-radius:14px;background:var(--panel);color:var(--text);padding:46px 16px 16px;max-width:96vw;max-height:94dvh;text-align:center}#image-viewer::backdrop{background:#000c}#image-viewer img{display:block;object-fit:contain;max-width:min(90vw,1600px);max-height:76dvh;margin:auto}#close-image{position:absolute;right:8px;top:6px;background:transparent;color:var(--text);font-size:28px;padding:0 10px}#original-image{display:inline-block;color:var(--text);margin-top:10px;font-size:13px}
@media(max-width:780px){.app{width:100%;max-width:100%;min-width:0}.top,.client-chat,.bottom,.composer{min-width:0;max-width:100%}.composer textarea{width:0;flex:1 1 0}.composer .icon-action{flex:0 0 42px}.top .heading{flex:1 1 100px}.top .top-icon{flex:0 0 33px}}
@media(max-width:780px){.theme-switch button{padding:6px;font-size:11px}.top .top-icon{width:33px;height:33px}.heading{min-width:100px}.top .theme-switch{order:1}.top{gap:6px}.history{gap:8px}}
 
.client-menu{position:relative;flex:none}.client-menu summary{list-style:none;cursor:pointer;font-size:26px;padding:0 12px;color:var(--text)}.client-menu summary::-webkit-details-marker{display:none}.client-menu-body{position:absolute;right:0;top:100%;z-index:20;background:var(--panel);border:1px solid var(--line);border-radius:12px;padding:10px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;width:215px;box-shadow:0 8px 24px #0003}.client-menu-body .theme-switch{order:2;width:100%;justify-content:space-between}.attachment-preview{display:flex;align-items:center;gap:8px;margin-bottom:6px;min-width:0}.attachment-preview[hidden]{display:none}.attachment-preview img{width:48px;height:48px;object-fit:cover;border-radius:6px}.attachment-preview span{flex:1;margin:0}.attachment-preview button{background:transparent;color:var(--muted);font-size:22px;padding:4px 10px}
@media(max-width:780px){.top{flex-wrap:nowrap;min-height:0;padding:calc(7px + env(safe-area-inset-top)) 12px 7px}.support-head{display:none}.history{padding:10px;gap:6px}.bubble{padding:6px 9px;border-radius:12px}.bottom{padding:7px 10px max(7px,env(safe-area-inset-bottom))}.composer textarea{min-height:40px;height:40px;padding:8px 10px;font-size:16px}.composer .icon-action{height:40px}.top .theme-switch{order:2}}

/* Messenger layout: avoid intrinsic image sizes and inherited preformatted whitespace. */
.history{background:var(--bg);gap:5px;padding:12px clamp(10px,3vw,32px)}
.bubble{white-space:normal;display:flex;flex-direction:column;align-items:flex-start;width:fit-content;max-width:min(82%,420px);padding:6px 9px;border-radius:13px 13px 13px 4px;background:var(--panel);box-shadow:0 1px 2px #0001}
.mine{background:var(--out);border-radius:13px 13px 4px 13px}
.message-text{white-space:pre-wrap;overflow-wrap:anywhere;max-width:100%}.message-text:empty{display:none}
.bubble a{display:block;max-width:100%;width:fit-content;line-height:0}
.bubble img{display:block;width:auto;height:auto;max-width:100%;max-height:210px;object-fit:contain;margin:0;border-radius:8px}
.bubble small{align-self:flex-end;margin:2px 0 0;font-size:10px;line-height:1.2}
.attachment-delete{align-self:flex-end;background:transparent;color:var(--muted);font-size:11px;padding:5px 0;border-radius:0}
@media(max-width:780px){.top{padding:calc(4px + env(safe-area-inset-top)) 12px 4px;gap:8px}.top .avatar{width:32px;height:32px}.heading strong{font-size:16px;line-height:1.2}.heading small{font-size:11px}.heading .status{font-size:11px;line-height:1.2}.history{padding:8px 10px}.bubble{max-width:80%;font-size:14px}.bubble img{max-height:190px}.bottom{padding:6px 8px max(6px,env(safe-area-inset-bottom))}.composer{gap:6px}.composer textarea{min-height:36px;height:36px;max-height:116px;padding:7px 10px;border-radius:18px;line-height:20px}.composer .icon-action{height:36px;width:36px;flex-basis:36px;border-radius:50%}.composer .attach{border:0}.date-divider{margin:4px 0;font-size:11px}}
/* Mobile-first support entry screen. */
.welcome-shell{min-height:100dvh;display:grid;place-items:center;padding:calc(24px + env(safe-area-inset-top)) 18px calc(24px + env(safe-area-inset-bottom))}
.welcome-card{width:100%;max-width:440px;background:var(--panel);border:1px solid var(--line);border-radius:24px;padding:26px;box-shadow:var(--shadow)}
.welcome-brand{display:flex;align-items:center;gap:12px;margin-bottom:24px;font-weight:750;letter-spacing:.5px}
.welcome-brand span{width:38px;height:38px;display:grid;place-items:center;border-radius:12px;background:var(--accent);color:white;letter-spacing:1px}
.welcome-card h1{font-size:27px;line-height:1.2;letter-spacing:-.7px;margin:0 0 10px}
.welcome-card p{color:var(--muted);margin:0 0 18px;line-height:1.55}
.welcome-card .primary-link{display:flex;align-items:center;justify-content:center;gap:8px;min-height:49px;width:100%;text-decoration:none;background:var(--accent);color:white;border-radius:12px;font-weight:650;font-size:15px;padding:12px}
.welcome-card .secondary-link{display:flex;justify-content:center;align-items:center;min-height:46px;color:var(--text);border:1px solid var(--line);border-radius:12px;text-decoration:none;font-weight:600;margin-top:10px;padding:10px}
.welcome-card .welcome-note{font-size:12px;margin:14px 0 0;text-align:center}
.welcome-card label{display:block;font-size:13px;font-weight:600;margin:0 0 14px}
.welcome-card label input:not([type=checkbox]),.welcome-card textarea{display:block;width:100%;margin-top:5px;font-size:16px;background:var(--bg);border-radius:10px}
.welcome-card textarea{min-height:108px;resize:vertical}
.welcome-card .remember-choice{display:flex;align-items:center;gap:9px;font-weight:400}.welcome-card .remember-choice input{width:17px;height:17px;accent-color:var(--accent)}
.welcome-card .error{background:#e05b6012;border-radius:9px;padding:9px 12px;margin:0 0 14px;color:#df6266;font-size:13px}
.welcome-card .back-link{display:inline-block;color:var(--accent);text-decoration:none;font-size:13px;margin:0 0 14px}
.welcome-card .trap{position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden}
.contact-recovery{border:1px solid var(--line);background:var(--panel);border-radius:12px;padding:14px;margin:8px;color:var(--text);font-size:13px;flex:none}
.contact-recovery strong{display:block;font-size:15px;overflow-wrap:anywhere;margin:5px 0}.contact-recovery p{margin:4px 0}.contact-recovery button{padding:7px 10px;font-size:12px}
@media(max-width:480px){.welcome-card{padding:22px;border-radius:20px}.welcome-card h1{font-size:24px}.welcome-brand{margin-bottom:20px}}
.contact-password-row{display:flex;align-items:stretch;gap:8px;margin-top:-8px}.contact-password-row input{min-width:0;flex:1;font-size:16px;background:var(--bg)}.contact-password-row button{background:var(--bg);color:var(--text);border:1px solid var(--line);font-size:12px;padding:8px 10px}.welcome-card .contact-password-hint{font-size:12px;margin:6px 0 16px}

/* First-contact onboarding is independent of the conversation layout. */
.contact-onboarding{position:fixed;inset:0;margin:auto;width:min(440px,calc(100% - 32px));max-height:calc(100dvh - 32px);overflow:auto;padding:26px;border:1px solid var(--line);border-radius:24px;background:var(--panel);color:var(--text);box-shadow:0 24px 80px #0005;text-align:center;z-index:100}
.contact-onboarding::backdrop{background:#080e1caa;backdrop-filter:blur(4px)}
.contact-onboarding-icon{width:58px;height:58px;display:grid;place-items:center;margin:0 auto 15px;border-radius:18px;background:var(--out);color:var(--accent)}
.contact-kicker{font-size:10px;font-weight:750;letter-spacing:1.3px;color:var(--muted);margin:0 0 7px}
.contact-onboarding h2{font-size:24px;line-height:1.2;letter-spacing:-.6px;margin:0 0 10px}
.contact-intro{font-size:14px;line-height:1.55;color:var(--muted);margin:0 0 18px}
.contact-recommended{font-size:11px;font-weight:650;color:var(--text);margin-bottom:7px}
.contact-primary{display:flex;align-items:center;justify-content:center;gap:10px;background:var(--accent);color:#fff;text-decoration:none;min-height:48px;border-radius:12px;padding:12px;font-weight:700}
.contact-credentials-box{margin-top:12px;text-align:left;border:1px solid var(--line);border-radius:12px;padding:0 12px}
.contact-credentials-box summary{cursor:pointer;min-height:46px;padding:12px 0;font-weight:600;text-align:center}
.contact-credentials-box p{font-size:12px;color:var(--muted);margin:0 0 10px}
#contact-credentials{background:var(--bg);border-radius:10px;padding:10px;text-align:left;overflow-wrap:anywhere}
#contact-credentials small,#contact-credentials strong{display:block}
#contact-credentials div+div{margin-top:8px}
.contact-copy{width:100%;margin:10px 0;background:var(--out);color:var(--text);font-size:13px;font-weight:600}
#contact-copy-status{display:block;font-size:12px;color:var(--muted);text-align:center}
.contact-skip{background:transparent;color:var(--muted);font-size:13px;min-height:44px;margin-top:5px;width:100%}
@media(max-width:480px){.contact-onboarding{padding:22px;border-radius:20px}.contact-onboarding h2{font-size:22px}}
</style></head><body>
<script nonce="<?=esc($nonce)?>">
if(window.isSecureContext&&'serviceWorker' in navigator){navigator.serviceWorker.register('/vipv-client-sw.js',{scope:'/portal.php'}).catch(()=>{})}
</script>
<?php if($emailPage||(!isset($_SESSION['account_id'])&&$entryMode==='email')):?>
<main class="welcome-shell"><section class="welcome-card"><div class="welcome-brand"><span aria-hidden="true">•••</span>VIPV123</div>
<a class="back-link" href="<?=$emailPage?'/portal.php':'/portal.php?login=1'?>">← Назад</a>
<h1><?=$emailPage?'Электронная почта':'Вход по email'?></h1>
<?php if($error!==''):?><p class="error" role="alert"><?=esc($error)?></p><?php endif;?>
<?php if(isset($_SESSION['email_notice'])):?><p role="status"><?=esc((string)$_SESSION['email_notice'])?></p><?php unset($_SESSION['email_notice']);endif;?>
<?php if($emailPage&&$linkedEmail!==''):?>
<p>Подтверждённый адрес: <strong><?=esc($linkedEmail)?></strong></p><p>Теперь можно продолжить переписку на другом устройстве по коду из письма. Для изменения адреса обратитесь в поддержку.</p>
<a class="primary-link" href="/portal.php">Вернуться в чат</a>
<?php elseif(!$emailReady):?><p>Вход по почте временно недоступен. Используйте логин и пароль.</p>
<?php else:
$pending=$_SESSION['email_pending']??[];
$pendingActive=($pending['purpose']??'')===($emailPage?'link':'login')&&(int)($pending['expires']??0)>time();
?>
<p><?=$emailPage?'Привяжите почту, чтобы не потерять доступ к переписке.':'Введите ранее подтверждённый адрес. Мы пришлём одноразовый код.'?></p>
<?php if($pendingActive):?>
<p role="status">Если отправка доступна, код направлен на <?=esc((string)$pending['email'])?>. Проверьте входящие и спам.</p>
<form method="post" action="/portal.php?email=1"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="email-verify">
<label>Код из письма<input name="email_code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label>
<button class="primary-link"><?=$emailPage?'Подтвердить почту':'Войти'?></button></form>
<?php endif;?>
<form method="post" action="/portal.php?email=1" style="margin-top:16px"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="email-request">
<label>Email<input name="email_address" type="email" autocomplete="email" required maxlength="254" value="<?=esc(is_string($_POST['email_address']??null)?$_POST['email_address']:(string)($pending['email']??''))?>"></label>
<?php if($emailPage):?><label>Текущий пароль аккаунта поддержки<input name="current_password" type="password" autocomplete="current-password" maxlength="72" required></label><?php endif;?>
<button class="<?=$pendingActive?'secondary-link':'primary-link'?>" style="width:100%;background:<?=$pendingActive?'var(--panel)':'var(--accent)'?>"><?=$pendingActive?'Запросить новый код':'Получить код'?></button>
</form><p class="welcome-note">Код действует 5 минут. Повторная отправка — через 60 секунд.</p>
<?php endif;?></section></main>
<?php elseif (isset($_SESSION['account_id']) && isset($_GET['settings'])): ?>
<main class="login"><h1>Смена пароля</h1>
<?php if(!empty($_SESSION['password_changed'])): unset($_SESSION['password_changed']); ?><p role="status">Пароль изменён. Остальные сеансы завершены.</p><?php endif;?>
<?php if($error!==''):?><p class="error" role="alert"><?=esc($error)?></p><?php endif;?>
<form method="post" action="/portal.php?settings=1">
<input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="change-password">
<label>Текущий пароль<input type="password" name="current_password" autocomplete="current-password" required maxlength="72"></label>
<label>Новый пароль<input type="password" name="new_password" autocomplete="new-password" required minlength="8" maxlength="72" pattern="(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}" title="8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов."><small>8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов.</small></label>
<label>Повтори новый пароль<input type="password" name="confirm_password" autocomplete="new-password" required minlength="8" maxlength="72" pattern="(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}"></label>
<button>Сохранить пароль</button></form>
<p><a href="/portal.php?email=1" style="color:var(--accent)">Привязать электронную почту</a></p><p><a href="/portal.php" style="color:var(--accent)">Вернуться в чат</a></p></main>
<?php elseif (isset($_SESSION['account_id'])): ?>
<main class="app"><header class="top"><div class="avatar" aria-hidden="true">•••</div><div class="heading"><strong>Поддержка</strong><small>Аккаунт · <?=esc($_SESSION['login'])?></small><span class="status" id="status" role="status">Загрузка…</span></div>
<details class="client-menu"><summary aria-label="Настройки чата">⋮</summary><div class="client-menu-body"><button type="button" class="secondary top-icon" id="sound" aria-pressed="false" aria-label="Звук выключен" title="Звук выключен"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9v6h4l5 4V5L7 9H3Zm13 0 5 6m0-6-5 6"/></svg></button><div id="theme" class="theme-switch" role="group" aria-label="Тема"><button type="button" data-value="auto">Авто</button><button type="button" data-value="light">Светлая</button><button type="button" data-value="dark">Тёмная</button></div>
<a class="secondary top-icon" href="/portal.php?email=1" title="Привязать email" aria-label="Электронная почта"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg></a><a class="secondary top-icon" href="/portal.php?settings=1" title="Сменить пароль" aria-label="Сменить пароль"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2"/></svg></a><form method="post"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="logout"><button class="secondary top-icon" title="Выйти" aria-label="Выйти"><svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 3H4v18h6m4-15 6 6-6 6m-6-6h12"/></svg></button></form></div></details></header>
<?php if ($error !== ''): ?><p class="error" role="alert"><?=esc($error)?></p><?php endif; ?>
<aside class="client-rail"><div class="client-profile"><div class="avatar" aria-hidden="true"><?=esc(strtoupper(substr($_SESSION['login'],0,1)))?></div><div><strong>Мой аккаунт</strong><small><?=esc($_SESSION['login'])?></small></div></div><a class="rail-link" href="/portal.php" aria-current="page">Поддержка</a><div class="support-note"><div class="avatar" aria-hidden="true">П</div><strong>Поддержка клиентов</strong><p>Поможем с настройкой, подключением и вопросами по сервису.</p></div></aside><section class="client-chat"><header class="support-head"><div class="avatar" aria-hidden="true">П</div><div><strong>Поддержка</strong><small>Служба помощи</small></div></header><?php if(isset($_SESSION['new_contact_password'])):$newContactPassword=(string)$_SESSION['new_contact_password'];unset($_SESSION['new_contact_password']);?>
<dialog class="contact-onboarding" id="contact-recovery" aria-labelledby="contact-title">
<div class="contact-onboarding-icon" aria-hidden="true"><svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="m3 7 9 6 9-6"/></svg></div>
<p class="contact-kicker">АККАУНТ СОЗДАН</p>
<h2 id="contact-title">Не потеряйте доступ к переписке</h2>
<p class="contact-intro">Привяжите электронную почту, чтобы входить в чат с любого устройства без логина и пароля.</p>
<div class="contact-recommended">Рекомендуем · вход по коду из письма</div>
<a class="contact-primary" id="contact-link-email" href="/portal.php?email=1">Привязать email <span aria-hidden="true">→</span></a>
<details class="contact-credentials-box" id="contact-save-details"><summary>Сохранить логин и пароль</summary>
<p>Пароль показывается только один раз. Сохраните данные перед выходом из окна.</p>
<div id="contact-credentials"><div><small>Логин</small><strong><?=esc($_SESSION['login'])?></strong></div><div><small>Пароль</small><strong><?=esc($newContactPassword)?></strong></div></div>
<button type="button" class="contact-copy" id="contact-copy">Копировать данные</button><span id="contact-copy-status" role="status"></span>
</details>
<button type="button" class="contact-skip" id="contact-dismiss">Пропустить и перейти в чат</button>
</dialog>
<script nonce="<?=esc($nonce)?>">(function(){
const box=document.getElementById('contact-recovery'),details=document.getElementById('contact-save-details'),copy=document.getElementById('contact-copy'),status=document.getElementById('contact-copy-status');
function dismiss(){box.close();box.remove()}
box.addEventListener('cancel',e=>{e.preventDefault();dismiss()});
document.getElementById('contact-dismiss').addEventListener('click',dismiss);
copy.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(document.getElementById('contact-credentials').innerText);status.textContent='Данные скопированы';copy.textContent='Скопировано'}catch(e){status.textContent='Скопируйте данные вручную.'}});
if(typeof box.showModal==='function')box.showModal();else box.setAttribute('open','');
})();</script>
<?php endif;?>
<?php if(isset($_SESSION['contact_draft'])):?><p class="contact-recovery" role="alert">Аккаунт создан, но первое сообщение не отправилось. Оно сохранено в поле ввода — нажмите отправку.</p><?php endif;?>
<div class="history" id="history" role="log" aria-label="Переписка">
<?php if (!$history): ?><p class="empty">Напишите нам. Ответ появится здесь.</p><?php endif; ?>
<?php foreach ($history as $m): ?><div class="bubble <?=((int)$m['user_id']===0?'mine':'')?>" data-id="<?=(int)$m['id']?>"><?php if((int)$m['user_id']>0):?><strong class="operator-name" style="display:block;font-size:12px;margin-bottom:3px"><?=esc((string)($m['name_support']?:'Оператор'))?></strong><?php endif;?><span class="message-text"><?=esc((string)$m['msg'])?></span><?php if ($m['image']): ?><a href="/portal.php?image=<?=(int)$m['image']?>" target="_blank" rel="noopener"><img src="/portal.php?image=<?=(int)$m['image']?>" alt="Скриншот" loading="eager"></a><?php if((int)$m['user_id']===0):?><button type="button" class="attachment-delete" data-file="<?=(int)$m['image']?>" data-message="<?=(int)$m['id']?>">Удалить фото</button><?php endif;?><?php endif; ?><small><time data-ts="<?=(int)$m['time']?>"><?=esc(gmdate('d.m H:i',(int)$m['time']))?> UTC</time></small></div><?php endforeach; ?>
</div><footer class="bottom"><form method="post" enctype="multipart/form-data" id="composer"><div id="attachment-preview" class="attachment-preview" hidden><img id="attachment-thumb" alt="Вложение"><span id="attachment-name" class="attachment-name" role="status"></span><button type="button" id="attachment-remove" aria-label="Удалить вложение">×</button></div><div class="composer"><label class="attach icon-action" title="Прикрепить скриншот (до 20 МБ)"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5 11.4 21a6 6 0 0 1-8.5-8.5L14 1.5a4 4 0 0 1 5.7 5.7L8.6 18.3a2 2 0 0 1-2.8-2.8L16 5.3"/></svg><input type="file" name="screenshot" id="screenshot" accept="image/png,image/jpeg" aria-label="Прикрепить скриншот"></label><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="send"><textarea name="message" id="message" rows="1" maxlength="500" placeholder="Написать сообщение…" aria-label="Сообщение"><?=esc($error !== '' && isset($message) ? $message : (string)($_SESSION['contact_draft']??''))?></textarea><button id="send" class="icon-action" aria-label="Отправить" title="Отправить"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4 20-7Z M22 2 11 13"/></svg></button></div></form><small class="hint">Enter — отправить · Shift+Enter — новая строка</small></footer></section></main><dialog id="image-viewer" aria-label="Просмотр скриншота"><button type="button" id="close-image" aria-label="Закрыть" title="Закрыть">×</button><img id="full-image" alt="Скриншот"><a id="original-image" target="_blank" rel="noopener">Открыть оригинал</a></dialog>
<script nonce="<?=esc($nonce)?>">
(()=>{'use strict';
const history=document.getElementById('history'), status=document.getElementById('status'), theme=document.getElementById('theme'), input=document.getElementById('message'), form=document.getElementById('composer');
function setTheme(v){if(v==='auto')delete document.documentElement.dataset.theme;else document.documentElement.dataset.theme=v;theme.querySelectorAll('button').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.value===v)));try{localStorage.setItem('vipv-theme',v)}catch(e){}}
let pref='auto';try{pref=localStorage.getItem('vipv-theme')||'auto'}catch(e){}setTheme(['auto','light','dark'].includes(pref)?pref:'auto');theme.addEventListener('click',e=>{const b=e.target.closest('[data-value]');if(b)setTheme(b.dataset.value)});
const fmt=new Intl.DateTimeFormat('ru-RU',{hour:'2-digit',minute:'2-digit'}), dateFmt=new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'long',year:'numeric'});
function time(ts){return fmt.format(new Date(Number(ts)*1000))}
let follow=true;function bottom(){history.scrollTop=history.scrollHeight}function dates(){history.querySelectorAll('.date-divider').forEach(el=>el.remove());let last='';for(const el of history.querySelectorAll('[data-id]')){const t=el.querySelector('time[data-ts]');if(!t)continue;const d=new Date(Number(t.dataset.ts)*1000),key=d.toDateString();t.textContent=time(t.dataset.ts);if(key!==last){const day=document.createElement('div');day.className='date-divider';day.textContent=key===new Date().toDateString()?'Сегодня':dateFmt.format(d);el.before(day);last=key}}}history.addEventListener('scroll',()=>{follow=history.scrollHeight-history.scrollTop-history.clientHeight<100});history.addEventListener('load',e=>{if(e.target.tagName==='IMG'&&follow)bottom()},true);if('ResizeObserver' in window){const observer=new ResizeObserver(()=>{if(follow)bottom()});observer.observe(history)}dates();bottom();
const viewer=document.getElementById('image-viewer'),fullImage=document.getElementById('full-image'),original=document.getElementById('original-image');history.addEventListener('click',e=>{const a=e.target.closest('a');if(!a||!a.querySelector('img')||!viewer.showModal||e.metaKey||e.ctrlKey||e.shiftKey)return;e.preventDefault();fullImage.src=a.href;original.href=a.href;viewer.showModal()});document.getElementById('close-image').addEventListener('click',()=>viewer.close());viewer.addEventListener('click',e=>{if(e.target===viewer)viewer.close()});viewer.addEventListener('close',()=>fullImage.removeAttribute('src'));
input.addEventListener('keydown',e=>{if(e.key==='Enter'&&!e.shiftKey&&!e.isComposing&&!e.ctrlKey&&!e.altKey&&!e.metaKey){e.preventDefault();if(input.value.trim()||document.getElementById('screenshot').files.length)form.requestSubmit()}});
async function compressAttachment(file){
    if(!['image/jpeg','image/png'].includes(file.type))return file;
    let url=null,img=null,canvas=null;
    try{
        url=URL.createObjectURL(file);
        img=new Image();
        await new Promise((resolve,reject)=>{img.onload=resolve;img.onerror=reject;img.src=url});
        const w=img.naturalWidth,h=img.naturalHeight;
        if(!w||!h||w*h>40000000||Math.max(w,h)>12000)return file;
        const ratio=Math.min(1,1920/Math.max(w,h));
        if(ratio===1&&file.size<=256*1024)return file;
        canvas=document.createElement('canvas');
        canvas.width=Math.max(1,Math.round(w*ratio));canvas.height=Math.max(1,Math.round(h*ratio));
        const ctx=canvas.getContext('2d',{alpha:file.type==='image/png'});
        if(!ctx)return file;
        ctx.drawImage(img,0,0,canvas.width,canvas.height);
        const encode=(c,type,quality)=>new Promise(resolve=>c.toBlob(resolve,type,quality));
        let best=null;
        if(file.type==='image/png')best=await encode(canvas,'image/png');
        // Flatten transparency only for the JPEG candidate.
        ctx.globalCompositeOperation='destination-over';ctx.fillStyle='#fff';ctx.fillRect(0,0,canvas.width,canvas.height);
        const jpeg=await encode(canvas,'image/jpeg',.82);
        if(jpeg?.type==='image/jpeg'&&(!best||jpeg.size<best.size))best=jpeg;
        if(!best||!['image/png','image/jpeg'].includes(best.type)||!best.size)return file;
        if(ratio===1&&best.size>=file.size)return file;
        return new File([best],best.type==='image/png'?'screenshot.png':'photo.jpg',{type:best.type});
    }catch{return file}
    finally{if(url)URL.revokeObjectURL(url);if(canvas){canvas.width=1;canvas.height=1}}
}
let sending=false;
history.addEventListener('click',async e=>{
 const del=e.target.closest('.attachment-delete');if(!del||sending||!confirm('Удалить фотографию у обеих сторон? Текст сообщения сохранится.'))return;
 sending=true;del.disabled=true;
 try{
  const res=await fetch('/portal.php',{method:'POST',credentials:'same-origin',cache:'no-store',body:new URLSearchParams({action:'delete-attachment',csrf:form.elements.namedItem('csrf').value,message_id:del.dataset.message,file_id:del.dataset.file})});
  const data=await res.json();if(!res.ok||!data.ok)throw Error('Не удалось удалить фотографию.');
  if(!data.cleanup)alert('Вложение удалено из чата, очистка файла требует проверки сервера.');
 }catch(err){alert(err.message||'Не удалось удалить фотографию.')}finally{sending=false;del.disabled=false;previous=null;await poll()}
});
form.addEventListener('submit',async e=>{
    e.preventDefault();
    if(sending||(!input.value.trim()&&!attachment.files.length))return;
    if(soundEnabled)unlockAudio().catch(()=>{});
    const payload=new FormData(), button=document.getElementById('send');
    payload.append('action','send');
    payload.append('csrf',form.elements.namedItem('csrf').value);
    payload.append('message',input.value);
    const original=attachment.files[0];
    sending=true;button.disabled=true;input.disabled=true;attachment.disabled=true;
    status.textContent='Отправка…';
    let failure='';
    try{
        if(original){
            status.textContent='Сжатие изображения…';
            const prepared=await compressAttachment(original);
            if(prepared.size>20*1024*1024)throw Error('Изображение превышает 20 МБ. Выберите файл меньшего размера.');
            payload.append('screenshot',prepared,prepared.name);
            status.textContent='Отправка…';
        }
        const res=await fetch('/portal.php',{method:'POST',body:payload,headers:{'X-Portal-Request':'1'},credentials:'same-origin',cache:'no-store'});
        if(res.status===403||res.status===401)throw Error('Сессия завершена. Скопируйте текст и войдите снова.');
        if(res.status===413)throw Error('Изображение слишком большое.');
        let data;
        try{data=await res.json()}catch{throw Error('Сервер вернул неожиданный ответ (HTTP '+res.status+'). Проверьте переписку перед повтором.')}
        if(!res.ok||data?.ok!==true)throw Error(data?.error||'Не удалось отправить сообщение.');
        input.value='';fitInput();attachment.value='';showAttachment();
    }catch(e){failure=e.message||'Не удалось подтвердить отправку. Проверьте переписку перед повтором.';}
    finally{sending=false;button.disabled=false;input.disabled=false;attachment.disabled=false;await poll();if(failure){status.textContent=failure;window.alert(failure)}}
});
const attachment=document.getElementById('screenshot');
const attachmentName=document.getElementById('attachment-name');
let previewUrl=null;
function showAttachment(){
 const file=attachment.files[0],preview=document.getElementById('attachment-preview'),thumb=document.getElementById('attachment-thumb');
 if(previewUrl)URL.revokeObjectURL(previewUrl);previewUrl=null;thumb.removeAttribute('src');
 preview.hidden=!file;attachmentName.textContent=file?file.name:'';
 if(file){previewUrl=URL.createObjectURL(file);thumb.src=previewUrl}
}
document.getElementById('attachment-remove').addEventListener('click',()=>{if(sending)return;attachment.value='';showAttachment()});
function fitInput(){input.style.height='auto';input.style.height=Math.min(116,input.scrollHeight)+'px'}
input.addEventListener('input',fitInput);fitInput();
attachment.addEventListener('change',showAttachment);
function useImage(files){const file=Array.from(files).find(f=>['image/png','image/jpeg'].includes(f.type));if(!file)return false;try{const dt=new DataTransfer();dt.items.add(file);attachment.files=dt.files;showAttachment();return true}catch(e){return false}}
input.addEventListener('paste',e=>{if(useImage(e.clipboardData.files))e.preventDefault()});
history.addEventListener('dragover',e=>{if(Array.from(e.dataTransfer.types).includes('Files'))e.preventDefault()});history.addEventListener('drop',e=>{e.preventDefault();useImage(e.dataTransfer.files)});
let busy=false,previous=null,latest=0,audio=null,soundEnabled=false;
try{soundEnabled=localStorage.getItem('vipv-sound')==='on'}catch(e){}
const sound=document.getElementById('sound');
function soundLabel(){const running=audio&&audio.state==='running';sound.innerHTML=soundEnabled?"<svg viewBox=\"0 0 24 24\" width=\"20\" height=\"20\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.7\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M3 9v6h4l5 4V5L7 9H3Zm13-2a7 7 0 0 1 0 10m3-13a11 11 0 0 1 0 16\"/></svg>":"<svg viewBox=\"0 0 24 24\" width=\"20\" height=\"20\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.7\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M3 9v6h4l5 4V5L7 9H3Zm13 0 5 6m0-6-5 6\"/></svg>";sound.title=soundEnabled?(running?'Звук включён':'Нажмите для активации звука'):'Звук выключен';sound.setAttribute('aria-label',sound.title);sound.setAttribute('aria-pressed',String(soundEnabled));sound.dataset.pending=String(soundEnabled&&!running)}
function saveSound(){try{localStorage.setItem('vipv-sound',soundEnabled?'on':'off')}catch(e){}}
async function unlockAudio(){const AC=window.AudioContext||window.webkitAudioContext;if(!AC)throw Error('unsupported');if(!audio){audio=new AC();audio.addEventListener('statechange',soundLabel)}if(audio.state!=='running')await audio.resume();soundLabel()}
function tone(){if(!soundEnabled||!audio||audio.state!=='running')return;try{const o=audio.createOscillator(),g=audio.createGain();o.type='sine';o.frequency.setValueAtTime(780,audio.currentTime);g.gain.setValueAtTime(.07,audio.currentTime);g.gain.exponentialRampToValueAtTime(.001,audio.currentTime+.22);o.connect(g);g.connect(audio.destination);o.start();o.stop(audio.currentTime+.24)}catch(e){}}
soundLabel();
sound.addEventListener('click',async()=>{if(soundEnabled&&audio&&audio.state==='running'){soundEnabled=false;saveSound();soundLabel();return}soundEnabled=true;saveSound();try{await unlockAudio();tone()}catch(e){sound.title='Звук недоступен';sound.setAttribute('aria-label',sound.title)}});
document.addEventListener('pointerdown',e=>{if(!sound.contains(e.target)&&soundEnabled&&(!audio||audio.state!=='running'))unlockAudio().catch(()=>{})});
document.addEventListener('keydown',()=>{if(soundEnabled&&(!audio||audio.state!=='running'))unlockAudio().catch(()=>{})});
for(const el of history.querySelectorAll('[data-id]'))latest=Math.max(latest,Number(el.dataset.id));
function render(rows){if(rows.some(m=>Number(m.id)>latest&&Number(m.user_id)>0))tone();for(const m of rows)latest=Math.max(latest,Number(m.id));const signature=JSON.stringify(rows);if(signature===previous)return;previous=signature;const near=history.scrollHeight-history.scrollTop-history.clientHeight<100;const oldTop=history.scrollTop;const frag=document.createDocumentFragment();
if(!rows.length){const p=document.createElement('p');p.className='empty';p.textContent='Напишите нам. Ответ появится здесь.';frag.append(p)}
for(const m of rows){const d=document.createElement('div');d.className='bubble'+(Number(m.user_id)===0?' mine':'');d.dataset.id=m.id;const span=document.createElement('span');span.textContent=m.msg;span.className='message-text';const small=document.createElement('small'),stamp=document.createElement('time');stamp.dataset.ts=m.time;stamp.textContent=time(m.time);small.append(stamp);if(Number(m.user_id)>0){const name=document.createElement('strong');name.className='operator-name';name.style.cssText='display:block;font-size:12px;margin-bottom:3px';name.textContent=m.name_support||'Оператор';d.append(name)}d.append(span);if(m.image){const a=document.createElement('a'),img=document.createElement('img');a.href='/portal.php?image='+encodeURIComponent(m.image);a.target='_blank';a.rel='noopener';img.src=a.href;img.alt='Скриншот';img.loading='eager';a.append(img);d.append(a);if(Number(m.user_id)===0){const del=document.createElement('button');del.type='button';del.className='attachment-delete';del.dataset.file=m.image;del.dataset.message=m.id;del.textContent='Удалить фото';d.append(del)}}d.append(small);frag.append(d)}
history.replaceChildren(frag);dates();follow=near;history.scrollTop=near?history.scrollHeight:oldTop}
async function poll(){if(busy||sending)return;busy=true;const controller=new AbortController();const timeout=setTimeout(()=>controller.abort(),8000);try{const res=await fetch('/portal.php?history=1',{cache:'no-store',credentials:'same-origin',signal:controller.signal});if(res.status===401){status.textContent='Сессия завершена. Войдите снова.';location.reload();return}if(!res.ok)throw Error('request');const data=await res.json();if(!Array.isArray(data.messages))throw Error('response');render(data.messages);status.textContent=''}catch(e){status.textContent='Нет связи. Повторяем…'}finally{clearTimeout(timeout);busy=false}}
poll();setInterval(poll,4000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)poll()});
})();
</script>
<?php else: ?>
<main class="welcome-shell"><section class="welcome-card"><div class="welcome-brand"><span aria-hidden="true">•••</span>VIPV123</div>
<?php if($entryMode==='welcome'):?>
<h1>Служба поддержки</h1><p>Не работает VPN? Проблемы с подключением, подпиской или оплатой? Напишите нам — поможем разобраться.</p>
<a class="primary-link" href="/portal.php?start=1">Написать в поддержку <span aria-hidden="true">→</span></a>
<a class="secondary-link" href="/portal.php?login=1">Продолжить переписку</a>
<p class="welcome-note">Уже обращались к нам? Войдите, чтобы увидеть свои сообщения.</p>
<?php elseif($entryMode==='start'):?>
<a class="back-link" href="/portal.php">← Назад</a><h1>Новое обращение</h1><p>Расскажите, что случилось. Мы ответим в чате.</p>
<?php if($error!==''):?><p class="error" role="alert"><?=esc($error)?></p><?php endif;?>
<form method="post" action="/portal.php?start=1"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="first-contact">
<label>Как к вам обращаться?<input name="contact_name" required maxlength="60" autocomplete="given-name" placeholder="Ваше имя" value="<?=esc(is_string($_POST['contact_name']??null)?$_POST['contact_name']:'')?>"></label>
<label>Что случилось?<textarea name="message" required minlength="5" maxlength="420" placeholder="Например, VPN перестал подключаться на телефоне"><?=esc(is_string($_POST['message']??null)?$_POST['message']:'')?></textarea></label>
<label for="contact-password">Придумайте пароль</label><div class="contact-password-row"><input id="contact-password" name="contact_password" type="password" required minlength="8" maxlength="72" pattern="(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}" autocomplete="new-password" placeholder="Например, от 8 символов"><button type="button" id="contact-password-toggle" aria-pressed="false" aria-label="Показать пароль">Показать</button></div><p class="contact-password-hint">Латинские буквы и цифры, минимум одна заглавная буква и одна цифра. Не используйте пароль от VPN или других сервисов.</p>
<script nonce="<?=esc($nonce)?>">(function(){const input=document.getElementById('contact-password'),button=document.getElementById('contact-password-toggle');button.addEventListener('click',()=>{const show=input.type==='password';input.type=show?'text':'password';button.textContent=show?'Скрыть':'Показать';button.setAttribute('aria-pressed',String(show));button.setAttribute('aria-label',show?'Скрыть пароль':'Показать пароль')})})();</script>
<div class="trap" aria-hidden="true"><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div>
<button class="primary-link">Отправить обращение</button></form>
<p class="welcome-note">Логин создаётся автоматически из вашего имени. После отправки сохраните логин и пароль, чтобы продолжить переписку с любого устройства.</p>
<?php else:?>
<a class="back-link" href="/portal.php">← Назад</a><h1>Продолжить переписку</h1><p>Введите данные своего аккаунта поддержки.</p>
<?php if($error!==''):?><p class="error" role="alert"><?=esc($error)?></p><?php endif;?>
<form method="post" action="/portal.php?login=1"><input type="hidden" name="csrf" value="<?=esc($_SESSION['csrf'])?>"><input type="hidden" name="action" value="login">
<label>Логин<input name="login" value="<?=esc($login??$rememberedLogin)?>" autocomplete="username" required maxlength="64" autocapitalize="none" spellcheck="false"></label>
<label>Пароль<input name="password" type="password" autocomplete="current-password" required maxlength="72"></label>
<label class="remember-choice"><input type="checkbox" name="remember_me" value="1" <?=((isset($_POST['remember_me'])&&$_POST['remember_me']==='1')||(!isset($_POST['action'])&&$rememberedLogin!==''))?'checked':''?>> Оставаться в системе</label>
<button class="primary-link">Войти</button></form><?php if($emailReady):?><a class="secondary-link" href="/portal.php?email=1">Войти по email</a><?php endif;?><a class="secondary-link" href="/portal.php?start=1">Новое обращение</a>
<?php endif;?></section></main>
<?php endif; ?></body></html>
