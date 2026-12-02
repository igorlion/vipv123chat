<?php
function portalImagePath($file): ?string {
    if (!is_object($file) || (int)$file->tmp !== 0 || !in_array($file->type,['image/png','image/jpeg'],true)) return null;
    $chatId = (int)$file->chat_id;
    if ($chatId <= 0) return null;
    if ((int)$file->user_id === 0) {
        if ($file->file_path !== 'var/storage/vipv/'.$chatId.'/' || !preg_match('/^[a-f0-9]{48}\.bin$/D',$file->name)) return null;
    } elseif ((int)$file->user_id > 0) {
        if (!preg_match('~^var/storage/[0-9]{4}y/[0-9]{2}/[0-9]{2}/'.$chatId.'/$~D',$file->file_path) || basename($file->name) !== $file->name) return null;
    } else return null;
    $base = realpath(dirname(__DIR__,2).'/var/storage');
    $path = realpath(dirname(__DIR__,2).'/'.$file->file_path.$file->name);
    if (!$base || !$path || !str_starts_with($path,$base.DIRECTORY_SEPARATOR) || !is_file($path)) return null;
    return $path;
}

function vipvDeleteAttachment(PDO $db,int $account,int $message,int $fileId,bool $client,?int $authVersion=null): bool {
    $db->beginTransaction();
    try {
        if ($client) {
            $q=$db->prepare('SELECT disabled,auth_version FROM vipv_portal_accounts WHERE id=? FOR UPDATE');
            $q->execute([$account]);$state=$q->fetch(PDO::FETCH_ASSOC);
            if (!$state || (int)$state['disabled']!==0 || (int)$state['auth_version']!==$authVersion) throw new DomainException('Access denied');
        }
        $q=$db->prepare('SELECT f.*,m.msg AS published_msg FROM lh_msg m JOIN vipv_portal_chats p ON p.chat_id=m.chat_id JOIN lh_chat_file f ON f.chat_id=m.chat_id AND f.user_id=m.user_id WHERE p.account_id=? AND m.id=? AND f.id=? AND f.tmp=0 AND m.user_id>=0 AND (COALESCE(m.meta_msg,\'\')=\'\' OR CASE WHEN JSON_VALID(m.meta_msg) THEN JSON_EXTRACT(m.meta_msg,\'$.content.whisper\') IS NULL ELSE 0 END) FOR UPDATE');
        $q->execute([$account,$message,$fileId]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($client && (int)$row['user_id']!==0)) throw new DomainException('Access denied');
        if (!$client) {
            $chat=erLhcoreClassModelChat::fetch((int)$row['chat_id']);
            if (!is_object($chat)||!erLhcoreClassChat::hasAccessToRead($chat)||!erLhcoreClassChat::hasAccessToWrite($chat)) throw new DomainException('Access denied');
        }
        $path=portalImagePath((object)$row);
        if ($path===null) throw new DomainException('File unavailable');
        $token='[file='.$fileId.'_'.md5(basename($row['name']).'_'.$row['chat_id']);
        if (!str_contains($row['published_msg'],$token.']')&&!str_contains($row['published_msg'],$token.'_img]')) throw new DomainException('File unavailable');
        $q=$db->prepare('UPDATE lh_msg SET msg=REPLACE(REPLACE(msg,?,?),?,?) WHERE chat_id=? AND (LOCATE(?,msg)>0 OR LOCATE(?,msg)>0)');
        $q->execute([$token.']','[Вложение удалено]',$token.'_img]','[Вложение удалено]',(int)$row['chat_id'],$token.']',$token.'_img]']);
        $q=$db->prepare('DELETE FROM lh_chat_file WHERE id=? AND chat_id=?');
        $q->execute([$fileId,(int)$row['chat_id']]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if (!@unlink($path)&&is_file($path)) {error_log('vipv attachment cleanup failed: id='.$fileId);return false;}
    return true;
}
