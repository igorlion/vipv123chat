<?php
// This view runs inside the authenticated LHC site_admin module.
if (!$currentUser->isLogged() || (int)$currentUser->getUserID() !== 1 || !$currentUser->hasAccessTo('lhuser','createuser') || !$currentUser->hasAccessTo('lhuser','edituser')) {
    http_response_code(403); exit('Access denied');
}
require_once __DIR__.'/../../lib/vipv/accounts.php';
header('Cache-Control: no-store');
require_once __DIR__.'/../../lib/vipv/support.php';
if(isset($_GET['directory'])){
    header('Content-Type: application/json; charset=utf-8');
    try{
        $key=$_GET['panel']??'';$offset=$_GET['offset']??'0';
        if(!is_string($key)||!preg_match('/\A[a-f0-9]{64}\z/D',$key)||!is_string($offset)||!preg_match('/\A[0-9]{1,6}\z/D',$offset))throw new DomainException('Некорректный запрос списка.');
        session_write_close();
        $data=vipvSupportGet('/internal/v1/users/'.$key.'/'.$offset);
        echo json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    }catch(DomainException $ex){http_response_code(502);echo json_encode(['error'=>$ex->getMessage()],JSON_UNESCAPED_UNICODE);}
    catch(Throwable $ex){http_response_code(502);echo '{"error":"Не удалось получить список"}';}
    exit;
}
$rwPanels=[];$rwFound=null;$rwCurrent=null;$rwError='';$rwLink=null;$rwPanelId='';$rwUsername='';
$escape=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('user/portalaccounts');
$error='';$inboxUrl=erLhcoreClassDesign::baseurl('chat/portalinbox');
$cardId=(int)(filter_var($_GET['account']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:0);
$cardMeta=['display_name'=>'','notes'=>'','rw_panel'=>'','rw_user_uuid'=>''];
$detailsReady=static function(PDO $db):void{
    try{$db->query('SELECT account_id,display_name,notes,rw_panel,rw_user_uuid FROM vipv_portal_account_details LIMIT 0');}
    catch(PDOException $ex){
        if((int)($ex->errorInfo[1]??0)!==1146)throw $ex;
        $db->exec("CREATE TABLE IF NOT EXISTS vipv_portal_account_details (
            account_id BIGINT UNSIGNED PRIMARY KEY,
            display_name VARCHAR(120) NOT NULL DEFAULT '',
            notes TEXT NOT NULL,
            rw_panel VARCHAR(64) NOT NULL DEFAULT '',
            rw_user_uuid VARCHAR(36) CHARACTER SET ascii NOT NULL DEFAULT '',
            CONSTRAINT vipv_details_account_fk FOREIGN KEY(account_id) REFERENCES vipv_portal_accounts(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
};
try {
    $db=portalDb();
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (!is_string($_POST['csfr_token'] ?? null) || !$currentUser->validateCSFRToken($_POST['csfr_token'])) {
            http_response_code(403); exit('Invalid CSRF token');
        }
        $action=$_POST['action'] ?? '';
        $password=is_string($_POST['password'] ?? null)?$_POST['password']:'';
        if ($action==='create') {
            $login=is_string($_POST['login'] ?? null)?trim($_POST['login']):'';
            portalAccountCreate($db,$login,$password);
        } else {
            $id=filter_var($_POST['id'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) throw new DomainException('Некорректный аккаунт.');
            if(in_array($action,['rw_search','rw_bind','rw_unbind'],true)){
                if($cardId!==$id)throw new DomainException('Откройте карточку клиента.');
                $q=$db->prepare('SELECT id FROM vipv_portal_accounts WHERE id=?');$q->execute([$id]);if(!$q->fetchColumn())throw new DomainException('Клиент не найден.');
                try{
                    vipvSupportLinkSchema($db);
                    if($action==='rw_unbind'){
                        $db->beginTransaction();try{vipvSupportUnbind($db,$id);$db->commit();}catch(Throwable $e){$db->rollBack();throw $e;}
                        header('Location: '.$url.'?account='.$id.'&saved=1',true,303);exit;
                    }
                    $rwPanelId=is_string($_POST['panel_id']??null)?$_POST['panel_id']:'';
                    $rwUsername=is_string($_POST['rw_username']??null)?trim($_POST['rw_username']):'';
                    $u=vipvSupportLookup($rwPanelId,$rwUsername);
                    if($action==='rw_search'){$rwFound=$u;}
                    else{
                        if(!is_string($_POST['rw_id']??null)||$u['identity']!==$_POST['rw_id'])throw new DomainException('Данные пользователя изменились. Повторите поиск.');
                        $db->beginTransaction();
                        try{
                            $q=$db->prepare('SELECT id FROM vipv_portal_accounts WHERE id=? FOR UPDATE');$q->execute([$id]);if(!$q->fetchColumn())throw new DomainException('Клиент не найден.');
                            $q=$db->prepare('DELETE FROM vipv_support_links WHERE account_id=?');$q->execute([$id]);
                            $q=$db->prepare('INSERT INTO vipv_support_links(account_id,panel_key,identity,username,panel_name) VALUES (?,?,?,?,?)');
                            $q->execute([$id,$rwPanelId,$u['identity'],$u['username'],$u['panel_name']]);
                            $db->commit();
                        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
                        header('Location: '.$url.'?account='.$id.'&saved=1',true,303);exit;
                    }
                }catch(DomainException $ex){$rwError=$ex->getMessage();}catch(Throwable $ex){$rwError='Не удалось выполнить операцию. Возможно, пользователь уже связан с другим аккаунтом.';error_log('vipv rw link: '.get_class($ex));}
            } elseif ($action==='details') {
                if($cardId!==$id)throw new DomainException('Откройте карточку нужного клиента.');
                $fields=[];
                foreach(['display_name'=>120,'notes'=>2000] as $key=>$limit){
                    $value=$_POST[$key]??'';
                    if(!is_string($value)||!mb_check_encoding($value,'UTF-8')||mb_strlen($value,'UTF-8')>$limit)throw new DomainException('Проверьте длину полей карточки.');
                    $fields[$key]=trim($value);
                }
                $detailsReady($db);
                $db->beginTransaction();
                try{
                    $check=$db->prepare('SELECT id FROM vipv_portal_accounts WHERE id=? FOR UPDATE');$check->execute([$id]);
                    if(!$check->fetchColumn())throw new DomainException('Аккаунт не найден.');
                    $q=$db->prepare('INSERT INTO vipv_portal_account_details(account_id,display_name,notes,rw_panel,rw_user_uuid) VALUES (?,?,?,\'\',\'\') ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),notes=VALUES(notes)');
                    $q->execute([$id,$fields['display_name'],$fields['notes']]);
                    $db->commit();
                }catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
                header('Location: '.$url.'?account='.$id.'&saved=1',true,303);exit;
            } elseif ($action==='rename') {
                $login=is_string($_POST['login']??null)?trim($_POST['login']):'';
                if(!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D',$login))throw new DomainException('Логин: от 3 до 64 латинских букв, цифр, точек, дефисов и подчёркиваний.');
                $q=$db->prepare('UPDATE vipv_portal_accounts SET login=?,auth_version=auth_version+1 WHERE id=? AND BINARY login<>BINARY ?');
                $q->execute([$login,$id,$login]);
                if($q->rowCount()===0){$check=$db->prepare('SELECT id FROM vipv_portal_accounts WHERE id=?');$check->execute([$id]);if(!$check->fetchColumn())throw new DomainException('Аккаунт не найден.');header('Location: '.$url.($cardId===$id?'?account='.$id:''),true,303);exit;}
            } elseif ($action==='password') {
                $q=$db->prepare('UPDATE vipv_portal_accounts SET password_hash=?,auth_version=auth_version+1,failed_attempts=0,locked_until=0 WHERE id=?');
                $q->execute([portalAccountPassword($password),$id]);
            } elseif (in_array($action,['block','unblock'],true)) {
                $q=$db->prepare('UPDATE vipv_portal_accounts SET disabled=?,auth_version=auth_version+1,failed_attempts=0,locked_until=0 WHERE id=?');
                $q->execute([$action==='block'?1:0,$id]);
            } else throw new DomainException('Неизвестное действие.');
            if (!in_array($action,['rw_search','rw_bind','rw_unbind'],true)&&$q->rowCount()!==1) throw new DomainException('Аккаунт не найден.');
        }
        if(!in_array($action,['rw_search','rw_bind','rw_unbind'],true)){header('Location: '.$url.($cardId&&isset($id)&&$cardId===$id?'?account='.$id.'&saved=1':'?saved=1'),true,303); exit;}
    }
} catch (DomainException $e) {
    $error=$e->getMessage();
} catch (Throwable $e) {
    $error=$e instanceof PDOException && (int)($e->errorInfo[1]??0)===1062?'Такой логин уже существует.':'Не удалось выполнить операцию.';
    error_log('vipv account admin: '.get_class($e));
}
$search=is_string($_GET['q']??null)?substr(trim($_GET['q']),0,64):'';
$page=max(1,min(100000,(int)($_GET['page']??1)));
$rows=[];$total=0;
if(isset($db)) {
    try {
        if($cardId){
            $q=$db->prepare('SELECT id,login,disabled,locked_until,created_at FROM vipv_portal_accounts WHERE id=?');
            $q->execute([$cardId]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
            if(!$rows){$error='Аккаунт не найден.';}
            else{
                $detailsReady($db);
                $q=$db->prepare('SELECT display_name,notes,rw_panel,rw_user_uuid FROM vipv_portal_account_details WHERE account_id=?');$q->execute([$cardId]);
                $stored=$q->fetch(PDO::FETCH_ASSOC);if($stored)$cardMeta=$stored;
            }
        }else{
        $q=$db->prepare('SELECT COUNT(*) FROM vipv_portal_accounts WHERE LOCATE(?,login)>0');
        $q->execute([$search]);$total=(int)$q->fetchColumn();
        $page=min($page,max(1,(int)ceil($total/25)));
        $q=$db->prepare('SELECT id,login,disabled,locked_until,created_at FROM vipv_portal_accounts WHERE LOCATE(?,login)>0 ORDER BY id DESC LIMIT 25 OFFSET '.(($page-1)*25));
        $q->execute([$search]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch(Throwable $e) {$error='Список аккаунтов недоступен.';}
}
if($cardId&&$rows&&isset($db)){
    try{
        $rwLink=vipvSupportLink($db,$cardId);
        if($rwLink&&isset($_GET['rw_refresh']))$rwCurrent=vipvSupportSubscription($rwLink);
        if(!$rwLink)$rwPanels=vipvSupportGet('/internal/v1/panels')['panels']??[];
        if(!$rwLink&&!$rwPanels&&!$rwError)$rwError='В Vpanel нет доступных настроенных панелей.';
    }catch(Throwable $ex){if(!$rwError)$rwError=$ex instanceof DomainException?$ex->getMessage():'Не удалось получить данные Vpanel.';}
}
$token=$escape($currentUser->getCSFRToken());
$actionUrl=$url.($cardId?'?account='.$cardId:'');
ob_start();
?>
<h1 class="vipv-page-title">Клиенты</h1>
<style>
.client-card{max-width:860px;margin:0 auto}.client-card .card-head{display:flex;align-items:center;gap:14px;margin-bottom:22px}.client-card .card-head .account-avatar{width:52px;height:52px;font-size:21px}.client-card .card-head h2{margin:0}.client-card .card-meta{display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:20px}.client-card .card-fields{display:grid;gap:15px}.client-card .card-fields textarea{resize:vertical;min-height:100px}.client-card .card-fields h3{font-size:15px;margin:12px 0 0}.client-card .card-fields .card-field-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}.client-card .card-fields .btn{justify-self:start}.client-card .back-link{display:inline-block;margin-bottom:18px;color:var(--vipv-accent)}.vip-accounts .account-person[href]:hover{color:var(--vipv-accent)}@media(max-width:650px){.client-card .card-meta,.client-card .card-fields .card-field-grid{grid-template-columns:1fr}}
</style>
<?php if($cardId):?><div class="client-card"><a class="back-link" href="<?=$escape($url)?>">← Все клиенты</a><div id="vipv-password-status" class="small text-muted mb-2" role="status"></div>
<?php if($error!==''):?><div class="alert alert-danger"><?=$escape($error)?></div><?php elseif(isset($_GET['saved'])):?><div class="alert alert-success">Изменения сохранены.</div><?php endif;?>
<?php if($rows):$client=$rows[0];?><div class="card"><div class="card-head"><span class="account-avatar"><?= $escape(strtoupper(substr($client['login'],0,1))) ?></span><div><h2><?=$escape($cardMeta['display_name']!==''?$cardMeta['display_name']:$client['login'])?></h2><span class="text-muted small"><?=$escape($client['login'])?> · ID <?=(int)$client['id']?></span></div></div><div class="card-meta"><div><label>Статус доступа</label><span class="account-status <?=((int)$client['disabled']?'blocked':((int)$client['locked_until']>time()?'locked':''))?>"><?=((int)$client['disabled']?'Заблокирован':((int)$client['locked_until']>time()?'Временная блокировка':'Активен'))?></span></div><div><label>Дата создания</label><?=$escape($client['created_at'])?></div></div>
<form class="card-fields" method="post" action="<?=$escape($actionUrl)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=$cardId?>"><input type="hidden" name="action" value="details">
<div><label for="display-name">Имя клиента</label><input class="form-control" id="display-name" name="display_name" maxlength="120" value="<?=$escape($cardMeta['display_name'])?>" placeholder="Необязательно"></div>
<div><label for="client-notes">Заметки администратора</label><textarea class="form-control" id="client-notes" name="notes" maxlength="2000" placeholder="Внутренние заметки"><?=$escape($cardMeta['notes'])?></textarea></div>
<button class="btn btn-primary">Сохранить карточку</button></form></div>
<div class="card"><h2>Remnawave</h2><p class="small text-muted">Панели и подписки получаем из Vpanel. Username VPN не зависит от логина поддержки.</p>
<?php if($rwError):?><p class="alert"><?=$escape($rwError)?></p><?php endif;?>
<?php if($rwLink):?><p>Привязан: <strong><?=$escape($rwLink['username'])?></strong> · ID <?=$escape($rwLink['identity'])?> · <?=$escape($rwLink['panel_name'])?></p><p><a class="btn" href="<?=$escape($actionUrl.'&rw_refresh=1')?>">Обновить данные подписки</a></p>
<?php if($rwCurrent):?><div class="card-meta"><?php foreach(['status'=>'Статус','expires_at'=>'Действует до','device_limit'=>'Лимит устройств','traffic_limit'=>'Лимит трафика (байт)'] as $key=>$label):?><div><label><?=$escape($label)?></label><?=$escape(is_scalar($rwCurrent[$key]??null)?$rwCurrent[$key]:'—')?></div><?php endforeach;?><div><label>Использовано (байт)</label><?=$escape(is_numeric($rwCurrent['traffic_used']??null)?$rwCurrent['traffic_used']:'—')?></div></div><?php endif;?>
<form method="post" action="<?=$escape($actionUrl)?>" onsubmit="return confirm('Отвязать пользователя? Подписка VPN не изменится.')"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=$cardId?>"><button class="btn" name="action" value="rw_unbind">Отвязать</button></form>
<?php else:?>
<form method="post" class="card-fields" action="<?=$escape($actionUrl)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=$cardId?>"><div><label>Панель</label><select class="form-control" id="vipv-panel-picker" name="panel_id" required><option value="">Выбрать панель</option><?php foreach($rwPanels as $panel):?><option value="<?=$escape($panel['panel_key'])?>" <?=($panel['panel_key']===$rwPanelId?'selected':'')?>><?=$escape($panel['name'])?></option><?php endforeach;?></select></div><div><label>Username Remnawave</label><input class="form-control" id="vipv-picked-user" name="rw_username" required maxlength="128" value="<?=$escape($rwUsername)?>"></div><button class="btn" type="button" id="vipv-open-picker">Выбрать пользователя</button><button class="btn" name="action" value="rw_search">Найти пользователя</button></form>
<style>
#vipv-user-picker{width:min(1360px,96vw);height:min(820px,91dvh);max-height:91dvh;border:1px solid var(--vipv-line);border-radius:12px;background:var(--vipv-surface);color:var(--ink);padding:16px;overflow:hidden}
#vipv-user-picker[open]{display:flex;flex-direction:column;gap:12px}
#vipv-user-picker.full{width:100vw;max-width:100vw;height:100dvh;max-height:100dvh;margin:0;border-radius:0}
#vipv-user-picker::backdrop{background:#101a3066}
.ut-head,.ut-tools,.ut-foot{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.ut-head h2{margin:0;font-size:19px;flex:1}.ut-tools input[type=search]{flex:1;min-width:170px}.ut-foot{justify-content:space-between;font-size:12px;color:var(--vipv-muted)}
.ut-tools .btn,.ut-foot .btn,.ut-head .btn{padding:7px 10px;min-height:32px;font-size:12px}
.ut-scroll{flex:1;min-height:0;overflow:auto;border:1px solid var(--vipv-line);border-radius:8px}
.ut-table{border-collapse:separate;border-spacing:0;table-layout:fixed;font-size:13px;text-align:left;min-width:100%}
.ut-table th,.ut-table td{padding:9px 10px;text-align:left;border-bottom:1px solid var(--vipv-line);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;background:var(--vipv-surface)}
.ut-table th{position:sticky;top:0;z-index:3;background:var(--vipv-bg);vertical-align:top}
.ut-table.dense td{padding:5px 10px;font-size:12px}.ut-table tr[data-row]{cursor:pointer}.ut-table tr[data-row]:hover td,.ut-table tr[data-row]:focus-within td{background:var(--vipv-selected)}
.ut-table .pinned{position:sticky;left:0;z-index:2;box-shadow:1px 0 var(--vipv-line)}.ut-table th.pinned{z-index:4}
.ut-label{display:flex;align-items:center;justify-content:space-between;gap:5px;margin-bottom:6px;min-height:22px}
.ut-sort,.ut-user{border:0;background:transparent;color:inherit;font:inherit;font-weight:600;cursor:pointer;text-align:left;padding:0;max-width:100%;overflow:hidden;text-overflow:ellipsis}
.ut-filter{width:100%;min-width:0;font:inherit;background:var(--vipv-surface);color:var(--ink);border:1px solid var(--vipv-line);border-radius:5px;padding:5px 6px}
.ut-resize{position:absolute;right:0;top:0;bottom:0;width:7px;cursor:col-resize;touch-action:none;border-right:1px solid var(--vipv-line)}
.ut-state{display:inline-block;padding:2px 7px;border-radius:5px;font-weight:650;font-size:11px;background:var(--vipv-bg);color:var(--vipv-muted)}.ut-state.active{background:#16a36a18;color:#159b62}.ut-state.expired{background:#dc555518;color:#e05b60}.ut-state.limited{background:#d9770618;color:#d97706}
.ut-sub{display:block;color:var(--vipv-muted);font-size:10px;overflow:hidden;text-overflow:ellipsis;margin-top:2px}
.ut-meter{height:4px;background:var(--vipv-line);border-radius:3px;margin-top:4px;overflow:hidden}.ut-meter i{display:block;background:#159b62;height:100%}
.ut-settings{position:relative}.ut-settings>summary{cursor:pointer;list-style:none}.ut-settings>div{position:absolute;right:0;top:100%;z-index:9;background:var(--vipv-surface);border:1px solid var(--vipv-line);box-shadow:0 6px 20px #0003;border-radius:8px;padding:10px;width:290px;max-height:55dvh;overflow:auto}
.ut-setting-row{display:flex;align-items:center;gap:6px;padding:4px 0}.ut-setting-row label{flex:1;font-size:12px;margin:0}.ut-setting-row button{padding:2px 6px;border:1px solid var(--vipv-line);background:var(--vipv-bg);color:inherit;border-radius:4px}
.ut-kpis{display:flex;gap:7px;flex-wrap:wrap}.ut-kpis button{flex:1;min-width:100px;border:1px solid var(--vipv-line);border-radius:7px;background:var(--vipv-bg);color:inherit;text-align:left;padding:7px 10px;font-size:12px}.ut-kpis button strong{display:block;font-size:18px}.ut-kpis button.selected{border-color:var(--vipv-accent);background:var(--vipv-selected)}
@media(max-width:600px){#vipv-user-picker{padding:10px}.ut-kpis button{min-width:75px}.ut-tools input[type=search]{flex-basis:100%}.ut-settings>div{right:auto;left:0;width:240px}}
</style>
<dialog id="vipv-user-picker" aria-labelledby="vipv-picker-title">
<div class="ut-head"><h2 id="vipv-picker-title">Пользователи Remnawave</h2><button class="btn" type="button" data-act="refresh">Обновить</button><button class="btn" type="button" data-act="full">На весь экран</button><button class="btn" type="button" data-act="close">Закрыть</button></div>
<div class="ut-kpis" data-role="kpis"></div>
<div class="ut-tools"><input class="form-control" data-role="search" type="search" placeholder="Поиск по всем полям" autocomplete="off" aria-label="Общий поиск"><button class="btn" type="button" data-act="filters">Фильтры</button><button class="btn" type="button" data-act="clear">Сбросить фильтры</button><button class="btn" type="button" data-act="dense">Плотность</button><details class="ut-settings"><summary class="btn">Колонки</summary><div data-role="settings"></div></details></div>
<div class="ut-scroll"><table class="ut-table"><colgroup></colgroup><thead></thead><tbody></tbody></table></div>
<div class="ut-foot"><span data-role="status" role="status"></span><div class="ut-tools"><button class="btn" type="button" data-act="prev">‹</button><span data-role="page"></span><button class="btn" type="button" data-act="next">›</button><select data-role="size" aria-label="Строк на странице"><option>25</option><option>50</option><option>100</option></select></div></div>
</dialog>
<script>(function(){
'use strict';
const modal=document.getElementById('vipv-user-picker'),panel=document.getElementById('vipv-panel-picker'),input=document.getElementById('vipv-picked-user');if(!modal||!panel||!input)return;
const role=k=>modal.querySelector('[data-role="'+k+'"]'),act=k=>modal.querySelector('[data-act="'+k+'"]'),table=modal.querySelector('table'),head=table.tHead,body=table.tBodies[0],cols=table.querySelector('colgroup'),search=role('search'),settings=role('settings');
const defs=[['username','Username',230],['id','ID',80],['status','Статус',120],['last_node','Последняя нода',170],['last_online','Последнее подключение',165],['expires_at','Истекает',130],['traffic_used','Трафик',190],['traffic_limit','Лимит трафика',130],['device_limit','Устройства',105],['tag','Тег',140]];
const byKey=Object.fromEntries(defs.map(x=>[x[0],x])), labels={ACTIVE:'ACTIVE',EXPIRED:'EXPIRED',DISABLED:'DISABLED',LIMITED:'LIMITED'},key='vipv-users-table-v2';
const defaults=()=>({order:defs.map(x=>x[0]),hidden:['last_online','traffic_limit','device_limit','tag'],width:{},pin:true,dense:true,filters:true,size:25,sort:'id',desc:true});
let pref=defaults();try{const p=JSON.parse(localStorage.getItem(key)||'null');if(p){pref={...pref,...p};pref.order=[...new Set([...(Array.isArray(p.order)?p.order:[]).filter(k=>Object.hasOwn(byKey,k)),...defs.map(x=>x[0])])];pref.hidden=(Array.isArray(p.hidden)?p.hidden:[]).filter(k=>Object.hasOwn(byKey,k)&&k!=='username');pref.width=Object.fromEntries(Object.entries(p.width||{}).filter(([k,v])=>Object.hasOwn(byKey,k)&&Number.isFinite(v)&&v>=70&&v<=600));if(!Object.hasOwn(byKey,pref.sort))pref.sort='id';if(![25,50,100].includes(pref.size))pref.size=25}}catch(e){pref=defaults()}
function save(){try{localStorage.setItem(key,JSON.stringify(pref))}catch(e){}}
let rows=[],filters={},page=0,total=null,offset=0,busy=false,error='',generation=0,controller=null,selectedPanel='',dragKey=null;
const el=(tag,text,cls)=>{const n=document.createElement(tag);if(text!==undefined)n.textContent=text;if(cls)n.className=cls;return n};
const visible=()=>{const v=pref.order.filter(k=>!pref.hidden.includes(k));return pref.pin?['username',...v.filter(k=>k!=='username')]:v};
function bytes(n){if(n==null||!Number.isFinite(n))return '—';let i=0,v=n;const u=['B','KiB','MiB','GiB','TiB','PiB'];while(v>=1024&&i<u.length-1){v/=1024;i++}return v.toLocaleString('ru-RU',{maximumFractionDigits:2})+' '+u[i]}
function fmt(k,u){const v=u[k];if(v==null||v==='')return '—';if(k==='traffic_used'||k==='traffic_limit')return k==='traffic_limit'&&v===0?'∞':bytes(v);if(k==='expires_at'||k==='last_online'){if(typeof v!=='string')return '—';return k==='expires_at'?v.slice(0,10):v.replace('T',' ').slice(0,16)}return String(v)}
function choose(u){if(!modal.open||selectedPanel!==panel.value)return;input.value=u.username;modal.close();input.form.requestSubmit(input.form.querySelector('button[value=rw_search]'))}
function move(k,to){const i=pref.order.indexOf(k),j=pref.order.indexOf(to);if(i<0||j<0||i===j)return;pref.order.splice(i,1);pref.order.splice(j,0,k);save();build();render()}
function build(){
 const keys=visible();cols.replaceChildren();head.replaceChildren();table.classList.toggle('dense',pref.dense);let width=0;const tr=el('tr');
 for(const k of keys){const d=byKey[k],w=pref.width[k]||d[2];width+=w;const col=el('col');col.style.width=w+'px';cols.append(col);
  const th=el('th');th.dataset.key=k;th.classList.toggle('pinned',pref.pin&&k==='username');th.scope='col';
  const label=el('div',undefined,'ut-label'),sort=el('button',d[1]+(pref.sort===k?(pref.desc?' ↓':' ↑'):' ↕'),'ut-sort');sort.type='button';sort.draggable=true;sort.title='Сортировать или перетащить колонку';sort.onclick=()=>{pref.desc=pref.sort===k?!pref.desc:false;pref.sort=k;page=0;save();build();render()};sort.ondragstart=e=>{dragKey=k;e.dataTransfer.setData('text/plain',k)};th.ondragover=e=>e.preventDefault();th.ondrop=e=>{e.preventDefault();if(dragKey)move(dragKey,k);dragKey=null};sort.ondragend=()=>dragKey=null;label.append(sort);th.append(label);
  if(pref.filters){const field=k==='status'?el('select'):el('input');field.className='ut-filter';field.setAttribute('aria-label','Фильтр '+d[1]);if(k==='status'){for(const v of ['',...Object.keys(labels)]){const o=el('option',v||'Все');o.value=v;field.append(o)}}else{field.type='search';field.placeholder='Фильтр…';field.autocomplete='off'}field.value=filters[k]||'';field.oninput=()=>{filters[k]=field.value;page=0;render()};th.append(field)}
  const handle=el('span',undefined,'ut-resize');handle.title='Изменить ширину';handle.onpointerdown=e=>{e.preventDefault();const x=e.clientX,start=col.getBoundingClientRect().width;handle.setPointerCapture(e.pointerId);handle.onpointermove=ev=>{const n=Math.max(70,Math.min(600,Math.round(start+ev.clientX-x)));pref.width[k]=n;col.style.width=n+'px';table.style.width=keys.reduce((sum,c)=>sum+(pref.width[c]||byKey[c][2]),0)+'px'};const stop=()=>{handle.onpointermove=null;save()};handle.onpointerup=stop;handle.onpointercancel=stop};th.append(handle);tr.append(th)
 }
 table.style.width=width+'px';head.append(tr);role('size').value=String(pref.size);act('filters').setAttribute('aria-pressed',String(pref.filters));act('dense').setAttribute('aria-pressed',String(pref.dense));buildSettings();
}
function buildSettings(){
 settings.replaceChildren();const pin=el('label');const cb=el('input');cb.type='checkbox';cb.checked=pref.pin;cb.onchange=()=>{pref.pin=cb.checked;save();build();render()};pin.append(cb,document.createTextNode(' Закрепить username'));settings.append(pin);
 for(const k of pref.order){const r=el('div',undefined,'ut-setting-row'),l=el('label'),c=el('input');c.type='checkbox';c.checked=!pref.hidden.includes(k);c.disabled=k==='username';c.onchange=()=>{pref.hidden=c.checked?pref.hidden.filter(x=>x!==k):[...pref.hidden,k];delete filters[k];page=0;save();build();render()};l.append(c,document.createTextNode(' '+byKey[k][1]));r.append(l);for(const n of [-1,1]){const btn=el('button',n<0?'↑':'↓');btn.type='button';btn.title='Переместить колонку';const target=pref.order[pref.order.indexOf(k)+n];btn.disabled=!target;btn.onclick=()=>{if(target)move(k,target)};r.append(btn)}settings.append(r)}
 const reset=el('button','Сбросить вид таблицы','btn');reset.type='button';reset.onclick=()=>{pref=defaults();filters={};page=0;save();build();render()};settings.append(reset);
}
function match(u,k,q){if(!q)return true;return k==='status'?u.status===q:(fmt(k,u)+' '+String(u[k]??'')).toLowerCase().includes(q.toLowerCase())}
function render(){
 const q=search.value.trim().toLowerCase(),keys=visible(),found=rows.filter(u=>(!q||defs.some(d=>match(u,d[0],q)||String(u[d[0]]??'').toLowerCase().includes(q)))&&Object.entries(filters).every(([k,v])=>match(u,k,v.trim())));
 found.sort((a,b)=>{const x=a[pref.sort],y=b[pref.sort];if(x==null)return y==null?0:1;if(y==null)return -1;const n=typeof x==='number'&&typeof y==='number'?x-y:String(x).localeCompare(String(y),undefined,{numeric:true,sensitivity:'base'});return pref.desc?-n:n});
 const pages=Math.max(1,Math.ceil(found.length/pref.size));page=Math.min(page,pages-1);const frag=document.createDocumentFragment();
 for(const u of found.slice(page*pref.size,(page+1)*pref.size)){const tr=el('tr');tr.dataset.row='1';tr.onclick=()=>choose(u);
  for(const k of keys){const td=el('td');td.title=fmt(k,u);td.classList.toggle('pinned',pref.pin&&k==='username');
   if(k==='username'){const btn=el('button',u.username,'ut-user');btn.type='button';btn.onclick=e=>{e.stopPropagation();choose(u)};td.append(btn);if(u.last_online)td.append(el('span',fmt('last_online',u),'ut-sub'))}
   else if(k==='status'){const st=Object.hasOwn(labels,u.status)?u.status:'';td.append(el('span',st||fmt(k,u),'ut-state '+st.toLowerCase()))}
   else if(k==='traffic_used'){td.append(el('span',fmt(k,u)+' / '+fmt('traffic_limit',u)));if(typeof u.traffic_used==='number'&&u.traffic_limit>0){const meter=el('div',undefined,'ut-meter'),bar=el('i');bar.style.width=Math.max(0,Math.min(100,u.traffic_used*100/u.traffic_limit))+'%';meter.append(bar);td.append(meter)}}
   else td.textContent=fmt(k,u);tr.append(td)
  }frag.append(tr)
 }
 if(!found.length){const tr=el('tr'),td=el('td',busy?'Загрузка базы…':error?'Список неполный':'Ничего не найдено');td.colSpan=keys.length;tr.append(td);frag.append(tr)}body.replaceChildren(frag);
 role('status').textContent=error?error+' — обнови список':busy?'Загрузка: '+rows.length+' / '+(total??'…'):'Найдено: '+found.length+' из '+rows.length;
 role('page').textContent=(page+1)+' / '+pages;act('prev').disabled=page===0;act('next').disabled=page>=pages-1;
 const kpis=role('kpis');kpis.replaceChildren();for(const [v,label] of [['','Всего'],['ACTIVE','Active'],['EXPIRED','Expired'],['LIMITED','Limited'],['DISABLED','Disabled']]){const btn=el('button',label,(filters.status||'')===v?'selected':'');btn.type='button';btn.append(el('strong',String(v?rows.filter(u=>u.status===v).length:rows.length)));btn.onclick=()=>{filters.status=v;page=0;build();render()};kpis.append(btn)}
}
async function load(){
 const seq=++generation;controller?.abort();controller=new AbortController();rows=[];offset=0;total=null;busy=true;error='';page=0;render();const seen=new Set();
 try{while(offset!==null&&seq===generation&&modal.open){
  const url=new URL(input.form.getAttribute('action'),location.href);url.searchParams.set('directory','1');url.searchParams.set('panel',selectedPanel);url.searchParams.set('offset',String(offset));
  const res=await fetch(url,{credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{Accept:'application/json'}});const data=await res.json();if(seq!==generation)return;if(!res.ok||!Array.isArray(data.users)||!Number.isInteger(data.total))throw Error(data.error||'Ошибка загрузки пользователей');
  for(const u of data.users)if(typeof u.username==='string'&&!seen.has(u.username)){rows.push(u);seen.add(u.username)}total=data.total;const next=data.next_offset;if(next!==null&&(!Number.isInteger(next)||next<=offset||next>999999))throw Error('Ошибка пагинации');offset=next;render();
 }if(total!==null&&rows.length!==total)error='Получен неполный список ('+rows.length+' из '+total+')';
 }catch(e){if(seq===generation&&e.name!=='AbortError')error=e.message||'Ошибка загрузки'}finally{if(seq===generation){busy=false;render()}}
}
document.getElementById('vipv-open-picker').onclick=()=>{if(!panel.value){panel.reportValidity();return}selectedPanel=panel.value;filters={};search.value='';modal.showModal();build();load();search.focus()};
modal.addEventListener('close',()=>{generation++;controller?.abort();rows=[];body.replaceChildren();modal.classList.remove('full')});
act('close').onclick=()=>modal.close();act('refresh').onclick=load;act('full').onclick=()=>modal.classList.toggle('full');act('filters').onclick=()=>{pref.filters=!pref.filters;save();build();render()};act('dense').onclick=()=>{pref.dense=!pref.dense;save();build();render()};act('clear').onclick=()=>{filters={};search.value='';page=0;build();render()};act('prev').onclick=()=>{page--;render()};act('next').onclick=()=>{page++;render()};role('size').onchange=()=>{pref.size=Number(role('size').value);page=0;save();render()};search.oninput=()=>{page=0;render()};
})();</script>
<?php if($rwFound):?><hr><p>Найден: <strong><?=$escape($rwFound['username']??'')?></strong> · ID <?=$escape($rwFound['identity'])?> · <?=$escape($rwFound['status']??'')?></p><form method="post" action="<?=$escape($actionUrl)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=$cardId?>"><input type="hidden" name="panel_id" value="<?=$escape($rwPanelId)?>"><input type="hidden" name="rw_id" value="<?=$escape($rwFound['identity'])?>"><input type="hidden" name="rw_username" value="<?=$escape($rwFound['username']??'')?>"><button class="btn btn-primary" name="action" value="rw_bind">Привязать пользователя</button></form><?php endif;?>
<?php endif;?></div><?php endif;?>
<?php else:?><p class="account-intro">Доступ к поддержке не зависит от срока подписки VPN. Блокировка не удаляет переписку.</p><p class="small text-muted">Пароль: 8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов. Скопируй новый пароль до сохранения: после сохранения посмотреть его невозможно.</p><div id="vipv-password-status" role="status" class="small text-muted mb-2"></div>
<?php if($error!==''): ?><div class="alert alert-danger"><?=$escape($error)?></div><?php elseif(isset($_GET['saved'])): ?><div class="alert alert-success">Изменения сохранены.</div><?php endif; ?>
<div class="card mb-3"><div class="card-body"><h2 class="h5">Создать аккаунт</h2>
<form method="post" action="<?=$escape($url)?>" autocomplete="off">
<input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="create">
<div class="row g-2 align-items-end"><div class="col-md-4"><label class="form-label">Логин</label><input class="form-control" name="login" required minlength="3" maxlength="64" pattern="[a-zA-Z0-9_.\\-]{3,64}" autocomplete="off"></div>
<div class="col-md-4"><label class="form-label">Пароль</label><div class="input-group"><input class="form-control" type="text" name="password" required minlength="8" maxlength="72" pattern="(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}" title="8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов." autocomplete="off" spellcheck="false" autocapitalize="off"><button type="button" class="btn btn-outline-secondary" data-vipv-password="generate">Генерировать</button><button type="button" class="btn btn-outline-secondary" data-vipv-password="copy">Копировать</button></div></div>
<div class="col-md-4"><button class="btn btn-primary">Создать</button></div></div></form></div></div>
<div class="account-search"><form method="get" action="<?=$escape($url)?>" class="d-flex gap-2" id="vipv-account-search"><input class="form-control" type="search" name="q" id="vipv-account-query" autocomplete="off" aria-label="Поиск по логину" value="<?=$escape($search)?>" placeholder="Поиск по логину"><noscript><button class="btn btn-secondary">Найти</button></noscript></form>
<span id="vipv-account-count" role="status" aria-live="polite">Аккаунтов: <?=$total?></span></div>
<div id="vipv-account-results"><div class="table-responsive"><table class="table align-middle"><thead><tr><th>ID</th><th>Логин</th><th>Статус</th><th>Создан</th><th>Управление</th></tr></thead><tbody><?php endif;?>
<?php foreach($rows as $row): ?><?php if($cardId):?><div class="card"><h2>Управление аккаунтом</h2><?php else:?><tr><td><?=(int)$row['id']?></td><td><a class="account-person" href="<?=$escape($url.'?account='.(int)$row['id'])?>"><span class="account-avatar" aria-hidden="true"><?=$escape(strtoupper(substr($row['login'],0,1)))?></span><?=$escape($row['login'])?></a></td><td><span class="account-status <?=((int)$row['disabled']?'blocked':((int)$row['locked_until']>time()?'locked':''))?>"><?=((int)$row['disabled']?'Заблокирован':((int)$row['locked_until']>time()?'Временная блокировка':'Активен'))?></span></td><td><?=$escape($row['created_at'])?></td><td><?php endif;?>
<div class="account-actions"><?php if(!$cardId):?><a class="btn" href="<?=$escape($url.'?account='.(int)$row['id'])?>">Карточка</a><?php endif;?><?php if($currentUser->hasAccessTo('lhchat','use')):?><a class="btn" href="<?=$escape($inboxUrl.'?client='.(int)$row['id'].'&q='.rawurlencode($row['login']))?>">Переписка</a><?php endif;?><details><summary class="btn">Изменить логин</summary><form method="post" action="<?=$escape($actionUrl)?>" class="account-reset" data-rename="1"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><input type="hidden" name="action" value="rename"><input class="form-control" name="login" value="<?=$escape($row['login'])?>" aria-label="Новый логин" required minlength="3" maxlength="64" pattern="[a-zA-Z0-9_.\-]{3,64}" autocomplete="off" spellcheck="false" autocapitalize="off"><button class="btn btn-primary">Сохранить</button><small class="text-muted">При изменении логина клиенту нужно войти заново. История останется.</small></form></details><details><summary class="btn">Сменить пароль</summary><form method="post" action="<?=$escape($actionUrl)?>" class="account-reset" autocomplete="off"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><input type="hidden" name="action" value="password"><input class="form-control form-control-sm" type="text" name="password" placeholder="Новый пароль" required minlength="8" maxlength="72" pattern="(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}" title="8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов." autocomplete="off" spellcheck="false" autocapitalize="off"><button type="button" class="btn btn-sm btn-outline-secondary" data-vipv-password="generate">Генерировать</button><button type="button" class="btn btn-sm btn-outline-secondary" data-vipv-password="copy">Копировать</button><button class="btn btn-sm btn-outline-primary text-nowrap">Сохранить</button></form></details>
<form method="post" action="<?=$escape($actionUrl)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><button type="submit" class="btn btn-sm <?=((int)$row['disabled']||(int)$row['locked_until']>time())?'btn-outline-success':'btn-outline-danger'?>" name="action" value="<?=((int)$row['disabled']||(int)$row['locked_until']>time())?'unblock':'block'?>"><?=((int)$row['disabled']||(int)$row['locked_until']>time())?'Разблокировать':'Заблокировать'?></button></form>
</div><?php if($cardId):?></div><?php else:?></td></tr><?php endif;?><?php endforeach; ?><?php if($cardId):?></div><?php else:?></tbody></table></div>
<nav class="d-flex gap-3"><?php if($page>1): ?><a href="<?=$escape($url.'?q='.rawurlencode($search).'&page='.($page-1))?>">Назад</a><?php endif; ?>Страница <?=$page?> из <?=max(1,(int)ceil($total/25))?><?php if($page*25<$total): ?><a href="<?=$escape($url.'?q='.rawurlencode($search).'&page='.($page+1))?>">Далее</a><?php endif; ?></nav><?php if(!$rows):?><p class="text-muted">Клиенты не найдены.</p><?php endif;?></div><?php endif;?>
<script>
(function(){
const status=document.getElementById('vipv-password-status');
if(!status)return;
const search=document.getElementById('vipv-account-search'),query=document.getElementById('vipv-account-query'),results=document.getElementById('vipv-account-results'),count=document.getElementById('vipv-account-count');
if(search&&query&&results&&count){
 let timer,controller,version=0;
 async function load(url){const id=++version;controller?.abort();controller=new AbortController();results.setAttribute('aria-busy','true');try{const res=await fetch(url,{credentials:'same-origin',cache:'no-store',signal:controller.signal});if(!res.ok)throw Error('request');const doc=new DOMParser().parseFromString(await res.text(),'text/html'),next=doc.getElementById('vipv-account-results'),nextCount=doc.getElementById('vipv-account-count');if(!next||!nextCount)throw Error('response');if(id!==version)return;results.replaceChildren(...next.childNodes);count.textContent=nextCount.textContent;history.replaceState(null,'',url);status.textContent='';}catch(e){if(e.name!=='AbortError'&&id===version)status.textContent='Не удалось обновить список. Повтори поиск.'}finally{if(id===version)results.removeAttribute('aria-busy')}}
 function schedule(delay=300){clearTimeout(timer);++version;controller?.abort();const url=new URL(search.action,location.href);url.searchParams.set('q',query.value.trim());timer=setTimeout(()=>load(url.href),delay)}
 query.addEventListener('input',()=>schedule());query.addEventListener('search',()=>schedule(0));search.addEventListener('submit',e=>{e.preventDefault();schedule(0)});
 results.addEventListener('click',e=>{const a=e.target.closest('nav a');if(!a||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey||e.button!==0)return;e.preventDefault();clearTimeout(timer);const u=new URL(a.href);if(u.searchParams.get('q')!==query.value.trim()){schedule(0);return}load(u.href)});
}

document.addEventListener('submit',e=>{if(e.target.matches('form[data-rename]')&&!confirm('Изменить логин клиента? Его активные сеансы будут завершены.'))e.preventDefault()});
const alphabet='ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
function pick(chars){
 const limit=256-256%chars.length, buf=new Uint8Array(1);
 do{crypto.getRandomValues(buf)}while(buf[0]>=limit);
 return chars[buf[0]%chars.length];
}
function generate(){
 let password;
 do{password=Array.from({length:12},()=>pick(alphabet)).join('')}while(!/[A-Z]/.test(password)||!/[0-9]/.test(password));
 return password;
}
document.addEventListener('click',async e=>{
 const btn=e.target.closest('[data-vipv-password]');if(!btn||!status.isConnected)return;
 const input=btn.closest('form')?.querySelector('input[name="password"]');if(!input)return;
 if(btn.dataset.vipvPassword==='generate'){
  try{input.value=generate();status.textContent='Новый пароль готов. Скопируй его и сохрани изменения.'}catch(e){status.textContent='Генератор недоступен.'}
 }else{
  if(!input.value||!input.checkValidity()){input.reportValidity();return}
  try{await navigator.clipboard.writeText(input.value);status.textContent='Пароль скопирован. Не забудь сохранить изменения.'}
  catch(e){input.focus();input.select();status.textContent='Выделен пароль. Скопируй вручную.'}
 }
});
})();
</script>
<?php
$Result['body_class']='vipv-accounts-page';
$Result['content']=ob_get_clean();
$Result['path']=[['url'=>erLhcoreClassDesign::baseurl('user/userlist'),'title'=>'Пользователи'],['title'=>'Клиентские аккаунты']];
