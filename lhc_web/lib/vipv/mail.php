<?php
declare(strict_types=1);
require_once __DIR__.'/rw-secrets.php';

function vipvMailConfig(PDO $db): array {
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_mail_settings (id TINYINT PRIMARY KEY, login VARCHAR(254) NOT NULL, sender VARCHAR(254) NOT NULL, sender_name VARCHAR(100) NOT NULL, smtp_secret TEXT NOT NULL, tested_at BIGINT NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    return $db->query("SELECT * FROM vipv_mail_settings WHERE id=1")->fetch(PDO::FETCH_ASSOC) ?: ['login'=>'','sender'=>'vipv123@security12.tech','sender_name'=>'VIPV123 — Поддержка','smtp_secret'=>'','tested_at'=>0];
}
function vipvMailAddress($value): string {
    if(!is_string($value)||strlen($value)>254||!filter_var($value,FILTER_VALIDATE_EMAIL)||preg_match('/[\r\n<>]/',$value))throw new DomainException('Укажите корректный email.');
    return $value;
}
function vipvMailSave(PDO $db,array $input): void {
    $old=vipvMailConfig($db);
    $login=vipvMailAddress(trim(is_string($input['smtp_login']??null)?$input['smtp_login']:''));
    $sender=vipvMailAddress(trim(is_string($input['smtp_sender']??null)?$input['smtp_sender']:''));
    $name=trim(is_string($input['smtp_name']??null)?$input['smtp_name']:'');
    if($name===''||!mb_check_encoding($name,'UTF-8')||mb_strlen($name)>80||preg_match('/[\x00-\x1f\x7f]/',$name))throw new DomainException('Проверьте имя отправителя.');
    $password=is_string($input['smtp_password']??null)?$input['smtp_password']:'';
    if($password===''&&($old['login']!==$login||$old['smtp_secret']===''))throw new DomainException('Введите пароль приложения.');
    if(strlen($password)>256)throw new DomainException('Слишком длинный пароль приложения.');
    $secret=$password!==''?vipvSecretEncrypt($password,'vipv-mail:smtp'):$old['smtp_secret'];
    $q=$db->prepare("INSERT INTO vipv_mail_settings VALUES(1,?,?,?,?,0) ON DUPLICATE KEY UPDATE login=VALUES(login),sender=VALUES(sender),sender_name=VALUES(sender_name),smtp_secret=VALUES(smtp_secret),tested_at=0");
    $q->execute([$login,$sender,$name,$secret]);
}
function vipvMailSend(array $cfg,string $recipient,string $subject,string $body): void {
    $recipient=vipvMailAddress($recipient);
    $sender=vipvMailAddress($cfg['sender']);
    $login=vipvMailAddress($cfg['login']);
    $password=vipvStoredSecret(['smtp_secret'=>$cfg['smtp_secret'],'token_key'=>'vipv-mail'],'smtp');
    if($password==='')throw new DomainException('Сначала сохраните параметры SMTP.');
    // Fixed Apple endpoint prevents arbitrary network access via configuration.
    $host='smtp.mail.me.com';
    $ctx=stream_context_create(['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true,'peer_name'=>$host,'allow_self_signed'=>false,'SNI_enabled'=>true]]);
    $s=@stream_socket_client('tcp://'.$host.':587',$errno,$errstr,8,STREAM_CLIENT_CONNECT,$ctx);
    if(!$s)throw new DomainException('SMTP: соединение не установлено.');
    stream_set_timeout($s,8);
    $deadline=microtime(true)+25;
    $read=static function(array $codes,string $stage)use($s,$deadline):void{
        for($i=0;$i<100;$i++){
            $remaining=$deadline-microtime(true);
            if($remaining<=0)throw new DomainException('SMTP: превышено время ожидания.');
            stream_set_timeout($s,max(1,min(8,(int)ceil($remaining))));
            $line=fgets($s,2048);
            if($line===false||!preg_match('/^(\d{3})([ -])/',$line,$m))throw new DomainException('SMTP: нет корректного ответа ('.$stage.').');
            if($m[2]===' '){
                $code=(int)$m[1];
                if(!in_array($code,$codes,true))throw new DomainException('SMTP: '.$stage.' — код '.$code.'.');
                return;
            }
        }
        throw new DomainException('SMTP: слишком длинный ответ.');
    };
    $write=static function(string $data)use($s,$deadline):void{
        while($data!==''){
            if(microtime(true)>$deadline)throw new DomainException('SMTP: превышено время ожидания.');
            $n=fwrite($s,$data);
            if(!$n)throw new DomainException('SMTP: ошибка записи.');
            $data=substr($data,$n);
        }
    };
    $cmd=static function(string $line,array $codes,string $stage)use($write,$read):void{$write($line."\r\n");$read($codes,$stage);};
    try{
        $read([220],'приветствие');
        $cmd('EHLO security12.tech',[250],'EHLO');
        $cmd('STARTTLS',[220],'STARTTLS');
        if(!stream_socket_enable_crypto($s,true,STREAM_CRYPTO_METHOD_TLS_CLIENT))throw new DomainException('SMTP: проверка TLS не пройдена.');
        $cmd('EHLO security12.tech',[250],'EHLO TLS');
        $cmd('AUTH LOGIN',[334],'авторизация');
        $cmd(base64_encode($login),[334],'логин');
        $cmd(base64_encode($password),[235],'пароль приложения');
        $cmd('MAIL FROM:<'.$sender.'>',[250],'отправитель');
        $cmd('RCPT TO:<'.$recipient.'>',[250,251],'получатель');
        $cmd('DATA',[354],'DATA');
        $encoded=static fn(string $v):string=>'=?UTF-8?B?'.base64_encode($v).'?=';
        $headers=['Date: '.date(DATE_RFC2822),'Message-ID: <'.bin2hex(random_bytes(16)).'@security12.tech>','From: '.$encoded($cfg['sender_name']).' <'.$sender.'>','To: <'.$recipient.'>','Subject: '.$encoded($subject),'MIME-Version: 1.0','Content-Type: text/plain; charset=UTF-8','Content-Transfer-Encoding: base64'];
        $write(implode("\r\n",$headers)."\r\n\r\n".chunk_split(base64_encode($body),76,"\r\n").".\r\n");
        $read([250],'приём письма');
        // Once accepted, a failed QUIT must not report delivery failure.
        try{$write("QUIT\r\n");}catch(Throwable $e){}
    }finally{fclose($s);}
}
