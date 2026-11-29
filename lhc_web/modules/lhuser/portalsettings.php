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
    if($_SERVER['REQUEST_METHOD']==='POST'){
        if(!is_string($_POST['csfr_token']??null)||!$currentUser->validateCSFRToken($_POST['csfr_token'])){http_response_code(403);exit('Invalid CSRF token');}
        $action=$_POST['action']??'';
        if($action==='add'){
            $name=is_string($_POST['name']??null)?trim($_POST['name']):'';
            $origin=is_string($_POST['origin']??null)?vipvPanelOrigin($_POST['origin']):'';
            if($name===''||!mb_check_encoding($name,'UTF-8')||mb_strlen($name)>64||$origin==='')throw new DomainException('Укажите название и адрес панели.');
            $key=strtoupper(bin2hex(random_bytes(8)));
            $q=$db->prepare('INSERT INTO vipv_rw_panels(name,origin,token_key) VALUES (?,?,?)');$q->execute([$name,$origin,$key]);
            header('Location: '.$url.'?saved=1',true,303);exit;
        }elseif($action==='test'){
            $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $q=$db->prepare('SELECT * FROM vipv_rw_panels WHERE id=?');$q->execute([$id]);$row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row)throw new DomainException('Панель не найдена.');
            $notice=$row['name'].': '.vipvPanelTest($row);
        }else throw new DomainException('Неизвестное действие.');
    }
}catch(DomainException $ex){$error=$ex->getMessage();}
catch(Throwable $ex){$error='Не удалось выполнить операцию. Проверьте настройки или уникальность названия.';error_log('vipv panel settings: '.get_class($ex));}
if(isset($db)){try{$rows=$db->query('SELECT * FROM vipv_rw_panels ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $ex){$error='Список панелей недоступен.';}}
$token=$e($currentUser->getCSFRToken());
ob_start();
?>
<style>.rw-settings{max-width:1000px;margin:0 auto}.rw-settings .rw-form{display:grid;grid-template-columns:1fr 2fr auto;gap:12px;align-items:end}.rw-settings .rw-item{display:flex;gap:15px;justify-content:space-between;align-items:center;flex-wrap:wrap}.rw-settings .rw-item h2{margin:0 0 4px}.rw-settings .rw-key{overflow-wrap:anywhere;font-size:12px;color:var(--vipv-muted)}.rw-settings .rw-present{color:#159b62}.rw-settings .rw-missing{color:var(--vipv-muted)}@media(max-width:700px){.rw-settings .rw-form{grid-template-columns:1fr}}</style>
<div class="rw-settings"><p class="account-intro">Подключения к Remnawave. Только чтение данных; подписки и настройки VPN не изменяются.</p>
<?php if($error!==''):?><div class="alert alert-danger" role="alert"><?=$e($error)?></div><?php elseif($notice!==''):?><div class="alert alert-success" role="status"><?=$e($notice)?></div><?php elseif(isset($_GET['saved'])):?><div class="alert alert-success">Панель добавлена. Настройте токен на сервере.</div><?php endif;?>
<div class="card"><h2>Добавить панель</h2><form method="post" action="<?=$e($url)?>" class="rw-form"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="action" value="add"><div><label for="rw-name">Название</label><input class="form-control" id="rw-name" name="name" maxlength="64" required placeholder="Панель 1"></div><div><label for="rw-origin">Адрес HTTPS</label><input class="form-control" id="rw-origin" name="origin" type="url" maxlength="280" required placeholder="https://panel.example.com"></div><button class="btn btn-primary">Добавить</button></form></div>
<?php foreach($rows as $row):?><div class="card rw-item"><div><h2><?=$e($row['name'])?></h2><div class="small text-muted"><?=$e($row['origin'])?></div><div class="rw-key">Переменная токена: VIPV_RW_TOKEN_<?=$e($row['token_key'])?></div><div class="<?=vipvPanelToken($row['token_key'])!==''?'rw-present':'rw-missing'?> small"><?=vipvPanelToken($row['token_key'])!==''?'Токен настроен':'Токен не настроен'?></div></div><form method="post" action="<?=$e($url)?>"><input type="hidden" name="csfr_token" value="<?=$token?>"><input type="hidden" name="id" value="<?=(int)$row['id']?>"><button class="btn" name="action" value="test" <?=vipvPanelToken($row['token_key'])===''?'disabled':''?>>Проверить API</button></form></div><?php endforeach;?>
<?php if(!$rows):?><p class="text-muted">Панели ещё не добавлены.</p><?php endif;?></div>
<?php
$Result['body_class']='vipv-settings-page';
$Result['content']=ob_get_clean();
$Result['path']=[['title'=>'Настройки']];
