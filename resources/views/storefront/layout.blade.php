@php $sfTheme = \App\Services\StorefrontTheme::resolve($sf ?? null, $page ?? null, (bool) ($preview ?? false), $brand['color']); @endphp
<!DOCTYPE html>
<html lang="bn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
@php
    $seoTitle = $seo['title'] ?? ($brand['name'].(isset($pageTitle) ? ' - '.$pageTitle : ''));
    $seoDesc = $seo['description'] ?? ($brand['name'].' - order online, cash on delivery.');
    $seoImg = $seo['image'] ?? ($brand['logo'] ? (str_starts_with($brand['logo'], 'http') ? $brand['logo'] : request()->getSchemeAndHttpHost().$brand['logo']) : null);
@endphp
<title>{{ $seoTitle }}</title>
<meta name="description" content="{{ $seoDesc }}">
@isset($seo['url'])<link rel="canonical" href="{{ $seo['url'] }}">@endisset
<meta property="og:site_name" content="{{ $brand['name'] }}">
<meta property="og:title" content="{{ $seoTitle }}">
<meta property="og:description" content="{{ $seoDesc }}">
<meta property="og:type" content="{{ $seo['type'] ?? 'website' }}">
@isset($seo['url'])<meta property="og:url" content="{{ $seo['url'] }}">@endisset
@if($seoImg)<meta property="og:image" content="{{ $seoImg }}">@endif
<meta name="twitter:card" content="{{ $seoImg ? 'summary_large_image' : 'summary' }}">
@isset($seo['price'])
<meta property="product:price:amount" content="{{ $seo['price'] }}">
<meta property="product:price:currency" content="BDT">
<meta property="og:price:amount" content="{{ $seo['price'] }}">
<meta property="og:price:currency" content="BDT">
<meta property="product:availability" content="{{ $seo['availability'] ?? 'in stock' }}">
@endisset
@isset($seo['jsonld'])<script type="application/ld+json">{!! json_encode($seo['jsonld'], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP) !!}</script>@endisset
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&family=Noto+Sans+Bengali:wght@400;600;700;800&family=Noto+Serif+Bengali:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="/css/storefront.css?v={{ filemtime(public_path('css/storefront.css')) }}">
<style>:root{ {!! $sfTheme['style'] !!} }
.sf-header{background:var(--sf-header-bg, inherit);color:var(--sf-header-fg, inherit)}
.sf-header a,.sf-header .sf-shopname,.sf-header .sf-shopsub{color:var(--sf-header-fg, inherit)}
.sf-btn,button.sf-btn{border-radius:var(--sf-btn-radius, 10px)}
.sf-card,.sf-pcard,.sf-offerbox{border-radius:var(--sf-card-radius, 12px)}
.sf-hero h1{font-size:calc(2rem * var(--sf-headline-scale, 1));text-align:var(--sf-text-align, inherit)}
</style>
<script>
// Event ids are needed by the order forms AND the pixel block below.
window.sfEventId=function(){return 'sf.'+Date.now()+'.'+Math.random().toString(36).slice(2,12)};
window.sfTrack=function(ev,params,eventID){
  if(window.fbq) fbq('track',ev,params||{},{eventID:eventID||window.sfEventId()});
  if(window.gtag) gtag('event',ev.toLowerCase(),params||{});
};
</script>
@if($brand['ga4'])
<script async src="https://www.googletagmanager.com/gtag/js?id={{ urlencode($brand['ga4']) }}"></script>
<script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag('js',new Date());gtag('config',@js($brand['ga4']));</script>
@endif
@if($brand['pixel'])
<script>
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');
fbq('init',@js($brand['pixel']));
fbq('track','PageView',{},{eventID:window.sfEventId()});
</script>
<noscript><img height="1" width="1" style="display:none" src="https://www.facebook.com/tr?id={{ urlencode($brand['pixel']) }}&ev=PageView&noscript=1"></noscript>
@endif
</head>
<body class="{{ $sfTheme['classes'] }}"@if($sfTheme['theme']) data-sf-theme="{{ $sfTheme['theme'] }}"@endif>
<header class="sf-header">
  @if($sfTheme['theme'] && $sfTheme['theme'] !== 'shohoj')<div class="sf-announcement">সারা দেশে Delivery | Cash on Delivery</div>@endif
  <div class="sf-wrap sf-header-in">
    <a class="sf-brand" href="/">
      @if($brand['logo'])<img class="sf-logo" src="{{ $brand['logo'] }}" alt="">@else<div class="sf-logo-fallback">{{ mb_strtoupper(mb_substr($brand['name'],0,1)) }}</div>@endif
      <div>
        <div class="sf-shopname">{{ $brand['name'] }}</div>
        <div class="sf-shopsub">Cash on delivery · সারা দেশে ডেলিভারি</div>
      </div>
    </a>
  </div>
