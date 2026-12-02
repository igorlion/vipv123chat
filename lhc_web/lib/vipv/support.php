<?php
require_once __DIR__.'/remnawave.php';
function vipvSupportEnabled():bool {
    return is_string(getenv('VPANEL_SUPPORT_URL'))&&getenv('VPANEL_SUPPORT_URL')!==''&&is_string(getenv('VPANEL_SUPPORT_TOKEN'))&&getenv('VPANEL_SUPPORT_TOKEN')!=='';
}
function vipvSupportGet(string $path):array {
    $base=rtrim((string)getenv('VPANEL_SUPPORT_URL'),'/');$token=(string)getenv('VPANEL_SUPPORT_TOKEN');
    if(!preg_match('~\Ahttp://[a-zA-Z0-9][a-zA-Z0-9.-]*:8082\z~D',$base)||!preg_match('/\A[A-Za-z0-9_-]{43,128}\z/D',$token))throw new DomainException('Интеграция Vpanel не настроена.');
    if(!in_array($path,['/internal/v1/infrastructure','/internal/v1/panels'],true)&&!preg_match('~\A/internal/v1/(?:users/[a-f0-9]{64}/[0-9]{1,6}|lookup/[a-f0-9]{64}/[A-Za-z0-9_.-]{1,128}|subscription/[a-f0-9]{64}/[A-Za-z0-9_.-]{1,128}/[1-9][0-9]{0,19})\z~D',$path))throw new DomainException('Недопустимый запрос.');
    $body='';$ch=curl_init($base.$path);
    curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],CURLOPT_PROTOCOLS_STR=>'HTTP',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>10,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>2097152)return 0;$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);unset($ch,$token);
    if($ok&&$code!==200){
        $err=json_decode($body,true);
        if(($err['error']??null)==='user_not_found')throw new DomainException('Пользователь не найден в выбранной панели.');
        if(($err['error']??null)==='panel_permission')throw new DomainException('Токен Vpanel не имеет доступа к пользователям Remnawave.');
    }
    if(!$ok||$code!==200)throw new DomainException('Данные Vpanel недоступны.');
    $data=json_decode($body,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($data)||($data['version']??null)!==1)throw new DomainException('Неизвестный формат Vpanel.');
    return $data;
}
function vipvSupportLinkSchema(PDO $db):void {
    try{$db->query('SELECT account_id,panel_key,identity FROM vipv_support_links LIMIT 0');}
    catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1146)throw $e;
        $db->exec("CREATE TABLE IF NOT EXISTS vipv_support_links(account_id BIGINT UNSIGNED PRIMARY KEY,panel_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,identity VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,username VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,panel_name VARCHAR(255) NOT NULL,UNIQUE KEY support_identity(panel_key,identity),FOREIGN KEY(account_id) REFERENCES vipv_portal_accounts(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}
function vipvSupportLink(PDO $db,int $id):?array {
    vipvSupportLinkSchema($db);
    $q=$db->prepare('SELECT * FROM vipv_support_links WHERE account_id=?');$q->execute([$id]);$link=$q->fetch(PDO::FETCH_ASSOC);
    if($link)return $link;
    // Keep legacy links readable until explicitly rebound or unbound.
    try{$q=$db->prepare('SELECT l.username,l.user_id,p.origin,p.name FROM vipv_rw_links l JOIN vipv_rw_panels p ON p.id=l.panel_id WHERE l.account_id=?');$q->execute([$id]);$old=$q->fetch(PDO::FETCH_ASSOC);}
    catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1146)throw $e;$old=false;}
    return $old?['panel_key'=>hash('sha256',vipvPanelOrigin($old['origin'])),'identity'=>(string)$old['user_id'],'username'=>$old['username'],'panel_name'=>$old['name'],'legacy'=>true]:null;
}
function vipvSupportLookup(string $key,string $username):array {
    if(!preg_match('/\A[a-f0-9]{64}\z/D',$key)||!preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D',$username))throw new DomainException('Выберите панель и укажите username Remnawave.');
    $u=vipvSupportGet('/internal/v1/lookup/'.$key.'/'.$username);
    if(($u['panel_key']??null)!==$key||($u['username']??null)!==$username||!is_string($u['identity']??null)||!preg_match('/\A(?:[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}|[1-9][0-9]{0,19})\z/D',$u['identity']))throw new DomainException('Не удалось подтвердить пользователя.');
    return $u;
}
function vipvSupportSubscription(array $link):array {
    if(!empty($link['legacy']))return vipvSupportGet('/internal/v1/subscription/'.$link['panel_key'].'/'.$link['username'].'/'.$link['identity']);
    $u=vipvSupportLookup($link['panel_key'],$link['username']);
    if($u['identity']!==$link['identity'])throw new DomainException('Пользователь изменился. Проверьте привязку.');
    return $u;
}
function vipvSupportUnbind(PDO $db,int $id):void {
    $q=$db->prepare('DELETE FROM vipv_support_links WHERE account_id=?');$q->execute([$id]);
    try{$q=$db->prepare('DELETE FROM vipv_rw_links WHERE account_id=?');$q->execute([$id]);}
    catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1146)throw $e;}
}
function vipvSupportDiagnostics(PDO $db,int $client,string $part):array {
    $link=vipvSupportLink($db,$client);
    $out=['linked'=>(bool)$link,'configured'=>vipvSupportEnabled()];
    if(!$link)return $out;
    $out['username']=$link['username'];$out['panel_name']=$link['panel_name'];
    if(!$out['configured'])return $out;
    $key=$link['panel_key'];
    if($part==='subscription'){
        $s=vipvSupportSubscription($link);
        $out['subscription']=array_intersect_key($s,array_flip(['checked_at','username','status','expires_at','traffic_limit','traffic_used','device_limit','last_online','last_node','last_node_known']));
    }else{
        $s=vipvSupportGet('/internal/v1/infrastructure');$panel=null;
        foreach($s['panels']??[] as $p)if(($p['panel_key']??null)===$key){if($panel!==null)throw new DomainException('Неоднозначная панель Vpanel.');$panel=$p;}
        $out['collector_stale']=($s['summary']['stale']??true)!==false;
        $out['panel']=$panel;
        $out['incidents']=$panel?array_values(array_filter($s['incidents']??[],static fn($e)=>($e['panel_id']??null)===$panel['id'])):[];
        $out['incidents_truncated']=($s['incidents_truncated']??true)!==false;
    }
    return $out;
}
