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
            $token=is_string($_POST['bot_token']??null)?trim($_POST['bot_token']):'';
            $chat=is_string($_POST['chat_id']??null)?trim($_POST['chat_id']):'';
            vipvTelegramSave($db,($_POST['enabled']??'')==='1',$token,$chat);
            $_SESSION['vipv_tg_notice']='Настройки Telegram сохранены.';
        }elseif($action==='test'){
            vipvTelegramSend(vipvTelegramToken($tg),$tg['chat_id'],'vipv123chat: тестовое уведомление техподдержки.');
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
<p class="text-muted">Новые сообщения клиентов будут приходить в личный чат с ботом. Ответить можно по кнопке «Открыть обращение».</p>
<?php if($tgError):?><p class="alert alert-danger" role="alert"><?=$e($tgError)?></p><?php endif;?>
<?php if($tgNotice):?><p class="alert-success" role="status"><?=$e($tgNotice)?></p><?php endif;?>
<?php if($tg!==null):?>
<p>Доставка: <strong><?=(int)$tg['enabled']?'Включена':'Выключена'?></strong> · Сборщик: <strong><?=time()-(int)$tg['heartbeat']<45?'На связи':'Не запущен или недоступен'?></strong> · В очереди: <?=$pending?></p>
<?php if($tg['last_error']!==''):?><p class="alert alert-danger"><?=$e($tg['last_error'])?></p><?php endif;?>
<form method="post" style="display:grid;gap:14px;max-width:480px">
<input type="hidden" name="csfr_token" value="<?=$e($currentUser->getCSFRToken())?>">
<input type="hidden" name="telegram_action" value="save">
<div><label for="tg-token">Токен бота</label><input id="tg-token" name="bot_token" type="password" maxlength="160" class="form-control" autocomplete="new-password" placeholder="<?=$tg['token_secret']?'Токен сохранён — оставь пустым':'Токен из BotFather'?>"></div>
<div><label for="tg-chat">Твой Telegram Chat ID</label><input id="tg-chat" name="chat_id" inputmode="numeric" pattern="[0-9]+" maxlength="19" class="form-control" value="<?=$e($tg['chat_id'])?>"></div>
<label><input name="enabled" type="checkbox" value="1" <?=(int)$tg['enabled']?'checked':''?>> Включить уведомления</label>
<small class="text-muted">Сначала нажми Start в Telegram-боте. При сохранении включённой интеграции будет отправлено тестовое сообщение. Сохранение заменяет настройки и очищает очередь старых уведомлений. Текст сообщений будет передаваться Telegram; изображения и ссылки с секретами вложений не отправляются.</small>
<button class="btn btn-primary" type="submit">Сохранить настройки</button>
</form>
<?php if($tg['token_secret']&&$tg['chat_id']):?><form method="post" style="margin-top:12px"><input type="hidden" name="csfr_token" value="<?=$e($currentUser->getCSFRToken())?>"><button class="btn" name="telegram_action" value="test">Отправить тестовое сообщение</button></form><?php endif;?>
<?php endif;?></div>
<?php
$Result['body_class']='vipv-settings-page';$Result['content']=ob_get_clean();$Result['path']=[['title'=>'Настройки']];
