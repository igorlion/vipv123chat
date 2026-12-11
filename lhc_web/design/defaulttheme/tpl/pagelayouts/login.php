<!DOCTYPE html>

<html lang="<?php echo erConfigClassLhConfig::getInstance()->getOverrideValue('site','content_language')?>" dir="<?php echo erConfigClassLhConfig::getInstance()->getOverrideValue('site','dir_language')?>">
<head>
<?php include_once(erLhcoreClassDesign::designtpl('pagelayouts/parts/page_head.tpl.php'));?>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
body.vip-login-ui{--login-bg:#f4f6fa;--login-panel:#fff;--login-text:#182236;--login-muted:#65738a;--login-line:#e3e8f1;--login-accent:#465ec2;--login-button:#465ec2;--login-on:#fff;background:var(--login-bg);color:var(--login-text);font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",system-ui,sans-serif}
body.vip-login-ui[data-theme=dark]{color-scheme:dark;--login-bg:#101522;--login-panel:#1a2235;--login-text:#edf2ff;--login-muted:#a7b5d1;--login-line:#303b54;--login-accent:#aabaff;--login-button:#aabaff;--login-on:#172044}
body.vip-login-ui .modal{position:static!important;height:auto!important;min-height:100dvh;overflow:visible!important;padding:24px 16px;display:grid!important;place-items:center}
body.vip-login-ui .modal-dialog{width:100%;max-width:390px;margin:0 auto}
body.vip-login-ui .modal-content{border:1px solid var(--login-line);border-radius:22px;background:var(--login-panel);color:var(--login-text);box-shadow:0 12px 40px #0001;overflow:hidden}
body.vip-login-ui .modal-header{display:none}
body.vip-login-ui .modal-body{padding:26px}
body.vip-login-ui .vip-login-intro h1{font-size:23px;font-weight:650;letter-spacing:-.6px;margin:0 0 6px}
body.vip-login-ui .vip-login-intro p{font-size:13px;color:var(--login-muted);margin:0 0 24px}
body.vip-login-ui #form-start-chat .form-group{margin-bottom:16px}
body.vip-login-ui #form-start-chat label{font-size:13px;color:var(--login-text);margin-bottom:6px}
body.vip-login-ui #form-start-chat .form-control{font-size:16px;min-height:44px;background:var(--login-bg);color:var(--login-text);border:1px solid var(--login-line);border-radius:12px;padding:10px 12px}
body.vip-login-ui #form-start-chat .form-control:focus{border-color:var(--login-accent);box-shadow:0 0 0 3px color-mix(in srgb,var(--login-accent) 15%,transparent)}
body.vip-login-ui #form-start-chat input[type=checkbox]{accent-color:var(--login-accent)}
body.vip-login-ui #form-start-chat .btn-group{display:flex;flex-direction:column;gap:8px;width:100%}
body.vip-login-ui #form-start-chat .btn-group .btn{border-radius:12px!important;margin:0!important;padding:10px;font-size:14px;min-height:42px}
body.vip-login-ui #form-start-chat .btn-primary{background:var(--login-button);color:var(--login-on);border:0;font-weight:650}
body.vip-login-ui #form-start-chat .btn-outline-secondary{color:var(--login-accent);border:0;background:transparent}
body.vip-login-ui #form-start-chat .material-icons{display:none}
body.vip-login-ui .vip-login-debug{display:none}
html.vip-login-document{background:var(--login-document-bg,#f4f6fa)!important;color-scheme:light}
html.vip-login-document[data-theme=dark]{--login-document-bg:#101522;color-scheme:dark}
body.vip-login-ui.vip-login-embedded{background:var(--login-bg)!important}
body.vip-login-ui.vip-login-embedded .modal,body.vip-login-ui.vip-login-embedded .modal-dialog,body.vip-login-ui.vip-login-embedded .modal-body{background:transparent!important}
body.vip-login-ui.vip-login-embedded .modal-content{color:var(--login-text)!important}
body.vip-login-ui.vip-login-embedded .modal{min-height:100dvh;padding:18px}
body.vip-login-ui.vip-login-embedded .modal-content{background:transparent;border:0;box-shadow:none}
body.vip-login-ui.vip-login-embedded .modal-body{padding:12px}
body.vip-login-ui.vip-login-embedded> .container-fluid{display:none}
@media(max-width:450px){body.vip-login-ui .modal-body{padding:20px}}
</style>
</head>
<body>

<div class="modal d-block" tabindex="-1" role="dialog">
<div class="modal-dialog<?php isset($Result['modal_size']) ? print ' ' . $Result['modal_size'] : ''?>">
	<div class="modal-content">
		<div class="modal-header">
			<span><a href="<?php echo erLhcoreClassDesign::baseurl()?>" title="<?php echo erTranslationClassLhTranslation::getInstance()->getTranslation('pagelayout/pagelayout','Home')?>"><img src="<?php echo erLhcoreClassDesign::design('images/general/logo_login.png');?>" class="img-fluid" alt="<?php echo erConfigClassLhConfig::getInstance()->getSetting( 'site', 'title' )?>" title="<?php echo erConfigClassLhConfig::getInstance()->getSetting( 'site', 'title' )?>"></a></span>
		</div>
		<div class="modal-body">
                <?php echo $Result['content'];?>
        </div>
	</div>
</div>
</div>


<div class="container-fluid">
<?php include_once(erLhcoreClassDesign::designtpl('pagelayouts/parts/page_footer.tpl.php'));?>
</div>

<?php if (erConfigClassLhConfig::getInstance()->getSetting( 'site', 'debug_output' ) == true) {
    $debug = ezcDebug::getInstance();
    echo "<div><pre class='bg-light text-dark m-2 p-2 border'>" . json_encode(erLhcoreClassUser::$permissionsChecks, JSON_PRETTY_PRINT) . "</pre></div>";
    echo $debug->generateOutput();
} ?>
<script>
(function(){
if(!document.querySelector('.vip-login-intro'))return;
const body=document.body, media=matchMedia('(prefers-color-scheme: dark)'), embedded=window.parent!==window, origin='https://vpanel.security12.tech';
body.classList.add('vip-login-ui');if(embedded)body.classList.add('vip-login-embedded');
let theme='auto';try{theme=localStorage.getItem('vipv-admin-theme')||'auto'}catch(e){}
function apply(){const mode=theme==='auto'?(media.matches?'dark':'light'):theme;body.dataset.theme=mode;document.documentElement.classList.add('vip-login-document');document.documentElement.dataset.theme=mode}
apply();media.addEventListener('change',apply);
if(embedded){window.addEventListener('message',e=>{if(e.origin!==origin||e.source!==window.parent||e.data?.type!=='vpanel-support-appearance')return;const p=e.data;if(['light','dark'].includes(p.theme)){theme=p.theme;apply()}if(typeof p.accent==='string'&&/^#[0-9a-f]{6}$/i.test(p.accent)){body.style.setProperty('--login-accent',p.accent);body.style.setProperty('--login-button',p.accent);const rgb=p.accent.slice(1).match(/../g).map(x=>parseInt(x,16));body.style.setProperty('--login-on',rgb[0]*.299+rgb[1]*.587+rgb[2]*.114>145?'#101522':'#fff')}});window.parent.postMessage({type:'vipv-support-login-required'},origin)}
})();
</script>
</body>
</html>