<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {http_response_code(404);exit;}
chdir(__DIR__);
require_once __DIR__.'/lib/vendor/autoload.php';
require_once __DIR__.'/ezcomponents/Base/src/base.php';
spl_autoload_register(['ezcBase','autoload'],true,false);
erLhcoreClassSystem::init();
ezcBaseInit::setCallback('ezcInitDatabaseInstance','erLhcoreClassLazyDatabaseConfiguration');
try {
    $user=erLhcoreClassModelUser::fetch(1);
    if (!$user instanceof erLhcoreClassModelUser) throw new RuntimeException('Администратор ID 1 не найден');
    $password=rtrim((string)fgets(STDIN),"\r\n");
    if(strlen($password)<8||strlen($password)>72||str_contains($password,chr(0)))throw new DomainException('Пароль должен содержать от 8 до 72 байт.');
    $user->setPassword($password);
    $user->session_id='';
    erLhcoreClassUser::getSession()->update($user);
    erLhcoreClassModelUserSession::revokeForUser($user->id);
    erLhcoreClassModelForgotPassword::deleteHash($user->id);
    echo "Пароль администратора изменён: ".$user->username.PHP_EOL;
} catch(Throwable $e) {
    fwrite(STDERR,($e instanceof DomainException?$e->getMessage():'Сброс не выполнен или выполнен частично. Проверь вход и журнал сервера.').PHP_EOL);
    exit(1);
}
