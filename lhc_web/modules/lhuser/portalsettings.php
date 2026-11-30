<?php
if (!$currentUser->isLogged() || (int)$currentUser->getUserID()!==1 || !$currentUser->hasAccessTo('lhuser','selfedit')) {http_response_code(403);exit('Access denied');}
header('Cache-Control: no-store');
if((int)$currentUser->getUserData(true)->force_logout===1){$currentUser->logout();erLhcoreClassModule::redirect('user/login');exit;}
require_once __DIR__.'/../../lib/vipv/accounts.php';
$e=static fn($v)=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$url=erLhcoreClassDesign::baseurl('user/portalsettings');
$error='';$notice='';$rows=[];
require_once __DIR__.'/../../lib/vipv/remnawave.php';
try{
    $db=portalDb();
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_rw_panels (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(64) NOT NULL UNIQUE, origin VARCHAR(280) NOT NULL, token_key VARCHAR(48) CHARACTER SET ascii NOT NULL UNIQUE, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    vipvSecretSchema($db);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!is_string($_POST['csfr_token']??null)||!$currentUser->validateCSFRToken($_POST['csfr_token'])){http_response_code(403);exit('Invalid CSRF token');}
        $action=$_POST['action']??'';
        if($action==='add'){
            $name=is_string($_POST['name']??null)?trim($_POST['name']):'';
            $origin=is_string($_POST['origin']??null)?vipvPanelOrigin($_POST['origin']):'';
            if($name===''||!mb_check_encoding($name,'UTF-8')||mb_strlen($name)>64||$origin==='')throw new DomainException('Укажите название и адрес панели.');
            $key=strtoupper(bin2hex(random_bytes(8)));
            $api=is_string($_POST['api_token']??null)?trim($_POST['api_token']):'';
            if(!preg_match('/\A[!-~]{1,4096}\z/D',$api))throw new DomainException('Укажите API-токен только для чтения.');
            $encrypted=vipvSecretEncrypt($api,$key.':api');
            vipvPanelTest(['origin'=>$origin,'token_key'=>$key,'api_secret'=>$encrypted]);
            $q=$db->prepare('INSERT INTO vipv_rw_panels(name,origin,token_key,api_secret) VALUES (?,?,?,?)');$q->execute([$name,$origin,$key,$encrypted]);
            header('Location: '.$url.'?saved=1',true,303);exit;
        }elseif(in_array($action,['test','save_api','save_metrics','disable_metrics','test_metrics'],true)){
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $q=$db->prepare('SELECT * FROM vipv_rw_panels WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new DomainException('Панель не найдена.');
            if($action==='save_api'){
                $api=is_string($_POST['api_token']??null)?trim($_POST['api_token']):'';
                if(!preg_match('/\A[!-~]{1,4096}\z/D',$api))throw new DomainException('Некорректный API-токен.');
                $row['api_secret']=vipvSecretEncrypt($api,$row['token_key'].':api');
                vipvPanelTest($row);
                $db->prepare('UPDATE vipv_rw_panels SET api_secret=? WHERE id=?')->execute([$row['api_secret'],$id]);
                $notice='API-токен проверен и сохранён.';
            }elseif($action==='save_metrics'){
                $user=is_string($_POST['metrics_user']??null)?trim($_POST['metrics_user']):'';
                $pass=is_string($_POST['metrics_pass']??null)?$_POST['metrics_pass']:'';
                if(!preg_match('/\A[!-~]{1,255}\z/D',$user)||str_contains($user,':'))throw new DomainException('Некорректный логин метрик.');
                $row['metrics_user']=$user;$row['metrics_secret']=vipvSecretEncrypt($pass,$row['token_key'].':metrics');
                $nodes=vipvMetricsGet($row,true);
                $db->prepare('UPDATE vipv_rw_panels SET metrics_user=?,metrics_secret=? WHERE id=?')->execute([$user,$row['metrics_secret'],$id]);
                $notice='Метрики подключены. Получены данные нод: '.count($nodes).'.';
            }elseif($action==='disable_metrics'){
                $db->prepare('UPDATE vipv_rw_panels SET metrics_user=NULL,metrics_secret=NULL WHERE id=?')->execute([$id]);
                $notice='Расширенные метрики отключены в приложении.';
            }elseif($action==='test_metrics'){
                $notice='Метрики доступны. Нод: '.count(vipvMetricsGet($row,true)).'.';
            }else $notice=$row['name'].': '.vipvPanelTest($row);
        }else throw new DomainException('Неизвестное действие.');
    }
}catch(DomainException $ex){$error=$ex->getMessage();}
catch(Throwable $ex){$error='Не удалось выполнить операцию. Проверьте настройки или уникальность названия.';error_log('vipv panel settings: '.get_class($ex));}
if(isset($db)){try{$rows=$db->query('SELECT * FROM vipv_rw_panels ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $ex){$error='Список панелей недоступен.';}}
$token=$e($currentUser->getCSFRToken());
ob_start();
?>
<style>.rw-settings{max-width:1000px;margin:0 auto}.rw-settings .rw-form{display:grid;grid-template-columns:1fr 2fr;gap:12px;align-items:end}.rw-settings .rw-item{display:flex;gap:15px;justify-content:space-between;align-items:center;flex-wrap:wrap}.rw-settings .rw-item>div,.rw-settings .rw-item>details{width:100%}.rw-settings .rw-item h2{margin:0 0 4px}.rw-settings .rw-key{overflow-wrap:anywhere;font-size:12px;color:var(--vipv-muted)}.rw-settings .rw-present{color:#159b62}.rw-settings .rw-missing{color:var(--vipv-muted)}@media(max-width:700px){.rw-settings .rw-form{grid-template-columns:1fr}}.rw-guide{margin:12px 0}.rw-guide pre{white-space:pre-wrap;overflow-wrap:anywhere;padding:12px;border:1px solid var(--vipv-border,#64748b);border-radius:8px;font-size:12px}.rw-guide [hidden]{display:none!important}.rw-guide summary{cursor:pointer}</style>
<div class="rw-settings"><p class="account-intro">Подключения к Remnawave. Только чтение данных; подписки и настройки VPN не изменяются.</p>
<?php if($error!==''):?><div class="alert alert-danger" role="alert"><?=$e($error)?></div><?php elseif($notice!==''):?><div class="alert alert-success" role="status"><?=$e($notice)?></div><?php elseif(isset($_GET['saved'])):?><div class="alert alert-success">Панель добавлена, API проверен.</div><?php endif;?>
<div class="card"><h2>Добавить панель</h2><form method="post" action="<?=$e($url)?>" class="rw-form"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="add"><div><label for="rw-name">Название</label><input class="form-control" id="rw-name" name="name" maxlength="64" required placeholder="Панель 1"></div><div><label for="rw-origin">Адрес HTTPS</label><input class="form-control" id="rw-origin" name="origin" type="url" maxlength="280" required placeholder="https://panel.example.com"></div><div><label for="rw-api">API-токен (Read Only)</label><input class="form-control" id="rw-api" name="api_token" type="password" maxlength="4096" autocomplete="new-password" required></div><button class="btn btn-primary">Проверить и подключить</button></form></div>
<?php foreach($rows as $row): $hasApi=!empty($row['api_secret'])||vipvPanelToken($row['token_key'])!=='';$hasMetrics=!empty($row['metrics_secret']);?><div class="card rw-item"><div><h2><?=$e($row['name'])?></h2><div class="small text-muted"><?=$e($row['origin'])?></div><div class="<?=$hasApi?'rw-present':'rw-missing'?> small"><?=$hasApi?'API-токен настроен':'API-токен не настроен'?> · <?=!empty($row['api_secret'])?'Зашифрованное хранение':'Переменная окружения'?></div><div class="<?=$hasMetrics?'rw-present':'rw-missing'?> small"><?=$hasMetrics?'Расширенные метрики подключены':'Расширенные метрики не подключены'?></div></div>
<form method="post" action="<?=$e($url)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><button class="btn" name="action" value="test" <?=$hasApi?'':'disabled'?>>Проверить API</button> <?php if($hasMetrics):?><button class="btn" name="action" value="test_metrics">Проверить метрики</button><button class="btn" name="action" value="disable_metrics" onclick="return confirm('Отключить расширенные метрики?')">Отключить метрики</button><?php endif;?></form>
<details><summary>Изменить API-токен</summary><form method="post" action="<?=$e($url)?>" class="rw-form"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><input type="hidden" name="action" value="save_api"><div><label>Новый токен</label><input class="form-control" type="password" name="api_token" maxlength="4096" autocomplete="new-password" required></div><button class="btn">Проверить и сохранить</button></form></details>
<details <?=!$hasMetrics?'open':''?>><summary>Расширенный мониторинг</summary><p class="small text-muted">Адрес метрик: <?=$e($row['origin'])?>/metrics. Используйте METRICS_USER и METRICS_PASS панели. Endpoint должен требовать авторизацию и быть доступен через HTTPS. Не открывайте порт 3001 напрямую.</p><details class="rw-guide"><summary>Однократная настройка HTTPS /metrics</summary>
<p>Выбери вариант прокси. Если адрес уже возвращает 401 без авторизации, этот шаг не нужен.</p>
<select class="form-control rw-proxy" aria-label="Обратный прокси"><option value="nginx">Nginx в Docker</option><option value="caddy">Caddy в Docker</option><option value="host">Caddy на хосте</option><option value="ready">Уже настроено</option></select>
<div data-proxy="nginx"><p>Сохрани резервную копию действующего nginx.conf. Добавь отдельный upstream вне server, на уровне http (не дублируй существующее имя).</p><pre>upstream remnawave-metrics {
    server remnawave:3001;
}</pre><p>Внутри существующего server для <?=$e($row['origin'])?> добавь:</p><pre>location = /metrics {
    proxy_pass http://remnawave-metrics;
    proxy_http_version 1.1;
    proxy_set_header Authorization $http_authorization;
    proxy_connect_timeout 5s;
    proxy_read_timeout 10s;
    proxy_cache off;
    add_header Cache-Control "no-store" always;
}</pre><p>Контейнеры должны быть в общей Docker-сети. Для стандартного имени контейнера:</p><pre>docker exec remnawave-nginx nginx -t &amp;&amp;
docker exec remnawave-nginx nginx -s reload</pre><p>При ошибке не выполняй reload. Для отката восстанови резервную копию в исходный файл и повтори проверку и reload.</p></div>
<div data-proxy="caddy" hidden><p>Сохрани резервную копию Caddyfile. В существующем блоке домена добавь точный маршрут к контейнеру Remnawave. Контейнеры должны быть в общей Docker-сети.</p><pre>handle /metrics {
    reverse_proxy remnawave:3001
}</pre><p>Если в блоке есть общий handle, сохрани его как fallback. Не заменяй существующие маршруты. Для контейнера с именем caddy и стандартным путём:</p><pre>docker exec caddy caddy validate --config /etc/caddy/Caddyfile &amp;&amp;
docker exec caddy caddy reload --config /etc/caddy/Caddyfile</pre><p>Если имена или пути отличаются, используй фактические. При ошибке восстанови резервную копию, проверь и перезагрузи конфигурацию.</p></div>
<div data-proxy="host" hidden><p>Сначала проверь Compose Remnawave. Если порт метрик не опубликован на loopback, добавь к существующему списку ports сервиса remnawave (не заменяй другие порты):</p><pre>- "127.0.0.1:3001:3001"</pre><p>Это потребует пересоздания контейнера Remnawave. Проверь тома и Compose-конфигурацию, запланируй короткое окно обслуживания. Не выполняй массовый перезапуск. В существующем блоке домена Caddy:</p><pre>handle /metrics {
    reverse_proxy 127.0.0.1:3001
}</pre><p>Проверь реальный путь Caddyfile. Для стандартной системной установки:</p><pre>caddy validate --config /etc/caddy/Caddyfile &amp;&amp;
systemctl reload caddy</pre><p>Откат: восстанови Caddyfile и Compose из резервных копий, проверь конфигурацию и примени только затронутые сервисы.</p></div>
<div data-proxy="ready" hidden><p>Изменять прокси не требуется.</p></div>
<p>Проверка без авторизации: ожидается HTTP 401. Если 200 — немедленно убери маршрут. Не публикуй 3001 на внешнем интерфейсе.</p><pre>curl -sS --max-time 10 -o /dev/null -w 'HTTP=%{http_code}\\n' <?=$e($row['origin'])?>/metrics</pre>
<p>Логин и пароль посмотри на сервере панели и введи ниже. Не отправляй их в чат.</p><pre>docker exec remnawave printenv METRICS_USER METRICS_PASS</pre>
</details><form method="post" action="<?=$e($url)?>" class="rw-form"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><input type="hidden" name="action" value="save_metrics"><div><label>Логин метрик</label><input class="form-control" name="metrics_user" maxlength="255" autocomplete="off" required></div><div><label>Пароль метрик</label><input class="form-control" type="password" name="metrics_pass" maxlength="4096" autocomplete="new-password" required></div><button class="btn btn-primary">Проверить и подключить метрики</button></form></details></div><?php endforeach;?>
<?php if(!$rows):?><p class="text-muted">Панели ещё не добавлены.</p><?php endif;?></div>
<script>
document.querySelectorAll('.rw-guide').forEach(guide=>{
 const select=guide.querySelector('.rw-proxy');
 select.addEventListener('change',()=>guide.querySelectorAll('[data-proxy]').forEach(block=>block.hidden=block.dataset.proxy!==select.value));
 guide.querySelectorAll('pre').forEach(pre=>{const btn=document.createElement('button');btn.type='button';btn.className='btn';btn.textContent='Копировать';btn.addEventListener('click',async()=>{try{await navigator.clipboard.writeText(pre.textContent);btn.textContent='Скопировано'}catch(e){const range=document.createRange();range.selectNodeContents(pre);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);btn.textContent='Выделено — скопируй'}});pre.after(btn)});
});
</script>
<?php
$Result['body_class']='vipv-settings-page';
$Result['content']=ob_get_clean();
$Result['path']=[['title'=>'Настройки']];