</header>

<main class="sf-wrap">
@yield('content')
</main>

<footer class="sf-footer">
  <div class="sf-wrap">
    <div class="sf-fname">{{ $brand['name'] }}</div>
    @if($brand['footer'] || $sfTheme['footerText'])<p>{{ $brand['footer'] ?: $sfTheme['footerText'] }}</p>@endif
    <p><a href="/report">Report this page</a> · Powered by Scalenow Bd</p>
  </div>
</footer>
@yield('scripts')
<script>
(function(){
  // --- checkout error from the one-shot cookie (pages are render-cached) ---
  var m=document.cookie.match(/(?:^|; )sf_err=([^;]*)/);
  if(m){
    var msg=decodeURIComponent(m[1].replace(/\+/g,' '));
    var firstErr=null;
    document.querySelectorAll('.sf-err-slot').forEach(function(el){ el.textContent=msg; el.className='sf-err'; el.style.display='block'; if(!firstErr) firstErr=el; });
    document.cookie='sf_err=; Max-Age=0; path=/';
    if(firstErr){ try{ firstErr.scrollIntoView({behavior:'smooth',block:'center'}); }catch(e){} }
  }
  function bnToEnDigits(str){
    return String(str||'').replace(/[০-৯]/g, function(ch){ return String('০১২৩৪৫৬৭৮৯'.indexOf(ch)); });
  }
  function normalizeBdMobile(raw){
    var d=bnToEnDigits(raw).replace(/[^\d+]/g,'');
    if(d.indexOf('+880')===0) return '0'+d.slice(4);
    if(d.indexOf('880')===0 && d.length===13) return '0'+d.slice(3);
    return d.replace(/^\+/,'');
  }
  // --- attribution: URL params -> session -> hidden fields ---
  var keys=['utm_source','utm_medium','utm_campaign','fbclid'];
  try{
    var q=new URLSearchParams(location.search), stored=JSON.parse(sessionStorage.getItem('sf_attr')||'{}'), changed=false;
    keys.forEach(function(k){ if(q.get(k)){ stored[k]=q.get(k); changed=true; } });
    if(changed) sessionStorage.setItem('sf_attr', JSON.stringify(stored));
    keys.forEach(function(k){ document.querySelectorAll('input[name="'+k+'"]').forEach(function(i){ i.value=stored[k]||''; }); });
  }catch(e){}
  // --- order forms: event ids, totals, qty ---
  var fmt=function(n){ return '৳'+Math.round(n).toLocaleString('en-IN'); };
  document.querySelectorAll('.sf-order-form').forEach(function(form){
    var ic=form.querySelector('input[name="ic_event_id"]'); if(ic) ic.value=window.sfEventId();
    var price=parseFloat(form.dataset.price||'0'), inside=parseFloat(form.dataset.inside||'0'), outside=parseFloat(form.dataset.outside||'0');
    var district=form.querySelector('.sf-district'), qty=form.querySelector('.sf-qty-input');
    function totals(){
      var qn=Math.max(1, parseInt(qty&&qty.value||'1',10)||1);
      var del=district&&district.value ? (district.value==='Dhaka'?inside:outside) : inside;
      var sub=form.querySelector('.sf-t-sub'), d=form.querySelector('.sf-t-del'), g=form.querySelector('.sf-t-grand');
      if(sub) sub.textContent=fmt(price*qn); if(d) d.textContent=fmt(del); if(g) g.textContent=fmt(price*qn+del);
    }
    if(district) district.addEventListener('change', totals);
    if(qty){ qty.addEventListener('input', totals);
      var minus=form.querySelector('.sf-qminus'), plus=form.querySelector('.sf-qplus');
      if(minus) minus.addEventListener('click', function(){ qty.value=Math.max(1,(parseInt(qty.value||'1',10)||1)-1); totals(); });
      if(plus) plus.addEventListener('click', function(){ qty.value=Math.min(20,(parseInt(qty.value||'1',10)||1)+1); totals(); });
    }
    var vsel=form.querySelector('select[name="variant_id"]');
    if(vsel){ vsel.addEventListener('change', function(){ var o=vsel.selectedOptions[0]; if(o&&o.dataset.price){ price=parseFloat(o.dataset.price); } totals(); }); }
    totals();
    form.addEventListener('submit', function(ev){
      var box=form.closest('.sf-orderbox');
      var errEl=box ? box.querySelector('.sf-err-slot, .sf-err') : null;
      function showErr(text){
        ev.preventDefault();
        if(errEl){
          errEl.textContent=text;
          errEl.className='sf-err';
          errEl.style.display='block';
          try{ errEl.scrollIntoView({behavior:'smooth',block:'center'}); }catch(e){}
        }
      }
      if(form.dataset.preview==='1'){
        showErr('এটি প্রিভিউ মোড। আসল অর্ডার নিতে পেজটি পাবলিশ করে আপনার স্টোরফ্রন্ট লিংক থেকে অর্ডার করুন।');
        return;
      }
      var nameInp=form.querySelector('input[name="customer_name"]');
      var phoneInp=form.querySelector('input[name="customer_phone"]');
      var addrInp=form.querySelector('textarea[name="customer_address"]');
      var distSel=form.querySelector('select[name="district"]');
      var varSel=form.querySelector('select[name="variant_id"]');

      if(!nameInp || !nameInp.value.trim()){
        showErr('অনুগ্রহ করে আপনার নাম লিখুন।');
        if(nameInp) nameInp.focus();
        return;
      }
      var normPhone=normalizeBdMobile(phoneInp ? phoneInp.value : '');
      if(!/^01[3-9]\d{8}$/.test(normPhone)){
        showErr('অনুগ্রহ করে ১১ ডিজিটের সঠিক বাংলাদেশি মোবাইল নম্বর দিন (যেমন: 01712345678)।');
        if(phoneInp) phoneInp.focus();
        return;
      }
      if(phoneInp) phoneInp.value=normPhone;
      if(!addrInp || addrInp.value.trim().length<5){
        showErr('অনুগ্রহ করে আপনার সম্পূর্ণ ডেলিভারি ঠিকানা লিখুন।');
        if(addrInp) addrInp.focus();
        return;
      }
      if(varSel && !varSel.value){
        showErr('অনুগ্রহ করে পণ্যের ধরন/ভ্যারিয়েন্ট বেছে নিন।');
        varSel.focus();
        return;
      }
      if(!distSel || !distSel.value){
        showErr('অনুগ্রহ করে আপনার জেলা বেছে নিন।');
        if(distSel) distSel.focus();
        return;
      }
      if(errEl){ errEl.style.display='none'; }

      var btn=form.querySelector('button[type="submit"]');
      if(btn && !btn.disabled){
        var origText=btn.textContent;
        btn.disabled=true;
        btn.textContent='অর্ডার পাঠানো হচ্ছে...';
        window.setTimeout(function(){ btn.disabled=false; btn.textContent=origText; }, 10000);
      }

      var pe=form.querySelector('input[name="purchase_event_id"]'); if(pe) pe.value=window.sfEventId();
      var pid=form.querySelector('input[name="product_id"]').value;
      window.sfTrack('InitiateCheckout',{currency:'BDT',value:price*(parseInt(qty&&qty.value||'1',10)||1),content_ids:[pid],content_type:'product'}, ic?ic.value:undefined);
    });
  });
  // --- countdown blocks ---
  document.querySelectorAll('.sf-timer').forEach(function(el){
    var end=new Date(el.dataset.ends).getTime();
    function tick(){
      var s=Math.max(0, Math.floor((end-Date.now())/1000));
      var d=Math.floor(s/86400), h=Math.floor(s%86400/3600), mi=Math.floor(s%3600/60), se=s%60;
      el.textContent=(d>0?d+'d ':'')+String(h).padStart(2,'0')+':'+String(mi).padStart(2,'0')+':'+String(se).padStart(2,'0');
    }
    tick(); setInterval(tick,1000);
  });
  // --- gallery thumbs ---
  document.querySelectorAll('.sf-thumbs img').forEach(function(img){
    img.addEventListener('click', function(){
      var main=document.querySelector('.sf-gallery-main img'); if(main) main.src=img.src;
      document.querySelectorAll('.sf-thumbs img').forEach(function(i){ i.classList.remove('on'); }); img.classList.add('on');
    });
  });
})();
</script>
</body>
</html>
