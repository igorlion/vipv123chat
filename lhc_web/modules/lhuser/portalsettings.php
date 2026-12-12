<?php
if (!$currentUser->isLogged() || (int)$currentUser->getUserID()!==1 || !$currentUser->hasAccessTo('lhuser','selfedit')) {http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
require_once __DIR__.'/../../lib/vipv/support.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
require_once __DIR__.'/../../lib/vipv/accounts.php';
require_once __DIR__.'/../../lib/vipv/telegram-support.php';
require_once __DIR__.'/../../lib/vipv/telegram-replies.php';
$operators=[];
$tgError='';$tgNotice='';$tg=null;$pending=0;
try{
    $db=portalDb();
    $tg=vipvTelegramConfig($db);
    vipvTelegramOperatorsSchema($db);
    $operators=$db->query('SELECT u.id,u.username,u.name,u.surname,u.disabled,t.telegram_id,t.enabled FROM lh_users u LEFT JOIN vipv_telegram_operators t ON t.operator_id=u.id ORDER BY u.id')->fetchAll(PDO::FETCH_ASSOC);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!is_string($_POST['csfr_token']??null)||!$currentUser->validateCSFRToken($_POST['csfr_token'])){http_response_code(403);exit('Invalid CSRF token');}
        $action=$_POST['telegram_action']??'';
        if($action==='save'){
            vipvTelegramSave($db,($_POST['enabled']??'')==='1');
            $_SESSION['vipv_tg_notice']='Настройки Telegram сохранены.';
        }elseif($action==='operator'){
            $id=filter_var($_POST['operator_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if(!$id||!is_string($_POST['telegram_id']??null))throw new DomainException('Проверь данные администратора.');
            vipvTelegramOperatorSave($db,$id,trim($_POST['telegram_id']),($_POST['reply_enabled']??'')==='1');
            $_SESSION['vipv_tg_notice']='Привязка администратора сохранена.';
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
<p class="text-muted">Новые сообщения клиентов приходят в тему «Техподдержка». Привязанные администраторы могут отвечать через Telegram.</p>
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
<div class="card"><h2>Telegram · администраторы</h2>
<p class="text-muted">Укажи уникальный числовой Telegram ID для каждой учётной записи. Пустое поле удаляет привязку. Разрешение действует только вместе с текущими правами на обращение. В общей теме все участники видят уведомления, поэтому добавляй только доверенных сотрудников.</p>
<?php foreach($operators as $op):?>
<form method="post" style="display:flex;flex-wrap:wrap;align-items:end;gap:12px;padding:12px 0;border-bottom:1px solid var(--bs-border-color)">
<input type="hidden" name="csfr_token" value="<?=$e($currentUser->getCSFRToken())?>">
<input type="hidden" name="telegram_action" value="operator">
<input type="hidden" name="operator_id" value="<?=(int)$op['id']?>">
<div style="flex:1;min-width:140px"><strong><?=$e(trim($op['name'].' '.$op['surname'])?:$op['username'])?></strong><div class="text-muted"><?=$e($op['username'])?> · #<?=(int)$op['id']?><?=(int)$op['disabled']?' · Отключён':''?></div></div>
<div style="flex:1;min-width:150px"><label for="tg-op-<?=(int)$op['id']?>">Telegram ID</label><input id="tg-op-<?=(int)$op['id']?>" name="telegram_id" class="form-control" inputmode="numeric" pattern="[0-9]+" maxlength="16" value="<?=$e($op['telegram_id']??'')?>"></div>
<label style="align-self:center"><input type="checkbox" name="reply_enabled" value="1" <?=!empty($op['enabled'])?'checked':''?> <?=(int)$op['disabled']?'disabled':''?>> Разрешить ответы</label>
<button class="btn btn-primary" type="submit">Сохранить</button>
</form>
<?php endforeach;?>
</div>
<?php
$Result['body_class']='vipv-settings-page';$Result['content']=ob_get_clean();$Result['path']=[['title'=>'Настройки']];
