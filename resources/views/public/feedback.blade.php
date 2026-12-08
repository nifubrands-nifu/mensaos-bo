<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ $f->title ?: 'How was your visit?' }}</title>
<meta name="robots" content="noindex">
@include('public._style')
<style>
:root{--brand:{{ $color }}}
main{max-width:560px;@if($embed)padding-top:8px @endif}
.top{background:var(--brand);color:#fff;border-radius:16px;padding:20px}.top h1{color:#fff;margin:0}.top p{margin:6px 0 0;opacity:.92}
.stars{display:flex;flex-direction:row-reverse;justify-content:center;gap:4px}.stars input{position:absolute;opacity:0;width:1px;height:1px}
.stars label{margin:0;font-size:40px;line-height:1;color:var(--line);cursor:pointer;transition:transform .1s,color .1s;padding:2px}.stars label:hover,.stars label:hover~label,.stars input:checked~label{color:#F5A623}.stars label:active{transform:scale(.9)}
.stars input:focus-visible+label{outline:3px solid var(--brand);border-radius:8px}
.stars.sm label{font-size:26px}
.asp{display:flex;justify-content:space-between;align-items:center;gap:10px;padding:10px 0;border-bottom:1px solid var(--line)}.asp:last-child{border:0}.asp .nm{font-weight:600}
.asp .stars{justify-content:flex-end}
.faces{display:flex;justify-content:center;gap:6px;margin-top:4px;color:var(--muted);font-size:14px}
.nps{display:grid;grid-template-columns:repeat(11,1fr);gap:4px}.nps label{margin:0;text-align:center;border:1px solid var(--line);border-radius:8px;padding:9px 0;font-weight:600;cursor:pointer;background:var(--card)}.nps input{display:none}.nps label:has(input:checked){background:var(--brand);color:#fff;border-color:var(--brand)}
.btn{background:var(--brand);color:#fff}
.thanks{text-align:center;padding:30px 10px}.thanks .big{font-size:2.4rem}
@media(max-width:380px){.stars label{font-size:34px}}
</style></head>
<body><main>
@unless($embed)<header class="top"><h1>{{ $f->title ?: 'How was your visit?' }}</h1><p>{{ $f->intro ?: 'Tell us how we did. It takes less than a minute.' }}@if($f->site) <br><span style="opacity:.85">{{ $f->site->name }}</span>@endif</p></header>
@else<h1 style="margin-top:0">{{ $f->title ?: 'How was your visit?' }}</h1>@if($f->intro)<p class="muted">{{ $f->intro }}</p>@endif @endunless
<form id="fb" class="card" novalidate>
<div class="hp" aria-hidden="true"><label>Website<input name="website" tabindex="-1" autocomplete="off"></label></div>
@if($sites->isNotEmpty())<label for="site">Where did you visit?</label><select id="site" name="site"><option value="">Choose the place</option>@foreach($sites as $s)<option value="{{ $s->id }}" @selected($s->id === $site)>{{ $s->name }}</option>@endforeach</select>@endif
<fieldset style="border:0;padding:0;margin:0"><legend style="font-weight:700;text-align:center;width:100%;margin-bottom:6px">Overall, how was it?</legend>
<div class="stars" role="radiogroup">@for($i = 5; $i >= 1; $i--)<input type="radio" id="o{{ $i }}" name="overall" value="{{ $i }}"><label for="o{{ $i }}" title="{{ $i }} of 5" aria-label="{{ $i }} {{ $i === 1 ? 'star' : 'stars' }}">★</label>@endfor</div>
<div class="faces"><span>Poor</span><span>·</span><span>Excellent</span></div></fieldset>
@if(count((array) $f->aspects))<h3 class="sec-h" style="margin:22px 0 4px;font-size:1.05rem">Rate what you used <span class="muted" style="font-weight:400;font-size:13px">(skip what does not apply)</span></h3>
@foreach($f->aspects as $a)<div class="asp"><span class="nm">{{ $a['label'] }}</span><div class="stars sm" role="radiogroup" aria-label="{{ $a['label'] }}">@for($i = 5; $i >= 1; $i--)<input type="radio" id="a_{{ $a['key'] }}_{{ $i }}" name="r_{{ $a['key'] }}" value="{{ $i }}"><label for="a_{{ $a['key'] }}_{{ $i }}" aria-label="{{ $a['label'] }} {{ $i }} of 5">★</label>@endfor</div></div>@endforeach @endif
@if($f->ask_recommend)<h3 style="margin:22px 0 6px;font-size:1.05rem">How likely are you to recommend us to a friend?</h3><div class="nps">@for($i = 0; $i <= 10; $i++)<label><input type="radio" name="recommend" value="{{ $i }}">{{ $i }}</label>@endfor</div><div class="faces" style="justify-content:space-between"><span>Not likely</span><span>Very likely</span></div>@endif
@if($f->ask_comment)<label for="comment">Anything you would like to tell us?</label><textarea id="comment" name="comment" rows="4" maxlength="2000" placeholder="What did we do well? What could be better?"></textarea>@endif
@if($f->ask_contact)<details style="margin-top:14px"><summary style="cursor:pointer;font-weight:600">Want us to get back to you? (optional)</summary>
<label for="name">Your name</label><input id="name" name="name" maxlength="100" autocomplete="name"><label for="email">Email</label><input id="email" name="email" type="email" maxlength="190" autocomplete="email"><label for="phone">Phone</label><input id="phone" name="phone" inputmode="tel" maxlength="30" autocomplete="tel">
<label class="check" style="font-weight:500"><input type="checkbox" name="may_contact" value="1" style="width:auto"> You may contact me about this feedback</label></details>@endif
<p id="msg" class="err" role="alert"></p>
<button class="btn" id="go" type="submit">Send feedback</button>
</form>
<div id="done" class="card thanks" hidden><div class="big">💙</div><h2 id="thx" style="margin:6px 0"></h2><a id="rev" class="btn" href="#" target="_blank" rel="noopener" hidden>Share it on Google / TripAdvisor too</a></div>
</main>
<script>
(function(){
const form=document.getElementById('fb'),msg=document.getElementById('msg'),go=document.getElementById('go');
const SRC=@json($src),REF=@json($ref),EMBED=@json($embed),URL_=@json(route('fb.submit', $f->slug)),ASP=@json(collect((array) $f->aspects)->pluck('key'));
function size(){if(EMBED&&parent!==window)parent.postMessage({mensaFeedback:document.documentElement.scrollHeight},'*');}
size();addEventListener('load',size);if(window.ResizeObserver)new ResizeObserver(size).observe(document.body);
form.addEventListener('submit',async e=>{
  e.preventDefault();msg.textContent='';
  const fd=new FormData(form),b={overall:fd.get('overall'),ratings:{},recommend:fd.get('recommend')||'',comment:fd.get('comment')||'',name:fd.get('name')||'',email:fd.get('email')||'',phone:fd.get('phone')||'',may_contact:!!fd.get('may_contact'),site:fd.get('site')||'',website:fd.get('website')||'',src:SRC,ref:REF};
  ASP.forEach(k=>{const v=fd.get('r_'+k);if(v)b.ratings[k]=v;});
  if(!b.overall){msg.textContent='Please tap a star rating to say how your visit was.';return;}
  go.disabled=true;go.textContent='Sending…';
  try{const r=await fetch(URL_,{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content},body:JSON.stringify(b)});const j=await r.json().catch(()=>({}));
    if(r.ok&&j.ok){form.hidden=true;const d=document.getElementById('done');d.hidden=false;document.getElementById('thx').textContent=j.thanks;if(j.review){const a=document.getElementById('rev');a.href=j.review;a.hidden=false;}scrollTo(0,0);size();return;}
    msg.textContent=j.message||'Something went wrong. Please try again.';
  }catch(x){msg.textContent='We could not send that. Check your connection and try again.';}
  go.disabled=false;go.textContent='Send feedback';size();
});
})();
</script></body></html>
