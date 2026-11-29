<?php
if (!$currentUser->isLogged() || (int)$currentUser->getUserID()!==1 || !$currentUser->hasAccessTo('lhuser','selfedit')) {http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
$user=$currentUser->getUserData(true);
if((int)$user->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
$e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('user/portalprofile');
$tab=is_string($_GET['tab']??null)&&in_array($_GET['tab'],['profile','password','notifications'],true)?$_GET['tab']:'profile';
$errors=[];
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!is_string($_POST['csfr_token']??null)||!$currentUser->validateCSFRToken($_POST['csfr_token'])){http_response_code(403);exit('Invalid CSRF token');}
    if($tab!=='password'){http_response_code(400);exit;}
    try{
        foreach(['OldPassword','NewPassword','NewPassword1'] as $key)if(!is_string($_POST[$key]??null)||strlen($_POST[$key])>72)throw new DomainException('Проверьте пароль.');
        if(!password_verify($_POST['OldPassword'],$user->password))throw new DomainException('Текущий пароль неверен.');
        if(strlen($_POST['NewPassword'])<8||$_POST['NewPassword']!==$_POST['NewPassword1'])throw new DomainException('Новый пароль должен содержать не менее 8 символов. Пароли должны совпадать.');
        $errors=erLhcoreClassUserValidator::validatePasswordChange($user,[]);
        if(count($errors)===0){
            $user->updateThis();
            erLhcoreClassModelUserSession::revokeForUser($user->id);
            erLhcoreClassModelForgotPassword::deleteHash($user->id);
            $currentUser->refreshSessionPasswordHash($user);
            $_SESSION['vipv_profile_saved']=true;
            header('Location: '.$url.'?tab=password',true,303);exit;
        }
    }catch(DomainException $ex){$errors=[$ex->getMessage()];}
    catch(Throwable $ex){error_log('vipv profile: '.get_class($ex));$errors=['Не удалось завершить изменение. Проверьте вход с новым паролем перед повтором.'];}
}
ob_start();
?>
<style>
.vip-profile-page{max-width:760px;width:100%;margin:0 auto}.vip-profile-page .profile-tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:22px}.profile-tabs a.active{background:var(--vipv-selected);color:var(--vipv-accent)}.vip-profile-page .profile-fields{display:grid;gap:16px}.vip-profile-page .profile-field{padding-bottom:14px;border-bottom:1px solid var(--vipv-line)}.vip-profile-page .profile-field:last-child{border:0;padding-bottom:0}.vip-profile-page .profile-field small{display:block;color:var(--vipv-muted)}.vip-profile-page .profile-form{max-width:440px;display:grid;gap:16px}.vip-profile-page .profile-form button{justify-self:start}.vip-profile-page .pref-row{display:flex;gap:16px;align-items:center;justify-content:space-between;padding:16px 0;border-bottom:1px solid var(--vipv-line)}.vip-profile-page .pref-row:last-child{border:0}.vip-profile-page .pref-row small{display:block;color:var(--vipv-muted)}.vip-profile-page .pref-row input{width:19px;height:19px;accent-color:#1765ed}
</style>
<div class="vip-profile-page"><nav class="profile-tabs"><?php foreach(['profile'=>'Мой профиль','password'=>'Пароль','notifications'=>'Уведомления'] as $key=>$title):?><a class="btn <?=$tab===$key?'active':''?>" href="<?=$e($url.'?tab='.$key)?>"><?=$e($title)?></a><?php endforeach;?></nav>
<?php if($tab==='profile'):?>
<div class="card"><h2>Мой профиль</h2><div class="profile-fields">
<div class="profile-field"><small>Имя</small><strong><?=$e(trim($user->name.' '.$user->surname)?:'Не указано')?></strong></div>
<div class="profile-field"><small>Логин</small><strong><?=$e($user->username)?></strong></div>
<div class="profile-field"><small>Email</small><strong><?=$e($user->email?:'Не указан')?></strong></div>
<div class="profile-field"><small>Роль</small><strong>Администратор</strong></div></div></div>
<?php elseif($tab==='password'):?>
<div class="card"><h2>Сменить пароль</h2>
<?php if(!empty($_SESSION['vipv_profile_saved'])):unset($_SESSION['vipv_profile_saved']);?><p class="alert-success" role="status">Пароль изменён.</p><?php endif;?>
<?php foreach($errors as $err):?><p class="alert alert-danger" role="alert"><?=$e($err)?></p><?php endforeach;?>
<form class="profile-form" method="post" action="<?=$e($url.'?tab=password')?>"><input type="hidden" name="csfr_token" value="<?=$e($currentUser->getCSFRToken())?>">
<div><label for="old-password">Текущий пароль</label><input id="old-password" class="form-control" type="password" name="OldPassword" required maxlength="72" autocomplete="current-password"></div>
<div><label for="new-password">Новый пароль</label><input id="new-password" class="form-control" type="password" name="NewPassword" required minlength="8" maxlength="72" autocomplete="new-password"></div>
<div><label for="repeat-password">Повтори новый пароль</label><input id="repeat-password" class="form-control" type="password" name="NewPassword1" required minlength="8" maxlength="72" autocomplete="new-password"></div><button class="btn btn-primary">Сохранить пароль</button></form></div>
<?php else:?>
<div class="card"><h2>Уведомления</h2><div class="pref-row"><div><strong>Звук новых сообщений</strong><small>Звуковой сигнал в открытых обращениях.</small></div><input id="pref-sound" type="checkbox" aria-label="Звук новых сообщений"></div><div class="pref-row"><div><strong>Уведомления браузера</strong><small>Новые сообщения, когда открытый экран обращений не в фокусе.</small></div><input id="pref-notify" type="checkbox" aria-label="Уведомления браузера"></div><p class="text-muted small" id="pref-status" role="status">Настройки сохраняются в этом браузере. При закрытом приложении уведомления пока не приходят.</p></div>
<script>(function(){const sound=document.getElementById('pref-sound'),notify=document.getElementById('pref-notify'),status=document.getElementById('pref-status');function get(k){try{return localStorage.getItem(k)==='on'}catch(e){return false}}function save(k,v){try{localStorage.setItem(k,v?'on':'off');return true}catch(e){status.textContent='Браузер не разрешает сохранить настройку.';return false}}sound.checked=get('vipv-admin-sound');sound.addEventListener('change',()=>{if(save('vipv-admin-sound',sound.checked))status.textContent=sound.checked?'Звук включён. В обращениях браузер может потребовать нажатие для активации.':'Звук выключен.'});const supported='Notification' in window&&window.isSecureContext;notify.disabled=!supported;notify.checked=supported&&Notification.permission==='granted'&&get('vipv-admin-notify');if(!supported)status.textContent='Уведомления недоступны в этом браузере.';notify.addEventListener('change',async()=>{if(!notify.checked){save('vipv-admin-notify',false);status.textContent='Уведомления выключены.';return}try{const granted=await Notification.requestPermission()==='granted';notify.checked=granted;save('vipv-admin-notify',granted);status.textContent=granted?'Уведомления включены.':'Разрешите уведомления в настройках браузера.'}catch(e){notify.checked=false;status.textContent='Не удалось включить уведомления.'}})})();</script>
<?php endif;?></div>
<?php
$Result['body_class']='vipv-profile-page';
$Result['content']=ob_get_clean();
$Result['path']=[['title'=>'Мой аккаунт']];
