<?php
if (!$currentUser->isLogged() || (int)$currentUser->getUserID()!==1 || !$currentUser->hasAccessTo('lhuser','selfedit')) {http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
require_once __DIR__.'/../../lib/vipv/support.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit('Read only');}
try{$panels=vipvSupportGet('/internal/v1/panels')['panels']??[];$error='';}catch(Throwable $ex){$panels=[];$error='Связь с Vpanel недоступна.';}
ob_start();?>
<div class="card"><h2>Интеграция Vpanel</h2><p>Панели Remnawave, токены API и метрики настраиваются только в Vpanel. Повторное добавление не требуется.</p><?php if($error):?><p class="alert alert-danger"><?=$e($error)?></p><?php else:?><p>Связь с Vpanel установлена.</p><?php foreach($panels as $panel):?><p><?=$e($panel['name'])?></p><?php endforeach;?><?php endif;?></div>
<?php
$Result['body_class']='vipv-settings-page';$Result['content']=ob_get_clean();$Result['path']=[['title'=>'Настройки']];
