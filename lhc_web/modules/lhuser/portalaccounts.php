<?php
// This view runs inside the authenticated LHC site_admin module.
if (!$currentUser->isLogged() || (int)$currentUser->getUserID() !== 1 || !$currentUser->hasAccessTo('lhuser','createuser') || !$currentUser->hasAccessTo('lhuser','edituser')) {
    http_response_code(403); exit('Access denied');
}
require_once __DIR__.'/../../lib/vipv/accounts.php';
header('Cache-Control: no-store');
require_once __DIR__.'/../../lib/vipv/remnawave.php';
$rwPanels=[];$rwFound=null;$rwCurrent=null;$rwError='';$rwLink=null;$rwPanelId=0;$rwUsername='';
function vipvRwLinks(PDO $db):void {$db->exec('CREATE TABLE IF NOT EXISTS vipv_rw_links (account_id BIGINT UNSIGNED PRIMARY KEY,panel_id BIGINT UNSIGNED NOT NULL,user_id BIGINT UNSIGNED NOT NULL,username VARCHAR(255) NOT NULL, UNIQUE KEY rw_unique(panel_id,user_id), FOREIGN KEY(account_id) REFERENCES vipv_portal_accounts(id) ON DELETE CASCADE, FOREIGN KEY(panel_id) REFERENCES vipv_rw_panels(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');}
function vipvRwPanel(PDO $db,int $id):array {$q=$db->prepare('SELECT * FROM vipv_rw_panels WHERE id=?');$q->execute([$id]);$p=$q->fetch(PDO::FETCH_ASSOC);if(!$p)throw new DomainException('Панель не найдена.');return $p;}
function vipvRwId(array $u):int {$id=filter_var($u['id']??$u['userId']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);if(!$id)throw new DomainException('API не вернул числовой ID пользователя.');return $id;}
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
                    vipvRwLinks($db);
                    if($action==='rw_unbind'){
                        $q=$db->prepare('DELETE FROM vipv_rw_links WHERE account_id=?');$q->execute([$id]);header('Location: '.$url.'?account='.$id.'&saved=1',true,303);exit;
                    }
                    $rwPanelId=(int)($_POST['panel_id']??0);$panel=vipvRwPanel($db,$rwPanelId);
                    $rwUsername=is_string($_POST['rw_username']??null)?trim($_POST['rw_username']):'';
                    if($action==='rw_search'){
                        if(!preg_match('/^[a-zA-Z0-9_.-]{1,128}$/D',$rwUsername))throw new DomainException('Укажите username Remnawave.');
                        $rwFound=vipvPanelGet($panel,'/api/users/by-username/'.rawurlencode($rwUsername));vipvRwId($rwFound);
                    }else{
                        $uid=filter_var($_POST['rw_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                        if(!$uid)throw new DomainException('Сначала найдите пользователя.');
                        $u=vipvPanelGet($panel,'/api/users/'.$uid);
                        if(vipvRwId($u)!==$uid||!is_string($u['username']??null)||$u['username']!==$rwUsername)throw new DomainException('Данные пользователя изменились. Повторите поиск.');
                        $q=$db->prepare('INSERT INTO vipv_rw_links(account_id,panel_id,user_id,username) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE account_id=IF(account_id=VALUES(account_id),account_id,NULL),panel_id=VALUES(panel_id),user_id=VALUES(user_id),username=VALUES(username)');
                        $q->execute([$id,$rwPanelId,$uid,$u['username']]);header('Location: '.$url.'?account='.$id.'&saved=1',true,303);exit;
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
        $rwPanels=$db->query('SELECT id,name FROM vipv_rw_panels ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        vipvRwLinks($db);$q=$db->prepare('SELECT * FROM vipv_rw_links WHERE account_id=?');$q->execute([$cardId]);$rwLink=$q->fetch(PDO::FETCH_ASSOC);
        if($rwLink&&isset($_GET['rw_refresh'])){$rwCurrent=vipvPanelGet(vipvRwPanel($db,(int)$rwLink['panel_id']),'/api/users/'.(int)$rwLink['user_id']);if(vipvRwId($rwCurrent)!==(int)$rwLink['user_id']){$rwCurrent=null;throw new DomainException('ID пользователя не совпадает.');}}
    }catch(Throwable $ex){if(!$rwError)$rwError=$ex instanceof DomainException?$ex->getMessage():'Сначала добавьте панель в настройках.';}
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
<div class="card"><h2>Remnawave</h2><p class="small text-muted">Username VPN не зависит от логина поддержки.</p>
<?php if($rwError):?><p class="alert"><?=$escape($rwError)?></p><?php endif;?>
<?php if($rwLink):?><p>Привязан: <strong><?=$escape($rwLink['username'])?></strong> · ID <?=(int)$rwLink['user_id']?></p><p><a class="btn" href="<?=$escape($actionUrl.'&rw_refresh=1')?>">Обновить данные подписки</a></p>
<?php if($rwCurrent):?><div class="card-meta"><?php foreach(['status'=>'Статус','expireAt'=>'Действует до','hwidDeviceLimit'=>'Лимит устройств','trafficLimitBytes'=>'Лимит трафика (байт)'] as $key=>$label):?><div><label><?=$escape($label)?></label><?=$escape(is_scalar($rwCurrent[$key]??null)?$rwCurrent[$key]:'—')?></div><?php endforeach;?><div><label>Использовано (байт)</label><?=$escape(is_numeric($rwCurrent['userTraffic']['usedTrafficBytes']??$rwCurrent['usedTrafficBytes']??null)?($rwCurrent['userTraffic']['usedTrafficBytes']??$rwCurrent['usedTrafficBytes']):'—')?></div></div><?php endif;?>
<form method="post" action="<?=$escape($actionUrl)?>" onsubmit="return confirm('Отвязать пользователя? Подписка VPN не изменится.')"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=$cardId?>"><button class="btn" name="action" value="rw_unbind">Отвязать</button></form>
<?php else:?>
<form method="post" class="card-fields" action="<?=$escape($actionUrl)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=$cardId?>"><div><label>Панель</label><select class="form-control" name="panel_id" required><option value="">Выбрать панель</option><?php foreach($rwPanels as $panel):?><option value="<?=(int)$panel['id']?>" <?=((int)$panel['id']===$rwPanelId?'selected':'')?>><?=$escape($panel['name'])?></option><?php endforeach;?></select></div><div><label>Username Remnawave</label><input class="form-control" name="rw_username" required maxlength="128" value="<?=$escape($rwUsername)?>"></div><button class="btn" name="action" value="rw_search">Найти пользователя</button></form>
<?php if($rwFound):?><hr><p>Найден: <strong><?=$escape($rwFound['username']??'')?></strong> · ID <?=vipvRwId($rwFound)?> · <?=$escape($rwFound['status']??'')?></p><form method="post" action="<?=$escape($actionUrl)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=$cardId?>"><input type="hidden" name="panel_id" value="<?=$rwPanelId?>"><input type="hidden" name="rw_id" value="<?=vipvRwId($rwFound)?>"><input type="hidden" name="rw_username" value="<?=$escape($rwFound['username']??'')?>"><button class="btn btn-primary" name="action" value="rw_bind">Привязать пользователя</button></form><?php endif;?>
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
