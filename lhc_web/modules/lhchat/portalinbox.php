<?php
if (!$currentUser->isLogged() || !$currentUser->hasAccessTo('lhchat','use')) {
    http_response_code(403); exit('Access denied');
}
require_once __DIR__.'/../../lib/vipv/accounts.php';
require_once __DIR__.'/../../lib/vipv/attachments.php';
header('Cache-Control: no-store');
$e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('chat/portalinbox');
$search=is_string($_GET['q']??null)?substr(trim($_GET['q']),0,64):'';
$selected=max(0,(int)($_GET['client']??0));
$filter=is_string($_GET['filter']??null)&&in_array($_GET['filter'],['all','unread','open'],true)?$_GET['filter']:'all';
$page=max(1,min(10000,(int)($_GET['page']??1)));
$rows=[];$messages=[];$selectedRow=null;$target=null;$error='';$hasMore=false;
$canSeeText=false;$incomingId=0;$miniUnread=0;
try {
    $canSeeText=(int)erLhcoreClassModelChatConfig::fetch('guardrails_enabled')->current_value!==1 || $currentUser->hasAccessTo('lhchat','see_sensitive_information');
    $db=portalDb();
    // Acknowledge only messages rendered by the inbox, never future arrivals.
    // Keep the native message delivery state and notification workflow intact.
    $db->exec('CREATE TABLE IF NOT EXISTS vipv_inbox_read (account_id BIGINT UNSIGNED NOT NULL, operator_id BIGINT UNSIGNED NOT NULL, last_read_id BIGINT UNSIGNED NOT NULL DEFAULT 0, PRIMARY KEY(account_id,operator_id)) ENGINE=InnoDB');
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        header('Content-Type: application/json; charset=UTF-8');
        if (!in_array(($_POST['action']??''),['read','delete-attachment'],true) || !is_string($_SERVER['HTTP_X_CSRFTOKEN']??null) || !$currentUser->validateCSFRToken($_SERVER['HTTP_X_CSRFTOKEN']) || !$canSeeText) {http_response_code(403);echo '{"ok":false}';exit;}
        $accountId=filter_var($_POST['client']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (($_POST['action']??'')==='delete-attachment') {
            if (!$currentUser->hasAccessTo('lhfile','file_delete')||!$currentUser->hasAccessTo('lhfile','use_operator')){http_response_code(403);echo '{"ok":false}';exit;}
            $message=filter_var($_POST['message_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $file=filter_var($_POST['file_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!$accountId||!$message||!$file){http_response_code(400);echo '{"ok":false}';exit;}
            try{$clean=vipvDeleteAttachment($db,$accountId,$message,$file,false);echo json_encode(['ok'=>true,'cleanup'=>$clean]);}
            catch(DomainException $ex){http_response_code(403);echo '{"ok":false}';}
            catch(Throwable $ex){error_log('vipv delete attachment: '.get_class($ex));http_response_code(503);echo '{"ok":false}';}
            exit;
        }
        $lastId=filter_var($_POST['last']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$accountId||!$lastId) {http_response_code(400);echo '{"ok":false}';exit;}
        $q=$db->prepare('SELECT m.chat_id FROM lh_msg m JOIN vipv_portal_chats p ON p.chat_id=m.chat_id WHERE p.account_id=? AND m.id=? AND m.user_id=0');
        $q->execute([$accountId,$lastId]);$chatId=$q->fetchColumn();
        $chat=$chatId?erLhcoreClassModelChat::fetch((int)$chatId):null;
        if (!is_object($chat)||!erLhcoreClassChat::hasAccessToRead($chat)) {http_response_code(403);echo '{"ok":false}';exit;}
        $q=$db->prepare('INSERT INTO vipv_inbox_read(account_id,operator_id,last_read_id) VALUES (?,?,?) ON DUPLICATE KEY UPDATE last_read_id=GREATEST(last_read_id,VALUES(last_read_id))');
        $q->execute([$accountId,(int)$currentUser->getUserID(),$lastId]);
        echo '{"ok":true}';exit;
    }
    if(isset($_GET['diagnostics'])){
        header('Content-Type: application/json; charset=UTF-8');
        $accountId=filter_var($_GET['client']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $part=$_GET['diagnostics'];
        if(!$accountId||!in_array($part,['subscription','infrastructure'],true)||!$canSeeText||!$currentUser->hasAccessTo('lhuser','edituser')){http_response_code(403);echo '{"error":"Доступ запрещён"}';exit;}
        $q=$db->prepare('SELECT chat_id FROM vipv_portal_chats WHERE account_id=? ORDER BY chat_id DESC');$q->execute([$accountId]);$allowed=false;
        foreach($q->fetchAll(PDO::FETCH_COLUMN) as $id){try{$chat=erLhcoreClassModelChat::fetch((int)$id);if(is_object($chat)&&erLhcoreClassChat::hasAccessToRead($chat)){$allowed=true;break;}}catch(Throwable $ignored){}}
        if(!$allowed){http_response_code(403);echo '{"error":"Доступ запрещён"}';exit;}
        session_write_close();
        try{require_once __DIR__.'/../../lib/vipv/support.php';echo json_encode(vipvSupportDiagnostics($db,$accountId,$part),JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);}
        catch(Throwable $ex){http_response_code(503);echo '{"error":"Диагностические сведения недоступны"}';}
        exit;
    }
    // Independent of search, pagination and the selected conversation. Owner-only inbox.
    $incomingId=0;
    $miniUnread=0;
    // Count only messages in conversations the current operator may read.
    if($canSeeText){
        $q=$db->prepare('SELECT p.account_id,p.chat_id,MAX(m.id) AS latest,SUM(CASE WHEN m.id>COALESCE(r.last_read_id,0) THEN 1 ELSE 0 END) AS unread FROM vipv_portal_chats p JOIN lh_msg m ON m.chat_id=p.chat_id LEFT JOIN vipv_inbox_read r ON r.account_id=p.account_id AND r.operator_id=? WHERE m.user_id=0 AND m.del_st IN (0,1,2) GROUP BY p.account_id,p.chat_id');
        $q->execute([(int)$currentUser->getUserID()]);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $entry){
            try{$chat=erLhcoreClassModelChat::fetch((int)$entry['chat_id']);if(!is_object($chat)||!erLhcoreClassChat::hasAccessToRead($chat))continue;
                $incomingId=max($incomingId,(int)$entry['latest']);$miniUnread+=(int)$entry['unread'];
            }catch(Throwable $ignored){}
        }
    }
    // Filter candidates before pagination; retain native chat ACL checks below.
    $predicate='';$args=[$search];
    if($filter==='open')$predicate=' AND EXISTS (SELECT 1 FROM vipv_portal_chats fp JOIN lh_chat fc ON fc.id=fp.chat_id WHERE fp.account_id=a.id AND fc.status IN (0,1))';
    if($filter==='unread'){
        $predicate=' AND EXISTS (SELECT 1 FROM vipv_portal_chats fp JOIN lh_chat fc ON fc.id=fp.chat_id JOIN lh_msg fm ON fm.chat_id=fc.id LEFT JOIN vipv_inbox_read fr ON fr.account_id=a.id AND fr.operator_id=? WHERE fp.account_id=a.id AND fm.user_id=0 AND fm.del_st IN (0,1,2) AND fm.id>COALESCE(fr.last_read_id,0))';
        $args[]=(int)$currentUser->getUserID();
    }
    $sql='SELECT a.id,a.login,a.disabled,MAX(c.last_msg_id) latest FROM vipv_portal_accounts a JOIN vipv_portal_chats p ON p.account_id=a.id JOIN lh_chat c ON c.id=p.chat_id WHERE LOCATE(?,a.login)>0'.$predicate.' GROUP BY a.id,a.login,a.disabled ORDER BY latest DESC,a.id DESC';
    // Scan in bounded batches; paginate only after permission and status checks.
    $q=$db->prepare($sql);$q->execute($args);$accounts=$q->fetchAll(PDO::FETCH_ASSOC);
    // A selected conversation stays visible even when reading it removes it from the unread filter.
    if($selected&&!in_array($selected,array_map('intval',array_column($accounts,'id')),true)){
        $q=$db->prepare('SELECT a.id,a.login,a.disabled,MAX(c.last_msg_id) latest FROM vipv_portal_accounts a JOIN vipv_portal_chats p ON p.account_id=a.id JOIN lh_chat c ON c.id=p.chat_id WHERE a.id=? GROUP BY a.id,a.login,a.disabled');
        $q->execute([$selected]);$extra=$q->fetch(PDO::FETCH_ASSOC);if($extra)$accounts[]=$extra;
    }
    $matched=0;$offset=($page-1)*50;$selectedRow=null;
    $chatQuery=$db->prepare('SELECT c.id FROM vipv_portal_chats p JOIN lh_chat c ON c.id=p.chat_id WHERE p.account_id=? ORDER BY c.id DESC');
    foreach($accounts as $account) {
        $chatQuery->execute([$account['id']]);$ids=[];$active=null;$latest=null;$unread=0;
        foreach($chatQuery->fetchAll(PDO::FETCH_COLUMN) as $id) {
            try {
                $chat=erLhcoreClassModelChat::fetch((int)$id);
                if(!is_object($chat)||!erLhcoreClassChat::hasAccessToRead($chat))continue;
                $ids[]=(int)$chat->id;
                if($latest===null)$latest=$chat;
                if($active===null && in_array((int)$chat->status,[0,1],true))$active=$chat;
                if((int)$chat->has_unread_messages>0)$unread++;
            } catch(Throwable $ignored){}
        }
        if(!$ids)continue;
        $placeholders=implode(',',array_fill(0,count($ids),'?'));
        $q=$db->prepare('SELECT id,msg,time,user_id FROM lh_msg WHERE chat_id IN ('.$placeholders.') AND user_id>=0 ORDER BY id DESC LIMIT 1');
        $q->execute($ids);$last=$q->fetch(PDO::FETCH_ASSOC);
        $q=$db->prepare('SELECT COALESCE(MAX(last_read_id),0) FROM vipv_inbox_read WHERE account_id=? AND operator_id=?');
        $q->execute([$account['id'],(int)$currentUser->getUserID()]);$readId=(int)$q->fetchColumn();
        $q=$db->prepare('SELECT COUNT(*) FROM lh_msg WHERE chat_id IN ('.$placeholders.') AND user_id=0 AND id>? AND del_st IN (0,1,2)');
        $q->execute(array_merge($ids,[$readId]));
        $account['ids']=$ids;$account['target']=(int)($active??$latest)->id;$account['unread']=(int)$q->fetchColumn();
        $account['last']=$last;$account['open']=$active!==null;
        $account['can_close']=$active!==null && erLhcoreClassChat::hasAccessToWrite($active) && ((int)$active->user_id===(int)$currentUser->getUserID() || $currentUser->hasAccessTo('lhchat','allowcloseremote'));
        $account['can_reply']=$active !== null && erLhcoreClassChat::hasAccessToWrite($active) && ((int)$active->user_id===0 || (int)$active->user_id===(int)$currentUser->getUserID() || $currentUser->hasAccessTo('lhchat','writeremotechat'));
        if((int)$account['id']===$selected)$selectedRow=$account;
        $matches=($filter==='all'||($filter==='open'&&$account['open'])||($filter==='unread'&&$account['unread']>0))&&stripos($account['login'],$search)!==false;
        if($matches){if($matched>=$offset&&count($rows)<50)$rows[]=$account;elseif($matched>=$offset+50)$hasMore=true;$matched++;}
        if($hasMore&&(!$selected||$selectedRow))break;
    }
    if(!$selected && $rows){$selected=(int)$rows[0]['id'];$selectedRow=$rows[0];}
    if($selectedRow && $canSeeText){
        $ids=$selectedRow['ids'];$q=$db->prepare('SELECT id,msg,time,user_id,chat_id,name_support FROM lh_msg WHERE chat_id IN ('.implode(',',array_fill(0,count($ids),'?')).') AND user_id>=0 ORDER BY id DESC LIMIT 100');
        $q->execute($ids);$messages=array_reverse($q->fetchAll(PDO::FETCH_ASSOC));
    }
} catch(Throwable $ex) {error_log('vipv inbox: '.get_class($ex));if ($_SERVER['REQUEST_METHOD']==='POST'){http_response_code(503);echo '{"ok":false}';exit;}$error='Не удалось загрузить обращения.';}
$preview=static function($s){return trim(preg_replace('/\[file=[^\]]+\]/',' [Изображение или файл] ',(string)$s));};
// Reuse native file endpoint so its operator and image verification policies remain effective.
$renderMessage=static function(array $msg) use($e,$currentUser,$preview): string {
    $text=(string)$msg['msg'];
    if (!$currentUser->hasAccessTo('lhfile','use_operator')) return $e($preview($text));
    $parts=preg_split('/(\[file=(\d+)_([a-f0-9]{32})(?:_img)?\])/',$text,-1,PREG_SPLIT_DELIM_CAPTURE);
    if ($parts===false) return $e($preview($text));
    $html='';
    for ($i=0;$i<count($parts);$i+=4) {
        $html.=$e($parts[$i]);
        if (!isset($parts[$i+3])) break;
        $fallback='[Изображение или файл]';
        try {
            $file=erLhcoreClassModelChatFile::fetch((int)$parts[$i+2]);
            if (is_object($file) && (int)$file->chat_id===(int)$msg['chat_id'] && (int)$file->tmp===0 && hash_equals($file->security_hash,$parts[$i+3]) && in_array($file->type,['image/png','image/jpeg'],true)) {
                $link=erLhcoreClassDesign::baseurl('file/downloadfile').'/'.(int)$file->id.'/'.$file->security_hash.'/(inline)/true';
                $html.='<a class="vipv-image-link" href="'.$e($link).'" target="_blank" rel="noopener noreferrer"><img class="vipv-image" src="'.$e($link).'" alt="Скриншот" loading="lazy" decoding="async"></a>';
                if($currentUser->hasAccessTo('lhfile','file_delete') && portalImagePath($file)!==null)$html.='<button type="button" class="vipv-delete-attachment" data-file="'.(int)$file->id.'" data-message="'.(int)$msg['id'].'">Удалить фото</button>';
                continue;
            }
        } catch (Throwable $ignored) {}
        $html.=$e($fallback);
    }
    return $html;
};
ob_start();
?>
<style>
body.vipv-inbox-page #menu-rmtoggle{display:none!important}
body.vipv-mini-mode #sidebar-wrapper,body.vipv-mini-mode #menu-rmtoggle,body.vipv-mini-mode #vip-head-actions,body.vipv-mini-mode .vipv-toolbar,body.vipv-mini-mode #vipv-diagnostics{display:none!important}
body.vipv-mini-mode #page-content-wrapper{width:100%!important;margin:0!important;padding:0!important;min-width:0!important}
body.vipv-mini-mode .vipv-inbox{height:calc(100dvh - 16px)!important;min-height:0!important;border-radius:0!important;box-shadow:none!important}
body.vipv-mini-mode .vipv-thread-actions .vipv-diag-open{display:none}
body.vipv-mini-mode .vipv-history{padding:10px!important}
body.vipv-mini-mode .vipv-msg{max-width:90%!important}
.vipv-inbox{background:var(--vipv-surface);box-shadow:0 6px 24px rgba(15,23,42,.05);display:grid;grid-template-columns:minmax(200px,320px) minmax(0,1fr);height:calc(100dvh - 155px);min-height:420px;border:1px solid var(--bs-border-color);border-radius:12px;overflow:hidden}
.vipv-clients{border-right:1px solid var(--bs-border-color);min-height:0;overflow:auto}
.vipv-client{display:flex;align-items:center;gap:11px;padding:11px;margin:4px 8px;border-radius:12px;border:1px solid transparent;color:inherit;text-decoration:none}
.vipv-client:hover{background:var(--vipv-bg)}
.vipv-avatar{width:40px;height:40px;border-radius:13px;flex:0 0 40px;display:grid;place-items:center;background:var(--vipv-selected);color:var(--vipv-accent);font-size:15px;font-weight:700}
.vipv-client-info{flex:1;min-width:0}
.vipv-client-info strong{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:14px}
.vipv-thread>header,#vipv-composer{background:var(--vipv-surface)}
.vipv-history{background:var(--vipv-bg)}
.vipv-list-heading{font-size:14px;font-weight:700;padding:16px 12px 4px}
.vipv-inbox .badge{border-radius:99px;min-width:21px}
.vipv-toolbar{min-height:40px}
.vip-content .vipv-toolbar.relocated{display:none!important}
.vip-content .vipv-thread>header{min-height:52px;padding:8px 14px!important;flex:none}
.vip-content .vipv-thread>header .vipv-avatar{width:36px;height:36px;flex-basis:36px}
.vipv-diagnostics#vipv-diagnostics{max-height:none;overflow:visible;padding:6px 12px}
.vipv-diagnostics[open] .vipv-diag-content{max-height:min(230px,32dvh);overflow-y:auto;overscroll-behavior:contain;align-items:start;padding:6px 0 2px;gap:7px}
.vipv-diagnostics .vipv-diag-block{padding:7px 9px;border-radius:7px;font-size:12px}
.vipv-diagnostics .vipv-diag-block p{margin:3px 0;line-height:1.35}
.vipv-diagnostics .vipv-diag-block p span:first-child{color:var(--vipv-muted);margin-right:5px}
.vipv-diagnostics .vipv-diag-block p b{font-weight:550}
.vipv-diagnostics .vipv-diag-block details{margin-top:5px;border-top:1px solid var(--vipv-line);padding-top:4px}
.vipv-diagnostics .vipv-diag-block details summary{font-weight:550;color:var(--vipv-accent)}
.vipv-diagnostics .vipv-diag-content small{font-size:10px}
.vipv-diagnostics .vipv-diag-content button{font-size:11px;padding:4px 8px;min-height:26px}
@media(max-width:767px){.vipv-diagnostics[open] .vipv-diag-content{max-height:35dvh}.vipv-diagnostics#vipv-diagnostics{padding:5px 9px}}


.vipv-client.active{background:var(--vipv-selected);border-color:var(--vipv-line)}
.vipv-client small{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vipv-thread{min-width:0;display:flex;flex-direction:column;min-height:0}
.vipv-history{flex:1;min-height:0;overflow:auto;padding:16px;display:flex;flex-direction:column;gap:8px}
.vipv-history:before{content:'';flex:1 0 0;min-height:0}
.vipv-msg{flex:none;align-self:flex-start;max-width:85%;white-space:pre-wrap;overflow-wrap:anywhere;padding:10px 14px;background:var(--vipv-surface);border:1px solid var(--vipv-line);border-radius:16px 16px 16px 4px}
.vipv-msg.op{align-self:flex-end;background:#366be8;color:#fff;border-color:#366be8;border-radius:16px 16px 4px 16px}
.vipv-image-link{display:block;margin-top:4px}.vipv-image{display:block;max-width:100%;width:auto;max-height:340px;object-fit:contain;border-radius:8px}.vipv-msg small{display:block;text-align:right;opacity:.7}
#vipv-back-list{display:none}
@media(max-width:767px){
body.vipv-inbox-page #page-content-wrapper{width:100%;min-width:0}
.vipv-inbox{display:flex;flex-direction:column;height:calc(100dvh - 185px);min-height:300px}
.vipv-clients{flex:1;max-height:none;border:0}
.vipv-thread{display:none;flex:1;min-height:0}
.vipv-inbox.mobile-thread .vipv-clients{display:none}
.vipv-inbox.mobile-thread .vipv-thread{display:flex}
#vipv-back-list{display:inline-block}
.vipv-history{padding:10px}
.vipv-msg{max-width:90%}
#vipv-composer textarea{font-size:16px}
#vipv-composer{padding-bottom:max(8px,env(safe-area-inset-bottom))!important}
}

.vipv-inbox{height:calc(100dvh - 132px);grid-template-columns:minmax(260px,340px) minmax(0,1fr);border-radius:16px;box-shadow:0 12px 36px #203b6c0a;border-color:var(--vipv-line)}
.vipv-clients{background:var(--vipv-surface)}
.vipv-list-heading{padding:18px 16px 8px;font-size:16px;letter-spacing:-.3px}
.vipv-clients>form{padding:10px 14px!important}
.vipv-clients>form input{background:var(--vipv-bg);border-color:var(--vipv-line);padding:10px 12px;border-radius:10px}
.vipv-client{padding:14px 12px;margin:4px 10px;gap:13px}
.vipv-avatar{border-radius:50%;width:44px;height:44px;flex-basis:44px;background:var(--vipv-selected);color:var(--vipv-accent)}
.vipv-client:nth-child(4n+2) .vipv-avatar{background:#8b5cf626;color:#8757d8}.vipv-client:nth-child(4n+3) .vipv-avatar{background:#0891b226;color:#0891b2}.vipv-client:nth-child(4n+4) .vipv-avatar{background:#db277726;color:#db2777}
.vipv-client-info strong{font-size:15px}.vipv-client-info small{line-height:1.6}
.vipv-thread>header{padding:17px 22px!important;min-height:76px;border-color:var(--vipv-line)!important}
.vipv-thread>header strong{font-size:17px}
.vipv-history{background:var(--vipv-surface);padding:24px clamp(14px,3vw,46px);gap:14px}
.vipv-msg{background:var(--vipv-bg);border:0;border-radius:15px;max-width:min(78%,760px);font-size:15px;line-height:1.5;padding:11px 15px}
.vipv-msg.op{background:var(--vipv-selected);color:inherit;border-radius:15px}
.vipv-msg small{font-size:11px;margin-top:5px}
#vipv-composer{padding:14px 18px!important;border-color:var(--vipv-line)!important}
#vipv-reply-text{background:var(--vipv-bg);border-color:var(--vipv-line);border-radius:12px;resize:none;min-height:48px;padding:12px 14px;font-size:15px}
.vipv-icon-action{width:46px;height:46px;flex:0 0 46px;display:grid;place-items:center;border-radius:12px!important;padding:0!important}
.vipv-file-action{position:relative;cursor:pointer;margin:0;border:1px solid var(--vipv-line);color:var(--vipv-muted)}
.vipv-file-action:focus-within{outline:2px solid var(--vipv-accent)}
.vipv-file-action input{position:absolute;inset:0;opacity:0;width:100%;height:100%;cursor:pointer}
#vipv-file-name{font-size:12px;color:var(--vipv-muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap}#vipv-file-name:empty{display:none}
@media(max-width:767px){.vipv-inbox{height:calc(100dvh - 180px);min-height:300px}.vipv-msg{max-width:90%}.vipv-history{padding:12px}#vipv-composer{padding:10px!important}#vipv-reply-text{font-size:16px}}
.vipv-filters{display:flex;gap:3px;padding:0 10px 8px;border-bottom:1px solid var(--vipv-line)}.vipv-filters button{background:none;border:0;border-bottom:2px solid transparent;padding:8px 6px;font-size:12px;color:var(--vipv-muted);flex:1;white-space:nowrap}.vipv-filters button[aria-pressed=true]{color:var(--vipv-accent);border-color:var(--vipv-accent);font-weight:650}.vipv-client[hidden]{display:none!important}.vipv-client-info>.d-flex>small{min-width:0}.vipv-date{align-self:center;font-size:11px;color:var(--vipv-muted);background:var(--vipv-bg);padding:3px 10px;border-radius:20px;margin:8px 0}.vipv-client.active .vipv-avatar{background:var(--vipv-surface)}.vipv-msg small{opacity:1}.vipv-filter-empty{padding:16px;color:var(--vipv-muted);font-size:13px}
.vipv-image-link{cursor:zoom-in}#vipv-image-viewer{position:fixed;border:1px solid var(--vipv-line);border-radius:16px;background:var(--vipv-surface);color:var(--ink);max-width:96vw;max-height:94dvh;padding:46px 16px 16px;text-align:center}#vipv-image-viewer::backdrop{background:#000c}#vipv-image-viewer img{display:block;object-fit:contain;max-width:min(90vw,1600px);max-height:76dvh;margin:auto}#vipv-image-close{position:absolute;right:9px;top:6px;border:0;background:none;font-size:26px;padding:0 9px}#vipv-image-original{display:inline-block;color:var(--vipv-accent);font-size:13px;margin-top:12px}
.vipv-thread-actions{display:flex;align-items:center;justify-content:flex-end;gap:8px;flex-wrap:wrap}.vipv-card-link{gap:7px}.vipv-card-link svg{flex:none}@media(max-width:600px){.vipv-card-link span{display:none}.vipv-card-link{padding:8px!important}#vipv-close-chat{font-size:11px;white-space:normal;max-width:105px}.vipv-thread-actions{gap:5px}}
.vipv-diagnostics{flex:none;border-bottom:1px solid var(--vipv-line);padding:8px 18px;background:var(--vipv-surface);font-size:13px;max-height:38%;overflow:auto}.vipv-diagnostics summary{cursor:pointer;font-weight:650}.vipv-diagnostics summary span{float:right;color:var(--vipv-muted);font-size:12px;font-weight:400}.vipv-diag-content{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;padding:10px 0 4px}.vipv-diag-block{min-width:0;background:var(--vipv-bg);border-radius:9px;padding:10px;overflow-wrap:anywhere}.vipv-diag-block p{margin:5px 0}.vipv-diag-content small{color:var(--vipv-muted);align-self:center}.vipv-diag-content button{justify-self:start}@media(max-width:767px){.vipv-diag-content{grid-template-columns:1fr}.vipv-diagnostics{max-height:45%;padding:6px 12px}}
.vipv-thread-menu{position:relative}.vipv-thread-menu>summary{list-style:none;cursor:pointer;font-size:26px;padding:0 10px}.vipv-thread-menu>summary::-webkit-details-marker{display:none}.vipv-thread-menu .vipv-thread-actions{position:absolute;right:0;top:100%;z-index:15;background:var(--vipv-surface);border:1px solid var(--vipv-line);border-radius:10px;padding:8px;min-width:195px;display:flex;flex-direction:column;align-items:stretch;box-shadow:0 8px 24px #0003}.vipv-thread-menu:not([open]) .vipv-thread-actions{display:none}.vipv-thread-menu .vipv-card-link span{display:inline}.vipv-thread-menu #vipv-close-chat{max-width:none}.vipv-attachment-preview{display:flex;gap:8px;align-items:center;margin-bottom:6px;min-width:0}.vipv-attachment-preview[hidden]{display:none}.vipv-attachment-preview img{width:48px;height:48px;object-fit:cover;border-radius:6px}.vipv-attachment-preview #vipv-file-name{flex:1}.vipv-remove-file{background:transparent;border:0;color:var(--vipv-muted);font-size:22px;padding:4px 10px}
@media(max-width:767px){.vip-content .vipv-thread>header{min-height:52px;padding:6px 10px!important}.vipv-thread>header .vipv-avatar{width:34px;height:34px;flex-basis:34px}.vipv-thread>header strong{font-size:15px}.vipv-thread>header .small{font-size:11px}.vipv-diagnostics:not([open]){display:none}.vip-content .vipv-history{padding:8px 10px;gap:6px}.vip-content .vipv-msg{padding:6px 9px;border-radius:12px}.vip-content #vipv-composer{padding:7px 10px!important}.vip-content #vipv-reply-text{min-height:40px;height:40px;max-height:116px;padding:8px 10px;min-width:0;font-size:16px}.vipv-icon-action{width:40px;height:40px;flex-basis:40px}#vipv-send-status{font-size:11px}#vipv-send-status:not(:empty){overflow-wrap:anywhere}}

.vip-content .vipv-history{background:var(--vipv-bg);gap:5px}.vip-content .vipv-msg{padding:6px 9px;max-width:min(82%,420px);border-radius:13px 13px 13px 4px;background:var(--vipv-surface);font-size:14px;box-shadow:0 1px 2px #0001}.vip-content .vipv-msg.op{border-radius:13px 13px 4px 13px;background:var(--vipv-selected)}.vip-content .vipv-msg .vipv-image{width:auto;height:auto;max-width:100%;max-height:210px;object-fit:contain;display:block;margin:0}.vipv-image-link{width:fit-content;max-width:100%;line-height:0;margin:0}.vipv-delete-attachment{display:block;margin-left:auto;border:0;background:transparent;color:var(--vipv-muted);font-size:11px;padding:5px 0}.vip-content .vipv-msg small{font-size:10px;margin-top:2px}
@media(max-width:767px){.vip-content .vipv-history{padding:8px 10px}.vip-content .vipv-msg{max-width:80%}.vip-content .vipv-msg .vipv-image{max-height:190px}.vip-content #vipv-reply-text{min-height:36px;height:36px;line-height:20px;padding:7px 10px;border-radius:18px}.vipv-icon-action{width:36px;height:36px;flex-basis:36px;border-radius:50%!important}.vipv-file-action{border:0}.vip-content #vipv-composer{padding:6px 8px!important}}

/* Mini window only: keep the full inbox and its behavior intact. */
body.vipv-mini-mode{background:var(--vipv-surface)!important}
body.vipv-mini-mode .vip-content{padding:0!important;margin:0!important;min-height:0!important}
body.vipv-mini-mode .vipv-inbox{height:100dvh!important;border:0!important;background:var(--vipv-surface);overflow:hidden}
body.vipv-mini-mode .vipv-clients{padding:4px 0 12px;border:0;background:var(--vipv-surface)}
body.vipv-mini-mode .vipv-list-heading{font-size:13px;font-weight:650;letter-spacing:0;padding:16px 18px 4px;color:var(--vipv-muted)}
body.vipv-mini-mode .vipv-clients>form{padding:8px 16px 12px!important;gap:8px!important}
body.vipv-mini-mode .vipv-clients>form input{border:1px solid var(--vipv-line);border-radius:12px;padding:10px 12px;font-size:14px;min-width:0}
body.vipv-mini-mode .vipv-clients>form button{border-radius:12px;font-size:13px}
body.vipv-mini-mode .vipv-filters{margin:0 16px 10px;padding:4px;gap:3px;background:var(--vipv-bg);border:0;border-radius:12px}
body.vipv-mini-mode .vipv-filters button{border:0;border-radius:9px;padding:9px 5px;font-size:11px}
body.vipv-mini-mode .vipv-filters button[aria-pressed=true]{background:var(--vipv-surface);color:var(--vipv-accent);box-shadow:0 1px 5px #0001}
body.vipv-mini-mode .vipv-client{margin:5px 12px;padding:12px;gap:12px;border-radius:14px;border:1px solid transparent;background:transparent}
body.vipv-mini-mode .vipv-client:hover{background:var(--vipv-bg)}
body.vipv-mini-mode .vipv-client.active{background:color-mix(in srgb,var(--vipv-accent) 9%,var(--vipv-surface));border-color:color-mix(in srgb,var(--vipv-accent) 20%,transparent)}
body.vipv-mini-mode .vipv-avatar{width:38px;height:38px;flex-basis:38px;background:color-mix(in srgb,var(--vipv-accent) 13%,var(--vipv-surface));color:var(--vipv-accent)}
body.vipv-mini-mode .vipv-client-info strong{font-size:14px;font-weight:650}
body.vipv-mini-mode .vipv-client-info small{font-size:12px;color:var(--vipv-muted)}
body.vipv-mini-mode .vipv-thread>header{min-height:60px;padding:10px 14px!important;background:var(--vipv-surface);border-color:var(--vipv-line)!important}
body.vipv-mini-mode .vipv-thread>header strong{font-size:15px}
body.vipv-mini-mode #vipv-back-list{border:0;border-radius:10px;font-size:24px;line-height:1;padding:4px 9px}
body.vipv-mini-mode .vipv-history{padding:16px 14px!important;gap:9px;background:color-mix(in srgb,var(--vipv-bg) 65%,var(--vipv-surface))}
body.vipv-mini-mode .vipv-msg{padding:9px 12px!important;max-width:86%!important;border-radius:15px 15px 15px 5px!important;background:var(--vipv-surface);font-size:14px;line-height:1.55;box-shadow:none;border:1px solid var(--vipv-line)}
body.vipv-mini-mode .vipv-msg.op{border-radius:15px 15px 5px 15px!important;background:color-mix(in srgb,var(--vipv-accent) 13%,var(--vipv-surface));border-color:transparent;color:inherit}
body.vipv-mini-mode .vipv-msg small{font-size:10px;color:var(--vipv-muted);margin-top:4px}
body.vipv-mini-mode #vipv-composer{padding:12px!important;background:var(--vipv-surface);border-color:var(--vipv-line)!important}
body.vipv-mini-mode #vipv-reply-text{border-radius:18px;min-height:42px;height:42px;padding:10px 12px;background:var(--vipv-bg);border-color:var(--vipv-line);font-size:16px}
body.vipv-mini-mode .vipv-icon-action{width:42px;height:42px;flex-basis:42px;border-radius:50%!important}
body.vipv-mini-mode .vipv-thread-menu>summary{font-size:22px;border-radius:10px;padding:2px 9px}

/* Messenger layout: remove duplicate administration chrome in embedded mode. */
body.vipv-mini-mode .vipv-mini-outer-header,body.vipv-mini-mode .vipv-list-heading{display:none!important}
body.vipv-mini-mode .vipv-clients{padding-top:8px}
body.vipv-mini-mode .vipv-clients>form{padding:10px 16px 8px!important}
body.vipv-mini-mode .vipv-clients>form input{border:0;background:var(--vipv-bg);border-radius:20px;padding:9px 15px;min-height:36px;font-size:13px}
body.vipv-mini-mode .vipv-clients>form button[hidden]{display:none!important}
body.vipv-mini-mode .vipv-filters{background:transparent;margin:0 12px 4px;padding:3px 4px 8px;gap:4px}
body.vipv-mini-mode .vipv-filters button{flex:1;background:transparent;font-size:12px;padding:7px 5px}
body.vipv-mini-mode .vipv-filters button[aria-pressed=true]{background:color-mix(in srgb,var(--vipv-accent) 10%,var(--vipv-surface));box-shadow:none}
body.vipv-mini-mode .vipv-client{margin:2px 8px;padding:12px;border:0;border-radius:12px}
body.vipv-mini-mode .vipv-client.active{background:color-mix(in srgb,var(--vipv-accent) 7%,var(--vipv-surface))}
body.vipv-mini-mode .vipv-avatar{width:42px;height:42px;flex-basis:42px}
body.vipv-mini-mode .vipv-inbox{height:100dvh!important}

body.vipv-mini-mode{--vipv-accent:var(--mini-accent,var(--bs-primary));background:transparent!important}
body.vipv-mini-mode .vipv-inbox,body.vipv-mini-mode .vipv-clients,body.vipv-mini-mode .vipv-thread,body.vipv-mini-mode .vipv-history,body.vipv-mini-mode .vipv-thread>header,body.vipv-mini-mode #vipv-composer{background:transparent!important}
body.vipv-mini-mode .vipv-msg{font-size:var(--mini-font,14px)}
body.vipv-mini-mode .vipv-client-info strong{font-size:var(--mini-font,14px)}
body.vipv-mini-mode .vipv-msg.op{background:color-mix(in srgb,var(--vipv-accent) 15%,var(--vipv-surface))}
body.vipv-mini-mode .vipv-filters button[aria-pressed=true]{color:var(--vipv-accent)}
body.vipv-mini-mode .vipv-icon-action.btn-primary{background:var(--vipv-accent);border-color:transparent;color:light-dark(#fff,#101522)}
body.vipv-mini-mode.vipv-mini-custom-surface{--vipv-surface:var(--mini-surface);--vipv-bg:color-mix(in srgb,var(--mini-surface) 90%,var(--ink))}
body.vipv-mini-mode.vipv-mini-compact .vipv-client{padding:7px 10px}
body.vipv-mini-mode.vipv-mini-compact .vipv-history{gap:5px;padding:10px!important}
body.vipv-mini-mode.vipv-mini-compact .vipv-msg{padding:6px 9px!important}

@media(max-width:767px){
body.vipv-mini-mode.vipv-mini-phone{overflow:hidden!important}
body.vipv-mini-mode.vipv-mini-phone .vip-shell{height:100dvh;min-height:0;overflow:hidden}
body.vipv-mini-mode.vipv-mini-phone .vip-main,body.vipv-mini-mode.vipv-mini-phone .vip-content{flex:1 1 0;min-height:0;overflow:hidden}
body.vipv-mini-mode.vipv-mini-phone .vip-rail,body.vipv-mini-mode.vipv-mini-phone .vip-header{display:none!important}
body.vipv-mini-mode.vipv-mini-phone .vipv-inbox{height:100dvh!important;max-height:100dvh;min-height:0!important;display:flex;flex-direction:column;flex:1}
body.vipv-mini-mode.vipv-mini-phone .vipv-clients{flex:1;min-height:0;width:100%;overflow-y:auto;overscroll-behavior:contain}
body.vipv-mini-mode.vipv-mini-phone .vipv-inbox:not(.mobile-thread) .vipv-thread{display:none!important}
body.vipv-mini-mode.vipv-mini-phone .vipv-inbox.mobile-thread .vipv-clients{display:none!important}
body.vipv-mini-mode.vipv-mini-phone .vipv-inbox.mobile-thread .vipv-thread{display:flex!important;flex:1;min-height:0;width:100%;overflow:hidden}
body.vipv-mini-mode.vipv-mini-phone .vipv-clients>form{padding:10px 12px 8px!important}
body.vipv-mini-mode.vipv-mini-phone .vipv-clients>form input{font-size:16px;min-height:44px}
body.vipv-mini-mode.vipv-mini-phone .vipv-filters{margin:0 8px 6px}
body.vipv-mini-mode.vipv-mini-phone .vipv-filters button{min-height:40px;font-size:12px}
body.vipv-mini-mode.vipv-mini-phone .vipv-client{margin:2px 8px;padding:10px 12px}
body.vipv-mini-mode.vipv-mini-phone .vipv-thread>header{flex:none;min-height:54px;padding:8px 10px!important}
body.vipv-mini-mode.vipv-mini-phone #vipv-back-list{min-width:44px;min-height:44px}
body.vipv-mini-mode.vipv-mini-phone .vipv-history{flex:1 1 0;min-height:0;overflow-y:auto;overscroll-behavior:contain;padding:10px!important;gap:8px}
body.vipv-mini-mode.vipv-mini-phone #vipv-composer{flex:none;padding:8px!important}
body.vipv-mini-mode.vipv-mini-phone #vipv-reply-text{font-size:16px;min-height:44px}
body.vipv-mini-mode.vipv-mini-phone .vipv-icon-action{width:44px;height:44px;flex-basis:44px}
}
</style>
<script>document.addEventListener('change',function(e){if(e.target.id==='vipv-attachment'){const n=document.getElementById('vipv-file-name');if(n)n.textContent=e.target.files[0]?'Вложение: '+e.target.files[0].name:''}});</script>
<div class="vipv-toolbar d-flex flex-wrap gap-2 align-items-center mb-3"><h1 class="vipv-page-title mb-0 me-auto">Обращения клиентов</h1><button type="button" id="vipv-sound" class="btn btn-outline-secondary btn-sm" aria-pressed="false" title="Звук выключен" aria-label="Звук выключен"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 9v6h4l5 4V5L7 9H3Zm13 0 5 6m0-6-5 6"/></svg></button><button type="button" id="vipv-desktop-notify" class="btn btn-outline-secondary btn-sm" aria-pressed="false" title="Уведомления выключены" aria-label="Уведомления выключены"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 3l18 18M6 8c0 7-3 7-3 9h14M10 20a2 2 0 0 0 4 0m-4-17a6 6 0 0 1 8 5c0 2 .2 3.5.6 4.6"/></svg></button><a id="vipv-refresh" class="btn btn-outline-secondary btn-sm" href="<?=$e($url.'?client='.$selected.'&q='.rawurlencode($search).'&page='.$page.'&filter='.$filter)?>" title="Обновить переписку" aria-label="Обновить переписку"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 7v5h-5M4 17v-5h5M5.5 8a7 7 0 0 1 12-2L20 9M4 15l2.5 3a7 7 0 0 0 12-2"/></svg></a><small id="vipv-sync-status" class="text-muted" role="status">Автообновление</small></div>
<?php if($error):?><div class="alert alert-danger"><?=$e($error)?></div><?php endif;?>
<div class="vipv-inbox" id="vipv-inbox" data-client="<?=$selected?>" data-filter-mode="<?=$e($filter)?>" data-incoming="<?=$incomingId?>" data-mini-unread="<?=$miniUnread?>" data-token="<?=$e($currentUser->getCSFRToken())?>" data-read-url="<?=$e($url)?>">
<aside class="vipv-clients"><div class="vipv-list-heading">Диалоги</div><form method="get" action="<?=$e($url)?>" class="p-2 d-flex gap-1"><input class="form-control form-control-sm" name="q" id="vipv-live-search" type="search" autocomplete="off" value="<?=$e($search)?>" placeholder="Найти клиента" aria-label="Поиск клиента"><input type="hidden" name="filter" id="vipv-search-filter" value="<?=$e($filter)?>"><button class="btn btn-sm btn-outline-secondary" type="submit" hidden>Найти</button></form>
<div class="vipv-filters" aria-label="Фильтр диалогов"><button type="button" data-filter="all" aria-pressed="<?=$filter==='all'?'true':'false'?>">Все</button><button type="button" data-filter="unread" aria-pressed="<?=$filter==='unread'?'true':'false'?>">Непрочитанные</button><button type="button" data-filter="open" aria-pressed="<?=$filter==='open'?'true':'false'?>">Открытые</button></div><div id="vipv-client-list"><?php foreach($rows as $row):?><a class="vipv-client <?=((int)$row['id']===$selected?'active':'')?>" data-unread="<?=(int)$row['unread']?>" data-open="<?=$row['open']?1:0?>" href="<?=$e($url.'?client='.$row['id'].'&q='.rawurlencode($search).'&page='.$page.'&filter='.$filter)?>"><span class="vipv-avatar" aria-hidden="true"><?=$e(strtoupper(substr($row['login'],0,2)))?></span><div class="vipv-client-info"><div class="d-flex justify-content-between gap-1"><strong><?=$e($row['login'])?></strong><?php if($row['last']):?><small class="text-muted"><time data-vipv-ts="<?=(int)$row['last']['time']?>"></time></small><?php endif;?></div><div class="d-flex justify-content-between gap-1"><small class="text-muted"><?=$e($canSeeText&&$row['last']?$preview($row['last']['msg']):'Переписка')?></small><?php if($row['unread']):?><span class="badge bg-primary" aria-label="Непрочитанные"><?=(int)$row['unread']?></span><?php endif;?></div></div></a><?php endforeach;?>
<?php if(!$rows):?><p class="text-muted p-3"><?=$filter==='all'?'Обращений нет.':'Нет подходящих обращений.'?></p><?php endif;?>
<div class="p-2 d-flex gap-2"><?php if($page>1):?><a href="<?=$e($url.'?q='.rawurlencode($search).'&page='.($page-1).'&filter='.$filter)?>">Назад</a><?php endif;?><?php if($hasMore):?><a href="<?=$e($url.'?q='.rawurlencode($search).'&page='.($page+1).'&filter='.$filter)?>">Далее</a><?php endif;?></div>
</div></aside>
<section class="vipv-thread" id="vipv-thread">
<?php if($selectedRow):?><header class="p-3 border-bottom d-flex justify-content-between align-items-center gap-2"><div class="d-flex align-items-center gap-2"><button type="button" id="vipv-back-list" class="btn btn-sm btn-outline-secondary me-2" aria-label="К списку клиентов">‹</button><span class="vipv-avatar" aria-hidden="true"><?=$e(strtoupper(substr($selectedRow['login'],0,2)))?></span><div><strong><?=$e($selectedRow['login'])?></strong><div class="small text-muted"><?=((int)$selectedRow['disabled']?'Доступ заблокирован':($selectedRow['open']?'Открытое обращение':'Обращение закрыто'))?></div></div></div><details class="vipv-thread-menu"><summary aria-label="Действия с обращением">⋮</summary><div class="vipv-thread-actions"><button type="button" class="btn vipv-diag-open">Диагностика клиента</button><?php if($currentUser->hasAccessTo('lhuser','createuser')&&$currentUser->hasAccessTo('lhuser','edituser')):?><a class="btn vipv-card-link" href="<?=$e(erLhcoreClassDesign::baseurl('user/portalaccounts').'?account='.(int)$selectedRow['id'])?>" target="_blank" rel="noopener" title="Открыть карточку клиента в новой вкладке" aria-label="Карточка клиента"><svg viewBox="0 0 24 24" width="17" height="17" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="3"/><circle cx="9" cy="10" r="2"/><path d="M6 16c0-4 6-4 6 0m3-7h3m-3 4h3"/></svg><span>Карточка клиента</span></a><?php endif;?><?php if($selectedRow['can_close']):?><button type="button" id="vipv-close-chat" class="btn btn-outline-secondary" data-url="<?=$e(erLhcoreClassDesign::baseurl('chat/closechatadmin').'/'.(int)$selectedRow['target'])?>">Закрыть обращение</button><?php endif;?></div></details></header>
<?php if($canSeeText&&$currentUser->hasAccessTo('lhuser','edituser')):?><details class="vipv-diagnostics" id="vipv-diagnostics" data-account="<?=(int)$selectedRow['id']?>"><summary>Диагностика клиента <span id="vipv-diag-summary">Проверить</span></summary><div class="vipv-diag-content"><div class="vipv-diag-block"><strong>Подписка</strong><div id="vipv-diag-sub">Ожидание</div></div><div class="vipv-diag-block"><strong>Инфраструктура</strong><div id="vipv-diag-infra">Ожидание</div></div><button type="button" id="vipv-diag-refresh" class="btn btn-sm btn-outline-secondary">Обновить данные</button><small>Статус нод не подтверждает доступность VPN с устройства клиента.</small></div></details><?php endif;?>
<div class="vipv-history" id="vipv-history"><?php if(!$canSeeText):?><p>Для просмотра используйте штатное окно чата.</p><?php endif;?>
<?php foreach($messages as $msg):?><div class="vipv-msg <?=((int)$msg['user_id']>0?'op':'')?>" data-message-id="<?=(int)$msg['id']?>" data-message-user="<?=(int)$msg['user_id']?>"><?php if((int)$msg['user_id']>0):?><strong style="display:block;font-size:12px;color:var(--vipv-accent);margin-bottom:3px"><?=$e($msg['name_support']?:'Оператор')?></strong><?php endif;?><?=$renderMessage($msg)?><small><time data-vipv-ts="<?=(int)$msg['time']?>"><?=$e(date('d.m H:i',(int)$msg['time']))?></time></small></div><?php endforeach;?></div>
<footer class="p-2 border-top" id="vipv-composer">
<?php if($selectedRow['can_reply']):?>
<form id="vipv-reply" data-chat="<?=(int)$selectedRow['target']?>" data-send="<?=$e(erLhcoreClassDesign::baseurl('chat/addmsgadmin').'/'.(int)$selectedRow['target'])?>" data-upload="<?=$e(erLhcoreClassDesign::baseurl('file/uploadfileadmin').'/'.(int)$selectedRow['target'])?>" data-token="<?=$e($currentUser->getCSFRToken())?>">
<div class="vipv-attachment-preview" hidden><img alt="Вложение"><div id="vipv-file-name" role="status"></div><button type="button" class="vipv-remove-file" aria-label="Удалить вложение">×</button></div><div class="d-flex gap-2 align-items-end"><?php if($currentUser->hasAccessTo('lhfile','use_operator')):?><label class="vipv-icon-action vipv-file-action" title="Прикрепить скриншот"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 11.5 11.4 21a6 6 0 0 1-8.5-8.5L14 1.5a4 4 0 0 1 5.7 5.7L8.6 18.3a2 2 0 0 1-2.8-2.8L16 5.3"/></svg><input type="file" id="vipv-attachment" accept="image/png,image/jpeg" aria-label="Прикрепить скриншот"></label><?php endif;?><textarea id="vipv-reply-text" class="form-control" rows="1" maxlength="4000" placeholder="Написать ответ…" aria-label="Ответ клиенту"></textarea><button type="submit" class="btn btn-primary vipv-icon-action" title="Отправить" aria-label="Отправить"><svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4 20-7Z M22 2 11 13"/></svg></button></div>
<div class="small text-muted mt-1" id="vipv-send-status" role="status"></div>
</form>
<?php else:?><div class="small text-muted"><?= $selectedRow['open']?'Нет доступа для ответа в этом обращении.':'Обращение закрыто. Новое сообщение клиента откроет новый диалог с сохранением истории.' ?></div><?php endif;?>
</footer>

<?php else:?><div class="p-4 text-muted">Выберите клиента.</div><?php endif;?>
</section></div><dialog id="vipv-image-viewer" aria-label="Просмотр скриншота"><button type="button" id="vipv-image-close" aria-label="Закрыть" title="Закрыть">×</button><img id="vipv-image-full" alt="Скриншот"><a id="vipv-image-original" target="_blank" rel="noopener noreferrer">Открыть оригинал</a></dialog>
<?php
$html=ob_get_clean();
if (isset($_GET['fragment'])) {
    header('Content-Type: text/html; charset=UTF-8');
    if ($error !== '') http_response_code(503);
    echo $html; exit;
}
$Result['body_class']='vipv-inbox-page';
$Result['content']=$html . <<<'HTML'
<script>
(function(){
const root=document.getElementById('vipv-inbox'), status=document.getElementById('vipv-sync-status');
if(!root||!status)return;
const miniMode=new URLSearchParams(location.search).get('mini')==='1'&&window.parent!==window;
const miniOrigin='https://vpanel.security12.tech';let miniVisible=false;
if(miniMode){document.body.classList.add('vipv-mini-mode');const outerHeader=[...document.querySelectorAll('header, .vip-header, .vip-topbar, .vip-head')].find(el=>!root.contains(el)&&!el.contains(root)&&el.textContent.includes('Обращения клиентов'));if(outerHeader)outerHeader.classList.add('vipv-mini-outer-header');window.addEventListener('message',e=>{if(e.origin===miniOrigin&&e.source===window.parent&&e.data?.type==='vpanel-support-visibility'){miniVisible=e.data.visible===true;if(miniVisible)markRead()}})}
if(miniMode){window.addEventListener('message',e=>{
if(e.origin!==miniOrigin||e.source!==window.parent||e.data?.type!=='vpanel-support-appearance')return;
const p=e.data, body=document.body;
body.classList.toggle('vipv-mini-phone',p.mobile===true);
if(p.theme==='light'||p.theme==='dark')document.documentElement.dataset.theme=p.theme;
const hex=v=>typeof v==='string'&&/^#[0-9a-f]{6}$/i.test(v);
if(hex(p.accent))body.style.setProperty('--mini-accent',p.accent);else body.style.removeProperty('--mini-accent');
if(hex(p.surface))body.style.setProperty('--mini-surface',p.surface);else body.style.removeProperty('--mini-surface');
if(typeof p.font==='number'&&Number.isFinite(p.font))body.style.setProperty('--mini-font',Math.max(12,Math.min(18,p.font))+'px');
if(typeof p.opacity==='number'&&Number.isFinite(p.opacity))body.style.setProperty('--mini-alpha',Math.max(0,Math.min(100,p.opacity))+'%');
body.classList.toggle('vipv-mini-custom-surface',hex(p.surface));
body.classList.toggle('vipv-mini-compact',p.compact===true);
})}
function miniReport(el){if(miniMode)window.parent.postMessage({type:'vipv-support-status',incoming:Number(el.dataset.incoming)||0,unread:Number(el.dataset.miniUnread)||0},miniOrigin)}
const viewer=document.getElementById('vipv-image-viewer'),fullImage=document.getElementById('vipv-image-full'),original=document.getElementById('vipv-image-original');
root.addEventListener('click',e=>{const a=e.target.closest('a.vipv-image-link');if(!a||!viewer?.showModal||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey||e.button!==0)return;e.preventDefault();fullImage.src=a.href;original.href=a.href;viewer.showModal()});
document.getElementById('vipv-image-close').addEventListener('click',()=>viewer.close());viewer.addEventListener('click',e=>{if(e.target===viewer)viewer.close()});viewer.addEventListener('close',()=>fullImage.removeAttribute('src'));
const actions=document.getElementById('vip-head-actions');if(actions){for(const id of ['vipv-sound','vipv-desktop-notify','vipv-refresh','vipv-sync-status']){const el=document.getElementById(id);if(el)actions.append(el)}const toolbar=root.parentElement?.querySelector('.vipv-toolbar')||document.querySelector('.vipv-toolbar');if(toolbar)toolbar.classList.add('relocated')}
const fmt=new Intl.DateTimeFormat('ru-RU',{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'});
const clock=new Intl.DateTimeFormat('ru-RU',{hour:'2-digit',minute:'2-digit'}), dayFmt=new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'long',year:'numeric'});
function localTimes(scope){scope.querySelectorAll('time[data-vipv-ts]').forEach(el=>{const d=new Date(Number(el.dataset.vipvTs)*1000);el.textContent=el.closest('.vipv-msg')||d.toDateString()===new Date().toDateString()?clock.format(d):fmt.format(d)});
 const h=scope.querySelector('#vipv-history');if(!h)return;
 h.querySelectorAll('.vipv-date').forEach(x=>x.remove());let last='';
 for(const msg of h.querySelectorAll('[data-message-id]')){const d=new Date(Number(msg.querySelector('time').dataset.vipvTs)*1000),key=d.toDateString();if(key!==last){const tag=h.ownerDocument.createElement('div');tag.className='vipv-date';tag.textContent=key===new Date().toDateString()?'Сегодня':dayFmt.format(d);msg.before(tag);last=key}}
}
function applyFilter(){const filter=root.dataset.filterMode||'all';root.querySelectorAll('[data-filter]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.filter===filter)));document.getElementById('vipv-search-filter').value=filter}
root.addEventListener('click',e=>{const b=e.target.closest('[data-filter]');if(!b||busy||sending||b.dataset.filter===root.dataset.filterMode)return;const u=new URL(document.getElementById('vipv-refresh').href,location.href);u.searchParams.set('filter',b.dataset.filter);u.searchParams.set('page','1');refresh(u.href)});
function pinBottom(h){if(!h)return;h.scrollTop=h.scrollHeight;for(const img of h.querySelectorAll('img'))if(!img.complete)img.addEventListener('load',()=>{if(h.isConnected&&h.dataset.follow==='1')h.scrollTop=h.scrollHeight},{once:true})}
root.addEventListener('scroll',e=>{if(e.target.id==='vipv-history')e.target.dataset.follow=e.target.scrollHeight-e.target.scrollTop-e.target.clientHeight<100?'1':'0'},true);
localTimes(root);
const initial=document.getElementById('vipv-history');if(initial){initial.dataset.follow='1';pinBottom(initial)}
let busy=false,sending=false,uploaded=null,reading=false;
const acknowledged=new Map();
async function markRead(){
 if(reading||(miniMode&&!miniVisible)||document.hidden||!document.hasFocus()||!root.isConnected|| (matchMedia('(max-width:767px)').matches&&!root.classList.contains('mobile-thread')))return;
 const history=root.querySelector('#vipv-history'),client=Number(root.dataset.client);
 if(!history||!client||history.scrollHeight-history.scrollTop-history.clientHeight>100)return;
 let last=0;history.querySelectorAll('[data-message-user="0"]').forEach(el=>{last=Math.max(last,Number(el.dataset.messageId)||0)});
 if(!last||last<=(acknowledged.get(client)||0))return;
 reading=true;
 try{
  const res=await fetch(root.dataset.readUrl,{method:'POST',credentials:'same-origin',headers:{'X-CSRFToken':root.dataset.token,'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:new URLSearchParams({action:'read',client:String(client),last:String(last)})});
  if(!res.ok||!(await res.json()).ok)return;
  acknowledged.set(client,last);
  if(Number(root.dataset.client)===client){const badge=root.querySelector('.vipv-client.active .badge');if(badge)badge.remove();const active=root.querySelector('.vipv-client.active');if(active)active.dataset.unread='0';applyFilter()}
 }catch(e){}finally{reading=false}
}
root.addEventListener('scroll',e=>{if(e.target.id==='vipv-history')markRead()},true);
window.addEventListener('focus',()=>{markRead()});
let latest=Number(root.dataset.incoming)||0,audio=null,soundEnabled=false;
const sound=document.getElementById('vipv-sound');
try{soundEnabled=localStorage.getItem('vipv-admin-sound')==='on'}catch(e){}
function labelSound(){const running=audio&&audio.state==='running',label=soundEnabled?(running?'Звук включён':'Нажми для активации звука'):'Звук выключен';sound.innerHTML=soundEnabled?"<svg viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M3 9v6h4l5 4V5L7 9H3Zm13-2a7 7 0 0 1 0 10m3-13a11 11 0 0 1 0 16\"/></svg>":"<svg viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M3 9v6h4l5 4V5L7 9H3Zm13 0 5 6m0-6-5 6\"/></svg>";sound.title=label;sound.setAttribute('aria-label',label);sound.setAttribute('aria-pressed',String(soundEnabled));sound.dataset.pending=String(soundEnabled&&!running)}
function saveSound(){try{localStorage.setItem('vipv-admin-sound',soundEnabled?'on':'off')}catch(e){}}
async function unlockAudio(){const AC=window.AudioContext||window.webkitAudioContext;if(!AC)throw Error('unsupported');if(!audio){audio=new AC();audio.addEventListener('statechange',labelSound)}if(audio.state!=='running')await audio.resume();labelSound()}
function tone(){if(!soundEnabled||!audio||audio.state!=='running')return;try{for(const [offset,hz] of [[0,780],[.18,1040]]){const o=audio.createOscillator(),g=audio.createGain(),t=audio.currentTime+offset;o.type='sine';o.frequency.value=hz;g.gain.setValueAtTime(.10,t);g.gain.exponentialRampToValueAtTime(.001,t+.16);o.connect(g);g.connect(audio.destination);o.start(t);o.stop(t+.17)}}catch(e){}}
labelSound();
const notifyButton=document.getElementById('vipv-desktop-notify');
let notifyEnabled=false;
try{notifyEnabled=localStorage.getItem('vipv-admin-notify')==='on'}catch(e){}
function notifyLabel(){
 const supported='Notification' in window&&window.isSecureContext;
 notifyButton.disabled=!supported;
 const label=!supported?'Уведомления недоступны':Notification.permission==='denied'?'Уведомления запрещены':notifyEnabled&&Notification.permission==='granted'?'Уведомления включены':'Уведомления выключены';notifyButton.title=label;notifyButton.setAttribute('aria-label',label);notifyButton.innerHTML=supported&&notifyEnabled&&Notification.permission==='granted'?"<svg viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9m-8 12a2 2 0 0 0 4 0\"/></svg>":"<svg viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.8\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M3 3l18 18M6 8c0 7-3 7-3 9h14M10 20a2 2 0 0 0 4 0m-4-17a6 6 0 0 1 8 5c0 2 .2 3.5.6 4.6\"/></svg>";
 notifyButton.setAttribute('aria-pressed',String(supported&&notifyEnabled&&Notification.permission==='granted'));
}
function saveNotify(){try{localStorage.setItem('vipv-admin-notify',notifyEnabled?'on':'off')}catch(e){}}
notifyLabel();
notifyButton.addEventListener('click',async()=>{
 if(!('Notification' in window)||!window.isSecureContext)return;
 if(Notification.permission==='denied'){alert('Разрешите уведомления для этого сайта в настройках браузера.');return}
 if(notifyEnabled&&Notification.permission==='granted'){notifyEnabled=false;saveNotify();notifyLabel();return}
 try{notifyEnabled=(await Notification.requestPermission())==='granted';saveNotify();notifyLabel()}catch(e){notifyLabel()}
});
let currentNotice=null;
function desktopNotice(){
 if(!notifyEnabled||!('Notification' in window)||Notification.permission!=='granted'||(!document.hidden&&document.hasFocus()))return;
 try{
  if(currentNotice)currentNotice.close();
  currentNotice=new Notification('vipv123chat',{body:'Новое сообщение в поддержке',tag:'vipv-support-incoming',silent:true});
  currentNotice.onclick=()=>{window.focus();currentNotice?.close()};
 }catch(e){}
}
window.addEventListener('focus',()=>{if(currentNotice)currentNotice.close();notifyLabel()});
sound.addEventListener('click',async()=>{if(soundEnabled&&audio&&audio.state==='running'){soundEnabled=false;saveSound();labelSound();return}soundEnabled=true;saveSound();try{await unlockAudio();tone()}catch(e){sound.title='Звук недоступен';sound.setAttribute('aria-label',sound.title)}});
document.addEventListener('pointerdown',e=>{if(root.isConnected&&!sound.contains(e.target)&&soundEnabled&&(!audio||audio.state!=='running'))unlockAudio().catch(()=>{})});
function dismissThreadMenu(e){
    if(!root.isConnected)return;
    const menu=root.querySelector('.vipv-thread-menu[open]');
    if(!menu)return;
    const summary=menu.querySelector('summary'),panel=menu.querySelector('.vipv-thread-actions');
    const path=e.composedPath?e.composedPath():[];
    if(path.includes(summary)||path.includes(panel)||summary.contains(e.target)||panel.contains(e.target))return;
    menu.open=false;
}
document.addEventListener('pointerdown',dismissThreadMenu,true);
document.addEventListener('touchstart',dismissThreadMenu,{capture:true,passive:true});
document.addEventListener('click',dismissThreadMenu,true);
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&root.isConnected){const menu=root.querySelector('.vipv-thread-menu[open]');if(menu)menu.open=false;}});

document.addEventListener('keydown',()=>{if(root.isConnected&&soundEnabled&&(!audio||audio.state!=='running'))unlockAudio().catch(()=>{})});
let searchTimer=null,searchPending=false;
const liveSearch=document.getElementById('vipv-live-search');
function queueSearch(delay=300){clearTimeout(searchTimer);searchPending=true;searchTimer=setTimeout(runSearch,delay)}
async function runSearch(){if(busy||sending){queueSearch(150);return}searchPending=false;const u=new URL(document.getElementById('vipv-refresh').href,location.href);u.searchParams.set('q',liveSearch.value.trim());u.searchParams.set('page','1');await refresh(u.href);}
liveSearch.addEventListener('input',()=>queueSearch());liveSearch.addEventListener('search',()=>queueSearch(0));liveSearch.form.addEventListener('submit',e=>{e.preventDefault();queueSearch(0)});
async function refresh(destination=null,openThread=false){
 if(busy||sending||!root.isConnected||(!destination&&searchPending))return;
 busy=true;
 try{
  const url=new URL(destination||document.getElementById('vipv-refresh').href,location.href);
  url.searchParams.set('fragment','1');
  const res=await fetch(url,{cache:'no-store',credentials:'same-origin'});
  if(!res.ok)throw Error('request');
  const doc=new DOMParser().parseFromString(await res.text(),'text/html');
  const incoming=doc.getElementById('vipv-inbox');if(!incoming)throw Error('response');
  localTimes(doc);
  const switching=String(incoming.dataset.client)!==String(root.dataset.client);
  const nextId=Number(incoming.dataset.incoming)||0;if(nextId>latest){latest=nextId;if(!miniMode){tone();desktopNotice()}}
  root.dataset.incoming=incoming.dataset.incoming;root.dataset.miniUnread=incoming.dataset.miniUnread;miniReport(incoming);
  for(const id of ['vipv-client-list','vipv-thread']){
   const current=document.getElementById(id), next=doc.getElementById(id);
   if(!current||!next)throw Error('response');
   if(id==='vipv-thread'&&!switching){const oldHistory=current.querySelector('#vipv-history'),newHistory=next.querySelector('#vipv-history');const oldForm=current.querySelector('#vipv-reply'),newForm=next.querySelector('#vipv-reply');if(oldHistory&&newHistory&&oldHistory.innerHTML===newHistory.innerHTML&&oldForm?.dataset.chat===newForm?.dataset.chat&&current.querySelector('header')?.innerHTML===next.querySelector('header')?.innerHTML){if(oldForm&&newForm)oldForm.dataset.token=newForm.dataset.token;continue}}if(current.innerHTML===next.innerHTML)continue;
   const old=current.querySelector('#vipv-history'), top=old?old.scrollTop:0, near=!old||old.scrollHeight-old.scrollTop-old.clientHeight<100;
   if(id==='vipv-thread'){
    const composer=current.querySelector('#vipv-composer'), replacement=next.querySelector('#vipv-composer');
    if(composer&&replacement){const before=composer.querySelector('form'),after=replacement.querySelector('form');if(!switching&&before&&after&&before.dataset.chat===after.dataset.chat){replacement.replaceWith(composer);}else if(before&&(before.querySelector('textarea').value||before.querySelector('input[type=file]')?.files.length||uploaded)){status.textContent='Диалог изменился — сохраните черновик и обновите страницу';continue;}}
    const oldDiag=current.querySelector('#vipv-diagnostics'),newDiag=next.querySelector('#vipv-diagnostics');
    if(oldDiag&&newDiag&&oldDiag.dataset.account===newDiag.dataset.account)newDiag.replaceWith(oldDiag);
    current.replaceChildren(...next.childNodes);
   }else current.innerHTML=next.innerHTML;
   const fresh=current.querySelector('#vipv-history');if(fresh){fresh.dataset.follow=(switching||near)?'1':'0';if(switching||near)pinBottom(fresh);else fresh.scrollTop=top;}
  }
  root.dataset.client=incoming.dataset.client;
  if(switching){previewFile();fitReply()}
  diagTick();
  root.dataset.token=incoming.dataset.token;root.dataset.filterMode=incoming.dataset.filterMode;applyFilter();
  if(openThread){const h=root.querySelector('#vipv-history');if(h){h.dataset.follow='1';pinBottom(h);requestAnimationFrame(()=>{if(h.isConnected&&h.dataset.follow==='1'){pinBottom(h);markRead()}})}}
  markRead();
  const refreshLink=doc.getElementById('vipv-refresh');
  if(refreshLink)document.getElementById('vipv-refresh').href=refreshLink.href;
  if(destination){const address=new URL(destination,location.href);address.searchParams.delete('fragment');if(miniMode)address.searchParams.set('mini','1');window.history.replaceState(null,'',address.href)}
  status.textContent='Обновлено';document.getElementById('vipv-refresh').dataset.error='false';
 }catch(e){status.textContent='Нет связи — повторяем';document.getElementById('vipv-refresh').dataset.error='true';}finally{busy=false}
}
root.addEventListener('keydown',e=>{if(e.target.id==='vipv-reply-text'&&e.key==='Enter'&&!e.shiftKey&&!e.isComposing&&!e.ctrlKey&&!e.metaKey&&!e.altKey){e.preventDefault();e.target.form.requestSubmit()}});
root.addEventListener('paste',e=>{if(e.target.id!=='vipv-reply-text')return;const input=document.getElementById('vipv-attachment');const file=Array.from(e.clipboardData?.files||[]).find(f=>['image/png','image/jpeg'].includes(f.type));if(input&&file&&!sending){try{const dt=new DataTransfer();dt.items.add(file);input.files=dt.files;input.dispatchEvent(new Event('change',{bubbles:true}));e.preventDefault()}catch(err){}}});
let previewUrl=null;
function previewFile(){
 const attachment=root.querySelector('#vipv-attachment'),preview=root.querySelector('.vipv-attachment-preview');
 if(previewUrl)URL.revokeObjectURL(previewUrl);previewUrl=null;
 if(!preview)return;const file=attachment?.files[0],img=preview.querySelector('img');img.removeAttribute('src');preview.hidden=!file;
 if(file){previewUrl=URL.createObjectURL(file);img.src=previewUrl;preview.querySelector('#vipv-file-name').textContent=file.name}
}
function fitReply(){const input=root.querySelector('#vipv-reply-text');if(input){input.style.height='auto';input.style.height=Math.min(116,input.scrollHeight)+'px'}}
root.addEventListener('input',e=>{if(e.target.id==='vipv-reply-text')fitReply()});
root.addEventListener('change',e=>{if(e.target.id==='vipv-attachment'){uploaded=null;previewFile()}});
root.addEventListener('click',e=>{if(e.target.closest('.vipv-remove-file')&&!sending){const file=root.querySelector('#vipv-attachment');if(file){file.value='';uploaded=null;previewFile()}}if(e.target.closest('.vipv-diag-open')){const d=root.querySelector('#vipv-diagnostics');if(d)d.open=true;const menu=root.querySelector('.vipv-thread-menu');if(menu)menu.open=false}});
fitReply();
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
root.addEventListener('submit',async e=>{
 const form=e.target;if(form.id!=='vipv-reply')return;e.preventDefault();if(sending||busy){return}
 const input=form.querySelector('textarea'), attachment=form.querySelector('input[type=file]'), file=attachment?.files[0], notice=form.querySelector('#vipv-send-status'), button=form.querySelector('button[type=submit]');
 let message=input.value.trim();if(!message&&!file)return;
 if(file&&(!['image/png','image/jpeg'].includes(file.type)||file.size>20*1024*1024)){notice.textContent='PNG/JPEG до 20 МБ';return}
 sending=true;button.disabled=true;input.disabled=true;if(attachment)attachment.disabled=true;notice.textContent='Отправка…';
 try{
  if(file){
   if(!uploaded||uploaded.file!==file||uploaded.chat!==form.dataset.chat){
    notice.textContent='Сжатие изображения…';
    const prepared=await compressAttachment(file);
    if(prepared.size>20*1024*1024)throw Error('Изображение превышает 20 МБ после сжатия');
    notice.textContent='Отправка…';
    const payload=new FormData();payload.append('files[]',prepared,prepared.type==='image/png'?'screenshot.png':'screenshot.jpg');
    const res=await fetch(form.dataset.upload,{method:'POST',body:payload,credentials:'same-origin',headers:{'X-CSRFToken':form.dataset.token,'X-VIPV-Upload':'1'}});
    const data=await res.json();
    if(!res.ok||String(data.error)!=='false'||!/^\[file=\d+_[a-f0-9]{32}(?:_img)?\]$/.test(data.msg||''))throw Error(data.error_msg||'Не удалось загрузить изображение');
    uploaded={file,chat:form.dataset.chat,token:data.msg};
   }
   message+=(message?'\n':'')+uploaded.token;
  }
  const res=await fetch(form.dataset.send,{method:'POST',credentials:'same-origin',headers:{'X-CSRFToken':form.dataset.token,'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:new URLSearchParams({msg:message})});
  const data=await res.json();
  if(!res.ok||String(data.error)!=='false')throw Error(data.token?'Обновите страницу: сессия устарела.':'Сервер не принял сообщение. Проверьте текст или используйте штатное окно.');
  input.value='';fitReply();if(attachment){attachment.value='';attachment.dispatchEvent(new Event('change',{bubbles:true}))}uploaded=null;notice.textContent='';
 }catch(err){notice.textContent=err.message||'Ошибка отправки. Проверьте переписку перед повтором.'}
 finally{sending=false;button.disabled=false;input.disabled=false;if(attachment)attachment.disabled=false;refresh()}
});
root.addEventListener('click',async e=>{
 const del=e.target.closest('.vipv-delete-attachment');if(del){
  if(sending||busy||!confirm('Удалить фотографию у обеих сторон? Текст сообщения сохранится.'))return;
  sending=true;del.disabled=true;
  try{const res=await fetch(root.dataset.readUrl,{method:'POST',credentials:'same-origin',headers:{'X-CSRFToken':root.dataset.token,'Content-Type':'application/x-www-form-urlencoded;charset=UTF-8'},body:new URLSearchParams({action:'delete-attachment',client:root.dataset.client,message_id:del.dataset.message,file_id:del.dataset.file})});const data=await res.json();if(!res.ok||!data.ok)throw Error('Не удалось удалить фотографию.');if(!data.cleanup)alert('Вложение удалено из чата, очистка файла требует проверки сервера.')}catch(err){alert(err.message||'Ошибка удаления')}finally{sending=false;del.disabled=false;refresh()}return;
 }
 const close=e.target.closest('#vipv-close-chat');if(close){if(sending||busy)return;const draft=root.querySelector('#vipv-reply-text'),file=root.querySelector('#vipv-attachment');if(draft?.value.trim()||file?.files.length||uploaded){alert('Сначала отправьте или очистите черновик.');return}if(!confirm('Закрыть текущее обращение? История сохранится.'))return;sending=true;close.disabled=true;try{const res=await fetch(close.dataset.url,{method:'POST',credentials:'same-origin',headers:{'X-CSRFToken':root.dataset.token,'Content-Type':'application/json'},body:'{}'});const data=await res.json();if(!res.ok||String(data.error)!=='false')throw Error(data.result||'Не удалось закрыть обращение.')}catch(err){alert(err.message||'Не удалось подтвердить закрытие.')}finally{sending=false;close.disabled=false;refresh()}return}
 if(e.target.closest('#vipv-back-list')){root.classList.remove('mobile-thread');return}
 const link=e.target.closest('a.vipv-client');if(!link||e.metaKey||e.ctrlKey||e.shiftKey||e.altKey||e.button!==0)return;
 e.preventDefault();if(busy||sending)return;
 const draft=root.querySelector('#vipv-reply-text'),file=root.querySelector('#vipv-attachment');
 if((draft?.value.trim()||file?.files.length||uploaded)&&!window.confirm('Есть неотправленный ответ. Переключиться и очистить черновик?'))return;
 if(draft)draft.value='';if(file)file.value='';uploaded=null;previewFile();fitReply();
 root.classList.add('mobile-thread');
 const h=root.querySelector('#vipv-history');if(h){h.dataset.follow='1';pinBottom(h)}
 refresh(link.href,true);
});
const button=document.getElementById('vipv-refresh');button.addEventListener('click',e=>{e.preventDefault();refresh()});
miniReport(root);
markRead();
applyFilter();
let diagElement=null,diagSeq=0,diagLoaded=0,diagBusy=false;
const diagLabels={api:'API недоступен',metrics:'Метрики недоступны',offline:'Нода Offline',missing:'Неполные метрики',load:'Высокая нагрузка',ram:'Высокое использование RAM'};
const diagStatuses={ACTIVE:'Активна',DISABLED:'Отключена',LIMITED:'Лимит исчерпан',EXPIRED:'Истекла'};
function diagLine(parent,label,value){const p=document.createElement('p'),l=document.createElement('span'),v=document.createElement('b');l.textContent=label+':';v.textContent=value??'—';p.append(l,v);parent.append(p)}
function diagTraffic(n){return typeof n==='number'&&Number.isFinite(n)?(n/1073741824).toLocaleString('ru-RU',{maximumFractionDigits:2})+' ГиБ':'—'}
function diagDate(n){if(!n)return '—';const d=new Date(n);return Number.isFinite(d.getTime())?d.toLocaleString('ru-RU'):'—'}
function diagRender(part,data,el){
 const wasExpanded=!!el.querySelector('details[open]');el.replaceChildren();
 if(!data.linked){el.textContent='Клиент не привязан к Remnawave. Открой карточку клиента.';return}
 if(!data.configured){el.textContent='Интеграция Vpanel не настроена.';return}
 if(part==='subscription'){
  const s=data.subscription;if(!s){el.textContent='Нет данных подписки';return}
  diagLine(el,'Пользователь',s.username);diagLine(el,'Статус',diagStatuses[s.status]||s.status);diagLine(el,'Действует до',diagDate(s.expires_at));
  diagLine(el,'Трафик',diagTraffic(s.traffic_used)+' / '+(s.traffic_limit===0?'Без лимита':diagTraffic(s.traffic_limit)));
  if(typeof s.traffic_limit==='number'&&s.traffic_limit>0&&typeof s.traffic_used==='number')diagLine(el,'Осталось',diagTraffic(Math.max(0,s.traffic_limit-s.traffic_used)));
  diagLine(el,'Лимит устройств',s.device_limit===null||s.device_limit===undefined?'Не задан / нет данных':s.device_limit===0?'0 (значение API)':s.device_limit);diagLine(el,'Последнее подключение',s.last_online?diagDate(s.last_online):'Нет данных');diagLine(el,'Последняя нода',s.last_node||(s.last_node_known?'Нода не найдена в мониторинге':'Нет данных'));
 }else{
  const p=data.panel;if(!p){el.textContent='Панель не найдена в Vpanel.';return}
  const stale=data.collector_stale||p.stale;
  diagLine(el,'Панель',p.name);diagLine(el,'API',stale?'Данные устарели':p.status==='ok'?'Доступен':'Недоступен');
  diagLine(el,'Метрики',stale?'Устарели':p.metrics_status==='ok'?'Доступны':p.metrics_status==='unconfigured'?'Не настроены':'Недоступны');
  const nodes=p.nodes||[],online=nodes.filter(n=>n.status==='ok').length;
  diagLine(el,'Ноды панели',stale?'Данные устарели':online+' / '+nodes.length+' Online');
  diagLine(el,'События',data.incidents_truncated?'Список неполный':stale?'Нет свежих данных':String((data.incidents||[]).length));
  const detail=document.createElement('details'),summary=document.createElement('summary');summary.textContent='Подробнее о нодах';detail.open=wasExpanded;detail.append(summary);
  if(!stale&&p.status==='ok'){for(const n of nodes){const values=[n.status==='ok'?'Online':n.status==='disabled'?'Отключена':n.status==='error'?'Offline':'Нет подтверждения'];if(typeof n.load_ratio==='number')values.push('Load/vCPU '+n.load_ratio.toFixed(2));if(typeof n.ram_percent==='number')values.push('RAM '+n.ram_percent.toFixed(0)+'%');if(typeof n.online==='number')values.push('онлайн '+n.online);diagLine(detail,n.name,values.join(' · '))}}
  for(const e of data.incidents||[])diagLine(detail,e.name,diagLabels[e.kind]||'Событие');
  diagLine(detail,'Обновлено',diagDate(p.checked_at));el.append(detail);
 }
}
async function diagTick(force=false){
 const d=root.querySelector('#vipv-diagnostics');if(d!==diagElement){diagElement=d;diagSeq++;diagLoaded=0;diagBusy=false}
 if(!d||!d.open||document.hidden||diagBusy||(!force&&Date.now()-diagLoaded<30000))return;
 const seq=++diagSeq;diagBusy=true;diagLoaded=Date.now();d.querySelector('#vipv-diag-summary').textContent='Обновление…';
 const results=await Promise.all(['subscription','infrastructure'].map(async part=>{const target=d.querySelector(part==='subscription'?'#vipv-diag-sub':'#vipv-diag-infra');try{const u=new URL(root.dataset.readUrl,location.href);u.searchParams.set('client',d.dataset.account);u.searchParams.set('diagnostics',part);const res=await fetch(u,{credentials:'same-origin',cache:'no-store'});if(!res.ok)throw Error();const data=await res.json();if(seq!==diagSeq||!d.isConnected)return false;diagRender(part,data,target);return !!data.configured&&!!data.linked}catch(e){if(seq===diagSeq&&d.isConnected)target.textContent='Данные недоступны. Переписка работает независимо.';return false}}));
 if(seq===diagSeq&&d.isConnected){diagBusy=false;d.querySelector('#vipv-diag-summary').textContent=results.every(Boolean)?'Данные получены':'Проверь подключение'}
}
root.addEventListener('toggle',e=>{if(e.target.id==='vipv-diagnostics'&&e.target.open)diagTick(true)},true);
root.addEventListener('click',e=>{if(e.target.closest('#vipv-diag-refresh'))diagTick(true)});
const timer=setInterval(()=>{if(!root.isConnected){clearInterval(timer);return}refresh()},5000);
document.addEventListener('visibilitychange',()=>{if(!document.hidden&&root.isConnected)refresh()});
})();
</script>
HTML;
$Result['path']=[['title'=>'Обращения клиентов']];
