<?php
require_once __DIR__.'/rw-secrets.php';
function vipvPanelOrigin(string $value): string {
    $value=rtrim(trim($value),'/');
    if(!preg_match('~\Ahttps://([a-z0-9](?:[a-z0-9.-]*[a-z0-9])?)(?::443)?\z~Di',$value,$m)||strlen($m[1])>253||!filter_var($m[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)||!str_contains($m[1],'.')||filter_var($m[1],FILTER_VALIDATE_IP))throw new DomainException('Укажите HTTPS-адрес панели: https://panel.example.com, без пути и параметров.');
    return 'https://'.strtolower($m[1]);
}
function vipvPanelToken(string $key): string {
    // Existing environment credentials remain supported.
    $token=getenv('VIPV_RW_TOKEN_'.$key);
    return is_string($token)&&preg_match('/\A[!-~]{1,4096}\z/D',$token)?$token:'';
}
function vipvPanelGet(array $row,string $path): array {
    if(!preg_match('~^/api/(?:system/stats|system/nodes/metrics|nodes|hosts|users/by-username/[a-zA-Z0-9_.%\~-]+|users/[0-9]+)$~D', $path))throw new DomainException('Недопустимый метод API.');
    $origin=vipvPanelOrigin($row['origin']);$host=parse_url($origin,PHP_URL_HOST);$token=vipvStoredSecret($row,'api') ?: vipvPanelToken($row['token_key']);
    if($token==='')throw new DomainException('Токен не настроен на сервере.');
    if(!function_exists('curl_init'))throw new DomainException('PHP cURL недоступен.');
    // Only public IPv4 destinations; resolve once and pin the address to prevent DNS rebinding.
    $records=@gethostbynamel($host);
    if(!$records)throw new DomainException('Не удалось разрешить DNS-имя панели.');
    foreach($records as $ip)if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE))throw new DomainException('Адрес панели не является публичным IPv4.');
    $ch=curl_init($origin.$path);$body='';
    curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json'],CURLOPT_PROTOCOLS_STR=>'HTTPS',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_RESOLVE=>[$host.':443:'.$records[0]],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>1048576)return 0;$body.=$chunk;return strlen($chunk);}]);
    $ok=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);unset($ch,$token);
    if($ok===false)throw new DomainException('Не удалось установить защищённое соединение с API.');
    if($code!==200)throw new DomainException('API вернул HTTP '.$code.'. Проверьте адрес, токен и разрешения.');
    $json=json_decode($body,true);
    if(!is_array($json)||!isset($json['response'])||!is_array($json['response']))throw new DomainException('Ответ не соответствует формату Remnawave API.');
    return $json['response'];
}
function vipvPanelTest(array $row): string {vipvPanelGet($row,'/api/system/stats');return 'Соединение с API подтверждено (HTTP 200).';}

function vipvMetricsGet(array $row,bool $verifyProtected=false):array {
    $user=$row['metrics_user']??'';$pass=vipvStoredSecret($row,'metrics');
    if($user===''||$pass==='')throw new DomainException('Расширенные метрики не настроены.');
    $origin=vipvPanelOrigin($row['origin']);$host=parse_url($origin,PHP_URL_HOST);
    $records=@gethostbynamel($host);
    if(!$records)throw new DomainException('DNS панели недоступен.');
    foreach($records as $ip)if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE))throw new DomainException('Адрес панели не является публичным IPv4.');
    $ch=curl_init($origin.'/metrics');$body='';
    curl_setopt_array($ch,[CURLOPT_HTTPGET=>true,CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,CURLOPT_USERPWD=>$user.':'.$pass,CURLOPT_HTTPHEADER=>['Accept: text/plain'],CURLOPT_PROTOCOLS_STR=>'HTTPS',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',CURLOPT_RESOLVE=>[$host.':443:'.$records[0]],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>8,CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$body){if(strlen($body)+strlen($chunk)>4194304)return 0;$body.=$chunk;return strlen($chunk);}]);
    if($verifyProtected){
        curl_setopt($ch,CURLOPT_USERPWD,null);
        $probe=curl_exec($ch);$probeCode=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        if($probe===false||$probeCode!==401)throw new DomainException('HTTPS /metrics должен возвращать 401 без авторизации (получен HTTP '.$probeCode.').');
        $body='';curl_setopt($ch,CURLOPT_USERPWD,$user.':'.$pass);
    }
    $ok=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);unset($ch,$pass);
    if($ok===false||$code!==200)throw new DomainException('Метрики недоступны (HTTP '.$code.'). Проверьте HTTPS /metrics и авторизацию.');
    $allowed=['online_users','status','network_rx_bytes_per_sec','network_tx_bytes_per_sec','network_rx_bytes_total','network_tx_bytes_total','memory_total_bytes','memory_free_bytes','uptime_seconds','cpu_count','cpu_load_avg_1m','cpu_load_avg_5m','cpu_load_avg_15m','inbound_upload_bytes','inbound_download_bytes','outbound_upload_bytes','outbound_download_bytes'];
    $nodes=[];
    foreach(explode("\n",$body) as $line){
        if(!preg_match('/^remnawave_node_([a-z0-9_]+)\{(.*)\}\s+([0-9.eE+\-]+)(?:\s+\d+)?\s*$/D',$line,$m)||!in_array($m[1],$allowed,true))continue;
        if(!preg_match('/(?:^|,)node_uuid="([0-9a-fA-F-]{36})"(?:,|$)/',$m[2],$u)||!is_numeric($m[3]))continue;
        $v=(float)$m[3];if(!is_finite($v)||$v<0)continue;
        $id=strtolower($u[1]);
        if(preg_match('/^(inbound|outbound)_(upload|download)_bytes$/',$m[1],$d)){
            if(!preg_match('/(?:^|,)tag="([a-zA-Z0-9_.:\/ -]{1,256})"(?:,|$)/',$m[2],$t))continue;
            $nodes[$id][$d[1].'s'][$t[1]][$d[2]]=$v;
        }else $nodes[$id][$m[1]]=$v;
    }
    if(!$nodes)throw new DomainException('Ответ не содержит метрик нод Remnawave.');
    return $nodes;
}
