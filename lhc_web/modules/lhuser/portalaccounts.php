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
#vipv-user-picker{width:min(780px,94vw);height:min(660px,85dvh);max-height:85dvh;border:1px solid var(--vipv-line);border-radius:14px;background:var(--vipv-surface);color:var(--ink);padding:20px;overflow:hidden}
#vipv-user-picker[open]{display:flex;flex-direction:column;gap:12px}
#vipv-user-picker::backdrop{background:#101a304d}
.vipv-picker-head{display:flex;align-items:center;justify-content:space-between;gap:12px}.vipv-picker-head h2{margin:0;font-size:19px}
#vipv-picker-search{width:100%;min-height:44px}
#vipv-picker-status{margin:0;min-height:20px;font-size:12px}
.vipv-picker-scroll{flex:1;min-height:0;overflow:auto;border:1px solid var(--vipv-line);border-radius:9px}
.vipv-picker-table{width:100%;border-collapse:collapse;table-layout:fixed;font-size:13px;text-align:left}
.vipv-picker-table th{position:sticky;top:0;background:var(--vipv-bg);color:var(--vipv-muted);font-weight:600;z-index:1}
.vipv-picker-table th,.vipv-picker-table td{padding:10px 12px;border-bottom:1px solid var(--vipv-line);text-align:left}
.vipv-picker-table th:first-child{width:51%}.vipv-picker-table th:nth-child(2){width:28%}
.vipv-picker-table tr[data-user]{cursor:pointer}.vipv-picker-table tr[data-user]:hover,.vipv-picker-table tr[data-user]:focus-within{background:var(--vipv-selected)}
.vipv-picker-name{display:block;width:100%;text-align:left;border:0;background:transparent;padding:0;color:var(--ink);font:inherit;font-weight:600;overflow-wrap:anywhere;cursor:pointer}
.vipv-picker-state{display:inline-flex;align-items:center;gap:6px;white-space:nowrap}.vipv-picker-state:before{content:"";width:7px;height:7px;border-radius:50%;background:#94a3b8;flex:none}
.vipv-picker-state.active:before{background:#159b62}.vipv-picker-state.expired:before,.vipv-picker-state.disabled:before{background:#dc5555}.vipv-picker-state.limited:before{background:#d97706}
.vipv-picker-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:12px;color:var(--vipv-muted)}
@media(max-width:500px){#vipv-user-picker{padding:12px}.vipv-picker-table th,.vipv-picker-table td{padding:9px 6px;font-size:12px}.vipv-picker-table th:first-child{width:45%}.vipv-picker-table th:nth-child(2){width:30%}}
</style>
<dialog id="vipv-user-picker" aria-labelledby="vipv-picker-title">
<div class="vipv-picker-head"><h2 id="vipv-picker-title">Выбор пользователя</h2><button class="btn" type="button" id="vipv-picker-close">Закрыть</button></div>
<input class="form-control" id="vipv-picker-search" type="search" placeholder="Поиск по username" autocomplete="off" aria-label="Поиск по username">
<p id="vipv-picker-status" role="status" class="text-muted"></p>
<div class="vipv-picker-scroll"><table class="vipv-picker-table"><thead><tr><th>Username</th><th>Статус</th><th>Действует до</th></tr></thead><tbody id="vipv-picker-list"></tbody></table></div>
<div class="vipv-picker-foot"><span>Нажми на пользователя для выбора</span><button class="btn" type="button" id="vipv-picker-more" hidden>Повторить загрузку</button></div>
</dialog>
<script>
(function(){
const modal=document.getElementById('vipv-user-picker'),panel=document.getElementById('vipv-panel-picker'),input=document.getElementById('vipv-picked-user'),search=document.getElementById('vipv-picker-search'),list=document.getElementById('vipv-picker-list'),status=document.getElementById('vipv-picker-status'),retry=document.getElementById('vipv-picker-more');
if(!modal||!panel||!input)return;
let rows=[],offset=0,total=null,busy=false,generation=0,controller=null,error='',selectedPanel='';
const labels={ACTIVE:'Активна',EXPIRED:'Истекла',DISABLED:'Отключена',LIMITED:'Лимит'};
function choose(u){if(!modal.open||selectedPanel!==panel.value)return;input.value=u.username;modal.close();const submit=input.form.querySelector('button[value=rw_search]');input.form.requestSubmit(submit)}
function render(){
 const q=search.value.trim().toLowerCase(),matches=rows.filter(u=>u.username.toLowerCase().includes(q)).sort((a,b)=>a.username.localeCompare(b.username,undefined,{numeric:true,sensitivity:'base'}));
 const fragment=document.createDocumentFragment();
 for(const u of matches){
  const tr=document.createElement('tr');tr.dataset.user='1';
  const name=document.createElement('td'),button=document.createElement('button');button.type='button';button.className='vipv-picker-name';button.textContent=u.username;name.append(button);
  const state=document.createElement('td'),tag=document.createElement('span');tag.className='vipv-picker-state '+(Object.hasOwn(labels,u.status)?u.status.toLowerCase():'');tag.textContent=labels[u.status]||u.status||'—';state.append(tag);
  const expiry=document.createElement('td');expiry.textContent=typeof u.expires_at==='string'?u.expires_at.slice(0,10):'—';
  tr.append(name,state,expiry);tr.addEventListener('click',()=>choose(u));fragment.append(tr);
 }
 if(!matches.length){const tr=document.createElement('tr'),td=document.createElement('td');td.colSpan=3;td.textContent=busy?'Загружаем пользователей…':error?'Список загружен не полностью':offset===null?'Ничего не найдено':'Загрузка не завершена';tr.append(td);fragment.append(tr)}
 list.replaceChildren(fragment);
 status.textContent=error?error+' · результаты неполные':busy?'Загрузка базы: '+rows.length+(total===null?'':' из '+total)+' · совпадений: '+matches.length:'Найдено: '+matches.length+' из '+rows.length;
 retry.hidden=!error;retry.disabled=busy;
}
async function load(){
 if(busy||offset===null)return;
 const seq=generation;busy=true;error='';controller=new AbortController();render();
 try{
  while(offset!==null&&seq===generation&&modal.open){
   const url=new URL(input.form.getAttribute('action'),location.href);url.searchParams.set('directory','1');url.searchParams.set('panel',selectedPanel);url.searchParams.set('offset',String(offset));
   const res=await fetch(url,{credentials:'same-origin',cache:'no-store',signal:controller.signal,headers:{'Accept':'application/json'}});
   const raw=await res.text();let data;try{data=JSON.parse(raw)}catch(e){throw Error('Некорректный ответ сервера (HTTP '+res.status+')')}
   if(seq!==generation)return;
   if(!res.ok||!Array.isArray(data.users)||!Number.isInteger(data.total)||data.total<0)throw Error(data.error||'Не удалось загрузить список');
   const known=new Set(rows.map(u=>u.username));for(const u of data.users)if(typeof u.username==='string'&&!known.has(u.username)){rows.push(u);known.add(u.username)}
   total=data.total;const next=data.next_offset;
   if(next!==null&&(!Number.isInteger(next)||next<=offset||next>999999))throw Error('Ошибка пагинации');
   offset=next;render();
  }
 }catch(e){if(seq===generation&&e.name!=='AbortError')error=e.message||'Ошибка загрузки'}
 finally{if(seq===generation){busy=false;render()}}
}
document.getElementById('vipv-open-picker').addEventListener('click',()=>{if(!panel.value){panel.reportValidity();return}generation++;controller?.abort();rows=[];offset=0;total=null;busy=false;error='';selectedPanel=panel.value;search.value=input.value.trim();modal.showModal();load();search.focus();search.select()});
document.getElementById('vipv-picker-close').addEventListener('click',()=>modal.close());
modal.addEventListener('close',()=>{generation++;controller?.abort();busy=false;rows=[];list.replaceChildren()});
search.addEventListener('input',render);
retry.addEventListener('click',load);
search.addEventListener('keydown',e=>{if(e.key==='Enter'){e.preventDefault();const q=search.value.trim().toLowerCase();const found=rows.filter(u=>u.username.toLowerCase().includes(q));if(found.length===1&&offset===null&&!error)choose(found[0])}});
})();
</script>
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
