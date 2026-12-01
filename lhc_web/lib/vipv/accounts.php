<?php
declare(strict_types=1);

// Shared account storage. MariaDB 10.11 (compose.local.yaml).
function portalDb(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $config = require dirname(__DIR__,2).'/settings/settings.ini.php';
    $db = $config['settings']['db'];
    $connection = new PDO(
        'mysql:host='.$db['host'].';port='.($db['port'] ?? 3306).';dbname='.$db['database'].';charset=utf8mb4',
        $db['user'],$db['password'],
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]
    );
    // Normal requests do not take DDL locks. Existing installations migrate once.
    try {
        $connection->query('SELECT disabled,auth_version FROM vipv_portal_accounts LIMIT 0');
    } catch (PDOException $e) {
        if (!in_array((int)($e->errorInfo[1] ?? 0),[1054,1146],true)) throw $e;
        $connection->exec("CREATE TABLE IF NOT EXISTS vipv_portal_accounts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            login VARCHAR(64) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            failed_attempts INT UNSIGNED NOT NULL DEFAULT 0,
            locked_until BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            disabled TINYINT UNSIGNED NOT NULL DEFAULT 0,
            auth_version BIGINT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB");
        $connection->exec('ALTER TABLE vipv_portal_accounts ADD COLUMN IF NOT EXISTS disabled TINYINT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS auth_version BIGINT UNSIGNED NOT NULL DEFAULT 0');
    }
    // The operator inbox must work before the first client sends a message.
    try {
        $connection->query('SELECT account_id,chat_id FROM vipv_portal_chats LIMIT 0');
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0)!==1146) throw $e;
        $connection->exec("CREATE TABLE IF NOT EXISTS vipv_portal_chats (
            account_id BIGINT UNSIGNED NOT NULL,
            chat_id BIGINT UNSIGNED NOT NULL UNIQUE,
            PRIMARY KEY(account_id,chat_id)
        ) ENGINE=InnoDB");
    }
    $pdo = $connection;
    return $pdo;
}
function portalAccountPassword(string $password): string {
    if (!preg_match('/\\A(?=.*[A-Z])(?=.*[0-9])[A-Za-z0-9]{8,72}\\z/D',$password)) throw new DomainException('Пароль: 8–72 латинских букв и цифр, минимум одна заглавная буква и одна цифра, без спецсимволов.');
    return password_hash($password,PASSWORD_DEFAULT);
}
function portalAccountCreate(PDO $db,string $login,string $password): void {
    if (!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/D',$login)) throw new DomainException('Логин: 3–64 латинских символа, цифры, точка, дефис или подчёркивание.');
    $q=$db->prepare('INSERT INTO vipv_portal_accounts(login,password_hash) VALUES (?,?)');
    $q->execute([$login,portalAccountPassword($password)]);
}
