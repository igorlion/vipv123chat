<?php
if(!$currentUser->isLogged()||(int)$currentUser->getUserID()!==1||!$currentUser->hasAccessTo('lhuser','selfedit')){http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
require_once __DIR__.'/../../lib/vipv/support.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
try{$snapshot=vipvSupportGet('/internal/v1/infrastructure');$error='';}catch(Throwable $ex){$snapshot=null;$error='Мониторинг Vpanel недоступен.';}
if(isset($_GET['events'])){
    header('Content-Type: application/json; charset=utf-8');
    if(!$snapshot){http_response_code(503);echo '{"error":"unavailable"}';exit;}
    echo json_encode($snapshot['summary'],JSON_THROW_ON_ERROR);exit;
}
ob_start();
?>
<div id="infra-events"><h2>Инфраструктура Vpanel</h2><p class="text-muted">Данные мониторинга поступают из Vpanel. Настройка панелей и порогов выполняется только там.</p>
<?php if($error):?><p class="alert alert-danger"><?=$e($error)?></p><?php else:?>
<p><?=!empty($snapshot['summary']['stale'])?'Данные мониторинга устарели.':'Активных событий: '.(int)($snapshot['summary']['active']??0)?></p>
<?php foreach($snapshot['panels']??[] as $panel):?><div class="card"><h2><?=$e($panel['name'])?></h2><p>API: <?=$e($panel['status'])?> · Метрики: <?=$e($panel['metrics_status'])?></p><div class="table-responsive"><table class="table"><thead><tr><th>Нода</th><th>Статус</th><th>Онлайн</th><th>Load/vCPU</th><th>RAM %</th></tr></thead><tbody><?php foreach($panel['nodes']??[] as $n):?><tr><td><?=$e($n['name'])?></td><td><?=$e($n['status'])?></td><td><?=$e($n['online']??'—')?></td><td><?=$e(isset($n['load_ratio'])?round($n['load_ratio'],2):'—')?></td><td><?=$e(isset($n['ram_percent'])?round($n['ram_percent'],1):'—')?></td></tr><?php endforeach;?></tbody></table></div></div><?php endforeach;?>
<div class="card"><h2>Активные события</h2><?php foreach($snapshot['incidents']??[] as $event):?><p><?=$e($event['name'])?> · <?=$e($event['kind'])?></p><?php endforeach;?><?php if(empty($snapshot['incidents'])):?><p>Нет активных событий.</p><?php endif;?></div>
<?php endif;?><button class="btn" onclick="location.reload()">Обновить</button></div>
<?php
$Result['body_class']='vipv-infrastructure-page';$Result['content']=ob_get_clean();$Result['path']=[['title'=>'Инфраструктура']];
