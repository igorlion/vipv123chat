<?php
declare(strict_types=1);
// Only the private authenticated Vpanel worker calls this module.
require_once __DIR__.'/telegram-support.php';
function vipvTelegramOperatorsSchema(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_telegram_operators (
      operator_id BIGINT UNSIGNED PRIMARY KEY, telegram_id VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
      enabled TINYINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB");
}
function vipvTelegramOperatorSave(PDO $db,int $operator,string $telegram,bool $enabled): void {
    vipvTelegramOperatorsSchema($db);
    $q=$db->prepare('SELECT id,disabled FROM lh_users WHERE id=?');$q->execute([$operator]);$user=$q->fetch(PDO::FETCH_ASSOC);
    if(!$user)throw new DomainException('Администратор не найден.');
    if($telegram===''){
        $db->prepare('DELETE FROM vipv_telegram_operators WHERE operator_id=?')->execute([$operator]);return;
    }
    if(!preg_match('/\A[1-9][0-9]{0,15}\z/D',$telegram))throw new DomainException('Укажи числовой Telegram ID.');
    if($enabled&&(int)$user['disabled']!==0)throw new DomainException('Учётная запись отключена.');
    $db->beginTransaction();
    try{
        $q=$db->prepare('SELECT operator_id FROM vipv_telegram_operators WHERE telegram_id=? FOR UPDATE');$q->execute([$telegram]);$other=$q->fetchColumn();
        if($other!==false&&(int)$other!==$operator)throw new DomainException('Этот Telegram ID уже привязан к другому администратору.');
        $db->prepare('DELETE FROM vipv_telegram_operators WHERE operator_id=?')->execute([$operator]);
        $db->prepare('INSERT INTO vipv_telegram_operators(operator_id,telegram_id,enabled) VALUES (?,?,?)')->execute([$operator,$telegram,(int)$enabled]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
// Evaluate current native role grants directly in the same DB transaction.
// Restricted grants are conservatively rejected; never create a web session.
function vipvTelegramCan(PDO $db,int $operator,string $permission): bool {
    $q=$db->prepare("SELECT f.module,f.function,f.limitation,f.type FROM lh_rolefunction f JOIN lh_role r ON r.id=f.role_id JOIN lh_grouprole gr ON gr.role_id=r.id JOIN lh_groupuser gu ON gu.group_id=gr.group_id JOIN lh_group g ON g.id=gr.group_id WHERE gu.user_id=? AND g.disabled=0 AND f.module IN ('lhchat','*') AND f.function IN (?,'*')");
    $q->execute([$operator,$permission]);$grant=false;$deny=false;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $p){
        if((int)$p['type']!==0){$deny=true;continue;}
        if((string)$p['limitation']==='')$grant=true;
    }
    return $grant&&!$deny;
}
function vipvTelegramCanWrite(PDO $db,array $operator,array $chat): bool {
    $id=(int)$operator['id'];$assigned=(int)$chat['user_id'];$dep=(int)$chat['dep_id'];
    if(!vipvTelegramCan($db,$id,'use'))return false;
    $q=$db->prepare('SELECT ro FROM lh_userdep WHERE user_id=? AND dep_id=?');$q->execute([$id,$dep]);$rows=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
    if($assigned!==$id){
        if(!$operator['all_departments']&&$dep!==0&&!$rows)return false;
        if($rows&&!in_array(0,$rows,true))return false;
        if($assigned!==0&&(!vipvTelegramCan($db,$id,'allowopenremotechat')||!vipvTelegramCan($db,$id,'writeremotechat')))return false;
    }
    return true;
}
function vipvTelegramReplySchema(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_telegram_applied (
      bot CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
      update_id BIGINT UNSIGNED NOT NULL, message_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
      status VARCHAR(16) NOT NULL, PRIMARY KEY(bot,update_id)
    ) ENGINE=InnoDB");
}
function vipvTelegramApplyReply(PDO $db,array $reply): string {
    $bot=$reply['bot']??null;$update=$reply['update_id']??null;
    $sender=$reply['sender_id']??null;
    if(!is_string($sender)||!preg_match('/\A[1-9][0-9]{0,15}\z/D',$sender))return 'rejected';
    $account=$reply['account']??null;$source=$reply['source_id']??null;$body=$reply['body']??null;
    if(!is_string($bot)||!preg_match('/\A[a-f0-9]{64}\z/D',$bot)||!is_int($update)||$update<0||!is_int($account)||$account<1||!is_int($source)||$source<1||!is_string($body)||trim($body)===''||mb_strlen($body)>500)return 'rejected';
    vipvTelegramSchema($db);
    vipvTelegramReplySchema($db);
    vipvTelegramOperatorsSchema($db);
    $db->beginTransaction();
    try{
        $q=$db->prepare('INSERT IGNORE INTO vipv_telegram_applied(bot,update_id,status) VALUES (?,?,"pending")');
        $q->execute([$bot,$update]);
        if(!$q->rowCount()){
            $q=$db->prepare('SELECT status FROM vipv_telegram_applied WHERE bot=? AND update_id=?');
            $q->execute([$bot,$update]);$status=$q->fetchColumn();
            $db->commit();return (string)$status;
        }
        $status='rejected';$id=0;
        $cfg=$db->query('SELECT enabled FROM vipv_telegram_config WHERE id=1 FOR UPDATE')->fetchColumn();
        if(!(int)$cfg)$status='disabled';
        else{
            // The original client message must still belong to this exact account and conversation.
            $q=$db->prepare('SELECT disabled FROM vipv_portal_accounts WHERE id=? FOR UPDATE');
            $q->execute([$account]);$disabled=$q->fetchColumn();
            $q=$db->prepare('SELECT c.id,c.status,c.status_sub,c.user_id,c.dep_id,c.pnd_time,c.time,c.wait_time FROM lh_chat c JOIN vipv_portal_chats p ON p.chat_id=c.id JOIN lh_msg m ON m.chat_id=c.id WHERE p.account_id=? AND m.id=? AND m.user_id=0 FOR UPDATE');
            $q->execute([$account,$source]);$chat=$q->fetch(PDO::FETCH_ASSOC);
            $q=$db->prepare('SELECT u.id,u.disabled,u.name,u.surname,u.username,u.chat_nickname,u.all_departments FROM lh_users u JOIN vipv_telegram_operators t ON t.operator_id=u.id WHERE t.telegram_id=? AND t.enabled=1 FOR UPDATE');
            $q->execute([$sender]);$owner=$q->fetch(PDO::FETCH_ASSOC);
            // Do not bypass sensitive-message filtering: require web UI if guardrails enabled.
            $q=$db->prepare('SELECT value FROM lh_chat_config WHERE identifier=?');
            $q->execute(['guardrails_enabled']);$guard=$q->fetchColumn();
            if($disabled===false||(int)$disabled!==0||!$chat||!in_array((int)$chat['status'],[0,1],true)||!in_array((int)$chat['status_sub'],[0,1,4,7],true))$status='closed';
            elseif(!$owner||(int)$owner['disabled']!==0||!vipvTelegramCanWrite($db,$owner,$chat)||$guard===false||(int)$guard!==0)$status='rejected';
            else{
                $now=time();$operator=(int)$owner['id'];$name=trim((string)$owner['chat_nickname']);if($name==='')$name=trim($owner['name'].' '.$owner['surname']);if($name==='')$name=$owner['username'];
                // Literal text, never native BBCode commands, attachments, or internal messages.
                $body=str_replace(['[',']'],['［','］'],trim($body));
                $q=$db->prepare('INSERT INTO lh_msg (chat_id,user_id,time,name_support,msg,meta_msg,del_st) VALUES (?,?,?,?,?,"",1)');
                $q->execute([(int)$chat['id'],$operator,$now,$name,$body]);$id=(int)$db->lastInsertId();
                $q=$db->prepare('UPDATE lh_chat SET last_msg_id=GREATEST(last_msg_id,?),last_op_msg_time=?,lsync=?,has_unread_op_messages=1,unread_op_messages_informed=0,unanswered_chat=0,wait_time=IF(wait_time=0,GREATEST(0,?-IF(pnd_time>0,pnd_time,time)),wait_time),user_id=IF(user_id=0,?,user_id),status_sub=IF(status=0,1,status_sub),status=1 WHERE id=?');
                $q->execute([$id,$now,$now,$now,$operator,(int)$chat['id']]);
                $status='sent';
            }
        }
        $q=$db->prepare('UPDATE vipv_telegram_applied SET message_id=?,status=? WHERE bot=? AND update_id=?');
        $q->execute([$id,$status,$bot,$update]);
        $db->commit();return $status;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function vipvTelegramReceive(PDO $db): void {
    $cfg=vipvTelegramConfig($db);
    if(!(int)$cfg['enabled'])return;
    $result=vipvTelegramRelay(['pull'=>true],'replies');
    foreach($result['replies']??[] as $reply){
        if(!is_array($reply))continue;
        $status=vipvTelegramApplyReply($db,$reply);
        vipvTelegramRelay(['bot'=>$reply['bot'],'update_id'=>$reply['update_id'],'status'=>$status],'ack');
    }
}
