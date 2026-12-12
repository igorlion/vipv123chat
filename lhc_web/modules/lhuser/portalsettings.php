<?php
if (!$currentUser->isLogged() || (int)$currentUser->getUserID()!==1 || !$currentUser->hasAccessTo('lhuser','selfedit')) {http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
require_once __DIR__.'/../../lib/vipv/support.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
require_once __DIR__.'/../../lib/vipv/accounts.php';
require_once __DIR__.'/../../lib/vipv/telegram-support.php';
require_once __DIR__.'/../../lib/vipv/mail.php';
$mailError='';$mailNotice='';$mail=null;
try{
    $mailDb=portalDb();
    $mail=vipvMailConfig($mailDb);
    if($_SERVER['REQUEST_METHOD']==='POST'&&isset($_POST['mail_action'])){
        if(!is_string($_POST['csfr_token']??null)||!$currentUser->validateCSFRToken($_POST['csfr_token'])){http_response_code(403);exit('Invalid CSRF token');}
        if($_POST['mail_action']==='save'){
            vipvMailSave($mailDb,$_POST);
            $_SESSION['vipv_mail_notice']='Настройки SMTP сохранены. Отправьте тестовое письмо.';
        }elseif($_POST['mail_action']==='test'){
            if(time()-(int)($_SESSION['vipv_mail_test_at']??0)<30)throw new DomainException('Повторите через 30 секунд.');
            $_SESSION['vipv_mail_test_at']=time();
            $recipient=vipvMailAddress(trim(is_string($_POST['test_recipient']??null)?$_POST['test_recipient']:''));
            vipvMailSend($mail,$recipient,'Проверка VIPV123','Это тестовое письмо службы поддержки VIPV123. SMTP работает.');
            $q=$mailDb->prepare('UPDATE vipv_mail_settings SET tested_at=? WHERE id=1 AND smtp_secret=? AND login=? AND sender=? AND sender_name=?');
            $q->execute([time(),$mail['smtp_secret'],$mail['login'],$mail['sender'],$mail['sender_name']]);
            $_SESSION['vipv_mail_notice']='SMTP принял письмо. Проверьте входящие и папку «Спам».';
        }else{http_response_code(400);exit;}
        header('Location: '.erLhcoreClassDesign::baseurl('user/portalsettings').'#email',true,303);exit;
    }
    if(isset($_SESSION['vipv_mail_notice'])){$mailNotice=(string)$_SESSION['vipv_mail_notice'];unset($_SESSION['vipv_mail_notice']);}
}catch(Throwable $ex){$mailError=$ex instanceof DomainException?$ex->getMessage():'Не удалось обработать настройки почты.';}
$tgError='';$tgNotice='';$tg=null;$pending=0;
try{
    $db=portalDb();
    $tg=vipvTelegramConfig($db);
    if($_SERVER['REQUEST_METHOD']==='POST'&&!isset($_POST['mail_action'])){
        if(!is_string($_POST['csfr_token']??null)||!$currentUser->validateCSFRToken($_POST['csfr_token'])){http_response_code(403);exit('Invalid CSRF token');}
        $action=$_POST['telegram_action']??'';
        if($action==='save'){
            vipvTelegramSave($db,($_POST['enabled']??'')==='1');
            $_SESSION['vipv_tg_notice']='Настройки Telegram сохранены.';
        }elseif($action==='test'){
            vipvTelegramRelay(['test'=>true]);
            $_SESSION['vipv_tg_notice']='Тестовое сообщение отправлено.';
        }else{http_response_code(400);exit;}
        header('Location: '.erLhcoreClassDesign::baseurl('user/portalsettings'),true,303);exit;
    }
    if(isset($_SESSION['vipv_tg_notice'])){$tgNotice=(string)$_SESSION['vipv_tg_notice'];unset($_SESSION['vipv_tg_notice']);}
}catch(Throwable $ex){$tgError=$ex instanceof DomainException?$ex->getMessage():'Не удалось обработать настройки Telegram.';}
if($tg!==null)try{$pending=(int)$db->query('SELECT COUNT(*) FROM vipv_telegram_outbox')->fetchColumn();}catch(Throwable $ex){}

try{$panels=vipvSupportGet('/internal/v1/panels')['panels']??[];$error='';}catch(Throwable $ex){$panels=[];$error='Связь с Vpanel недоступна.';}
ob_start();?>
<div class="card"><h2>Интеграция Vpanel</h2><p>Панели Remnawave, токены API и метрики настраиваются только в Vpanel. Повторное добавление не требуется.</p><?php if($error):?><p class="alert alert-danger"><?=$e($error)?></p><?php else:?><p>Связь с Vpanel установлена.</p><?php foreach($panels as $panel):?><p><?=$e($panel['name'])?></p><?php endforeach;?><?php endif;?></div>
<div class="card"><h2>Telegram · уведомления техподдержки</h2>
<p class="text-muted">Новые сообщения клиентов приходят в тему «Техподдержка». Персональные разрешения и Telegram ID настраиваются в разделе «Операторы».</p>
<?php if($tgError):?><p class="alert alert-danger" role="alert"><?=$e($tgError)?></p><?php endif;?>
<?php if($tgNotice):?><p class="alert-success" role="status"><?=$e($tgNotice)?></p><?php endif;?>
<?php if($tg!==null):?>
<p>Доставка: <strong><?=(int)$tg['enabled']?'Включена':'Выключена'?></strong> · Сборщик: <strong><?=time()-(int)$tg['heartbeat']<45?'На связи':'Не запущен или недоступен'?></strong> · В очереди: <?=$pending?></p>
<?php if($tg['last_error']!==''):?><p class="alert alert-danger"><?=$e($tg['last_error'])?></p><?php endif;?>
<form method="post" style="display:grid;gap:14px;max-width:480px">
<input type="hidden" name="csfr_token" value="<?=$e($currentUser->getCSFRToken())?>">
<input type="hidden" name="telegram_action" value="save">
<label><input name="enabled" type="checkbox" value="1" <?=(int)$tg['enabled']?'checked':''?>> Включить уведомления</label>
<small class="text-muted">Бот, прокси и тема настраиваются в Vpanel → Серверы → Telegram. При включении будет отправлено тестовое сообщение. Сохранение заменяет настройки и очищает очередь старых уведомлений. Текст сообщений будет передаваться Telegram; изображения и ссылки с секретами вложений не отправляются.</small>
<button class="btn btn-primary" type="submit">Сохранить настройки</button>
</form>
<?php if((int)$tg['enabled']):?><form method="post" style="margin-top:12px"><input type="hidden" name="csfr_token" value="<?=$e($currentUser->getCSFRToken())?>"><button class="btn" name="telegram_action" value="test">Отправить тестовое сообщение</button></form><?php endif;?>
<?php endif;?></div>
<div class="card" id="email"><h2>Электронная почта · SMTP</h2>
<p class="text-muted">Отправка писем через iCloud Mail. Настройки доступны только владельцу. Вход клиентов по email пока не включён.</p>
<?php if($mailError):?><p class="alert alert-danger" role="alert"><?=$e($mailError)?></p><?php endif;?>
<?php if($mailNotice):?><p class="alert alert-success" role="status"><?=$e($mailNotice)?></p><?php endif;?>
<?php if($mail!==null):?>
<p>SMTP: <strong>smtp.mail.me.com:587 · STARTTLS</strong></p>
<p>Статус: <strong><?=empty($mail['smtp_secret'])?'Не настроено':((int)$mail['tested_at']?'SMTP принял тестовое письмо':'Настроено, требуется тест')?></strong></p>
<form method="post" style="display:grid;gap:12px;max-width:480px" autocomplete="off">
<input type="hidden" name="csfr_token" value="<?=$e($currentUser->getCSFRToken())?>">
<input type="hidden" name="mail_action" value="save">
<label>SMTP-логин (полный адрес iCloud)<input class="form-control" type="email" name="smtp_login" required maxlength="254" value="<?=$e($mail['login'])?>"></label>
<label>Пароль приложения Apple<input class="form-control" type="password" name="smtp_password" autocomplete="new-password" maxlength="256" placeholder="<?=empty($mail['smtp_secret'])?'Введите пароль приложения':'Сохранён — оставьте пустым, чтобы не менять'?>" <?=empty($mail['smtp_secret'])?'required':''?>></label>
<label>Email отправителя<input class="form-control" type="email" name="smtp_sender" required maxlength="254" value="<?=$e($mail['sender'])?>"></label>
<label>Имя отправителя<input class="form-control" name="smtp_name" required maxlength="80" value="<?=$e($mail['sender_name'])?>"></label>
<button class="btn btn-primary">Сохранить SMTP</button></form>
<?php if(!empty($mail['smtp_secret'])):?>
<form method="post" style="display:grid;gap:10px;max-width:480px;margin-top:20px">
<input type="hidden" name="csfr_token" value="<?=$e($currentUser->getCSFRToken())?>">
<input type="hidden" name="mail_action" value="test">
<label>Куда отправить тестовое письмо<input class="form-control" type="email" name="test_recipient" required maxlength="254" placeholder="Email получателя"></label>
<button class="btn">Отправить тестовое письмо</button></form>
<?php endif;endif;?></div>
<?php
$Result['body_class']='vipv-settings-page';$Result['content']=ob_get_clean();$Result['path']=[['title'=>'Настройки']];
