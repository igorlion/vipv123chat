<?php
function vipvHistorySchema(PDO $db):void {
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_rw_history (panel_id BIGINT UNSIGNED NOT NULL,node_uuid CHAR(36) CHARACTER SET ascii NOT NULL,sampled_at BIGINT UNSIGNED NOT NULL,online DOUBLE NULL,load1 DOUBLE NULL,load5 DOUBLE NULL,load15 DOUBLE NULL,ram_percent DOUBLE NULL,rx DOUBLE NULL,tx DOUBLE NULL,PRIMARY KEY(panel_id,node_uuid,sampled_at),KEY expiry(sampled_at)) ENGINE=InnoDB");
    $db->exec("CREATE TABLE IF NOT EXISTS vipv_rw_snapshots (panel_id BIGINT UNSIGNED PRIMARY KEY,sampled_at BIGINT UNSIGNED NOT NULL,attempted_at BIGINT UNSIGNED NOT NULL,payload MEDIUMTEXT NOT NULL,error_text VARCHAR(512) NOT NULL DEFAULT '') ENGINE=InnoDB");
}
function vipvHistoryStore(PDO $db,int $panel,array $nodes,int $now):void {
    $q=$db->prepare('INSERT INTO vipv_rw_history(panel_id,node_uuid,sampled_at,online,load1,load5,load15,ram_percent,rx,tx) VALUES (?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE online=VALUES(online),load1=VALUES(load1),load5=VALUES(load5),load15=VALUES(load15),ram_percent=VALUES(ram_percent),rx=VALUES(rx),tx=VALUES(tx)');
    $sample=intdiv($now,30)*30;
    foreach($nodes as $uuid=>$n){
        if(!is_array($n)||!preg_match('/^[a-f0-9-]{36}$/D',$uuid))continue;
        $online=$n['status']??null;
        $valid=$online===1.0||$online===1;
        $total=$n['memory_total_bytes']??null;$free=$n['memory_free_bytes']??null;
        $ram=$total>0&&$free!==null&&$free<=$total?100*($total-$free)/$total:null;
        $q->execute([$panel,$uuid,$sample,$valid?($n['online_users']??null):null,$valid?($n['cpu_load_avg_1m']??null):null,$valid?($n['cpu_load_avg_5m']??null):null,$valid?($n['cpu_load_avg_15m']??null):null,$valid?$ram:null,$valid?($n['network_rx_bytes_per_sec']??null):null,$valid?($n['network_tx_bytes_per_sec']??null):null]);
    }
}
function vipvHistoryRead(PDO $db,int $panel,string $uuid,int $hours,?int $anchor=null):array {
    if(!in_array($hours,[1,6,24,168],true)||!preg_match('/^[a-f0-9-]{36}$/D',$uuid))throw new DomainException('Недопустимый диапазон истории.');
    $step=match($hours){1=>30,6=>60,24=>180,168=>900};
    $end=intdiv($anchor??time(),$step)*$step;
    $q=$db->prepare('SELECT FLOOR(sampled_at / '.$step.') * '.$step.' AS t,MAX(online) AS online,AVG(load1) AS load1,AVG(load5) AS load5,AVG(load15) AS load15,AVG(ram_percent) AS ram,AVG(rx) AS rx,AVG(tx) AS tx FROM vipv_rw_history WHERE panel_id=? AND node_uuid=? AND sampled_at>=? AND sampled_at<? GROUP BY t ORDER BY t');
    $q->execute([$panel,$uuid,$end-$hours*3600,$end+$step]);
    $rows=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){$t=(int)$row['t'];foreach($row as $k=>$v)$row[$k]=$v===null?null:(in_array($k,['t','online'],true)?(int)$v:(float)$v);$rows[$t]=$row;}
    $out=[];for($t=$end-$hours*3600;$t<=$end;$t+=$step)$out[]=$rows[$t]??['t'=>$t,'online'=>null,'load1'=>null,'load5'=>null,'load15'=>null,'ram'=>null,'rx'=>null,'tx'=>null];
    return $out;
}
