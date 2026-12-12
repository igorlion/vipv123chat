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
.vip-operators{max-width:980px;margin:0 auto;display:grid;gap:12px}
.vip-operators .op-toolbar,.vip-operators .op-row,.vip-operators .op-heading{display:flex;align-items:center;gap:12px}
.vip-operators .op-toolbar{justify-content:space-between;margin-bottom:4px;flex-wrap:wrap}
.vip-operators h2{margin:0;font-size:19px;letter-spacing:-.4px}
.vip-operators .op-muted{color:var(--vipv-muted);font-size:12px;line-height:1.55}
.vip-operators .op-list{border:1px solid var(--vipv-line);border-radius:14px;overflow:hidden;background:var(--vipv-surface)}
.vip-operators .op-row{padding:15px 16px;justify-content:space-between}
.vip-operators .op-entry+.op-entry{border-top:1px solid var(--vipv-line)}
.vip-operators .op-person{display:flex;align-items:center;gap:12px;min-width:0;flex:1}
.vip-operators .op-avatar{width:42px;height:42px;flex:0 0 42px;border-radius:13px;display:grid;place-items:center;background:var(--vipv-selected);color:var(--vipv-accent);font-weight:750;font-size:17px}
.vip-operators .op-name{font-weight:650;font-size:15px;overflow-wrap:anywhere}
.vip-operators .op-badges{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.vip-operators .op-status{font-size:11px;font-weight:600;border:1px solid var(--vipv-line);border-radius:20px;padding:4px 9px;white-space:nowrap}
.vip-operators .op-status.on{color:#249b71;background:#249b7112;border-color:#249b7133}
:root[data-theme=dark] .vip-operators .op-status.on{color:#6ed4aa}
.vip-operators .op-status.owner{background:var(--vipv-selected);color:var(--vipv-accent);border-color:transparent}
.vip-operators .op-status.off{color:var(--vipv-muted)}
.vip-operators .op-icon{display:inline-flex;align-items:center;justify-content:center;gap:7px;white-space:nowrap}
.vip-operators .op-icon svg{width:16px;height:16px;flex:none}
.vip-operators .op-entry>details>summary{list-style:none;cursor:pointer}
.vip-operators summary::-webkit-details-marker{display:none}
.vip-operators .op-chevron{width:16px;height:16px;flex:none;color:var(--vipv-muted);transition:transform .15s}
.vip-operators .op-entry>details[open] .op-chevron{transform:rotate(180deg)}
.vip-operators .op-entry>details>summary:hover{background:var(--vipv-bg)}
.vip-operators .op-body{padding:4px 16px 16px;display:grid;gap:10px}
.vip-operators .op-body>details{border:1px solid var(--vipv-line);border-radius:10px;padding:0 12px}
.vip-operators .op-body>details>summary{padding:11px 0;cursor:pointer;font-size:13px;font-weight:600;list-style:none;display:flex;align-items:center;justify-content:space-between}
.vip-operators .op-body>details>summary:after{content:'+';color:var(--vipv-muted);font-size:18px;font-weight:400}
.vip-operators .op-body>details[open]>summary:after{content:'−'}
.vip-operators .op-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:13px}
.vip-operators label{display:block;font-size:12px;font-weight:550;min-width:0}
.vip-operators input.form-control,.vip-operators select{display:block;width:100%;height:40px;margin-top:5px;padding:8px 11px;border:1px solid var(--vipv-line);border-radius:8px;background:var(--vipv-bg);color:var(--ink);font:inherit;font-size:14px}
.vip-operators select{appearance:auto}
.vip-operators form{display:grid;gap:12px;margin:0 0 12px}
.vip-operators form button{justify-self:start}
.vip-operators .op-check{display:flex;align-items:center;gap:8px;font-size:13px}
.vip-operators input[type=checkbox]{width:17px;height:17px;accent-color:var(--vipv-accent)}
.vip-operators .op-body p,.vip-operators .op-dialog p{margin:0}
.vip-operators .op-actions{display:flex;justify-content:flex-end;gap:8px;padding-top:8px;border-top:1px solid var(--vipv-line)}
.vip-operators .op-actions button{justify-self:auto}
.vip-operators .op-dialog{width:min(560px,calc(100% - 24px));max-height:calc(100dvh - 30px);overflow:auto;border:1px solid var(--vipv-line);border-radius:16px;padding:20px;background:var(--vipv-surface);color:var(--ink);box-shadow:0 20px 70px #0005}
.vip-operators .op-dialog::backdrop{background:#0007;backdrop-filter:blur(3px)}
.vip-operators .op-dialog .op-heading{justify-content:space-between;margin-bottom:16px}
.vip-operators .op-dialog form{margin:0}
.vip-operators .op-dialog h3{margin:0;font-size:18px}
.vip-operators .op-optional{border-top:1px solid var(--vipv-line);padding-top:10px}
.vip-operators .op-optional summary{cursor:pointer;font-size:13px;color:var(--vipv-accent);font-weight:600;margin-bottom:10px}
.vip-operators .op-danger{color:#d15353}
@media(max-width:600px){.vip-operators .op-row{padding:12px;gap:8px;flex-wrap:wrap}.vip-operators .op-person{flex-basis:70%}.vip-operators .op-badges{padding-left:54px}.vip-operators .op-body{padding:0 12px 12px}.vip-operators .op-grid{grid-template-columns:1fr}.vip-operators input.form-control,.vip-operators select{font-size:16px}.vip-operators .op-dialog{padding:16px}.vip-operators .op-toolbar h2{font-size:17px}}
</style>
<div class="vip-operators">
<?php if($error):?><p class="alert alert-danger" role="alert"><?=$e($error)?></p><?php elseif(isset($_GET['saved'])):?><p class="alert-success" role="status">Изменения сохранены.</p><?php endif;?>
<div class="op-toolbar"><div><h2>Команда поддержки</h2><div class="op-muted">Учётных записей: <?=count($rows)?></div></div><button type="button" class="btn btn-primary op-icon" id="op-create"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 5v14M5 12h14"/></svg>Добавить оператора</button></div>
<dialog class="op-dialog" id="op-create-dialog" aria-labelledby="op-create-title"><div class="op-heading"><h3 id="op-create-title">Новый оператор</h3><button type="button" class="btn" data-op-close aria-label="Закрыть">×</button></div><form method="post" action="<?=$e($url)?>">
<input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="create">
<div class="op-grid">
<label>Логин<input class="form-control" name="username" required minlength="3" maxlength="50" autocomplete="off"></label>
<label>Имя<input class="form-control" name="name" required maxlength="50"></label>
<label>Группа прав<select name="group" required><option value="">Выбери группу</option><?php foreach($groups as $g):?><option value="<?=(int)$g['id']?>"><?=$e($g['name'])?></option><?php endforeach;?></select></label>
<label>Пароль<input class="form-control" type="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password"></label>
<label>Повтори пароль<input class="form-control" type="password" name="repeat" required minlength="8" maxlength="72" autocomplete="new-password"></label>
</div><details class="op-optional"><summary>Дополнительные данные</summary><div class="op-grid"><label>Фамилия<input class="form-control" name="surname" maxlength="50"></label><label>Имя в переписке<input class="form-control" name="chat_nickname" maxlength="50"></label><label>Email<input class="form-control" name="email" type="email" maxlength="100"></label></div></details><label class="op-check"><input type="checkbox" name="all_departments" value="1"> Доступ ко всем отделам</label>
<p class="op-muted">Выбери группу прав оператора. Отдельные отделы можно назначить в расширенном режиме.</p>
<div class="op-actions"><button type="button" class="btn" data-op-close>Отмена</button><button class="btn btn-primary">Создать</button></div></form></dialog>
<div class="op-list">
<?php foreach($rows as $op):$id=(int)$op['id'];$b=$bindings[$id]??[];?>
<div class="op-entry"><details><summary class="op-row"><div class="op-person"><span class="op-avatar"><?=$e(mb_strtoupper(mb_substr(trim($op['name'])?:$op['username'],0,1)))?></span><div><div class="op-name"><?=$e(trim($op['name'].' '.$op['surname'])?:$op['username'])?></div><div class="op-muted"><?=$e($op['username'])?> · <?=$e(implode(', ',$members[$id]??[])?:'Нет группы')?></div></div></div><div class="op-badges"><span class="op-status <?=$id===1?'owner':($op['disabled']?'off':'on')?>"><?=$id===1?'Владелец':($op['disabled']?'Отключён':'Активен')?></span><span class="op-status <?=!empty($b['enabled'])&&!$op['disabled']?'on':'off'?>">Telegram: <?=!empty($b['enabled'])&&!$op['disabled']?'вкл.':'выкл.'?></span></div><svg class="op-chevron" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg></summary><div class="op-body">
<?php if($id===1):?><div><a class="btn" href="<?=$e(erLhcoreClassDesign::baseurl('user/portalprofile'))?>">Редактировать мой профиль</a></div><?php else:?>
<details><summary>Профиль и права</summary><form method="post"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="action" value="edit"><div class="op-grid">
<label>Имя<input class="form-control" name="name" required maxlength="50" value="<?=$e($op['name'])?>"></label><label>Фамилия<input class="form-control" name="surname" maxlength="50" value="<?=$e($op['surname'])?>"></label><label>Имя в переписке<input class="form-control" name="chat_nickname" maxlength="50" value="<?=$e($op['chat_nickname'])?>"></label>
<label>Группа прав<select name="group"><option value="">Не менять группы</option><?php foreach($groups as $g):?><option value="<?=(int)$g['id']?>"><?=$e($g['name'])?></option><?php endforeach;?></select></label></div><small>Выбор новой группы заменит все прежние группы.</small><button class="btn btn-primary">Сохранить профиль</button></form></details>
<details><summary>Сменить пароль</summary><form method="post"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="password"><input type="hidden" name="id" value="<?=$id?>"><div class="op-grid"><label>Новый пароль<input class="form-control" type="password" name="password" required minlength="8" maxlength="72" autocomplete="new-password"></label><label>Повтори пароль<input class="form-control" type="password" name="repeat" required minlength="8" maxlength="72" autocomplete="new-password"></label></div><button class="btn btn-primary">Сохранить пароль</button></form></details>
<form method="post"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?=$id?>"><button class="btn <?=$op['disabled']?'':'op-danger'?>"><?=$op['disabled']?'Включить учётную запись':'Отключить учётную запись'?></button></form>
<?php endif;?>
<details><summary>Telegram · <?=!empty($b['enabled'])?'ответы разрешены':'ответы выключены'?></summary><form method="post"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="telegram"><input type="hidden" name="id" value="<?=$id?>"><p class="op-muted">Числовой ID Telegram. Пустое поле удаляет привязку. Ответы доступны в рамках прав оператора. Участники общей темы видят все уведомления.</p><label>Telegram ID<input class="form-control" name="telegram_id" inputmode="numeric" pattern="[0-9]+" maxlength="16" value="<?=$e($b['telegram_id']??'')?>"></label><label class="op-check"><input type="checkbox" name="reply_enabled" value="1" <?=!empty($b['enabled'])?'checked':''?> <?=$op['disabled']?'disabled':''?>> Разрешить ответы</label><button class="btn btn-primary">Сохранить Telegram</button></form></details></div></details></div>
<?php endforeach;?>
</div></div>
<script>(function(){const dialog=document.getElementById('op-create-dialog'),button=document.getElementById('op-create');button.addEventListener('click',()=>dialog.showModal());dialog.querySelectorAll('[data-op-close]').forEach(b=>b.addEventListener('click',()=>dialog.close()));dialog.addEventListener('close',()=>button.focus());})();</script>
<?php
$Result['body_class']='vipv-operators-page';$Result['content']=ob_get_clean();$Result['path']=[['title'=>'Операторы']];
