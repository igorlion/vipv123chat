<?php
function vipvEventsSchema(PDO $db):void {
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_rw_thresholds (panel_id BIGINT UNSIGNED NOT NULL,node_uuid CHAR(36) CHARACTER SET ascii NOT NULL,load_ratio DOUBLE NOT NULL DEFAULT 1.5,ram_percent DOUBLE NOT NULL DEFAULT 90,delay_seconds INT UNSIGNED NOT NULL DEFAULT 120,PRIMARY KEY(panel_id,node_uuid)) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_rw_event_state (panel_id BIGINT UNSIGNED NOT NULL,node_uuid VARCHAR(36) CHARACTER SET ascii NOT NULL,kind VARCHAR(32) CHARACTER SET ascii NOT NULL,pending_since BIGINT UNSIGNED NULL,last_seen BIGINT UNSIGNED NOT NULL DEFAULT 0,event_id BIGINT UNSIGNED NULL,PRIMARY KEY(panel_id,node_uuid,kind)) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_rw_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,panel_id BIGINT UNSIGNED NOT NULL,node_uuid VARCHAR(36) CHARACTER SET ascii NOT NULL,node_name VARCHAR(255) NOT NULL,kind VARCHAR(32) CHARACTER SET ascii NOT NULL,started_at BIGINT UNSIGNED NOT NULL,ended_at BIGINT UNSIGNED NULL,last_seen BIGINT UNSIGNED NOT NULL,detail VARCHAR(255) NOT NULL,KEY active_idx(ended_at,panel_id),KEY history_idx(started_at)) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_rw_collector_health (id TINYINT PRIMARY KEY,heartbeat BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB");
}
// null = unknown, never interpret missing telemetry as recovery.
// Only continuous observed breaches qualify; long gaps reset pending timers.
function vipvEventObserve(PDO $db,int $panel,string $uuid,string $name,string $kind,?bool $bad,int $delay,string $detail,int $now):void {
    $db->prepare('INSERT IGNORE INTO vipv_rw_event_state(panel_id,node_uuid,kind) VALUES (?,?,?)')->execute([$panel,$uuid,$kind]);
    $q=$db->prepare('SELECT * FROM vipv_rw_event_state WHERE panel_id=? AND node_uuid=? AND kind=? FOR UPDATE');
    $q->execute([$panel,$uuid,$kind]);$s=$q->fetch(PDO::FETCH_ASSOC);
    $pending=$s['pending_since']===null?null:(int)$s['pending_since'];$event=$s['event_id']===null?null:(int)$s['event_id'];
    if($bad===null){$pending=null;}
    elseif($bad){
        if($pending===null||$now-(int)$s['last_seen']>90)$pending=$now;
        if($event===null&&$now-$pending>=$delay){
            $db->prepare('INSERT INTO vipv_rw_events(panel_id,node_uuid,node_name,kind,started_at,last_seen,detail) VALUES (?,?,?,?,?,?,?)')->execute([$panel,$uuid,mb_substr($name,0,255),$kind,$pending,$now,$detail]);
            $event=(int)$db->lastInsertId();
        }
        if($event!==null)$db->prepare('UPDATE vipv_rw_events SET last_seen=?,detail=? WHERE id=? AND ended_at IS NULL')->execute([$now,$detail,$event]);
    }else{
        $pending=null;
        if($event!==null){$db->prepare('UPDATE vipv_rw_events SET ended_at=? WHERE id=? AND ended_at IS NULL')->execute([$now,$event]);$event=null;}
    }
    $db->prepare('UPDATE vipv_rw_event_state SET pending_since=?,last_seen=?,event_id=? WHERE panel_id=? AND node_uuid=? AND kind=?')->execute([$pending,$now,$event,$panel,$uuid,$kind]);
}
function vipvEventCycle(PDO $db,array $panel,?array $nodes,?array $inventory,bool $apiOk,bool $metricsEnabled,int $now):void{
    $id=(int)$panel['id'];
    $db->beginTransaction();
    try{
        vipvEventObserve($db,$id,'',$panel['name'],'api',!$apiOk,60,'REST API /api/nodes',$now);
        vipvEventObserve($db,$id,'',$panel['name'],'metrics',$metricsEnabled?($nodes===null):false,60,'HTTPS /metrics',$now);
        $q=$db->prepare('SELECT * FROM vipv_rw_thresholds WHERE panel_id=?');$q->execute([$id]);$thresholds=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $t)$thresholds[$t['node_uuid']]=$t;
        if($inventory!==null){
            foreach($inventory as $n){
                $uuid=strtolower((string)($n['uuid']??''));if(!preg_match('/^[a-f0-9-]{36}$/D',$uuid))continue;
                $name=(string)($n['name']??$uuid);$disabled=($n['isDisabled']??null)===true;
                $connected=$n['isConnected']??null;
                $p=$nodes[$uuid]??null;
                $t=$thresholds[$uuid]??['load_ratio'=>1.5,'ram_percent'=>90,'delay_seconds'=>120];
                $offline=$disabled?false:(is_bool($connected)?!$connected:null);
                vipvEventObserve($db,$id,$uuid,$name,'offline',$offline,60,'Статус подключения Remnawave',$now);
                $missing=$disabled||$connected===false||!$metricsEnabled?false:($nodes===null||$connected!==true?null:(!is_array($p)||!isset($p['cpu_load_avg_1m'],$p['cpu_count'],$p['memory_total_bytes'],$p['memory_free_bytes'],$p['network_rx_bytes_per_sec'],$p['network_tx_bytes_per_sec'])));
                vipvEventObserve($db,$id,$uuid,$name,'missing',$missing,90,'Неполные системные метрики ноды',$now);
                $valid=$connected===true&&!$disabled&&is_array($p)&&$metricsEnabled;
                $ratio=$valid&&($p['cpu_count']??0)>0&&isset($p['cpu_load_avg_1m'])?$p['cpu_load_avg_1m']/$p['cpu_count']:null;
                $ram=$valid&&($p['memory_total_bytes']??0)>0&&isset($p['memory_free_bytes'])&&$p['memory_free_bytes']<=$p['memory_total_bytes']?100*(1-$p['memory_free_bytes']/$p['memory_total_bytes']):null;
                $stop=$disabled||!$metricsEnabled;
                vipvEventObserve($db,$id,$uuid,$name,'load',$stop?false:($ratio===null?null:$ratio>=(float)$t['load_ratio']),(int)$t['delay_seconds'],$ratio===null?'Нет данных':'Load 1m / vCPU = '.round($ratio,2).' (порог '.$t['load_ratio'].')',$now);
                vipvEventObserve($db,$id,$uuid,$name,'ram',$stop?false:($ram===null?null:$ram>=(float)$t['ram_percent']),(int)$t['delay_seconds'],$ram===null?'Нет данных':'RAM total − free = '.round($ram,1).'% (порог '.$t['ram_percent'].'%)',$now);
            }
        }
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function vipvEventSummary(PDO $db):array{
    $panels=(int)$db->query('SELECT COUNT(*) FROM vipv_rw_panels')->fetchColumn();
    $beat=(int)$db->query('SELECT heartbeat FROM vipv_rw_collector_health WHERE id=1')->fetchColumn();
    $count=(int)$db->query('SELECT COUNT(*) FROM vipv_rw_events WHERE ended_at IS NULL')->fetchColumn();
    return ['active'=>$count,'panels'=>$panels,'heartbeat'=>$beat,'stale'=>$panels>0&&(!$beat||time()-$beat>120)];
}
