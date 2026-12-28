<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $seo['title'] }}</title>
<meta name="description" content="{{ $seo['description'] }}">
<link rel="canonical" href="{{ $seo['url'] }}">
@if($preview)<meta name="robots" content="noindex,nofollow">@endif
<meta property="og:type" content="website">
<meta property="og:site_name" content="{{ $brand['name'] }}">
<meta property="og:title" content="{{ $seo['title'] }}">
<meta property="og:description" content="{{ $seo['description'] }}">
<meta property="og:url" content="{{ $seo['url'] }}">
<meta property="og:locale" content="{{ $seo['locale'] }}">
@if($seo['image'])<meta property="og:image" content="{{ $seo['image'] }}">@endif
<meta name="twitter:card" content="{{ $seo['image'] ? 'summary_large_image' : 'summary' }}">
<meta name="twitter:title" content="{{ $seo['title'] }}">
<meta name="twitter:description" content="{{ $seo['description'] }}">
@if($seo['image'])<meta name="twitter:image" content="{{ $seo['image'] }}">@endif
@if($brand['logo'])<link rel="icon" href="{{ $brand['logo'] }}">@endif
@foreach($seo['jsonld'] as $ld)
<script type="application/ld+json">{!! json_encode($ld, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP) !!}</script>
@endforeach
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:ital,opsz,wght@0,9..40,400..700&family=Hind+Siliguri:wght@400;500;600;700&family=Noto+Sans+Bengali:wght@400;500;600;700&family=Outfit:wght@400;500;600;700&family=Playfair+Display:ital,wght@0,500;0,600;0,700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
@foreach($assets['css'] as $css)<link rel="stylesheet" href="{{ $css }}">@endforeach
@foreach($assets['preloads'] ?? [] as $preload)<link rel="modulepreload" href="{{ $preload }}">@endforeach
<script>
// Same event helpers the other storefront pages use (browser + server dedupe by event id).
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
<body class="bg-white text-slate-900 antialiased" style="margin:0">
<div id="root">
  {{-- Crawler / no-JS fallback; replaced as soon as the React storefront mounts. --}}
  <main style="max-width:720px;margin:0 auto;padding:24px;font-family:sans-serif">
    <h1>{{ $brand['name'] }}</h1>
    <p>{{ $seo['description'] }}</p>
    @if(count($noscriptProducts))
    <ul>
      @foreach($noscriptProducts as $p)
      <li><a href="/p/{{ $p['id'] }}">{{ $p['name'] }}</a> &ndash; &#2547;{{ number_format((float) $p['price']) }}</li>
      @endforeach
    </ul>
    @endif
  </main>
</div>
<script>window.__SFX__ = {!! json_encode($sfxData, JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) !!};</script>
@if($assets['js'])<script type="module" src="{{ $assets['js'] }}"></script>@endif
</body>
</html>
