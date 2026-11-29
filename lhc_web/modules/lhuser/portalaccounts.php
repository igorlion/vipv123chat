<?php
// This view runs inside the authenticated LHC site_admin module.
if (!$currentUser->isLogged() || (int)$currentUser->getUserID() !== 1 || !$currentUser->hasAccessTo('lhuser','createuser') || !$currentUser->hasAccessTo('lhuser','edituser')) {
    http_response_code(403); exit('Access denied');
}
require_once __DIR__.'/../../lib/vipv/accounts.php';
header('Cache-Control: no-store');
$escape=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('user/portalaccounts');
$error='';$inboxUrl=erLhcoreClassDesign::baseurl('chat/portalinbox');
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
            if ($action==='rename') {
                $login=is_string($_POST['login']??null)?trim($_POST['login']):'';
                if(!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D',$login))throw new DomainException('Логин: от 3 до 64 латинских букв, цифр, точек, дефисов и подчёркиваний.');
                $q=$db->prepare('UPDATE vipv_portal_accounts SET login=?,auth_version=auth_version+1 WHERE id=? AND BINARY login<>BINARY ?');
                $q->execute([$login,$id,$login]);
                if($q->rowCount()===0){$check=$db->prepare('SELECT id FROM vipv_portal_accounts WHERE id=?');$check->execute([$id]);if(!$check->fetchColumn())throw new DomainException('Аккаунт не найден.');header('Location: '.$url,true,303);exit;}
            } elseif ($action==='password') {
                $q=$db->prepare('UPDATE vipv_portal_accounts SET password_hash=?,auth_version=auth_version+1,failed_attempts=0,locked_until=0 WHERE id=?');
                $q->execute([portalAccountPassword($password),$id]);
            } elseif (in_array($action,['block','unblock'],true)) {
                $q=$db->prepare('UPDATE vipv_portal_accounts SET disabled=?,auth_version=auth_version+1,failed_attempts=0,locked_until=0 WHERE id=?');
                $q->execute([$action==='block'?1:0,$id]);
            } else throw new DomainException('Неизвестное действие.');
            if ($q->rowCount()!==1) throw new DomainException('Аккаунт не найден.');
        }
        header('Location: '.$url.'?saved=1',true,303); exit;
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
        $q=$db->prepare('SELECT COUNT(*) FROM vipv_portal_accounts WHERE LOCATE(?,login)>0');
        $q->execute([$search]);$total=(int)$q->fetchColumn();
        $page=min($page,max(1,(int)ceil($total/25)));
        $q=$db->prepare('SELECT id,login,disabled,locked_until,created_at FROM vipv_portal_accounts WHERE LOCATE(?,login)>0 ORDER BY id DESC LIMIT 25 OFFSET '.(($page-1)*25));
        $q->execute([$search]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
    } catch(Throwable $e) {$error='Список аккаунтов недоступен.';}
}
$token=$escape($currentUser->getCSFRToken());
ob_start();
?>
<h1 class="vipv-page-title">Клиенты</h1>
<p class="account-intro">Доступ к поддержке не зависит от срока подписки VPN. Блокировка не удаляет переписку.</p><p class="small text-muted">Пароль: 8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов. Скопируй новый пароль до сохранения: после сохранения посмотреть его невозможно.</p><div id="vipv-password-status" role="status" class="small text-muted mb-2"></div>
<?php if($error!==''): ?><div class="alert alert-danger"><?=$escape($error)?></div><?php elseif(isset($_GET['saved'])): ?><div class="alert alert-success">Изменения сохранены.</div><?php endif; ?>
<div class="card mb-3"><div class="card-body"><h2 class="h5">Создать аккаунт</h2>
<form method="post" action="<?=$escape($url)?>" autocomplete="off">
<input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="create">
<div class="row g-2 align-items-end"><div class="col-md-4"><label class="form-label">Логин</label><input class="form-control" name="login" required minlength="3" maxlength="64" pattern="[a-zA-Z0-9_.\\-]{3,64}" autocomplete="off"></div>
<div class="col-md-4"><label class="form-label">Пароль</label><div class="input-group"><input class="form-control" type="text" name="password" required minlength="8" maxlength="72" pattern="(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}" title="8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов." autocomplete="off" spellcheck="false" autocapitalize="off"><button type="button" class="btn btn-outline-secondary" data-vipv-password="generate">Генерировать</button><button type="button" class="btn btn-outline-secondary" data-vipv-password="copy">Копировать</button></div></div>
<div class="col-md-4"><button class="btn btn-primary">Создать</button></div></div></form></div></div>
<div class="account-search"><form method="get" action="<?=$escape($url)?>" class="d-flex gap-2"><input class="form-control" name="q" value="<?=$escape($search)?>" placeholder="Поиск по логину"><button class="btn btn-secondary">Найти</button></form>
<span>Аккаунтов: <?=$total?></span></div>
<div class="table-responsive"><table class="table align-middle"><thead><tr><th>ID</th><th>Логин</th><th>Статус</th><th>Создан</th><th>Управление</th></tr></thead><tbody>
<?php foreach($rows as $row): ?><tr><td><?=(int)$row['id']?></td><td><div class="account-person"><span class="account-avatar" aria-hidden="true"><?=$escape(strtoupper(substr($row['login'],0,1)))?></span><?=$escape($row['login'])?></div></td><td><span class="account-status <?=((int)$row['disabled']?'blocked':((int)$row['locked_until']>time()?'locked':''))?>"><?=((int)$row['disabled']?'Заблокирован':((int)$row['locked_until']>time()?'Временная блокировка':'Активен'))?></span></td><td><?=$escape($row['created_at'])?></td><td>
<div class="account-actions"><?php if($currentUser->hasAccessTo('lhchat','use')):?><a class="btn" href="<?=$escape($inboxUrl.'?client='.(int)$row['id'].'&q='.rawurlencode($row['login']))?>">Переписка</a><?php endif;?><details><summary class="btn">Изменить логин</summary><form method="post" action="<?=$escape($url)?>" class="account-reset" data-rename="1"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><input type="hidden" name="action" value="rename"><input class="form-control" name="login" value="<?=$escape($row['login'])?>" aria-label="Новый логин" required minlength="3" maxlength="64" pattern="[a-zA-Z0-9_.\-]{3,64}" autocomplete="off" spellcheck="false" autocapitalize="off"><button class="btn btn-primary">Сохранить</button><small class="text-muted">При изменении логина клиенту нужно войти заново. История останется.</small></form></details><details><summary class="btn">Сменить пароль</summary><form method="post" action="<?=$escape($url)?>" class="account-reset" autocomplete="off"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><input type="hidden" name="action" value="password"><input class="form-control form-control-sm" type="text" name="password" placeholder="Новый пароль" required minlength="8" maxlength="72" pattern="(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}" title="8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов." autocomplete="off" spellcheck="false" autocapitalize="off"><button type="button" class="btn btn-sm btn-outline-secondary" data-vipv-password="generate">Генерировать</button><button type="button" class="btn btn-sm btn-outline-secondary" data-vipv-password="copy">Копировать</button><button class="btn btn-sm btn-outline-primary text-nowrap">Сохранить</button></form></details>
<form method="post" action="<?=$escape($url)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><button type="submit" class="btn btn-sm <?=((int)$row['disabled']||(int)$row['locked_until']>time())?'btn-outline-success':'btn-outline-danger'?>" name="action" value="<?=((int)$row['disabled']||(int)$row['locked_until']>time())?'unblock':'block'?>"><?=((int)$row['disabled']||(int)$row['locked_until']>time())?'Разблокировать':'Заблокировать'?></button></form>
</div></td></tr><?php endforeach; ?></tbody></table></div>
<nav class="d-flex gap-3"><?php if($page>1): ?><a href="<?=$escape($url.'?q='.rawurlencode($search).'&page='.($page-1))?>">Назад</a><?php endif; ?>Страница <?=$page?> из <?=max(1,(int)ceil($total/25))?><?php if($page*25<$total): ?><a href="<?=$escape($url.'?q='.rawurlencode($search).'&page='.($page+1))?>">Далее</a><?php endif; ?></nav>
<script>
(function(){
const status=document.getElementById('vipv-password-status');
if(!status)return;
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
