<link rel="icon" href="{{ asset('favicon.ico') }}"><link rel="apple-touch-icon" href="{{ asset('brand/icon-180.png') }}"><meta name="theme-color" content="#072D59">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Space+Grotesk:wght@500;700&display=swap" rel="stylesheet">
<style>
:root{--ink:#0B1633;--muted:#4A5873;--line:#DDE7EF;--bg:#F3F9FC;--card:#fff;--accent:#FD6E88;--accent-ink:#070D22;--bad:#a4281b;--ok:#17634a}
@media (prefers-color-scheme:dark){:root{--ink:#EAF6FC;--muted:#9FB6CC;--line:#1A4170;--bg:#070D22;--card:#072D59;--accent:#FD6E88;--accent-ink:#070D22;--bad:#ff8c80;--ok:#7bd3ae}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:16px/1.5 var(--font,Inter,system-ui,-apple-system,"Segoe UI",sans-serif)}
main{max-width:520px;margin:0 auto;padding:20px 16px 48px}h1{font-family:var(--head,"Space Grotesk",Inter,system-ui,sans-serif);font-size:1.5rem;margin:8px 0 4px}.muted{color:var(--muted)}
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--r,14px);padding:18px;margin-top:16px}
label{display:block;font-weight:600;font-size:14px;margin:14px 0 4px}input,select,textarea{width:100%;font:inherit;padding:11px 12px;border:1px solid var(--line);border-radius:var(--rb,10px);background:var(--card);color:var(--ink)}
.row{display:grid;grid-template-columns:1fr 1fr;gap:10px}.slots{display:flex;flex-wrap:wrap;gap:8px;margin-top:6px}
.slot{padding:10px 14px;border:1px solid var(--line);border-radius:var(--rb,10px);background:var(--card);color:var(--ink);cursor:pointer;font:inherit;min-width:74px}
.slot[aria-pressed=true]{background:var(--accent);color:var(--accent-ink);border-color:var(--accent)}
.btn{display:block;width:100%;margin-top:18px;padding:13px;border:0;border-radius:var(--rb,10px);background:var(--accent);color:var(--accent-ink);font:inherit;font-weight:700;cursor:pointer}.btn[disabled]{opacity:.5;cursor:not-allowed}
.btn.quiet{background:transparent;color:var(--bad);border:1px solid var(--bad)}.err{color:var(--bad);font-size:14px;margin:6px 0 0}.ok{color:var(--ok);font-weight:600}
.hp{position:absolute;left:-9999px;height:0;overflow:hidden}.big{font-size:1.25rem;font-weight:700}
</style>
