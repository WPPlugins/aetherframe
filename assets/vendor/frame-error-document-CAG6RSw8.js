const e=e=>e.replace(/&/g,`&amp;`).replace(/</g,`&lt;`).replace(/>/g,`&gt;`).replace(/"/g,`&quot;`).replace(/'/g,`&#39;`),t=e=>`<!doctype html>\
<html lang=en>\
<meta charset=utf-8>\
<meta name=viewport content="width=device-width,initial-scale=1">\
<title>aetherframe</title>\
${e}\
<style>\
html,body{margin:0;padding:0;height:100%;background:#fafafa;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;color:#1f2937}\
.af-err{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;padding:24px;box-sizing:border-box}\
.af-err-card{max-width:340px;text-align:center}\
.af-err-glyph{display:inline-block;color:#64748b;margin-bottom:16px}\
.af-err-title{font-size:15px;font-weight:600;line-height:1.4;margin:0 0 8px;letter-spacing:-.01em}\
.af-err-body{font-size:13px;line-height:1.5;color:#6b7280;margin:0}\
</style>\
<div class=af-err role=alert aria-live=polite>\
<div class=af-err-card>\
<span class=af-err-glyph aria-hidden=true>\
<svg viewBox="0 0 24 24" width=28 height=28 fill=none stroke=currentColor stroke-width=1.8 stroke-linecap=round stroke-linejoin=round><path d="M10.3 3.8 2.6 17.1A2 2 0 0 0 4.3 20h15.4a2 2 0 0 0 1.7-2.9L13.7 3.8a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/></svg>\
</span>\
<h1 class=af-err-title>this embed could not be loaded</h1>\
<p class=af-err-body>the embed was stopped after a connection or validation failure.</p>\
</div>\
</div>\
</html>`,n=n=>t(`<!-- aetherframe: ${e(n)} -->`);export{n,t as r,e as t};