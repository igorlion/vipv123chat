<?php
require_once __DIR__.'/remnawave.php';
function vipvSupportEnabled():bool {
    return is_string(getenv('VPANEL_SUPPORT_URL'))&&getenv('VPANEL_SUPPORT_URL')!==''&&is_string(getenv('VPANEL_SUPPORT_TOKEN'))&&getenv('VPANEL_SUPPORT_TOKEN')!=='';
}
function vipvSupportGet(string $path):array {
    $base=rtrim((string)getenv('VPANEL_SUPPORT_URL'),'/');$token=(string)getenv('VPANEL_SUPPORT_TOKEN');
    if(!preg_match('~\Ahttp://[a-zA-Z0-9][a-zA-Z0-9.-]*:8082\z~D',$base)||!preg_match('/\A[A-Za-z0-9_-]{43,128}\z/D',$token))throw new DomainException('Интеграция Vpanel не настроена.');
    if($path!=='/internal/v1/infrastructure'&&!preg_match('~\A/internal/v1/subscription/[a-f0-9]{64}/[A-Za-z0-9_.-]{1,128}/[1-9][0-9]{0,19}\z~D',$path))throw new DomainException('Недопустимый запрос.');
    $body='';$ch=curl_init($base.$path);
    curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],CURLOPT_PROTOCOLS_STR=>'HTTP',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>10,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>2097152)return 0;$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);unset($ch,$token);
    if(!$ok||$code!==200)throw new DomainException('Данные Vpanel недоступны.');
    $data=json_decode($body,true,512,JSON_THROW_ON_ERROR);
    if(!is_array($data)||($data['version']??null)!==1)throw new DomainException('Неизвестный формат Vpanel.');
    return $data;
}
function vipvSupportDiagnostics(PDO $db,int $client,string $part):array {
    $q=$db->prepare('SELECT l.username,l.user_id,p.origin,p.name FROM vipv_rw_links l JOIN vipv_rw_panels p ON p.id=l.panel_id WHERE l.account_id=?');
    try{$q->execute([$client]);$link=$q->fetch(PDO::FETCH_ASSOC);}catch(PDOException $e){if((int)($e->errorInfo[1]??0)!==1146)throw $e;$link=false;}
    $out=['linked'=>(bool)$link,'configured'=>vipvSupportEnabled()];
    if(!$link)return $out;
    $out['username']=$link['username'];$out['panel_name']=$link['name'];
    if(!$out['configured'])return $out;
    $key=hash('sha256',vipvPanelOrigin($link['origin']));
    if($part==='subscription'){
        if(!preg_match('/\A[A-Za-z0-9_.-]{1,128}\z/D',$link['username'])||!preg_match('/\A[1-9][0-9]{0,19}\z/D',(string)$link['user_id']))throw new DomainException('Проверьте привязку клиента.');
        $s=vipvSupportGet('/internal/v1/subscription/'.$key.'/'.$link['username'].'/'.$link['user_id']);
        $out['subscription']=array_intersect_key($s,array_flip(['checked_at','username','status','expires_at','traffic_limit','traffic_used','device_limit']));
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
