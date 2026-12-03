{{-- In <head>: the venue's colours, shape and font. Needs $brand (GuestBrandService::clean output). --}}
@if($l = \App\Services\GuestBrandService::fontLink($brand))<link rel="stylesheet" href="{{ $l }}">@endif
<style>{!! \App\Services\GuestBrandService::css($brand) !!}
.bhero{position:relative;border-radius:var(--r,14px);overflow:hidden;margin-top:8px;background:var(--brand,#072D59);color:#fff}
.bhero .cv{display:block;width:100%;height:190px;object-fit:cover;opacity:.92}.bhero.nocover{padding:18px 18px 14px}
.bhero .ov{padding:14px 18px 16px;background:linear-gradient(0deg,rgba(0,0,0,.62),rgba(0,0,0,0));position:absolute;left:0;right:0;bottom:0}
.bhero.nocover .ov{position:static;background:none;padding:0}
.bhero h1{color:#fff;margin:0;font-size:1.6rem}.bhero p{margin:4px 0 0;opacity:.95}.bhero a{color:#fff}
.blogo{display:block;max-width:150px;max-height:64px;margin-bottom:8px;background:#fff;border-radius:var(--rb,10px);padding:6px}
.gal{display:flex;gap:8px;overflow-x:auto;scroll-snap-type:x mandatory;margin:12px 0 0;padding-bottom:4px;scrollbar-width:thin}
.gal a{flex:0 0 auto;scroll-snap-align:start}.gal img{height:104px;width:auto;max-width:200px;object-fit:cover;border-radius:var(--rb,10px);display:block}
.lb{position:fixed;inset:0;background:rgba(0,0,0,.88);display:none;align-items:center;justify-content:center;z-index:50;padding:16px;flex-direction:column;gap:8px}.lb.on{display:flex}
.lb img{max-width:100%;max-height:80vh;border-radius:var(--rb,10px)}.lb span{color:#fff;font-size:14px}.lb button{position:absolute;top:12px;right:12px;background:#fff;color:#000;border:0;border-radius:99px;padding:8px 14px;font:inherit;cursor:pointer}
</style>
