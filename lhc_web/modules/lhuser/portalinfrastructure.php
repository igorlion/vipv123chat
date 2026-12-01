<?php
if(!$currentUser->isLogged()||(int)$currentUser->getUserID()!==1||!$currentUser->hasAccessTo('lhuser','selfedit')){http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
require_once __DIR__.'/../../lib/vipv/accounts.php';
require_once __DIR__.'/../../lib/vipv/remnawave.php';
require_once __DIR__.'/../../lib/vipv/rw-history.php';
require_once __DIR__.'/../../lib/vipv/rw-events.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('user/portalinfrastructure');
$panels=[];$error='';
try{$db=portalDb();$panels=$db->query('SELECT * FROM vipv_rw_panels ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $ex){$error='Добавьте панель в настройках.';}
if(isset($_GET['events'])){
    header('Content-Type: application/json; charset=utf-8');
    try{
        $summary=vipvEventSummary($db);
        if($_GET['events']==='summary'){echo json_encode($summary,JSON_THROW_ON_ERROR);exit;}
        $id=($_GET['panel']??'all')==='all'?null:filter_var($_GET['panel'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($id===false)throw new DomainException('Недопустимая панель.');
        $q=$db->prepare('SELECT e.id,e.panel_id,p.name AS panel_name,e.node_uuid,e.node_name,e.kind,e.started_at,e.ended_at,e.last_seen,e.detail FROM vipv_rw_events e JOIN vipv_rw_panels p ON p.id=e.panel_id'.($id===null?'':' WHERE e.panel_id=?').' ORDER BY e.ended_at IS NOT NULL,e.started_at DESC LIMIT 200');
        $q->execute($id===null?[]:[$id]);$events=$q->fetchAll(PDO::FETCH_ASSOC);
        $q=$db->query('SELECT panel_id,node_uuid,load_ratio,ram_percent,delay_seconds FROM vipv_rw_thresholds');
        echo json_encode(['summary'=>$summary,'events'=>$events,'thresholds'=>$q->fetchAll(PDO::FETCH_ASSOC)],JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    }catch(Throwable $ex){http_response_code(503);echo '{"error":"Журнал пока недоступен"}';}
    exit;
}
if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['action']??'')==='threshold'){
    header('Content-Type: application/json; charset=utf-8');
    try{
        if(!is_string($_POST['csfr_token']??null)||!$currentUser->validateCSFRToken($_POST['csfr_token'])){http_response_code(403);echo '{"error":"CSRF"}';exit;}
        $id=filter_var($_POST['panel']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $uuid=is_string($_POST['node']??null)?strtolower($_POST['node']):'';
        $ratio=filter_var($_POST['load_ratio']??null,FILTER_VALIDATE_FLOAT);
        $ram=filter_var($_POST['ram_percent']??null,FILTER_VALIDATE_FLOAT);
        $delay=filter_var($_POST['delay_seconds']??null,FILTER_VALIDATE_INT);
        $allowed=false;foreach($panels as $p)if((int)$p['id']===$id)$allowed=true;
        if(!$allowed||!preg_match('/^[a-f0-9-]{36}$/D',$uuid)||$ratio===false||$ratio<0.25||$ratio>20||$ram===false||$ram<50||$ram>99||$delay===false||$delay<60||$delay>1800)throw new DomainException('Проверьте диапазоны порогов.');
        $db->prepare('INSERT INTO vipv_rw_thresholds(panel_id,node_uuid,load_ratio,ram_percent,delay_seconds) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE load_ratio=VALUES(load_ratio),ram_percent=VALUES(ram_percent),delay_seconds=VALUES(delay_seconds)')->execute([$id,$uuid,$ratio,$ram,$delay]);
        echo '{"ok":true}';
    }catch(DomainException $ex){http_response_code(400);echo json_encode(['error'=>$ex->getMessage()]);}
    catch(Throwable $ex){http_response_code(503);echo '{"error":"Не удалось сохранить пороги"}';}
    exit;
}
if(isset($_GET['history'])){
    header('Content-Type: application/json; charset=utf-8');
    $id=filter_var($_GET['panel']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $uuid=is_string($_GET['node']??null)?strtolower($_GET['node']):'';
    $hours=filter_var($_GET['hours']??1,FILTER_VALIDATE_INT);
    $allowed=false;foreach($panels as $p)if((int)$p['id']===$id&&!empty($p['metrics_secret']))$allowed=true;
    if(!$allowed||!in_array($hours,[1,6,24,168],true)||!preg_match('/^[a-f0-9-]{36}$/D',$uuid)){http_response_code(400);echo '{"error":"Недопустимый запрос"}';exit;}
    session_write_close();
    $anchor=filter_var($_GET['anchor']??time(),FILTER_VALIDATE_INT);
    if($anchor===false||abs(time()-$anchor)>300)$anchor=time();
    try{echo json_encode(['points'=>vipvHistoryRead($db,$id,$uuid,$hours,$anchor)],JSON_THROW_ON_ERROR);}
    catch(Throwable $ex){http_response_code(503);echo '{"error":"История пока недоступна"}';}
    exit;
}
if(isset($_GET['data'])){
    header('Content-Type: application/json; charset=utf-8');
    $id=filter_var($_GET['panel']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $panel=null;foreach($panels as $p)if((int)$p['id']===$id){$panel=$p;break;}
    if(!$panel){http_response_code(404);echo '{"error":"Панель не найдена"}';exit;}
    session_write_close();
    $out=['panel'=>(int)$id,'time'=>time(),'errors'=>[]];
    $scalar=static fn($v)=>is_scalar($v)?$v:null;
    $number=static fn($v)=>is_numeric($v)&&is_finite((float)$v)&&(float)$v>=0?(float)$v:null;
    // Remnawave returns rounded human-readable cumulative counters, not raw bytes.
    $counter=static function($v):?string{
        if(is_int($v)||is_float($v))return is_finite((float)$v)&&$v>=0?(string)$v:null;
        if(!is_string($v)||strlen($v)>64)return null;
        $v=trim($v);
        return preg_match('/\\A[0-9]+(?:\\.[0-9]+)?(?: (?:B|KiB|MiB|GiB|TiB|PiB|KB|MB|GB|TB|PB))?\\z/D',$v)?$v:null;
    };
    $list=static function(array $v,string $key):array{if(array_is_list($v))return $v;if(isset($v[$key])&&is_array($v[$key])&&array_is_list($v[$key]))return $v[$key];throw new DomainException('Неизвестный формат списка API.');};
    foreach(['nodes'=>'/api/nodes','hosts'=>'/api/hosts','metrics'=>'/api/system/nodes/metrics','stats'=>'/api/system/stats'] as $key=>$path){
        try{
            $raw=vipvPanelGet($panel,$path);
            if($key==='nodes'){
                $out[$key]=[];
                foreach($list($raw,'nodes') as $n){if(!is_array($n))continue;$out[$key][]=['uuid'=>$scalar($n['uuid']??null),'name'=>$scalar($n['name']??null),'country'=>$scalar($n['countryCode']??null),'connected'=>is_bool($n['isConnected']??null)?$n['isConnected']:null,'disabled'=>is_bool($n['isDisabled']??null)?$n['isDisabled']:null,'online'=>$number($n['usersOnline']??null),'traffic'=>$number($n['trafficUsedBytes']??null)];}
            }elseif($key==='hosts'){
                $out[$key]=[];
                foreach($list($raw,'hosts') as $h){if(!is_array($h))continue;$out[$key][]=['name'=>$scalar($h['remark']??null),'address'=>$scalar($h['address']??null),'port'=>$scalar($h['port']??null),'disabled'=>is_bool($h['isDisabled']??null)?$h['isDisabled']:null];}
            }elseif($key==='metrics'){
                $out[$key]=[];
                foreach($list($raw,'nodes') as $n){if(!is_array($n))continue;$m=['uuid'=>$scalar($n['nodeUuid']??null),'online'=>$number($n['usersOnline']??null),'inbounds'=>[],'outbounds'=>[]];foreach(['inbounds'=>'inboundsStats','outbounds'=>'outboundsStats'] as $dest=>$src){foreach(($n[$src]??[]) as $v){if(!is_array($v))continue;$m[$dest][]=['tag'=>$scalar($v['tag']??null),'upload'=>$counter($v['upload']??null),'download'=>$counter($v['download']??null)];}}$out[$key][]=$m;}
            }else{
                $out[$key]=['users'=>$number($raw['users']['totalUsers']??null),'online'=>$number($raw['onlineStats']['onlineNow']??null),'connections'=>$number($raw['nodes']['totalOnline']??null)];
            }
        }catch(Throwable $ex){$out['errors'][$key]=$ex instanceof DomainException?$ex->getMessage():'Не удалось получить данные API.';unset($out[$key]);}
    }
    if(!empty($panel['metrics_secret'])){
        try{
            $q=$db->prepare('SELECT sampled_at,attempted_at,payload,error_text FROM vipv_rw_snapshots WHERE panel_id=?');$q->execute([$id]);$cached=$q->fetch(PDO::FETCH_ASSOC);
            if(!$cached)throw new DomainException('Ожидание первого сбора метрик.');
            if((int)$cached['sampled_at']>0){
                $out['prometheus']=json_decode($cached['payload'],true,512,JSON_THROW_ON_ERROR);$out['metricsTime']=(int)$cached['sampled_at'];
            }
            if($cached['error_text']!=='')$out['errors']['prometheus']=$cached['error_text'];
            if(time()-(int)$cached['sampled_at']>90)$out['errors']['prometheus']='Расширенные метрики устарели. '.($out['errors']['prometheus']??'');
        }
        catch(Throwable $ex){$out['errors']['prometheus']=$ex instanceof DomainException?$ex->getMessage():'Не удалось получить расширенные метрики.';}
    }
    echo json_encode($out,JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);exit;
}
ob_start();
?>
<style>
.infra{max-width:1500px;margin:auto}.infra-top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:18px}.infra-top select{width:auto;min-width:180px}.infra-top #infra-status{margin-left:auto;font-size:12px;color:var(--vipv-muted)}.infra-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:18px}.infra .infra-kpi{margin:0;padding:16px}.infra-kpi span{display:block;color:var(--vipv-muted);font-size:13px}.infra-kpi strong{font-size:27px}.infra .infra-table{overflow:auto;padding:0}.infra-table h2{padding:16px 18px 0}.infra-table table{min-width:620px}.infra-state{display:inline-flex;gap:7px;align-items:center}.infra-state:before{content:"";width:8px;height:8px;border-radius:50%;background:var(--vipv-muted)}.infra-state.up:before{background:#159b62}.infra-state.down:before{background:#d95d68}.infra-errors{color:var(--vipv-muted);white-space:pre-line;font-size:13px}.infra-stale{color:#d99b36!important}.infra details summary{padding:8px;cursor:pointer}.infra small{color:var(--vipv-muted)}
.infra-node-link{background:none;border:0;color:inherit;text-decoration:underline;text-underline-offset:3px;cursor:pointer;padding:0;text-align:left}.infra-node-link:disabled{text-decoration:none;cursor:default}.infra-history{position:fixed;inset:0;margin:auto;width:min(1000px,94vw);max-height:90dvh;overflow:auto;background:var(--vipv-surface,#1e293b);color:inherit;border:1px solid var(--vipv-border,#64748b);border-radius:14px;padding:20px;box-sizing:border-box}.infra-history::backdrop{background:#0009}.infra-history-top{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.infra-history-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px}.infra-chart{padding:12px;border:1px solid var(--vipv-border,#64748b);border-radius:10px;min-width:0}.infra-chart svg{width:100%;height:auto;display:block;touch-action:pan-y}.infra-chart-legend{display:flex;gap:12px;flex-wrap:wrap;font-size:12px}.infra-chart-legend span{display:inline-flex;align-items:center;gap:5px}.infra-chart-legend i{width:10px;height:10px;border-radius:50%}.infra-chart small{display:block;min-height:18px}.infra-chart h3{margin:0 0 8px;font-size:14px}.infra-history{width:min(1160px,96vw);max-width:96vw;max-height:92dvh;left:0;right:0;margin:auto;padding:24px;color:var(--vipv-text,inherit);box-shadow:0 24px 80px #0005}.infra-history-top h2{margin:0;font-size:21px}.infra-history-top{gap:16px}.infra-history-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.infra-chart{position:relative;padding:16px;border-color:var(--vipv-border,#64748b55);border-radius:14px;min-height:210px}.infra-chart h3{font-size:14px;font-weight:600;opacity:.8}.infra-chart-value{font-size:26px;font-weight:650;letter-spacing:-.04em;margin:4px 0 10px;font-variant-numeric:tabular-nums}.infra-chart-legend{gap:8px;margin-bottom:8px}.infra-chart-legend span{background:#8090a013;border-radius:20px;padding:4px 8px}.infra-chart-legend i{width:7px;height:7px}.infra-chart-tip{position:absolute;z-index:2;pointer-events:none;white-space:pre-line;background:#142033;color:#f8fafc;border:1px solid #53647b;border-radius:9px;padding:9px 12px;font-size:12px;line-height:1.55;box-shadow:0 6px 20px #0003;max-width:80%}.infra-chart-tip[hidden]{display:none}.infra-chart svg{overflow:visible}.infra-range{display:flex;gap:3px;padding:3px;border:1px solid var(--vipv-border,#64748b55);border-radius:9px}.infra-range button{border:0;background:transparent;color:inherit;padding:7px 10px;border-radius:6px;cursor:pointer;font-size:12px}.infra-range button[aria-pressed=true]{background:#2563eb;color:#fff}.infra-history-close{background:transparent;border:0;color:inherit;font-size:24px;cursor:pointer;padding:0 8px}.infra-history-info{margin:12px 0 16px}@media(max-width:700px){.infra-history{padding:14px}.infra-history-grid{grid-template-columns:1fr}.infra-history-top h2{font-size:17px}.infra-chart{padding:12px}.infra-range button{padding:7px}}.infra-compare{margin-bottom:20px;padding:20px!important}.infra-compare-head,.infra-compare-actions,.infra-compare-nodes{display:flex;align-items:center;gap:8px;flex-wrap:wrap}.infra-compare-head{justify-content:space-between;margin-bottom:14px}.infra-compare-head h2{margin:0}.infra-compare-nodes{margin:12px 0}.infra-compare-chip{display:inline-flex;align-items:center;gap:7px;border:1px solid var(--vipv-border,#64748b55);border-radius:8px;padding:7px 10px;background:transparent;color:inherit;cursor:pointer;font-size:13px}.infra-compare-chip[aria-pressed=false]{opacity:.45}.infra-compare-chip[aria-pressed=true]{background:#8090a016}.infra-compare-chip i,.infra-compare-value i{display:inline-block;width:10px;height:10px;border-radius:50%;flex:none}.infra-compare-modes{display:flex;flex-wrap:wrap;gap:4px;padding:4px;border:1px solid var(--vipv-border,#64748b55);border-radius:10px;width:fit-content}.infra-compare-modes button{border:0;background:transparent;color:inherit;padding:8px 12px;border-radius:7px;cursor:pointer;font-size:13px}.infra-compare-modes button[aria-pressed=true]{background:#2563eb;color:#fff}.infra-compare-chart{position:relative;margin:12px 0}.infra-compare-chart svg{display:block;width:100%;height:auto;touch-action:pan-y}.infra-compare-values{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px}.infra-compare-value{padding:10px 12px;border:1px solid var(--vipv-border,#64748b55);border-radius:9px;min-width:0}.infra-compare-value span{display:flex;align-items:center;gap:7px;overflow-wrap:anywhere;font-size:12px;color:var(--vipv-muted)}.infra-compare-value strong{display:block;font-size:22px;margin-top:5px;font-variant-numeric:tabular-nums}.infra-compare-value:hover{background:#8090a016}.infra-compare-meta{font-size:12px;color:var(--vipv-muted);margin:8px 0}.infra-compare-slider{width:100%;accent-color:#2563eb;margin:0 0 12px}.infra-compare-plot{min-height:180px}.infra-compare .infra-range button{white-space:nowrap}@media(max-width:700px){.infra-compare{padding:12px!important}.infra-compare-values{grid-template-columns:repeat(2,minmax(0,1fr))}.infra-compare-modes button{padding:7px 8px}.infra-compare-value strong{font-size:18px}}#infra-events{margin-bottom:20px}#events-list{margin-top:12px}#infra-events button[aria-pressed=true]{background:#2563eb;color:#fff}#events-form label{display:grid;gap:5px}</style>
<div class="infra"><div class="infra-top"><label for="infra-panel">Панель</label><select id="infra-panel" class="form-control"><option value="all">Все панели</option><?php foreach($panels as $p):?><option value="<?=(int)$p['id']?>"><?=$e($p['name'])?></option><?php endforeach;?></select><button class="btn" id="infra-refresh" type="button">Обновить</button><span id="infra-status" role="status">Автообновление: 30 секунд</span></div>
<?php if($error):?><p class="alert"><?=$e($error)?></p><?php endif;?>
<section class="card infra-compare" id="infra-compare"><div class="infra-compare-head"><h2>Мониторинг нод</h2><div class="infra-range" id="compare-period" role="group" aria-label="Период сравнения"><button type="button" data-period="1" aria-pressed="true">1 ч</button><button type="button" data-period="6" aria-pressed="false">6 ч</button><button type="button" data-period="24" aria-pressed="false">24 ч</button><button type="button" data-period="168" aria-pressed="false">7 д</button></div></div><div class="infra-compare-nodes" id="compare-nodes"></div><div class="infra-compare-actions"><button type="button" class="btn" id="compare-all">Все ноды</button><button type="button" class="btn" id="compare-none">Снять выбор</button></div><div class="infra-compare-modes" id="compare-modes" style="margin-top:14px" role="group" aria-label="Показатель"><button type="button" data-metric="network" aria-pressed="true">Сеть</button><button type="button" data-metric="load1" aria-pressed="false">Load</button><button type="button" data-metric="ram" aria-pressed="false">RAM</button><button type="button" data-metric="online" aria-pressed="false">Онлайн</button></div><p class="infra-compare-meta" id="compare-meta" role="status">Ожидание данных…</p><div class="infra-compare-chart"><div id="compare-plot" class="infra-compare-plot"></div></div><input type="range" class="infra-compare-slider" id="compare-slider" min="0" max="1" value="1" aria-label="Время на графике" disabled><div class="infra-compare-meta" id="compare-time"></div><div class="infra-compare-values" id="compare-values"></div></section>
<section class="card" id="infra-events"><div class="infra-compare-head"><h2>События инфраструктуры</h2><span id="event-health" role="status">Ожидание сборщика…</span></div><div class="infra-compare-actions"><button type="button" class="btn" id="events-active" aria-pressed="true">Активные</button><button type="button" class="btn" id="events-all" aria-pressed="false">Все события</button><button type="button" class="btn" id="events-settings">Пороги нод</button></div><div id="events-list"></div><p class="small text-muted">Последние 200 событий выбранных панелей. Завершённые хранятся 30 дней. Длительность — от первого обнаруженного нарушения до подтверждённого восстановления.</p></section>
<dialog id="events-dialog" class="infra-history" style="max-width:560px"><div class="infra-history-top"><h2>Пороги мониторинга</h2><button type="button" class="infra-history-close" id="events-close" aria-label="Закрыть">×</button></div><form id="events-form" style="display:grid;gap:12px"><input type="hidden" name="action" value="threshold"><input type="hidden" name="csfr_token" value="<?=$e($currentUser->getCSFRToken())?>"><label>Нода<select class="form-control" id="events-node" required></select></label><label>Load 1m / vCPU<input class="form-control" type="number" name="load_ratio" min="0.25" max="20" step="0.05" required></label><label>RAM (total − free), %<input class="form-control" type="number" name="ram_percent" min="50" max="99" step="1" required></label><label>Продолжительность нарушения, секунд<input class="form-control" type="number" name="delay_seconds" min="60" max="1800" step="1" required></label><button class="btn btn-primary" type="submit">Сохранить</button><p id="events-form-info" role="status"></p></form></dialog>
<div id="infra-content" data-url="<?=$e($url)?>"></div><p class="small text-muted">Онлайн на ноде не означает успешный VPN-туннель. Пользователь может учитываться на нескольких нодах. Точное число клиентов на отдельном хосте, CPU/RAM нод и скорость не подменяются статистикой панели. Счётчики inbound/outbound показывают накопленный объём в исходных единицах API, а не мгновенную скорость. Период накопления API не уточняет.</p></div>
<dialog id="infra-history" class="infra-history"><div class="infra-history-top"><h2 id="infra-history-title">История ноды</h2><div class="infra-range" role="group" aria-label="Период"><button type="button" data-hours="1" aria-pressed="true">1 час</button><button type="button" data-hours="6" aria-pressed="false">6 часов</button><button type="button" data-hours="24" aria-pressed="false">24 часа</button><button type="button" data-hours="168" aria-pressed="false">7 дней</button></div><select id="infra-hours" hidden aria-hidden="true" tabindex="-1"><option value="1">1 час</option><option value="6">6 часов</option><option value="24">24 часа</option><option value="168">7 дней</option></select><button type="button" class="infra-history-close" id="infra-history-close" aria-label="Закрыть" title="Закрыть">×</button></div><p id="infra-history-info" class="small text-muted" role="status"></p><div id="infra-history-charts" class="infra-history-grid"></div></dialog>
<script>
(function(){
const root=document.getElementById('infra-content'),select=document.getElementById('infra-panel'),status=document.getElementById('infra-status'),button=document.getElementById('infra-refresh');
const snapshots=new Map(),expandedMetrics=new Map();let running=false,queued=false,timer;
const mbps=v=>v==null?'—':new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2}).format(v*8/1000000)+' Мбит/с';
const fmt=v=>v==null?'—':new Intl.NumberFormat('ru-RU').format(v);
const bytes=v=>{if(v==null)return '—';let i=0;while(v>=1024&&i<4){v/=1024;i++}return new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2}).format(v)+' '+['Б','КиБ','МиБ','ГиБ','ТиБ'][i]};
function el(tag,cls='',txt=''){const x=document.createElement(tag);if(cls)x.className=cls;x.textContent=txt;return x}
function table(parent,title,headers,rows){const box=el('div','card infra-table');box.append(el('h2','',title));const t=el('table'),head=el('thead'),tr=el('tr');headers.forEach(x=>tr.append(el('th','',x)));head.append(tr);t.append(head);const body=el('tbody');for(const row of rows){const r=el('tr');for(const v of row){const td=el('td');if(v instanceof Node)td.append(v);else td.textContent=v??'—';r.append(td)}body.append(r)}if(!rows.length){const r=el('tr'),td=el('td','','Нет данных');td.colSpan=headers.length;r.append(td);body.append(r)}t.append(body);box.append(t);parent.append(box)}
const historyDialog=document.getElementById('infra-history'),hours=document.getElementById('infra-hours'),historyInfo=document.getElementById('infra-history-info'),chartRoot=document.getElementById('infra-history-charts');
let historyTarget=null,historySeq=0,historyAbort=null;
function svgEl(tag,attrs){const n=document.createElementNS('http://www.w3.org/2000/svg',tag);for(const [k,v] of Object.entries(attrs))n.setAttribute(k,String(v));return n}
let chartSerial=0;
function drawChart(title,points,series,fixedMax,discrete=false){
 const card=el('section','infra-chart');card.append(el('h3','',title));
 const value=(p,s)=>p[s.key]==null||!Number.isFinite(p[s.key])?null:p[s.key]*(s.scale||1);
 const display=v=>v==null?'—':fmt(discrete?Math.round(v):Math.round(v*100)/100);
 const latest=points[points.length-1];
 const headline=el('div','infra-chart-value',series.map(s=>display(value(latest,s))).join(' / '));card.append(headline);
 const legend=el('div','infra-chart-legend');for(const s of series){const item=el('span'),dot=el('i');dot.style.background=s.color;item.append(dot,document.createTextNode(s.name));legend.append(item)}card.append(legend);
 const w=540,h=190,left=44,right=14,top=10,bottom=28,span=w-left-right,high=h-top-bottom;
 const svg=svgEl('svg',{viewBox:'0 0 '+w+' '+h,role:'img','aria-label':title});const values=points.flatMap(p=>series.map(s=>value(p,s))).filter(Number.isFinite);
 if(!values.length){card.append(el('p','text-muted','Нет накопленных данных'));chartRoot.append(card);return}
 const max=Math.max(...values,0),raw=Math.max(max*1.08/4,discrete?1:0.01),power=10**Math.floor(Math.log10(raw)),nice=[1,2,2.5,5,10].find(v=>v*power>=raw)||10;
 const step=discrete?Math.max(1,Math.ceil(raw)):nice*power,ymax=fixedMax||4*step,x=i=>left+span*i/Math.max(1,points.length-1),y=v=>top+high*(1-v/ymax);
 for(let i=0;i<=4;i++){const v=ymax*i/4,yy=y(v);svg.append(svgEl('line',{x1:left,y1:yy,x2:w-right,y2:yy,stroke:'currentColor','stroke-opacity':0.09}));const t=svgEl('text',{x:left-8,y:yy+3,fill:'currentColor','fill-opacity':0.65,'text-anchor':'end','font-size':11});t.textContent=display(v);svg.append(t)}
 const defs=svgEl('defs',{});svg.append(defs);
 for(const s of series){
  const gid='infra-grad-'+(++chartSerial),g=svgEl('linearGradient',{id:gid,x1:'0',x2:'0',y1:'0',y2:'1'});g.append(svgEl('stop',{offset:'0%','stop-color':s.color,'stop-opacity':0.20}),svgEl('stop',{offset:'100%','stop-color':s.color,'stop-opacity':0.01}));defs.append(g);
  let segment=[];const segments=[];points.forEach((p,i)=>{const v=value(p,s);if(v==null){if(segment.length)segments.push(segment);segment=[]}else segment.push([x(i),y(v)])});if(segment.length)segments.push(segment);
  for(const seg of segments){let path='M '+seg[0].join(' ');for(let i=1;i<seg.length;i++)path+=discrete?' H '+seg[i][0]+' V '+seg[i][1]:' L '+seg[i].join(' ');
   if(seg.length>1){const area=path+' L '+seg[seg.length-1][0]+' '+(h-bottom)+' L '+seg[0][0]+' '+(h-bottom)+' Z';svg.append(svgEl('path',{d:area,fill:'url(#'+gid+')'}))}
   svg.append(svgEl('path',{d:path,fill:'none',stroke:s.color,'stroke-width':2.3,'stroke-linecap':'round','stroke-linejoin':'round','vector-effect':'non-scaling-stroke'}));
   if(seg.length===1)svg.append(svgEl('circle',{cx:seg[0][0],cy:seg[0][1],r:3,fill:s.color}));
  }
 }
 for(const i of [0,Math.floor((points.length-1)/2),points.length-1]){const t=svgEl('text',{x:x(i),y:h-7,'text-anchor':i===0?'start':i===points.length-1?'end':'middle','font-size':11,fill:'currentColor','fill-opacity':0.65});t.textContent=new Date(points[i].t*1000).toLocaleString('ru-RU',Number(hours.value)>24?{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}:{hour:'2-digit',minute:'2-digit'});svg.append(t)}
 const cursor=svgEl('line',{x1:left,x2:left,y1:top,y2:h-bottom,stroke:'currentColor','stroke-opacity':0.45,'stroke-dasharray':'4 4',visibility:'hidden'});svg.append(cursor);
 const dots=series.map(s=>{const c=svgEl('circle',{r:4,fill:s.color,stroke:'#fff','stroke-width':1.4,visibility:'hidden'});svg.append(c);return c});
 const tip=el('div','infra-chart-tip');tip.hidden=true;
 function inspect(ev){const rect=svg.getBoundingClientRect();const px=(ev.clientX-rect.left)*w/rect.width,i=Math.max(0,Math.min(points.length-1,Math.round((px-left)/span*(points.length-1)))),p=points[i];cursor.setAttribute('x1',x(i));cursor.setAttribute('x2',x(i));cursor.setAttribute('visibility','visible');
  dots.forEach((c,j)=>{const v=value(p,series[j]);c.setAttribute('visibility',v==null?'hidden':'visible');if(v!=null){c.setAttribute('cx',x(i));c.setAttribute('cy',y(v))}});
  tip.textContent=new Date(p.t*1000).toLocaleString('ru-RU')+'\n'+series.map(s=>s.name+': '+display(value(p,s))).join('\n');tip.hidden=false;
  const cr=card.getBoundingClientRect(),at=rect.left-cr.left+x(i)*rect.width/w;tip.style.left=Math.max(8,Math.min(cr.width-tip.offsetWidth-8,at+12))+'px';tip.style.top=Math.max(8,rect.top-cr.top+4)+'px';
 }
 svg.addEventListener('pointermove',inspect);svg.addEventListener('pointerdown',inspect);svg.addEventListener('pointerleave',()=>{tip.hidden=true;cursor.setAttribute('visibility','hidden');dots.forEach(c=>c.setAttribute('visibility','hidden'))});card.append(svg,tip);chartRoot.append(card);
}
async function loadHistory(){
 if(!historyTarget||!historyDialog.open)return;
 const seq=++historySeq;historyAbort?.abort();historyAbort=new AbortController();
 try{const u=new URL(root.dataset.url,location.href);u.searchParams.set('history','1');u.searchParams.set('panel',historyTarget.id);u.searchParams.set('node',historyTarget.uuid);u.searchParams.set('hours',hours.value);
 const res=await fetch(u,{cache:'no-store',credentials:'same-origin',signal:historyAbort.signal});if(!res.ok)throw Error('HTTP '+res.status);const data=await res.json();if(seq!==historySeq||!historyDialog.open)return;
 const points=data.points;chartRoot.replaceChildren();const count=points.filter(p=>p.online!=null||p.load1!=null||p.ram!=null||p.rx!=null||p.tx!=null).length;
 historyInfo.textContent='Интервал агрегации: '+({1:'30 секунд',6:'1 минута',24:'3 минуты',168:'15 минут'}[hours.value])+'. Интервалов с данными: '+count+'. Онлайн — максимум за интервал, остальные показатели — средние.';
 drawChart('Сеть, Мбит/с',points,[{key:'rx',name:'RX',color:'#3b82f6',scale:0.000008},{key:'tx',name:'TX',color:'#10b981',scale:0.000008}]);
 drawChart('Load Average',points,[{key:'load1',name:'1 мин',color:'#3b82f6'},{key:'load5',name:'5 мин',color:'#f59e0b'},{key:'load15',name:'15 мин',color:'#a78bfa'}]);
 drawChart('RAM (total − free), %',points,[{key:'ram',name:'RAM',color:'#a78bfa'}],100);
 drawChart('Пользователи онлайн',points,[{key:'online',name:'Макс. онлайн',color:'#10b981'}],null,true);
 }catch(e){if(e.name!=='AbortError'&&seq===historySeq)historyInfo.textContent='История недоступна: '+e.message}
}
function openHistory(id,uuid,name){historyTarget={id,uuid};document.getElementById('infra-history-title').textContent=name+' · История';historyInfo.textContent='Загрузка…';chartRoot.replaceChildren();if(!historyDialog.open)historyDialog.showModal();loadHistory()}
historyDialog.querySelectorAll('.infra-range button').forEach(btn=>btn.addEventListener('click',()=>{hours.value=btn.dataset.hours;historyDialog.querySelectorAll('.infra-range button').forEach(b=>b.setAttribute('aria-pressed',String(b===btn)));hours.dispatchEvent(new Event('change'))}));
hours.addEventListener('change',()=>{chartRoot.replaceChildren();historyInfo.textContent='Загрузка…';loadHistory()});
document.getElementById('infra-history-close').addEventListener('click',()=>historyDialog.close());historyDialog.addEventListener('close',()=>{historySeq++;historyAbort?.abort();historyTarget=null});
const compareNodes=document.getElementById('compare-nodes'),comparePlot=document.getElementById('compare-plot'),compareValues=document.getElementById('compare-values'),compareMeta=document.getElementById('compare-meta'),compareTime=document.getElementById('compare-time'),compareSlider=document.getElementById('compare-slider');
const compareColors=['#3b82f6','#10b981','#a78bfa','#f59e0b','#ef7187','#06b6d4','#84cc16','#e879f9','#f97316','#64748b','#14b8a6','#818cf8'];
const compareConfig={network:{label:'Сеть · Мбит/с · RX — сплошная, TX — пунктир',unit:'Мбит/с',scale:.000008},load1:{label:'Load Average · 1 минута',unit:'',scale:1},ram:{label:'RAM (total − free) · %',unit:'%',scale:1},online:{label:'Максимум пользователей за интервал',unit:'',scale:1}};
let comparePrefs={};try{comparePrefs=JSON.parse(localStorage.getItem('vipv-infra-comparison-v1')||'{}')||{}}catch(e){}
let compareMetric=Object.hasOwn(compareConfig,comparePrefs.metric)?comparePrefs.metric:'network',comparePeriod=[1,6,24,168].includes(comparePrefs.period)?comparePrefs.period:1;
let compareDisabled=new Set(Array.isArray(comparePrefs.disabled)?comparePrefs.disabled.filter(v=>typeof v==='string'):[]),compareColorMap=new Map(Object.entries(comparePrefs.colors||{}).filter(([k,v])=>Number.isInteger(v)&&v>=0));
let compareCatalog=[],compareData=new Map(),compareSeq=0,compareAbort=null,compareCursor=null,compareLive=true,compareFailure=0,compareFocus=null,compareLoading=false;
function compareSave(){try{localStorage.setItem('vipv-infra-comparison-v1',JSON.stringify({metric:compareMetric,period:comparePeriod,disabled:[...compareDisabled],colors:Object.fromEntries(compareColorMap)}))}catch(e){}}
function compareColor(key){if(!compareColorMap.has(key)){const used=new Set(compareColorMap.values());let i=0;while(used.has(i))i++;compareColorMap.set(key,i)}const i=compareColorMap.get(key);return compareColors[i%compareColors.length]}
function compareDash(key){const i=compareColorMap.get(key)||0;return ['','7 4','2 4','10 3 2 3'][Math.floor(i/compareColors.length)%4]}
function compareButtons(){document.querySelectorAll('#compare-period button').forEach(b=>b.setAttribute('aria-pressed',String(Number(b.dataset.period)===comparePeriod)));document.querySelectorAll('#compare-modes button').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.metric===compareMetric)))}
function compareSync(){
 const ids=select.value==='all'?Array.from(select.options).slice(1).map(x=>x.value):[select.value],catalog=[];
 for(const id of ids){const data=snapshots.get(id)?.data;if(!data)continue;const panelName=Array.from(select.options).find(o=>o.value===id)?.textContent||id;for(const n of data.nodes||[]){if(!n.uuid||!data.prometheus?.[String(n.uuid).toLowerCase()])continue;const uuid=String(n.uuid).toLowerCase(),key=id+':'+uuid;catalog.push({id,uuid,key,name:n.name||uuid,panel:panelName})}}
 compareCatalog=catalog.sort((a,b)=>a.key.localeCompare(b.key));compareCatalog.forEach(n=>{n.color=compareColor(n.key);n.label=ids.length>1?n.name+' · '+n.panel:n.name});
 compareNodes.replaceChildren();for(const n of compareCatalog){const b=el('button','infra-compare-chip');b.type='button';b.setAttribute('aria-pressed',String(!compareDisabled.has(n.key)));const dot=el('i');dot.style.background=n.color;b.append(dot,document.createTextNode(n.label));b.addEventListener('click',()=>{if(compareDisabled.has(n.key))compareDisabled.delete(n.key);else compareDisabled.add(n.key);compareSave();compareSync();if(!compareDisabled.has(n.key)&&!compareData.has(n.key))compareLoad();else compareDraw()});compareNodes.append(b)}
 if(!compareCatalog.length)compareNodes.append(el('span','text-muted','Подключите расширенные метрики панели.'));
 compareButtons();compareSave();
}
function compareSelected(){return compareCatalog.filter(n=>!compareDisabled.has(n.key))}
function compareDraw(){
 comparePlot.replaceChildren();compareValues.replaceChildren();compareTime.textContent='';
 const config=compareConfig[compareMetric],chosen=compareSelected(),series=chosen.filter(n=>compareData.has(n.key));
 compareMeta.textContent=config.label+' · '+chosen.length+' нод'+(compareLoading?' · обновление…':'')+(compareFailure?' · ошибка истории: '+compareFailure:'');
 if(!chosen.length||!series.length){comparePlot.append(el('p','text-muted',chosen.length?'Ожидание истории…':'Выберите ноды для сравнения.'));compareSlider.disabled=true;return}
 const times=[...new Set(series.flatMap(n=>compareData.get(n.key).map(p=>p.t)))].sort((a,b)=>a-b);
 if(!times.length){comparePlot.append(el('p','text-muted','История пока не накоплена.'));compareSlider.disabled=true;return}
 const mapped=series.map(n=>({...n,points:new Map(compareData.get(n.key).map(p=>[p.t,p]))}));
 const directions=compareMetric==='network'?['rx','tx']:[compareMetric];
 const value=(n,t,d=compareMetric)=>{const v=n.points.get(t)?.[d];return v==null||!Number.isFinite(v)?null:v*config.scale};
 const nums=mapped.flatMap(n=>directions.flatMap(d=>times.map(t=>value(n,t,d)))).filter(Number.isFinite);
 if(!nums.length){comparePlot.append(el('p','text-muted','Нет накопленных значений выбранного показателя.'));compareSlider.disabled=true;return}
 const max=Math.max(...nums,0),raw=Math.max(max*1.08/4,compareMetric==='online'?1:.01),pow=10**Math.floor(Math.log10(raw)),nice=[1,2,2.5,5,10].find(v=>v*pow>=raw)||10,ymax=compareMetric==='ram'?100:4*(compareMetric==='online'?Math.max(1,Math.ceil(raw)):nice*pow);
 const w=1000,h=310,left=52,right=20,top=14,bottom=32,span=w-left-right,high=h-top-bottom,x=i=>left+span*i/Math.max(1,times.length-1),y=v=>top+high*(1-v/ymax);
 const display=v=>v==null?'—':fmt(compareMetric==='online'?Math.round(v):Math.round(v*100)/100);
 const svg=svgEl('svg',{viewBox:'0 0 '+w+' '+h,role:'img','aria-label':config.label});
 for(let i=0;i<=4;i++){const v=ymax*i/4,yy=y(v);svg.append(svgEl('line',{x1:left,x2:w-right,y1:yy,y2:yy,stroke:'currentColor','stroke-opacity':.10}));const t=svgEl('text',{x:left-9,y:yy+4,'text-anchor':'end',fill:'currentColor','fill-opacity':.65,'font-size':12});t.textContent=display(v);svg.append(t)}
 const paths=new Map();
 for(const n of mapped){const group=svgEl('g',{});for(const direction of directions){let segment=[];const segments=[];times.forEach((t,i)=>{const v=value(n,t,direction);if(v==null){if(segment.length)segments.push(segment);segment=[]}else segment.push([x(i),y(v)])});if(segment.length)segments.push(segment);
  for(const seg of segments){let d='M '+seg[0].join(' ');for(let i=1;i<seg.length;i++)d+=compareMetric==='online'?' H '+seg[i][0]+' V '+seg[i][1]:' L '+seg[i].join(' ');if(seg.length===1)group.append(svgEl('circle',{cx:seg[0][0],cy:seg[0][1],r:3,fill:n.color}));else group.append(svgEl('path',{d,fill:'none',stroke:n.color,'stroke-width':2.3,'stroke-dasharray':compareMetric==='network'?(direction==='tx'?'7 5':''):compareDash(n.key),'stroke-linejoin':'round','stroke-linecap':'round','vector-effect':'non-scaling-stroke'}))}
  }
  paths.set(n.key,group);svg.append(group);
 }
 for(let k=0;k<=4;k++){const i=Math.round((times.length-1)*k/4),t=svgEl('text',{x:x(i),y:h-9,'text-anchor':k===0?'start':k===4?'end':'middle','font-size':12,fill:'currentColor','fill-opacity':.65});t.textContent=new Date(times[i]*1000).toLocaleString('ru-RU',comparePeriod===168?{day:'2-digit',month:'2-digit',hour:'2-digit'}:{hour:'2-digit',minute:'2-digit'});svg.append(t)}
 const cursor=svgEl('line',{x1:left,x2:left,y1:top,y2:h-bottom,stroke:'currentColor','stroke-dasharray':'4 4','stroke-opacity':.45});svg.append(cursor);
 const dots=mapped.map(n=>directions.map(d=>{const c=svgEl('circle',{r:4,fill:d==='tx'?'none':n.color,stroke:d==='tx'?n.color:'#fff','stroke-width':1.5,visibility:'hidden'});svg.append(c);return c}));
 const cards=new Map();
 for(const n of chosen){const c=el('div','infra-compare-value'),label=el('span'),dot=el('i');dot.style.background=n.color;label.append(dot,document.createTextNode(n.label));const v=el('strong','','—');c.append(label,v);c.tabIndex=0;c.addEventListener('pointerenter',()=>highlight(n.key));c.addEventListener('pointerleave',()=>highlight(null));c.addEventListener('focus',()=>highlight(n.key));c.addEventListener('blur',()=>highlight(null));compareValues.append(c);cards.set(n.key,v)}
 function highlight(key){compareFocus=key;for(const [id,g] of paths)g.setAttribute('opacity',key&&key!==id?'.15':'1')}
 function inspect(i,live=false){i=Math.max(0,Math.min(times.length-1,i));compareCursor=times[i];compareLive=live;compareSlider.value=String(i);cursor.setAttribute('x1',x(i));cursor.setAttribute('x2',x(i));compareTime.textContent=new Date(times[i]*1000).toLocaleString('ru-RU')+(compareMetric==='online'?' · максимум за интервал':' · среднее за интервал');
  mapped.forEach((n,j)=>{const labels=directions.map((d,k)=>{const v=value(n,times[i],d),dot=dots[j][k];dot.setAttribute('visibility',v==null?'hidden':'visible');if(v!=null){dot.setAttribute('cx',x(i));dot.setAttribute('cy',y(v))}return (compareMetric==='network'?d.toUpperCase()+': ':'')+display(v)+(v!=null&&config.unit?' '+config.unit:'')});cards.get(n.key).textContent=labels.join(' / ')});
 }
 compareSlider.min='0';compareSlider.max=String(times.length-1);compareSlider.disabled=false;compareSlider.oninput=()=>inspect(Number(compareSlider.value),Number(compareSlider.value)===times.length-1);
 svg.addEventListener('pointermove',ev=>{const rect=svg.getBoundingClientRect();const i=Math.round(((ev.clientX-rect.left)*w/rect.width-left)/span*(times.length-1));inspect(i,i>=times.length-1)});
 svg.addEventListener('pointerdown',ev=>{const rect=svg.getBoundingClientRect();const i=Math.round(((ev.clientX-rect.left)*w/rect.width-left)/span*(times.length-1));inspect(i,i>=times.length-1)});
 comparePlot.append(svg);let index=times.length-1;if(!compareLive&&compareCursor!=null){index=times.reduce((best,t,i)=>Math.abs(t-compareCursor)<Math.abs(times[best]-compareCursor)?i:best,0)}inspect(index,compareLive);highlight(compareFocus);
}
async function compareLoad(){
 const seq=++compareSeq;compareAbort?.abort();compareAbort=new AbortController();const signal=compareAbort.signal;
 const chosen=compareSelected(),anchor=Math.floor(Date.now()/1000),period=comparePeriod;compareLoading=true;compareFailure=0;compareDraw();
 const result=new Map();let failures=0;
 // Limit concurrent requests; history comes from local MariaDB, not Remnawave.
 let next=0;await Promise.all(Array.from({length:Math.min(4,chosen.length)},async()=>{while(next<chosen.length&&!signal.aborted){const n=chosen[next++];try{const u=new URL(root.dataset.url,location.href);u.searchParams.set('history','1');u.searchParams.set('panel',n.id);u.searchParams.set('node',n.uuid);u.searchParams.set('hours',String(period));u.searchParams.set('anchor',String(anchor));const res=await fetch(u,{cache:'no-store',credentials:'same-origin',signal});if(!res.ok)throw Error('HTTP '+res.status);const data=await res.json();if(!Array.isArray(data.points))throw Error('invalid history');result.set(n.key,data.points)}catch(e){if(e.name!=='AbortError')failures++}}}));
 if(seq!==compareSeq)return;compareData=result;compareFailure=failures;compareLoading=false;compareDraw();
}
document.querySelectorAll('#compare-period button').forEach(b=>b.addEventListener('click',()=>{comparePeriod=Number(b.dataset.period);compareData.clear();compareLive=true;compareButtons();compareSave();compareLoad()}));
document.querySelectorAll('#compare-modes button').forEach(b=>b.addEventListener('click',()=>{compareMetric=b.dataset.metric;compareButtons();compareSave();compareDraw()}));
document.getElementById('compare-all').addEventListener('click',()=>{compareCatalog.forEach(n=>compareDisabled.delete(n.key));compareSync();compareLoad()});
document.getElementById('compare-none').addEventListener('click',()=>{compareCatalog.forEach(n=>compareDisabled.add(n.key));compareSync();compareLoad()});
compareButtons();
const eventList=document.getElementById('events-list'),eventHealth=document.getElementById('event-health'),eventDialog=document.getElementById('events-dialog'),eventForm=document.getElementById('events-form'),eventNode=document.getElementById('events-node'),eventFormInfo=document.getElementById('events-form-info');
let eventData=null,eventActive=true,eventSeq=0;
const eventLabels={api:'REST API недоступен',metrics:'Метрики недоступны',offline:'Нода Offline',missing:'Неполные метрики',load:'Высокая нагрузка',ram:'Высокое использование RAM'};
function eventDuration(seconds){seconds=Math.max(0,Math.floor(seconds));const d=Math.floor(seconds/86400),h=Math.floor(seconds%86400/3600),m=Math.floor(seconds%3600/60);return (d?d+' д ':'')+(h?h+' ч ':'')+m+' мин'}
function eventDate(v){return v?new Date(Number(v)*1000).toLocaleString('ru-RU'):'—'}
function eventsDraw(){eventList.replaceChildren();if(!eventData){eventList.append(el('p','text-muted','Журнал пока недоступен'));return}
 const s=eventData.summary;eventHealth.textContent=s.stale?'Сборщик не отвечает':s.panels===0?'Нет панелей':s.active?'Активных событий: '+s.active:'Нет активных событий';eventHealth.className=s.stale||s.active?'infra-stale':'text-muted';
 const rows=eventData.events.filter(e=>!eventActive||!e.ended_at).map(e=>[e.panel_name,e.node_name,eventLabels[e.kind]||e.kind,e.ended_at?'Завершено':'Активно',eventDate(e.started_at),eventDate(e.ended_at),eventDuration((e.ended_at?Number(e.ended_at):Date.now()/1000)-Number(e.started_at)),e.detail]);
 if(!rows.length){eventList.append(el('p','text-muted','Нет событий для отображения.'));return}
 table(eventList,'Журнал',['Панель','Объект','Событие','Статус','Начало','Окончание','Длительность','Подробности'],rows);
}
async function eventsLoad(){const seq=++eventSeq;try{const u=new URL(root.dataset.url,location.href);u.searchParams.set('events','list');u.searchParams.set('panel',select.value);const res=await fetch(u,{cache:'no-store',credentials:'same-origin'});if(!res.ok)throw Error('HTTP '+res.status);const data=await res.json();if(seq!==eventSeq)return;eventData=data;eventsDraw()}catch(e){if(seq!==eventSeq)return;eventData=null;eventHealth.textContent='Журнал недоступен';eventsDraw()}}
document.getElementById('events-active').addEventListener('click',()=>{eventActive=true;document.getElementById('events-active').setAttribute('aria-pressed','true');document.getElementById('events-all').setAttribute('aria-pressed','false');eventsDraw()});
document.getElementById('events-all').addEventListener('click',()=>{eventActive=false;document.getElementById('events-active').setAttribute('aria-pressed','false');document.getElementById('events-all').setAttribute('aria-pressed','true');eventsDraw()});
function eventFill(){const [id,uuid]=(eventNode.value||'').split(':');const t=eventData?.thresholds?.find(t=>String(t.panel_id)===id&&t.node_uuid===uuid);eventForm.elements.load_ratio.value=t?.load_ratio??1.5;eventForm.elements.ram_percent.value=t?.ram_percent??90;eventForm.elements.delay_seconds.value=t?.delay_seconds??120}
document.getElementById('events-settings').addEventListener('click',()=>{eventNode.replaceChildren();const ids=select.value==='all'?Array.from(select.options).slice(1).map(o=>o.value):[select.value];for(const id of ids){const name=Array.from(select.options).find(o=>o.value===id)?.textContent||id;for(const n of snapshots.get(id)?.data?.nodes||[]){if(!n.uuid)continue;const option=el('option','',name+' · '+n.name);option.value=id+':'+String(n.uuid).toLowerCase();eventNode.append(option)}}eventFormInfo.textContent=eventNode.options.length?'':'Нет доступных нод';eventForm.querySelector('button[type=submit]').disabled=!eventNode.options.length;eventFill();eventDialog.showModal()});
eventNode.addEventListener('change',eventFill);document.getElementById('events-close').addEventListener('click',()=>eventDialog.close());
eventForm.addEventListener('submit',async e=>{e.preventDefault();const [id,uuid]=eventNode.value.split(':');if(!id||!uuid)return;const data=new FormData(eventForm);data.set('panel',id);data.set('node',uuid);const btn=eventForm.querySelector('button[type=submit]');btn.disabled=true;eventFormInfo.textContent='Сохранение…';try{const res=await fetch(root.dataset.url,{method:'POST',body:data,credentials:'same-origin'});const result=await res.json();if(!res.ok||!result.ok)throw Error(result.error||'Ошибка');eventFormInfo.textContent='Пороги сохранены.';await eventsLoad()}catch(e){eventFormInfo.textContent=e.message}finally{btn.disabled=false}});
function render(){
 for(const block of root.querySelectorAll('details[data-panel-metrics]'))expandedMetrics.set(block.dataset.panelMetrics,block.open);
 const ids=select.value==='all'?Array.from(select.options).slice(1).map(x=>x.value):[select.value];root.replaceChildren();
 for(const id of ids){const snap=snapshots.get(id),name=Array.from(select.options).find(x=>x.value===id)?.textContent||id;
  root.append(el('h2','',name));if(!snap){root.append(el('p','text-muted','Получение данных…'));continue}
  const d=snap.data;if(!d){root.append(el('p','alert',snap.error));continue}
  const info=el('p','small '+(snap.error?'infra-stale':'text-muted'),(snap.error?'Данные устарели. ':'')+'Последнее получение: '+new Date(d.time*1000).toLocaleTimeString());root.append(info);
  if(d.errors&&Object.keys(d.errors).length)root.append(el('p','infra-errors',Object.entries(d.errors).map(([k,v])=>k+': '+v).join('\n')));
  if(d.metricsTime)root.append(el('p','small text-muted','Расширенные метрики получены: '+new Date(d.metricsTime*1000).toLocaleTimeString()));
  if(snap.error)root.append(el('p','infra-errors',snap.error));
  const grid=el('div','infra-summary');for(const [label,value] of [['Ноды',d.nodes?.length],['Хосты',d.hosts?.length],['Пользователи всего',d.stats?.users],['Онлайн по панели',d.stats?.online],['Онлайн на нодах (сумма)',d.stats?.connections]]){const c=el('div','card infra-kpi');c.append(el('span','',label),el('strong','',fmt(value)));grid.append(c)}root.append(grid);
  const metrics=new Map((d.metrics||[]).filter(x=>x.uuid).map(x=>[x.uuid,x]));
  table(root,'Ноды',['Нода','Статус панели','Онлайн','Трафик учтённый','vCPU / Load 1·5·15','RAM (total − free)','RX / TX'],(d.nodes||[]).map(n=>{const m=metrics.get(n.uuid),p=n.connected===true&&n.disabled!==true&&d.metricsTime&&Date.now()/1000-d.metricsTime<90&&!d.errors?.prometheus?d.prometheus?.[String(n.uuid).toLowerCase()]:null,state=n.disabled===true?['','Отключена']:n.connected===true?['up','Online']:n.connected===false?['down','Offline']:['','Неизвестно'];const nodeName=el('button','infra-node-link',n.name??'—');nodeName.type='button';nodeName.disabled=!d.prometheus?.[String(n.uuid).toLowerCase()];nodeName.addEventListener('click',()=>openHistory(id,n.uuid,n.name));return [nodeName,el('span','infra-state '+state[0],state[1]),fmt(n.disabled===true||n.connected===false?null:m?.online??n.online),bytes(n.traffic),p?fmt(p.cpu_count)+' / '+[p.cpu_load_avg_1m,p.cpu_load_avg_5m,p.cpu_load_avg_15m].map(fmt).join(' · '):'—',p?.memory_total_bytes>0&&p.memory_free_bytes!=null&&p.memory_free_bytes<=p.memory_total_bytes?bytes(p.memory_total_bytes-p.memory_free_bytes)+' / '+bytes(p.memory_total_bytes):'—',p?mbps(p.network_rx_bytes_per_sec)+' / '+mbps(p.network_tx_bytes_per_sec):'—']}));
  table(root,'Хосты',['Название','Адрес','Порт','Статус конфигурации','Клиенты онлайн'],(d.hosts||[]).map(h=>[h.name,h.address,h.port,h.disabled===true?'Отключён':h.disabled===false?'Включён':'Неизвестно','—']));
  if(d.metrics?.length||d.prometheus){const details=el('details','card');details.dataset.panelMetrics=id;details.open=expandedMetrics.get(id)===true;details.append(el('summary','','Счётчики inbound / outbound'));const rows=[];for(const n of d.metrics||[]){const name=(d.nodes||[]).find(x=>x.uuid===n.uuid)?.name||n.uuid||'—';for(const dir of ['inbounds','outbounds'])for(const m of n[dir]||[])rows.push([name,dir==='inbounds'?'Inbound':'Outbound',m.tag,m.upload??'—',m.download??'—'])}if(d.prometheus){for(const [uuid,p] of Object.entries(d.prometheus)){const name=(d.nodes||[]).find(x=>String(x.uuid).toLowerCase()===uuid)?.name||uuid;for(const dir of ['inbounds','outbounds'])for(const [tag,c] of Object.entries(p[dir]||{})){const type=dir==='inbounds'?'Inbound':'Outbound';const existing=rows.find(row=>row[0]===name&&row[1]===type&&row[2]===tag);const row=[name,type,tag,bytes(c.upload),bytes(c.download)];if(existing)rows[rows.indexOf(existing)]=row;else rows.push(row)}}}table(details,'Сетевые показатели',['Нода','Тип','Tag','Upload (накоплено)','Download (накоплено)'],rows);root.append(details)}
 }
 if(!ids.length)root.append(el('p','text-muted','Нет подключённых панелей.'));
}
async function refresh(){if(running){queued=true;return}if(document.hidden)return;running=true;button.disabled=true;status.textContent='Обновление…';const ids=select.value==='all'?Array.from(select.options).slice(1).map(x=>x.value):[select.value];
 await Promise.all(ids.map(async id=>{try{const u=new URL(root.dataset.url,location.href);u.searchParams.set('data','1');u.searchParams.set('panel',id);const res=await fetch(u,{cache:'no-store',credentials:'same-origin'});if(!res.ok)throw Error('HTTP '+res.status);const data=await res.json();if(data.panel!==Number(id))throw Error('Некорректный ответ');snapshots.set(id,{data,error:''})}catch(e){snapshots.set(id,{data:snapshots.get(id)?.data,error:'Ошибка получения данных: '+e.message})}}));
 render();compareSync();compareLoad();eventsLoad();if(historyDialog.open)loadHistory();status.textContent='Следующее обновление через 30 сек.';button.disabled=false;running=false;clearTimeout(timer);if(queued){queued=false;refresh()}else timer=setTimeout(refresh,30000);
}
select.addEventListener('change',()=>{render();compareSync();compareLoad();eventsLoad();refresh()});button.addEventListener('click',refresh);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh()});render();refresh();
})();
</script>
<?php
$Result['body_class']='vipv-infrastructure-page';
$Result['content']=ob_get_clean();
$Result['path']=[['title'=>'Инфраструктура']];
