<?php
declare(strict_types=1);
require_once __DIR__.'/rw-secrets.php';

function vipvTelegramSchema(PDO $db): void {
    static $ready=false;
    if($ready)return;
    try {
        $db->query('SELECT id,enabled,chat_id,token_secret,generation,last_ok,last_error,heartbeat FROM vipv_telegram_config LIMIT 0');
        $db->query('SELECT message_id,account_id,generation,attempts,next_try FROM vipv_telegram_outbox LIMIT 0');
    } catch(PDOException $e) {
        if((int)($e->errorInfo[1]??0)!==1146)throw $e;
        $db->exec("CREATE TABLE IF NOT EXISTS vipv_telegram_config (
          id TINYINT PRIMARY KEY, enabled TINYINT NOT NULL DEFAULT 0,
          chat_id VARCHAR(24) NOT NULL DEFAULT '', token_secret TEXT NULL,
          generation BIGINT UNSIGNED NOT NULL DEFAULT 0, last_ok BIGINT NOT NULL DEFAULT 0,
          last_error VARCHAR(255) NOT NULL DEFAULT '', heartbeat BIGINT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS vipv_telegram_outbox (
          message_id BIGINT UNSIGNED PRIMARY KEY, account_id BIGINT UNSIGNED NOT NULL,
          generation BIGINT UNSIGNED NOT NULL, attempts INT UNSIGNED NOT NULL DEFAULT 0,
          next_try BIGINT NOT NULL DEFAULT 0, KEY due(next_try,message_id)
        ) ENGINE=InnoDB");
    }
    $db->exec('INSERT IGNORE INTO vipv_telegram_config(id) VALUES(1)');
    $ready=true;
}
function vipvTelegramConfig(PDO $db): array {
    vipvTelegramSchema($db);
    return $db->query('SELECT * FROM vipv_telegram_config WHERE id=1')->fetch(PDO::FETCH_ASSOC);
}
function vipvTelegramToken(array $cfg): string {
    return vipvStoredSecret(['token_key'=>'vipv-support-telegram','bot_secret'=>$cfg['token_secret']??''],'bot');
}
function vipvTelegramValidate(string $token,string $chat): void {
    if(!preg_match('/\A[0-9]{5,20}:[A-Za-z0-9_-]{20,128}\z/D',$token))
        throw new DomainException('Проверьте токен Telegram-бота.');
    if(!preg_match('/\A[1-9][0-9]{0,18}\z/D',$chat))
        throw new DomainException('Укажите числовой Chat ID личного чата с ботом.');
}
function vipvTelegramSend(string $token,string $chat,string $message,?int $account=null): void {
    vipvTelegramValidate($token,$chat);
    $payload=['chat_id'=>$chat,'text'=>$message,'link_preview_options'=>['is_disabled'=>true]];
    if($account!==null)$payload['reply_markup']=['inline_keyboard'=>[[['text'=>'Открыть обращение','url'=>'https://support.security12.tech/index.php/site_admin/chat/portalinbox?client='.$account]]]];
    $ctx=stream_context_create(['http'=>['method'=>'POST','header'=>"Content-Type: application/json\r\nConnection: close\r\n",'content'=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE),'timeout'=>8,'ignore_errors'=>true,'follow_location'=>0],'ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]);
    $raw=@file_get_contents('https://api.telegram.org/bot'.$token.'/sendMessage',false,$ctx,0,65536);
    if($raw===false)throw new DomainException('Нет связи с Telegram API.');
    $result=json_decode($raw,true);
    if(!is_array($result)||($result['ok']??false)!==true){
        $code=(int)($result['error_code']??0);
        $msg=match($code){400=>'Telegram отклонил запрос. Проверьте Chat ID и нажмите Start у бота.',401=>'Telegram отклонил токен бота.',403=>'Бот не может писать в этот чат. Проверьте блокировку и нажмите Start.',429=>'Telegram ограничил частоту отправки.',default=>'Не удалось доставить уведомление в Telegram.'};
        throw new DomainException($msg,$code===429?min(3600,max(10,(int)($result['parameters']['retry_after']??60))):0);
    }
}
function vipvTelegramSave(PDO $db,bool $enabled,string $token,string $chat): void {
    $old=vipvTelegramConfig($db);
    if($token==='')$token=vipvTelegramToken($old);
    if($enabled){
        vipvTelegramValidate($token,$chat);
        vipvTelegramSend($token,$chat,'vipv123chat: уведомления техподдержки подключены.');
    }elseif($token!==''||$chat!==''){
        vipvTelegramValidate($token,$chat);
    }
    $secret=$token!==''?vipvSecretEncrypt($token,'vipv-support-telegram:bot'):null;
    $db->beginTransaction();
    try{
        $db->prepare('UPDATE vipv_telegram_config SET enabled=?,chat_id=?,token_secret=?,generation=generation+1,last_ok=?,last_error=? WHERE id=1')->execute([(int)$enabled,$chat,$secret,$enabled?time():0,'']);
        $db->exec('DELETE FROM vipv_telegram_outbox');
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
// Call only inside the same transaction that persists a client message.
// No historical messages are queued when the integration is enabled.
function vipvTelegramEnqueue(PDO $db,int $message,int $account): void {
    $q=$db->prepare('INSERT IGNORE INTO vipv_telegram_outbox(message_id,account_id,generation) SELECT ?,?,generation FROM vipv_telegram_config WHERE id=1 AND enabled=1');
    $q->execute([$message,$account]);
}
function vipvTelegramDeliver(PDO $db): bool {
    $cfg=vipvTelegramConfig($db);
    $db->prepare('UPDATE vipv_telegram_config SET heartbeat=? WHERE id=1')->execute([time()]);
    if(!(int)$cfg['enabled'])return false;
    $q=$db->prepare('SELECT o.message_id,o.account_id,o.attempts,m.msg,a.login FROM vipv_telegram_outbox o LEFT JOIN lh_msg m ON m.id=o.message_id AND m.user_id=0 LEFT JOIN vipv_portal_chats p ON p.chat_id=m.chat_id AND p.account_id=o.account_id LEFT JOIN vipv_portal_accounts a ON a.id=p.account_id WHERE o.generation=? AND o.next_try<=? ORDER BY o.message_id LIMIT 1');
    $q->execute([$cfg['generation'],time()]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if(!$row)return false;
    $id=(int)$row['message_id'];
    if($row['login']===null||$row['msg']===null){
        $db->prepare('DELETE FROM vipv_telegram_outbox WHERE message_id=?')->execute([$id]);return true;
    }
    $message=(string)$row['msg'];
    $hasFile=preg_match('/\[file=[^\]\r\n]+\]/',$message)===1;
    $message=trim(preg_replace('/\[file=[^\]\r\n]+\]/','',$message));
    $body="Новое сообщение в техподдержке\nКлиент: ".$row['login']."\n\n".mb_substr($message,0,1000);
    if($hasFile)$body.="\n\nПрикреплено изображение (открой обращение).";
    try{
        vipvTelegramSend(vipvTelegramToken($cfg),$cfg['chat_id'],$body,(int)$row['account_id']);
        $db->prepare('DELETE FROM vipv_telegram_outbox WHERE message_id=? AND generation=?')->execute([$id,$cfg['generation']]);
        $db->prepare("UPDATE vipv_telegram_config SET last_ok=?,last_error='' WHERE id=1 AND generation=?")->execute([time(),$cfg['generation']]);
    }catch(Throwable $e){
        $delay=max(10,min(300,10*(2**min(5,(int)$row['attempts']))));
        if($e instanceof DomainException)$delay=max($delay,$e->getCode());
        $db->prepare('UPDATE vipv_telegram_outbox SET attempts=attempts+1,next_try=? WHERE message_id=? AND generation=?')->execute([time()+$delay,$id,$cfg['generation']]);
        $db->prepare('UPDATE vipv_telegram_config SET last_error=? WHERE id=1 AND generation=?')->execute([$e instanceof DomainException?$e->getMessage():'Ошибка доставки уведомления.', $cfg['generation']]);
        return false;
    }
    return true;
}
