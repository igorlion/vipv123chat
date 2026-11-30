<?php
if(!$currentUser->isLogged()||(int)$currentUser->getUserID()!==1||!$currentUser->hasAccessTo('lhuser','selfedit')){http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
require_once __DIR__.'/../../lib/vipv/accounts.php';
require_once __DIR__.'/../../lib/vipv/remnawave.php';
require_once __DIR__.'/../../lib/vipv/rw-history.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('user/portalinfrastructure');
$panels=[];$error='';
try{$db=portalDb();$panels=$db->query('SELECT * FROM vipv_rw_panels ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $ex){$error='Добавьте панель в настройках.';}
if(isset($_GET['history'])){
    header('Content-Type: application/json; charset=utf-8');
    $id=filter_var($_GET['panel']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $uuid=is_string($_GET['node']??null)?strtolower($_GET['node']):'';
    $hours=filter_var($_GET['hours']??1,FILTER_VALIDATE_INT);
    $allowed=false;foreach($panels as $p)if((int)$p['id']===$id&&!empty($p['metrics_secret']))$allowed=true;
    if(!$allowed||!in_array($hours,[1,6,24,168],true)||!preg_match('/^[a-f0-9-]{36}$/D',$uuid)){http_response_code(400);echo '{"error":"Недопустимый запрос"}';exit;}
    session_write_close();
    try{echo json_encode(['points'=>vipvHistoryRead($db,$id,$uuid,$hours)],JSON_THROW_ON_ERROR);}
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
.infra-node-link{background:none;border:0;color:inherit;text-decoration:underline;text-underline-offset:3px;cursor:pointer;padding:0;text-align:left}.infra-node-link:disabled{text-decoration:none;cursor:default}.infra-history{position:fixed;inset:0;margin:auto;width:min(1000px,94vw);max-height:90dvh;overflow:auto;background:var(--vipv-surface,#1e293b);color:inherit;border:1px solid var(--vipv-border,#64748b);border-radius:14px;padding:20px;box-sizing:border-box}.infra-history::backdrop{background:#0009}.infra-history-top{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}.infra-history-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:12px}.infra-chart{padding:12px;border:1px solid var(--vipv-border,#64748b);border-radius:10px;min-width:0}.infra-chart svg{width:100%;height:auto;display:block;touch-action:pan-y}.infra-chart-legend{display:flex;gap:12px;flex-wrap:wrap;font-size:12px}.infra-chart-legend span{display:inline-flex;align-items:center;gap:5px}.infra-chart-legend i{width:10px;height:10px;border-radius:50%}.infra-chart small{display:block;min-height:18px}.infra-chart h3{margin:0 0 8px;font-size:14px}</style>
<div class="infra"><div class="infra-top"><label for="infra-panel">Панель</label><select id="infra-panel" class="form-control"><option value="all">Все панели</option><?php foreach($panels as $p):?><option value="<?=(int)$p['id']?>"><?=$e($p['name'])?></option><?php endforeach;?></select><button class="btn" id="infra-refresh" type="button">Обновить</button><span id="infra-status" role="status">Автообновление: 30 секунд</span></div>
<?php if($error):?><p class="alert"><?=$e($error)?></p><?php endif;?>
<div id="infra-content" data-url="<?=$e($url)?>"></div><p class="small text-muted">Онлайн на ноде не означает успешный VPN-туннель. Пользователь может учитываться на нескольких нодах. Точное число клиентов на отдельном хосте, CPU/RAM нод и скорость не подменяются статистикой панели. Счётчики inbound/outbound показывают накопленный объём в исходных единицах API, а не мгновенную скорость. Период накопления API не уточняет.</p></div>
<dialog id="infra-history" class="infra-history"><div class="infra-history-top"><h2 id="infra-history-title">История ноды</h2><select id="infra-hours" class="form-control" style="width:auto" aria-label="Период"><option value="1">1 час</option><option value="6">6 часов</option><option value="24">24 часа</option><option value="168">7 дней</option></select><button type="button" class="btn" id="infra-history-close">Закрыть</button></div><p id="infra-history-info" class="small text-muted" role="status"></p><div id="infra-history-charts" class="infra-history-grid"></div></dialog>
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
function drawChart(title,points,series,fixedMax){
 const card=el('section','infra-chart');card.append(el('h3','',title));
 const legend=el('div','infra-chart-legend');for(const s of series){const item=el('span'),dot=el('i');dot.style.background=s.color;item.append(dot,document.createTextNode(s.name));legend.append(item)}card.append(legend);
 const w=400,h=170,left=42,right=12,top=12,bottom=30,span=w-left-right,high=h-top-bottom;
 const svg=svgEl('svg',{viewBox:'0 0 '+w+' '+h,role:'img','aria-label':title});const values=points.flatMap(p=>series.map(s=>p[s.key]==null?null:p[s.key]*(s.scale||1))).filter(Number.isFinite);
 if(!values.length){card.append(el('p','text-muted','Нет накопленных данных'));chartRoot.append(card);return}
 const ymax=fixedMax||Math.max(1,...values)*1.08,x=i=>left+span*i/Math.max(1,points.length-1),y=v=>top+high*(1-v/ymax);
 for(let i=0;i<=4;i++){const v=ymax*i/4,yy=y(v);svg.append(svgEl('line',{x1:left,y1:yy,x2:w-right,y2:yy,stroke:'currentColor','stroke-opacity':0.14}));const t=svgEl('text',{x:left-5,y:yy+3,fill:'currentColor','text-anchor':'end','font-size':10});t.textContent=fmt(Math.round(v*10)/10);svg.append(t)}
 for(const s of series){let path='',active=false;points.forEach((p,i)=>{const v=p[s.key];if(v==null||!Number.isFinite(v)){active=false;return}const yy=y(v*(s.scale||1));path+=(active?' L ':' M ')+x(i)+' '+yy;active=true;svg.append(svgEl('circle',{cx:x(i),cy:yy,r:points.length>250?0:1.6,fill:s.color}))});svg.append(svgEl('path',{d:path,fill:'none',stroke:s.color,'stroke-width':1.8,'stroke-linejoin':'round'}))}
 for(const i of [0,Math.floor((points.length-1)/2),points.length-1]){const t=svgEl('text',{x:x(i),y:h-8,'text-anchor':i===0?'start':i===points.length-1?'end':'middle','font-size':10,fill:'currentColor'});t.textContent=new Date(points[i].t*1000).toLocaleString('ru-RU',Number(hours.value)>24?{day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}:{hour:'2-digit',minute:'2-digit'});svg.append(t)}
 const cursor=svgEl('line',{x1:left,x2:left,y1:top,y2:h-bottom,stroke:'currentColor','stroke-dasharray':'3 3',visibility:'hidden'});svg.append(cursor);
 const readout=el('small','text-muted','Наведите на график для просмотра значений.');
 svg.addEventListener('pointermove',ev=>{const rect=svg.getBoundingClientRect();const px=(ev.clientX-rect.left)*w/rect.width;const i=Math.max(0,Math.min(points.length-1,Math.round((px-left)/span*(points.length-1))));const p=points[i];cursor.setAttribute('x1',x(i));cursor.setAttribute('x2',x(i));cursor.setAttribute('visibility','visible');readout.textContent=new Date(p.t*1000).toLocaleString()+' · '+series.map(s=>s.name+': '+(p[s.key]==null?'—':fmt(Math.round(p[s.key]*(s.scale||1)*100)/100))).join(' · ')});
 svg.addEventListener('pointerleave',()=>cursor.setAttribute('visibility','hidden'));card.append(svg,readout);chartRoot.append(card);
}
async function loadHistory(){
 if(!historyTarget||!historyDialog.open)return;
 const seq=++historySeq;historyAbort?.abort();historyAbort=new AbortController();
 try{const u=new URL(root.dataset.url,location.href);u.searchParams.set('history','1');u.searchParams.set('panel',historyTarget.id);u.searchParams.set('node',historyTarget.uuid);u.searchParams.set('hours',hours.value);
 const res=await fetch(u,{cache:'no-store',credentials:'same-origin',signal:historyAbort.signal});if(!res.ok)throw Error('HTTP '+res.status);const data=await res.json();if(seq!==historySeq||!historyDialog.open)return;
 const points=data.points;chartRoot.replaceChildren();const count=points.filter(p=>p.online!=null||p.load1!=null||p.ram!=null||p.rx!=null||p.tx!=null).length;
 historyInfo.textContent='Интервал агрегации: '+({1:'30 секунд',6:'1 минута',24:'3 минуты',168:'15 минут'}[hours.value])+'. Интервалов с данными: '+count+'. Пропуски не заменяются нулями.';
 drawChart('Сеть, Мбит/с',points,[{key:'rx',name:'RX',color:'#3b82f6',scale:0.000008},{key:'tx',name:'TX',color:'#10b981',scale:0.000008}]);
 drawChart('Load Average',points,[{key:'load1',name:'1 мин',color:'#3b82f6'},{key:'load5',name:'5 мин',color:'#f59e0b'},{key:'load15',name:'15 мин',color:'#a78bfa'}]);
 drawChart('RAM (total − free), %',points,[{key:'ram',name:'RAM',color:'#a78bfa'}],100);
 drawChart('Пользователи онлайн',points,[{key:'online',name:'Онлайн',color:'#10b981'}]);
 }catch(e){if(e.name!=='AbortError'&&seq===historySeq)historyInfo.textContent='История недоступна: '+e.message}
}
function openHistory(id,uuid,name){historyTarget={id,uuid};document.getElementById('infra-history-title').textContent=name+' · История';historyInfo.textContent='Загрузка…';chartRoot.replaceChildren();if(!historyDialog.open)historyDialog.showModal();loadHistory()}
hours.addEventListener('change',()=>{chartRoot.replaceChildren();historyInfo.textContent='Загрузка…';loadHistory()});
document.getElementById('infra-history-close').addEventListener('click',()=>historyDialog.close());historyDialog.addEventListener('close',()=>{historySeq++;historyAbort?.abort();historyTarget=null});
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
 render();if(historyDialog.open)loadHistory();status.textContent='Следующее обновление через 30 сек.';button.disabled=false;running=false;clearTimeout(timer);if(queued){queued=false;refresh()}else timer=setTimeout(refresh,30000);
}
select.addEventListener('change',()=>{render();refresh()});button.addEventListener('click',refresh);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh()});render();refresh();
})();
</script>
<?php
$Result['body_class']='vipv-infrastructure-page';
$Result['content']=ob_get_clean();
$Result['path']=[['title'=>'Инфраструктура']];
