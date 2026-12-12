<?php
if(!$currentUser->isLogged()||(int)$currentUser->getUserID()!==1||!$currentUser->hasAccessTo('lhuser','createuser')||!$currentUser->hasAccessTo('lhuser','edituser')||!$currentUser->hasAccessTo('lhuser','editusergroupall')){http_response_code(403);exit('Access denied');}
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
header('Cache-Control: no-store');
require_once __DIR__.'/../../lib/vipv/accounts.php';
require_once __DIR__.'/../../lib/vipv/telegram-replies.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('user/portaloperators');
$error='';$rows=[];$groups=[];$members=[];$bindings=[];
$read=static function(string $key,int $max=50):string{
    $v=$_POST[$key]??'';
    if(!is_string($v)||!mb_check_encoding($v,'UTF-8')||mb_strlen($v)>$max||preg_match('/[\x00-\x1f\x7f]/',$v))throw new DomainException('Проверь длину и формат полей.');
    return trim($v);
};
$password=static function($user):void{
    $p=$_POST['password']??null;$repeat=$_POST['repeat']??null;
    if(!is_string($p)||strlen($p)<8||strlen($p)>72||$p!==$repeat||preg_match('/[\x00-\x1f\x7f]/',$p))throw new DomainException('Пароль: 8–72 байта, оба поля должны совпадать.');
    $user->password_temp_1=$p;$user->password_temp_2=$p;$errors=[];
    erLhcoreClassUserValidator::validatePassword($user,$errors);
    if($errors)throw new DomainException(implode(' ',array_map('strval',$errors)));
    $user->setPassword($p);
    if(!password_verify($p,$user->password))throw new RuntimeException('Password hashing failed');
};
try{
    $db=ezcDbInstance::get();
    $groups=$db->query('SELECT id,name FROM lh_group WHERE disabled=0 ORDER BY name,id')->fetchAll(PDO::FETCH_ASSOC);
    $groupIds=array_map('intval',array_column($groups,'id'));
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!is_string($_POST['csfr_token']??null)||!$currentUser->validateCSFRToken($_POST['csfr_token'])){http_response_code(403);exit;}
        $action=$_POST['action']??'';
        $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($action==='telegram'){
            if(!$id)throw new DomainException('Оператор не найден.');
            vipvTelegramOperatorSave(portalDb(),$id,$read('telegram_id',16),($_POST['reply_enabled']??'')==='1');
        }else{
            if(!in_array($action,['create','edit','password','toggle'],true))throw new DomainException('Неизвестное действие.');
            if($action!=='create'&&(!$id||$id===1))throw new DomainException('Профиль владельца изменяется отдельно.');
            $db->beginTransaction();
            try{
                if($action==='create'){
                    $user=new erLhcoreClassModelUser();
                    $login=$read('username',50);
                    if(!preg_match('/\A[A-Za-z0-9_.-]{3,50}\z/D',$login))throw new DomainException('Логин: 3–50 латинских букв, цифр, точек, дефисов или подчёркиваний.');
                    if(erLhcoreClassModelUser::userExists($login))throw new DomainException('Такой логин уже есть.');
                    $user->username=$login;$user->name=$read('name');$user->surname=$read('surname');$user->chat_nickname=$read('chat_nickname');
                    if($user->name==='')throw new DomainException('Укажи имя.');
                    $email=$read('email',100);if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))throw new DomainException('Проверь email.');
                    $user->email=$email;
                    $user->all_departments=($_POST['all_departments']??'')==='1'?1:0;
                    $group=filter_var($_POST['group']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    if(!$group||!in_array($group,$groupIds,true))throw new DomainException('Выбери действующую группу прав.');
                    $password($user);
                    erLhcoreClassUser::getSession()->save($user);
                    $user->user_groups_id=[$group];$user->setUserGroups();
                }else{
                    $q=$db->prepare('SELECT id FROM lh_users WHERE id=? FOR UPDATE');$q->execute([$id]);if(!$q->fetchColumn())throw new DomainException('Оператор не найден.');
                    $user=erLhcoreClassModelUser::fetch($id);
                    if($action==='edit'){
                        $user->name=$read('name');$user->surname=$read('surname');$user->chat_nickname=$read('chat_nickname');
                        if($user->name==='')throw new DomainException('Укажи имя.');
                        $fields=['name','surname','chat_nickname'];
                        // Preserve all existing memberships unless an explicit new group is selected.
                        $group=$read('group',12);
                        if($group!==''){
                            if(!ctype_digit($group)||!in_array((int)$group,$groupIds,true))throw new DomainException('Выбери действующую группу прав.');
                            $user->user_groups_id=[(int)$group];$user->setUserGroups();
                            $user->force_logout=1;$fields[]='force_logout';
                        }
                        $user->cache_version++;$fields[]='cache_version';
                        $user->updateThis(['update'=>$fields]);
                        if($group!=='')erLhcoreClassModelUserSession::revokeForUser($id);
                    }elseif($action==='password'){
                        $password($user);$user->force_logout=1;$user->cache_version++;
                        $user->updateThis(['update'=>['password','pswd_updated','force_logout','cache_version']]);
                        erLhcoreClassModelUserSession::revokeForUser($id);erLhcoreClassModelForgotPassword::deleteHash($id);
                    }else{
                        $user->disabled=$user->disabled?0:1;$user->force_logout=1;$user->cache_version++;
                        $user->updateThis(['update'=>['disabled','force_logout','cache_version']]);
                        erLhcoreClassModelUserSession::revokeForUser($id);
                        erLhcoreClassUserDep::changeDisableStatus($id,(bool)$user->disabled);
                    }
                }
                $db->commit();
            }catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
            erConfigClassLhCacheConfig::getInstance()->expireCache();
        }
        header('Location: '.$url.'?saved=1',true,303);exit;
    }
}catch(DomainException $ex){$error=$ex->getMessage();}
catch(Throwable $ex){error_log('vipv operators: '.get_class($ex));$error='Не удалось выполнить операцию. Проверь список перед повтором.';}
try{
    $db=ezcDbInstance::get();
    $rows=$db->query('SELECT id,username,name,surname,chat_nickname,disabled FROM lh_users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    foreach($db->query('SELECT gu.user_id,g.name FROM lh_groupuser gu JOIN lh_group g ON g.id=gu.group_id ORDER BY g.name')->fetchAll(PDO::FETCH_ASSOC) as $m)$members[$m['user_id']][]=$m['name'];
    $pd=portalDb();vipvTelegramOperatorsSchema($pd);
    foreach($pd->query('SELECT * FROM vipv_telegram_operators')->fetchAll(PDO::FETCH_ASSOC) as $b)$bindings[$b['operator_id']]=$b;
}catch(Throwable $ex){if(!$error)$error='Не удалось получить список операторов.';}
$token=$e($currentUser->getCSFRToken());
ob_start();
?>
<style>
.vip-operators{max-width:1000px;margin:auto;display:grid;gap:14px}.vip-operators .op-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px}.vip-operators label{display:block;font-size:13px}.vip-operators select{width:100%;padding:10px;border:1px solid var(--vipv-line);border-radius:8px;background:var(--vipv-bg);color:var(--ink);font:inherit}.vip-operators form{display:grid;gap:12px;margin:12px 0}.vip-operators form button{justify-self:start}.vip-operators details{border-top:1px solid var(--vipv-line);padding:10px 0}.vip-operators summary{cursor:pointer;font-weight:600}.vip-operators .op-heading{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.vip-operators .op-muted{color:var(--vipv-muted);font-size:13px}.vip-operators .op-status{font-size:12px;border:1px solid var(--vipv-line);border-radius:20px;padding:4px 10px}.vip-operators input[type=checkbox]{width:auto}.vip-operators .op-check{display:flex;gap:8px;align-items:center}@media(max-width:600px){.vip-operators .op-grid{grid-template-columns:1fr}.vip-operators input,.vip-operators select{font-size:16px}}
</style>
<div class="vip-operators">
<?php if($error):?><p class="alert alert-danger" role="alert"><?=$e($error)?></p><?php elseif(isset($_GET['saved'])):?><p class="alert-success" role="status">Изменения сохранены.</p><?php endif;?>
<div class="card"><div class="op-heading"><h2>Операторы</h2><span class="op-muted"><?=count($rows)?> учётных записей</span></div>
<details <?=$rows?'':'open'?>><summary>Добавить оператора</summary><form method="post" action="<?=$e($url)?>">
<input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="create">
<div class="op-grid">
<label>Логин<input class="form-control" name="username" required minlength="3" maxlength="50" autocomplete="off"></label>
<label>Имя<input class="form-control" name="name" required maxlength="50"></label>
<label>Фамилия<input class="form-control" name="surname" maxlength="50"></label>
<label>Имя в переписке<input class="form-control" name="chat_nickname" maxlength="50"></label>
<label>Email (необязательно)<input class="form-control" name="email" type="email" maxlength="100"></label>
<label>Группа прав<select name="group" required><option value="">Выбери группу</option><?php foreach($groups as $g):?><option value="<?=(int)$g['id']?>"><?=$e($g['name'])?></option><?php endforeach;?></select></label>
<label>Пароль<input class="form-control" type="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password"></label>
<label>Повтори пароль<input class="form-control" type="password" name="repeat" required minlength="8" maxlength="72" autocomplete="new-password"></label>
</div><label class="op-check"><input type="checkbox" name="all_departments" value="1"> Доступ ко всем отделам</label>
<p class="op-muted">Используются существующие группы прав Live Helper Chat. Не назначай административную группу обычным операторам. Если доступ ко всем отделам выключен, отдельные отделы назначаются в расширенном режиме.</p>
<button class="btn btn-primary">Создать оператора</button></form></details></div>
<?php foreach($rows as $op):$id=(int)$op['id'];$b=$bindings[$id]??[];?>
<div class="card"><div class="op-heading"><div><strong><?=$e(trim($op['name'].' '.$op['surname'])?:$op['username'])?></strong><div class="op-muted"><?=$e($op['username'])?> · #<?=$id?> · <?=$e(implode(', ',$members[$id]??[])?:'Нет группы')?></div></div><span class="op-status"><?=$id===1?'Владелец':($op['disabled']?'Отключён':'Активен')?></span></div>
<?php if($id===1):?><p><a class="btn" href="<?=$e(erLhcoreClassDesign::baseurl('user/portalprofile'))?>">Мой профиль · изменить имя</a></p><?php else:?>
<details><summary>Профиль и права</summary><form method="post"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="edit"><div class="op-grid">
<label>Имя<input class="form-control" name="name" required maxlength="50" value="<?=$e($op['name'])?>"></label><label>Фамилия<input class="form-control" name="surname" maxlength="50" value="<?=$e($op['surname'])?>"></label><label>Имя в переписке<input class="form-control" name="chat_nickname" maxlength="50" value="<?=$e($op['chat_nickname'])?>"></label>
<label>Группа прав<select name="group"><option value="">Не менять группы</option><?php foreach($groups as $g):?><option value="<?=(int)$g['id']?>"><?=$e($g['name'])?></option><?php endforeach;?></select></label></div><small>Выбор новой группы заменит все прежние группы.</small><button class="btn btn-primary">Сохранить профиль</button></form></details>
<details><summary>Сменить пароль</summary><form method="post"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="password"><input type="hidden" name="id" value="<?=$id?>"><div class="op-grid"><label>Новый пароль<input class="form-control" type="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password"></label><label>Повтори пароль<input class="form-control" type="password" name="repeat" required minlength="8" maxlength="72" autocomplete="new-password"></label></div><button class="btn btn-primary">Сохранить пароль</button></form></details>
<form method="post"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=$id?>"><button class="btn"><?=$op['disabled']?'Включить учётную запись':'Отключить учётную запись'?></button></form>
<?php endif;?>
<details><summary>Telegram · <?=!empty($b['enabled'])?'ответы разрешены':'ответы выключены'?></summary><form method="post"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="telegram"><input type="hidden" name="id" value="<?=$id?>"><p class="op-muted">Укажи уникальный числовой Telegram ID. Пустое поле удаляет привязку. Разрешение действует вместе с текущими правами на обращение. В общей теме все участники видят уведомления — добавляй только доверенных сотрудников.</p><label>Telegram ID<input class="form-control" name="telegram_id" inputmode="numeric" pattern="[0-9]+" maxlength="16" value="<?=$e($b['telegram_id']??'')?>"></label><label class="op-check"><input type="checkbox" name="reply_enabled" value="1" <?=!empty($b['enabled'])?'checked':''?> <?=$op['disabled']?'disabled':''?>> Разрешить ответы</label><button class="btn btn-primary">Сохранить Telegram</button></form></details></div>
<?php endforeach;?>
</div>
<?php
$Result['body_class']='vipv-operators-page';$Result['content']=ob_get_clean();$Result['path']=[['title'=>'Операторы']];
