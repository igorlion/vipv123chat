<?php
declare(strict_types=1);
require_once __DIR__.'/mail.php';
function vipvEmailSchema(PDO $db):void {
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_account_email (account_id BIGINT UNSIGNED PRIMARY KEY,email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,verified_at BIGINT UNSIGNED NOT NULL,FOREIGN KEY(account_id) REFERENCES vipv_portal_accounts(id) ON DELETE CASCADE) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_email_challenges (id CHAR(64) CHARACTER SET ascii PRIMARY KEY,email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,purpose VARCHAR(8) CHARACTER SET ascii NOT NULL,account_id BIGINT UNSIGNED NOT NULL,auth_version BIGINT UNSIGNED NOT NULL,binding CHAR(64) CHARACTER SET ascii NOT NULL,digest CHAR(64) CHARACTER SET ascii NOT NULL,expires BIGINT UNSIGNED NOT NULL,attempts INT UNSIGNED NOT NULL DEFAULT 0,INDEX(expires)) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_email_rate (scope CHAR(64) CHARACTER SET ascii PRIMARY KEY,bucket BIGINT UNSIGNED NOT NULL,attempts INT UNSIGNED NOT NULL,last_at BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB");
}
function vipvEmailNormalize($input):string{
    $email=vipvMailAddress(trim(is_string($input)?$input:''));
    if(preg_match('/[^\x21-\x7e]/',$email))throw new DomainException('Укажите обычный адрес электронной почты.');
    $at=strrpos($email,'@');
    return substr($email,0,$at).'@'.strtolower(substr($email,$at+1));
}
function vipvEmailCurrent(PDO $db,int $account):string{
    $q=$db->prepare('SELECT email FROM vipv_account_email WHERE account_id=?');$q->execute([$account]);return (string)$q->fetchColumn();
}
function vipvEmailAccount(PDO $db,string $email):?array{
    $q=$db->prepare('SELECT a.id,a.login,a.disabled,a.auth_version FROM vipv_account_email e JOIN vipv_portal_accounts a ON a.id=e.account_id WHERE e.email=?');
    $q->execute([$email]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function vipvEmailDigest(string $id,string $code):string{
    return hash_hmac('sha256','vipv-email-code:'.$id.':'.$code,vipvSecretKey());
}
function vipvEmailRate(PDO $db,string $email):void{
    $now=time();$bucket=intdiv($now,3600);
    $scopes=[hash('sha256','global'),hash_hmac('sha256','address:'.strtolower($email),vipvSecretKey())];
    $db->beginTransaction();
    try{
        foreach($scopes as $i=>$scope){
            $q=$db->prepare('INSERT IGNORE INTO vipv_email_rate VALUES(?,?,0,0)');$q->execute([$scope,$bucket]);
            $q=$db->prepare('SELECT bucket,attempts,last_at FROM vipv_email_rate WHERE scope=? FOR UPDATE');$q->execute([$scope]);$row=$q->fetch(PDO::FETCH_ASSOC);
            $count=(int)$row['bucket']===$bucket?(int)$row['attempts']:0;
            if($count>=($i===0?60:5)||($i===1&&$now-(int)$row['last_at']<60))throw new DomainException('Слишком много запросов. Повторите позже (не чаще раза в минуту).');
            $q=$db->prepare('UPDATE vipv_email_rate SET bucket=?,attempts=?,last_at=? WHERE scope=?');$q->execute([$bucket,$count+1,$now,$scope]);
        }
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function vipvEmailRequest(PDO $db,array $cfg,string $purpose,string $email,string $binding,int $account=0,int $version=0,string $previous=''):array{
    if(!in_array($purpose,['login','link'],true)||empty($cfg['tested_at'])||empty($cfg['smtp_secret']))throw new DomainException('Вход по email временно недоступен.');
    if($purpose==='link'&&($account<=0||vipvEmailCurrent($db,$account)!==''))throw new DomainException('Почта уже привязана. Для её изменения обратитесь в поддержку.');
    vipvEmailRate($db,$email);
    $now=time();$id=bin2hex(random_bytes(32));$code=(string)random_int(100000,999999);
    $found=vipvEmailAccount($db,$email);
    if($purpose==='login'){
        $account=$found&&(int)$found['disabled']===0?(int)$found['id']:0;
        $version=$account?(int)$found['auth_version']:0;
    }
    $db->beginTransaction();
    try{
        if($previous!==''){$q=$db->prepare('DELETE FROM vipv_email_challenges WHERE id=? AND binding=?');$q->execute([$previous,$binding]);}
        $q=$db->prepare('DELETE FROM vipv_email_challenges WHERE expires<?');$q->execute([$now]);
        $q=$db->prepare('DELETE FROM vipv_email_rate WHERE bucket<?');$q->execute([intdiv($now,3600)-48]);
        $q=$db->prepare('INSERT INTO vipv_email_challenges(id,email,purpose,account_id,auth_version,binding,digest,expires) VALUES(?,?,?,?,?,?,?,?)');
        $q->execute([$id,$email,$purpose,$account,$version,$binding,vipvEmailDigest($id,$code),$now+300]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    try{
        // Never send unsolicited login codes to unregistered addresses.
        if($purpose==='link'||$account>0)vipvMailSend($cfg,$email,'VIPV123 — код подтверждения',"Ваш код: ".$code."\n\nКод действует 5 минут. Если вы не запрашивали его, просто проигнорируйте письмо. Никому не сообщайте код, включая сотрудников поддержки.");
    }catch(Throwable $e){
        $q=$db->prepare('DELETE FROM vipv_email_challenges WHERE id=?');$q->execute([$id]);
        error_log('vipv email send failed: '.get_class($e));
        throw new DomainException('Не удалось отправить код. Повторите позже или войдите по логину и паролю.');
    }
    return ['id'=>$id,'email'=>$email,'purpose'=>$purpose,'sent_at'=>$now,'expires'=>$now+300];
}
function vipvEmailVerify(PDO $db,string $id,string $binding,string $purpose,string $code,int $sessionAccount=0,int $sessionVersion=0):array{
    $db->beginTransaction();
    try{
        $q=$db->prepare('SELECT * FROM vipv_email_challenges WHERE id=? AND binding=? AND purpose=? FOR UPDATE');
        $q->execute([$id,$binding,$purpose]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row||(int)$row['expires']<=time()||(int)$row['attempts']>=5)throw new DomainException('Код истёк или исчерпаны попытки. Запросите новый.');
        if(!hash_equals($row['digest'],vipvEmailDigest($id,$code))){
            $q=$db->prepare('UPDATE vipv_email_challenges SET attempts=attempts+1 WHERE id=?');$q->execute([$id]);$db->commit();
            throw new DomainException('Неверный код. Всего доступно 5 попыток.');
        }
        $q=$db->prepare('DELETE FROM vipv_email_challenges WHERE id=?');$q->execute([$id]);
        $account=(int)$row['account_id'];
        if($purpose==='link'&&($account!==$sessionAccount||(int)$row['auth_version']!==$sessionVersion)){$db->commit();throw new DomainException('Войдите повторно.');}
        $q=$db->prepare('SELECT id,login,disabled,auth_version FROM vipv_portal_accounts WHERE id=? FOR UPDATE');$q->execute([$account]);$user=$q->fetch(PDO::FETCH_ASSOC);
        if(!$user||(int)$user['disabled']!==0||(int)$user['auth_version']!==(int)$row['auth_version']){$db->commit();throw new DomainException('Вход недоступен. Если почта не привязана, войдите по логину и паролю.');}
        if($purpose==='link'){
            try{
                $q=$db->prepare('INSERT INTO vipv_account_email(account_id,email,verified_at) VALUES(?,?,?)');$q->execute([$account,$row['email'],time()]);
            }catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1062)throw $e;$db->commit();throw new DomainException('Этот адрес уже привязан или у аккаунта уже есть почта.');}
        }else{
            if(vipvEmailCurrent($db,$account)!==$row['email']){$db->commit();throw new DomainException('Адрес больше не привязан.');}
        }
        $db->commit();return $user;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
