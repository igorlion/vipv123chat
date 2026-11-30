<?php
if(!$currentUser->isLogged()||(int)$currentUser->getUserID()!==1||!$currentUser->hasAccessTo('lhuser','selfedit')){http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
require_once __DIR__.'/../../lib/vipv/accounts.php';
require_once __DIR__.'/../../lib/vipv/remnawave.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('user/portalinfrastructure');
$panels=[];$error='';
try{$db=portalDb();$panels=$db->query('SELECT * FROM vipv_rw_panels ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $ex){$error='Добавьте панель в настройках.';}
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
        try{$out['prometheus']=vipvMetricsGet($panel);$out['metricsTime']=time();}
        catch(Throwable $ex){$out['errors']['prometheus']=$ex instanceof DomainException?$ex->getMessage():'Не удалось получить расширенные метрики.';}
    }
    echo json_encode($out,JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);exit;
}
ob_start();
?>
<style>
.infra{max-width:1500px;margin:auto}.infra-top{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:18px}.infra-top select{width:auto;min-width:180px}.infra-top #infra-status{margin-left:auto;font-size:12px;color:var(--vipv-muted)}.infra-summary{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin-bottom:18px}.infra .infra-kpi{margin:0;padding:16px}.infra-kpi span{display:block;color:var(--vipv-muted);font-size:13px}.infra-kpi strong{font-size:27px}.infra .infra-table{overflow:auto;padding:0}.infra-table h2{padding:16px 18px 0}.infra-table table{min-width:620px}.infra-state{display:inline-flex;gap:7px;align-items:center}.infra-state:before{content:"";width:8px;height:8px;border-radius:50%;background:var(--vipv-muted)}.infra-state.up:before{background:#159b62}.infra-state.down:before{background:#d95d68}.infra-errors{color:var(--vipv-muted);white-space:pre-line;font-size:13px}.infra-stale{color:#d99b36!important}.infra details summary{padding:8px;cursor:pointer}.infra small{color:var(--vipv-muted)}
</style>
<div class="infra"><div class="infra-top"><label for="infra-panel">Панель</label><select id="infra-panel" class="form-control"><option value="all">Все панели</option><?php foreach($panels as $p):?><option value="<?=(int)$p['id']?>"><?=$e($p['name'])?></option><?php endforeach;?></select><button class="btn" id="infra-refresh" type="button">Обновить</button><span id="infra-status" role="status">Автообновление: 30 секунд</span></div>
<?php if($error):?><p class="alert"><?=$e($error)?></p><?php endif;?>
<div id="infra-content" data-url="<?=$e($url)?>"></div><p class="small text-muted">Онлайн на ноде не означает успешный VPN-туннель. Пользователь может учитываться на нескольких нодах. Точное число клиентов на отдельном хосте, CPU/RAM нод и скорость не подменяются статистикой панели. Счётчики inbound/outbound показывают накопленный объём в исходных единицах API, а не мгновенную скорость. Период накопления API не уточняет.</p></div>
<script>
(function(){
const root=document.getElementById('infra-content'),select=document.getElementById('infra-panel'),status=document.getElementById('infra-status'),button=document.getElementById('infra-refresh');
const snapshots=new Map(),expandedMetrics=new Map();let running=false,queued=false,timer;
const mbps=v=>v==null?'—':new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2}).format(v*8/1000000)+' Мбит/с';
const fmt=v=>v==null?'—':new Intl.NumberFormat('ru-RU').format(v);
const bytes=v=>{if(v==null)return '—';let i=0;while(v>=1024&&i<4){v/=1024;i++}return new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2}).format(v)+' '+['Б','КиБ','МиБ','ГиБ','ТиБ'][i]};
function el(tag,cls='',txt=''){const x=document.createElement(tag);if(cls)x.className=cls;x.textContent=txt;return x}
function table(parent,title,headers,rows){const box=el('div','card infra-table');box.append(el('h2','',title));const t=el('table'),head=el('thead'),tr=el('tr');headers.forEach(x=>tr.append(el('th','',x)));head.append(tr);t.append(head);const body=el('tbody');for(const row of rows){const r=el('tr');for(const v of row){const td=el('td');if(v instanceof Node)td.append(v);else td.textContent=v??'—';r.append(td)}body.append(r)}if(!rows.length){const r=el('tr'),td=el('td','','Нет данных');td.colSpan=headers.length;r.append(td);body.append(r)}t.append(body);box.append(t);parent.append(box)}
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
  table(root,'Ноды',['Нода','Статус панели','Онлайн','Трафик учтённый','vCPU / Load 1·5·15','RAM (total − free)','RX / TX'],(d.nodes||[]).map(n=>{const m=metrics.get(n.uuid),p=n.connected===true&&n.disabled!==true?d.prometheus?.[String(n.uuid).toLowerCase()]:null,state=n.disabled===true?['','Отключена']:n.connected===true?['up','Online']:n.connected===false?['down','Offline']:['','Неизвестно'];return [n.name??'—',el('span','infra-state '+state[0],state[1]),fmt(n.disabled===true||n.connected===false?null:m?.online??n.online),bytes(n.traffic),p?fmt(p.cpu_count)+' / '+[p.cpu_load_avg_1m,p.cpu_load_avg_5m,p.cpu_load_avg_15m].map(fmt).join(' · '):'—',p?.memory_total_bytes>0&&p.memory_free_bytes!=null&&p.memory_free_bytes<=p.memory_total_bytes?bytes(p.memory_total_bytes-p.memory_free_bytes)+' / '+bytes(p.memory_total_bytes):'—',p?mbps(p.network_rx_bytes_per_sec)+' / '+mbps(p.network_tx_bytes_per_sec):'—']}));
  table(root,'Хосты',['Название','Адрес','Порт','Статус конфигурации','Клиенты онлайн'],(d.hosts||[]).map(h=>[h.name,h.address,h.port,h.disabled===true?'Отключён':h.disabled===false?'Включён':'Неизвестно','—']));
  if(d.metrics?.length||d.prometheus){const details=el('details','card');details.dataset.panelMetrics=id;details.open=expandedMetrics.get(id)===true;details.append(el('summary','','Счётчики inbound / outbound'));const rows=[];for(const n of d.metrics||[]){const name=(d.nodes||[]).find(x=>x.uuid===n.uuid)?.name||n.uuid||'—';for(const dir of ['inbounds','outbounds'])for(const m of n[dir]||[])rows.push([name,dir==='inbounds'?'Inbound':'Outbound',m.tag,m.upload??'—',m.download??'—'])}if(d.prometheus){for(const [uuid,p] of Object.entries(d.prometheus)){const name=(d.nodes||[]).find(x=>String(x.uuid).toLowerCase()===uuid)?.name||uuid;for(const dir of ['inbounds','outbounds'])for(const [tag,c] of Object.entries(p[dir]||{})){const type=dir==='inbounds'?'Inbound':'Outbound';const existing=rows.find(row=>row[0]===name&&row[1]===type&&row[2]===tag);const row=[name,type,tag,bytes(c.upload),bytes(c.download)];if(existing)rows[rows.indexOf(existing)]=row;else rows.push(row)}}}table(details,'Сетевые показатели',['Нода','Тип','Tag','Upload (накоплено)','Download (накоплено)'],rows);root.append(details)}
 }
 if(!ids.length)root.append(el('p','text-muted','Нет подключённых панелей.'));
}
async function refresh(){if(running){queued=true;return}if(document.hidden)return;running=true;button.disabled=true;status.textContent='Обновление…';const ids=select.value==='all'?Array.from(select.options).slice(1).map(x=>x.value):[select.value];
 await Promise.all(ids.map(async id=>{try{const u=new URL(root.dataset.url,location.href);u.searchParams.set('data','1');u.searchParams.set('panel',id);const res=await fetch(u,{cache:'no-store',credentials:'same-origin'});if(!res.ok)throw Error('HTTP '+res.status);const data=await res.json();if(data.panel!==Number(id))throw Error('Некорректный ответ');snapshots.set(id,{data,error:''})}catch(e){snapshots.set(id,{data:snapshots.get(id)?.data,error:'Ошибка получения данных: '+e.message})}}));
 render();status.textContent='Следующее обновление через 30 сек.';button.disabled=false;running=false;clearTimeout(timer);if(queued){queued=false;refresh()}else timer=setTimeout(refresh,30000);
}
select.addEventListener('change',()=>{render();refresh()});button.addEventListener('click',refresh);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh()});render();refresh();
})();
</script>
<?php
$Result['body_class']='vipv-infrastructure-page';
$Result['content']=ob_get_clean();
$Result['path']=[['title'=>'Инфраструктура']];
