'use strict';
// Deliberately no Cache Storage and no offline copy of authenticated pages.
self.addEventListener('install',()=>self.skipWaiting());
self.addEventListener('activate',event=>event.waitUntil(self.clients.claim()));
self.addEventListener('fetch',event=>{
 const url=new URL(event.request.url);
 if(event.request.method!=='GET'||url.origin!==self.location.origin||url.pathname!=='/portal.php'||event.request.mode!=='navigate')return;
 event.respondWith(fetch(event.request).catch(()=>new Response('<!doctype html><html lang="ru"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Нет связи</title><body style="font:16px system-ui;padding:24px"><h1>Нет связи с поддержкой</h1><p>Проверьте интернет и обновите страницу. Переписка не хранится в офлайн-кеше.</p><a href="/portal.php">Повторить</a></body></html>',{status:503,headers:{'Content-Type':'text/html; charset=UTF-8','Cache-Control':'no-store','Content-Security-Policy':"default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'"}})));
});
