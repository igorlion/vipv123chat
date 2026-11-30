<?php
function vipvSecretKey(): string {
    $path='/var/lib/vipv-secrets/master.key';
    $raw=@file_get_contents($path);
    if(!is_string($raw)||strlen($raw)!==32)throw new DomainException('Ключ шифрования не настроен. Выполните локальное обновление.');
    return $raw;
}
function vipvSecretEncrypt(string $value,string $context):string{
    if($value===''||strlen($value)>4096||preg_match('/[\x00-\x1f\x7f]/',$value))throw new DomainException('Недопустимый формат секрета.');
    $nonce=random_bytes(12);$tag='';
    $cipher=openssl_encrypt($value,'aes-256-gcm',vipvSecretKey(),OPENSSL_RAW_DATA,$nonce,$tag,$context,16);
    if($cipher===false)throw new DomainException('Не удалось зашифровать секрет.');
    return base64_encode($nonce.$tag.$cipher);
}
function vipvStoredSecret(array $row,string $kind):string{
    $encoded=$row[$kind.'_secret']??'';
    if($encoded==='')return '';
    $raw=base64_decode($encoded,true);
    if($raw===false||strlen($raw)<29)throw new DomainException('Некорректный зашифрованный секрет.');
    $value=openssl_decrypt(substr($raw,28),'aes-256-gcm',vipvSecretKey(),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),$row['token_key'].':'.$kind);
    if($value===false)throw new DomainException('Не удалось расшифровать секрет. Проверьте ключ.');
    return $value;
}
function vipvSecretSchema(PDO $db):void{
    $db->exec("ALTER TABLE vipv_rw_panels ADD COLUMN IF NOT EXISTS api_secret TEXT NULL, ADD COLUMN IF NOT EXISTS metrics_user VARCHAR(255) NULL, ADD COLUMN IF NOT EXISTS metrics_secret TEXT NULL");
}
