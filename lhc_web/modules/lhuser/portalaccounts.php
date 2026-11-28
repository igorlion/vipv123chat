<?php
// This view runs inside the authenticated LHC site_admin module.
if (!$currentUser->isLogged() || (int)$currentUser->getUserID() !== 1 || !$currentUser->hasAccessTo('lhuser','createuser') || !$currentUser->hasAccessTo('lhuser','edituser')) {
    http_response_code(403); exit('Access denied');
}
require_once __DIR__.'/../../lib/vipv/accounts.php';
header('Cache-Control: no-store');
$escape=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('user/portalaccounts');
$error='';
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
            if ($action==='password') {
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
<h1>Клиентские аккаунты</h1>
<p class="text-muted">Доступ к поддержке не зависит от срока подписки VPN. Блокировка не удаляет переписку.</p>
<?php if($error!==''): ?><div class="alert alert-danger"><?=$escape($error)?></div><?php elseif(isset($_GET['saved'])): ?><div class="alert alert-success">Изменения сохранены.</div><?php endif; ?>
<div class="card mb-3"><div class="card-body"><h2 class="h5">Создать аккаунт</h2>
<form method="post" action="<?=$escape($url)?>" autocomplete="off">
<input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="create">
<div class="row g-2 align-items-end"><div class="col-md-4"><label class="form-label">Логин</label><input class="form-control" name="login" required minlength="3" maxlength="64" pattern="[a-zA-Z0-9_.\\-]{3,64}" autocomplete="off"></div>
<div class="col-md-4"><label class="form-label">Пароль (от 12 символов)</label><input class="form-control" type="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password"></div>
<div class="col-md-4"><button class="btn btn-primary">Создать</button></div></div></form></div></div>
<form method="get" action="<?=$escape($url)?>" class="d-flex gap-2 mb-3"><input class="form-control" name="q" value="<?=$escape($search)?>" placeholder="Поиск по логину"><button class="btn btn-secondary">Найти</button></form>
<p>Аккаунтов: <?=$total?></p>
<div class="table-responsive"><table class="table align-middle"><thead><tr><th>ID</th><th>Логин</th><th>Статус</th><th>Создан</th><th>Управление</th></tr></thead><tbody>
<?php foreach($rows as $row): ?><tr><td><?=(int)$row['id']?></td><td><?=$escape($row['login'])?></td><td><?=((int)$row['disabled']?'Заблокирован':((int)$row['locked_until']>time()?'Временная блокировка':'Активен'))?></td><td><?=$escape($row['created_at'])?></td><td>
<form method="post" action="<?=$escape($url)?>" class="d-flex gap-2 mb-2" autocomplete="off"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><input type="hidden" name="action" value="password"><input class="form-control form-control-sm" type="password" name="password" placeholder="Новый пароль" required minlength="12" maxlength="72" autocomplete="new-password"><button class="btn btn-sm btn-outline-primary text-nowrap">Сменить пароль</button></form>
<form method="post" action="<?=$escape($url)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><button class="btn btn-sm <?=((int)$row['disabled']||(int)$row['locked_until']>time())?'btn-outline-success':'btn-outline-danger'?>" name="action" value="<?=((int)$row['disabled']||(int)$row['locked_until']>time())?'unblock':'block'?>"><?=((int)$row['disabled']||(int)$row['locked_until']>time())?'Разблокировать':'Заблокировать'?></button></form>
</td></tr><?php endforeach; ?></tbody></table></div>
<nav class="d-flex gap-3"><?php if($page>1): ?><a href="<?=$escape($url.'?q='.rawurlencode($search).'&page='.($page-1))?>">Назад</a><?php endif; ?>Страница <?=$page?> из <?=max(1,(int)ceil($total/25))?><?php if($page*25<$total): ?><a href="<?=$escape($url.'?q='.rawurlencode($search).'&page='.($page+1))?>">Далее</a><?php endif; ?></nav>
<?php
$Result['content']=ob_get_clean();
$Result['path']=[['url'=>erLhcoreClassDesign::baseurl('user/userlist'),'title'=>'Пользователи'],['title'=>'Клиентские аккаунты']];
