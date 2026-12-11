<div class="vip-login-intro"><h1>Вход в техподдержку</h1><p>Войди в аккаунт оператора, чтобы отвечать на сообщения.</p></div>

<?php if (isset($errors)) : ?>
		<?php include(erLhcoreClassDesign::designtpl('lhkernel/validation_error.tpl.php'));?>
<?php endif; ?>

<?php if (isset($logout_reason)) : ?>
	<?php include(erLhcoreClassDesign::designtpl('lhuser/logout_reason.tpl.php'));?>
<?php endif;?>

<?php if (isset($session_ended)) : ?>
    <?php $errors = array(erTranslationClassLhTranslation::getInstance()->getTranslation('user/login','Your session has ended. Please login!')); ?>
    <?php include(erLhcoreClassDesign::designtpl('lhkernel/validation_error.tpl.php'));?>
<?php endif;?>

<form id="form-start-chat" method="post" action="<?php echo erLhcoreClassDesign::baseurl('user/login')?>">

<?php if (isset($crossdomain) && $crossdomain == true) : ?>
    <input type="hidden" name="cookie" value="crossdomain" />
<?php endif; ?>

<div class="form-group">
    <label>Логин или электронная почта</label>
    <input class="form-control" type="text" name="Username" value="<?php echo htmlspecialchars(is_string($_POST['Username'] ?? null) ? substr($_POST['Username'],0,254) : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>" autocomplete="<?php echo $passkeyLoginAvailable ? 'username webauthn' : 'username'?>" />
</div>

<div class="form-group">
    <label>Пароль</label>
    <input type="password" class="form-control" name="Password" value="" autocomplete="current-password" />
</div>

<div class="form-group">
    <label class="mb-1"><input class="input-checkbox me-1" type="checkbox" name="rememberMe" value="1" <?php if(($_POST['rememberMe']??null)==1)echo 'checked';?>>Оставаться в системе</label>
</div>

<?php include(erLhcoreClassDesign::designtpl('lhuser/oauth_login_multiinclude_tab.tpl.php'));?>

<?php include(erLhcoreClassDesign::designtpl('lhkernel/csfr_token.tpl.php'));?>

    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center">
        <div class="btn-group btn-group-sm text-nowrap" role="group" aria-label="Login">
            <button type="submit" class="btn btn-primary" name="Login" value="Login"><span class="material-icons me-1">login</span>Войти</button>
            <?php if ($passkeyLoginAvailable) : ?>
            <button type="button" class="btn btn-outline-secondary" data-lh-passkey-login data-options-url="<?php echo erLhcoreClassDesign::baseurl('user/passkeylogin')?>/options" data-verify-url="<?php echo erLhcoreClassDesign::baseurl('user/passkeylogin')?>/verify"><span class="material-icons me-1">passkey</span>Вход с ключом доступа</button>
            <?php endif;?>
            <a class="btn btn-outline-secondary" href="<?php echo erLhcoreClassDesign::baseurl('user/forgotpassword')?>"><span class="material-icons me-1">lock_reset</span>Забыли пароль?</a>
        </div>
        <div class="text-muted small fs11 vip-login-debug"><em title="<?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('user/login','Taken time');?> - <?php echo round((microtime(true) - erLhcoreClassLazyDatabaseConfiguration::$connectionStartTime) * 1000, 2)?> ms"><?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('user/login','Your IP');?>: <?php echo htmlspecialchars(erLhcoreClassIPDetect::getIP());?></em>
        <div class="hide"><br><em>Server: <?php echo time();?> / User: <script>document.write(Math.round((new Date()).getTime()/1000));</script></em></div></div>
    </div>

<?php if ($passkeyLoginAvailable) : ?>
<div class="text-danger small mt-1" id="lh-passkey-login-error"></div>
<?php endif;?>

<input type="hidden" name="redirect" value="<?php echo htmlspecialchars($redirect_url);?>" />

<?php $captchaAction = 'login_action'; ?>
<?php include(erLhcoreClassDesign::designtpl('lhkernel/recaptcha.tpl.php'));?>



</form>
