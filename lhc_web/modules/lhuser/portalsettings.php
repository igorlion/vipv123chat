<?php
if (!$currentUser->isLogged() || (int)$currentUser->getUserID()!==1 || !$currentUser->hasAccessTo('lhuser','selfedit')) {http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
require_once __DIR__.'/../../lib/vipv/support.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
require_once __DIR__.'/../../lib/vipv/accounts.php';
require_once __DIR__.'/../../lib/vipv/telegram-support.php';
$tgError='';$tgNotice='';$tg=null;$pending=0;
try{
    $db=portalDb();
    $tg=vipvTelegramConfig($db);
    if($_SERVER['REQUEST_METHOD']==='POST'){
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
<?php
$Result['body_class']='vipv-settings-page';$Result['content']=ob_get_clean();$Result['path']=[['title'=>'Настройки']];
