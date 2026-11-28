<?php
if (!$currentUser->isLogged() || (int)$currentUser->getUserID() !== 1 || !$currentUser->hasAccessTo('lhchat','use')) {
    http_response_code(403); exit('Access denied');
}
require_once __DIR__.'/../../lib/vipv/accounts.php';
header('Cache-Control: no-store');
$e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('chat/portalinbox');
$search=is_string($_GET['q']??null)?substr(trim($_GET['q']),0,64):'';
$selected=max(0,(int)($_GET['client']??0));
$page=max(1,min(10000,(int)($_GET['page']??1)));
$rows=[];$messages=[];$selectedRow=null;$target=null;$error='';$hasMore=false;
$canSeeText=false;
try {
    $canSeeText=(int)erLhcoreClassModelChatConfig::fetch('guardrails_enabled')->current_value!==1 || $currentUser->hasAccessTo('lhchat','see_sensitive_information');
    $db=portalDb();
    $sql='SELECT a.id,a.login,a.disabled,MAX(c.last_msg_id) latest FROM vipv_portal_accounts a JOIN vipv_portal_chats p ON p.account_id=a.id JOIN lh_chat c ON c.id=p.chat_id WHERE LOCATE(?,a.login)>0 GROUP BY a.id,a.login,a.disabled ORDER BY latest DESC,a.id DESC LIMIT 51 OFFSET '.(($page-1)*50);
    $q=$db->prepare($sql);$q->execute([$search]);$accounts=$q->fetchAll(PDO::FETCH_ASSOC);
    $hasMore=count($accounts)>50;$accounts=array_slice($accounts,0,50);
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
        $account['ids']=$ids;$account['target']=(int)($active??$latest)->id;$account['unread']=$unread;
        $account['last']=$last;
        $rows[]=$account;
    }
    if(!$selected && $rows)$selected=(int)$rows[0]['id'];
    foreach($rows as $row)if((int)$row['id']===$selected){$selectedRow=$row;break;}
    if($selectedRow && $canSeeText){
        $ids=$selectedRow['ids'];$q=$db->prepare('SELECT id,msg,time,user_id,chat_id FROM lh_msg WHERE chat_id IN ('.implode(',',array_fill(0,count($ids),'?')).') AND user_id>=0 ORDER BY id DESC LIMIT 100');
        $q->execute($ids);$messages=array_reverse($q->fetchAll(PDO::FETCH_ASSOC));
    }
} catch(Throwable $ex) {$error='Не удалось загрузить обращения.';error_log('vipv inbox: '.get_class($ex));}
$preview=static function($s){return trim(preg_replace('/\[file=[^\]]+\]/',' [Изображение или файл] ',(string)$s));};
ob_start();
?>
<style>
.vipv-inbox{display:grid;grid-template-columns:minmax(200px,320px) minmax(0,1fr);min-height:65vh;border:1px solid var(--bs-border-color);border-radius:12px;overflow:hidden}
.vipv-clients{border-right:1px solid var(--bs-border-color);max-height:74vh;overflow:auto}
.vipv-client{display:block;padding:13px;border-bottom:1px solid var(--bs-border-color);color:inherit;text-decoration:none}
.vipv-client.active{background:var(--bs-primary-bg-subtle);border-left:3px solid var(--bs-primary)}
.vipv-client small{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.vipv-thread{min-width:0;display:flex;flex-direction:column;max-height:74vh}
.vipv-history{flex:1;min-height:0;overflow:auto;padding:16px;display:flex;flex-direction:column;gap:8px}
.vipv-msg{align-self:flex-start;max-width:85%;white-space:pre-wrap;overflow-wrap:anywhere;padding:10px 14px;background:var(--bs-tertiary-bg);border:1px solid var(--bs-border-color);border-radius:14px}
.vipv-msg.op{align-self:flex-end;background:var(--bs-primary-bg-subtle)}
.vipv-msg small{display:block;text-align:right;opacity:.7}
@media(max-width:700px){.vipv-inbox{grid-template-columns:1fr}.vipv-clients{max-height:32vh;border-right:0;border-bottom:1px solid var(--bs-border-color)}.vipv-thread{min-height:40vh}}
</style>
<div class="d-flex justify-content-between align-items-center mb-3"><h1 class="h3 mb-0">Обращения клиентов</h1><a class="btn btn-outline-secondary btn-sm" href="<?=$e($url.'?client='.$selected.'&q='.rawurlencode($search).'&page='.$page)?>">Обновить</a></div>
<?php if($error):?><div class="alert alert-danger"><?=$e($error)?></div><?php endif;?>
<div class="vipv-inbox">
<aside class="vipv-clients"><form method="get" action="<?=$e($url)?>" class="p-2 d-flex gap-1"><input class="form-control form-control-sm" name="q" value="<?=$e($search)?>" placeholder="Найти клиента"><button class="btn btn-sm btn-outline-secondary">Найти</button></form>
<?php foreach($rows as $row):?><a class="vipv-client <?=((int)$row['id']===$selected?'active':'')?>" href="<?=$e($url.'?client='.$row['id'].'&q='.rawurlencode($search).'&page='.$page)?>"><div class="d-flex justify-content-between"><strong><?=$e($row['login'])?></strong><?php if($row['unread']):?><span class="badge bg-primary">Новые</span><?php endif;?></div><small class="text-muted"><?=$e($canSeeText&&$row['last']?$preview($row['last']['msg']):'Переписка')?></small><?php if($row['last']):?><small class="text-muted"><?=$e(date('d.m H:i',(int)$row['last']['time']))?></small><?php endif;?></a><?php endforeach;?>
<?php if(!$rows):?><p class="text-muted p-3">Обращений нет.</p><?php endif;?>
<div class="p-2 d-flex gap-2"><?php if($page>1):?><a href="<?=$e($url.'?q='.rawurlencode($search).'&page='.($page-1))?>">Назад</a><?php endif;?><?php if($hasMore):?><a href="<?=$e($url.'?q='.rawurlencode($search).'&page='.($page+1))?>">Далее</a><?php endif;?></div>
</aside>
<section class="vipv-thread">
<?php if($selectedRow):?><header class="p-3 border-bottom d-flex justify-content-between align-items-center gap-2"><div><strong><?=$e($selectedRow['login'])?></strong><div class="small text-muted"><?=((int)$selectedRow['disabled']?'Доступ заблокирован':'Клиент поддержки')?></div></div><a class="btn btn-primary chat-link" href="#/chat-id-<?=(int)$selectedRow['target']?>">Открыть чат и ответить</a></header>
<div class="vipv-history" id="vipv-history"><?php if(!$canSeeText):?><p>Для просмотра используйте штатное окно чата.</p><?php endif;?>
<?php foreach($messages as $msg):?><div class="vipv-msg <?=((int)$msg['user_id']>0?'op':'')?>"><?=$e($preview($msg['msg']))?><small><?=$e(date('d.m H:i',(int)$msg['time']))?></small></div><?php endforeach;?></div>
<footer class="p-2 border-top text-muted small">Последние 100 сообщений по аккаунту. Ответы и вложения — в штатном окне чата.</footer>
<script>(function(){var el=document.getElementById('vipv-history');if(el)el.scrollTop=el.scrollHeight;})();</script>
<?php else:?><div class="p-4 text-muted">Выберите клиента.</div><?php endif;?>
</section></div>
<?php
$Result['content']=ob_get_clean();
$Result['path']=[['title'=>'Обращения клиентов']];
