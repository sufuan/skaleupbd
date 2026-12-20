@extends('storefront.layout')
@section('content')
@php $sfTheme = \App\Services\StorefrontTheme::resolve($sf ?? null, $page ?? null, (bool) ($preview ?? false), $brand['color']); @endphp
@if($reported)
  <div class="sf-thanks">Thank you - your report has been received. Our team will review this page.</div>
@endif
@if($preview)
  <div class="sf-thanks">Preview - this is your draft. Customers do not see these changes until you publish them.</div>
@endif

@foreach($sections as $section)
  @php $p = $section['props']; $r = $section['resolved']; @endphp
  @switch($section['type'])

    @case('hero')
      @if(empty($p['hidden']))
      <section class="sf-hero {{ \App\Services\StorefrontTheme::sectionClasses($sfTheme, $section['id'] ?? null) }}" data-bid="{{ $section['id'] ?? '' }}">
        @php $heroImg = \App\Services\StorefrontTheme::heroIsTextOnly($sfTheme, $section['id'] ?? null) ? null : ($r['image'] ?? $sfTheme['heroImage']); @endphp
        <div class="sf-hero-grid">
          <div class="sf-hero-copy">
            <h1>{{ $p['title'] ?? '' }}</h1>
            @if(!empty($p['subtitle']))<p>{{ $p['subtitle'] }}</p>@endif
            @if($ctaProduct)
              <a class="sf-btn" href="/p/{{ $ctaProduct['id'] }}">অর্ডার করুন</a>
            @endif
            @if($sfTheme['theme'] === 'focus')
              {{-- Builder Focus spec rows: price and facts up front,
                   from the page's real first product, never invented. --}}
              <dl class="sf-spec">
                @if($ctaProduct)<div><dt>Product</dt><dd>{{ $ctaProduct['name'] }}</dd></div>
                <div><dt>দাম</dt><dd>৳{{ number_format($ctaProduct['effective']) }}</dd></div>@endif
                <div><dt>Payment</dt><dd>Cash on Delivery</dd></div>
                <div><dt>Delivery</dt><dd>সারা দেশে</dd></div>
              </dl>
            @endif
          </div>
          @if($heroImg)<div class="sf-hero-media"><img src="{{ $heroImg }}" alt="{{ $p['alt'] ?? '' }}"></div>@endif
        </div>
      </section>
      @endif
      @break

    @case('offer')
      @if(empty($p['hidden']) && !empty($p['text']))
      <section class="sf-section {{ \App\Services\StorefrontTheme::sectionClasses($sfTheme, $section['id'] ?? null) }}" data-bid="{{ $section['id'] ?? '' }}">
        <div class="sf-offerbox"><h2 style="margin:0">{{ $p['text'] }}</h2></div>
      </section>
      @endif
      @break

    @case('products')
      <section class="sf-section {{ \App\Services\StorefrontTheme::sectionClasses($sfTheme, $section['id'] ?? null) }}" id="products" data-bid="{{ $section['id'] ?? '' }}">
        @if(!empty($p['title']))<h2>{{ $p['title'] }}</h2>@endif
        <div class="sf-grid">
          @foreach($r['products'] ?? [] as $prod)
            <a class="sf-card" href="/p/{{ $prod['id'] }}">
              <span class="sf-thumb">@if($prod['image'])<img src="{{ $prod['image'] }}" alt="" loading="lazy">@else<span class="sf-noimg">No image</span>@endif</span>
              <span class="sf-card-body">
                <span class="sf-card-name">{{ $prod['name'] }}</span>
                <span>
                  @if($prod['has_offer'])<span class="sf-badge offer">Offer</span> @endif
                  @if($prod['available'])<span class="sf-badge">In stock</span>@else<span class="sf-badge out">Out of stock</span>@endif
                </span>
                <span class="sf-price">@if($prod['has_offer'])<s>৳{{ number_format($prod['price']) }}</s>@endif৳{{ number_format($prod['effective']) }}</span>
                <span class="sf-btn">Order now</span>
              </span>
            </a>
          @endforeach
        </div>
        @if(empty($r['products']))<p>No products yet.</p>@endif
      </section>
      @break

    @case('faq')
      @if(empty($p['hidden']) && !empty($p['items']))
      <section class="sf-section sf-faq {{ \App\Services\StorefrontTheme::sectionClasses($sfTheme, $section['id'] ?? null) }}" data-bid="{{ $section['id'] ?? '' }}">
        @foreach($p['items'] as $f)
          <details><summary>{{ $f['q'] ?? '' }}</summary><p>{{ $f['a'] ?? '' }}</p></details>
        @endforeach
      </section>
      @endif
      @break

    @case('info')
      @if(empty($p['hidden']) && !empty($r['lines']))
      <section class="sf-section {{ \App\Services\StorefrontTheme::sectionClasses($sfTheme, $section['id'] ?? null) }}" data-bid="{{ $section['id'] ?? '' }}">
        <div class="sf-infobox"><ul>
          @foreach($r['lines'] as $line)<li>{{ $line }}</li>@endforeach
        </ul></div>
      </section>
      @endif
      @break

    @case('countdown')
      @if(empty($p['hidden']) && !empty($r['active']))
      <section class="sf-section {{ \App\Services\StorefrontTheme::sectionClasses($sfTheme, $section['id'] ?? null) }}" data-bid="{{ $section['id'] ?? '' }}" data-sf-countdown>
        <div class="sf-count">
          <h2 style="margin-top:0">অফার শেষ হতে বাকি</h2>
          <div class="sf-timer" data-ends="{{ $r['ends'] }}">{{ $r['remaining'] }}</div>
        </div>
      </section>
      @endif
      @break

    @case('order_form')
      @if(!empty($r['product']))
      <section class="sf-section {{ \App\Services\StorefrontTheme::sectionClasses($sfTheme, $section['id'] ?? null) }}" data-bid="{{ $section['id'] ?? '' }}">
        @include('storefront.partials.order-form', ['product' => $r['product'], 'showQty' => true, 'pageId' => $page->id])
        @if(!empty($fbPage))
        <p style="text-align:center;margin-top:10px"><a class="sf-btn messenger" href="https://m.me/{{ $fbPage }}?ref={{ $r['product']['id'] }}" target="_blank" rel="noopener">Order on Messenger</a></p>
        @endif
      </section>
      @endif
      @break
  @endswitch
@endforeach

<section class="sf-section">
  <div class="sf-legal">
    <h2>Terms &amp; Conditions</h2>
    <div>{!! $legal['terms'] !!}</div>
  </div>
</section>
<section class="sf-section">
  <div class="sf-legal">
    <h2>Privacy Policy</h2>
    <div>{!! $legal['privacy'] !!}</div>
  </div>
</section>
<section class="sf-section">
  <div class="sf-legal">
    <h2>Return Policy</h2>
    <div>{!! $legal['return'] !!}</div>
  </div>
</section>

@if($ctaProduct)
<div class="sf-sticky">
  <div class="sf-sp"><span>{{ $ctaProduct['name'] }}</span><b>৳{{ number_format($ctaProduct['effective']) }}</b></div>
  <a class="sf-btn" href="/p/{{ $ctaProduct['id'] }}">Order now</a>
</div>
@endif
@endsection

@section('scripts')
<script>
  // Countdown sections vanish the moment their end time passes —
  // the layout script ticks the timer text; this only hides at zero.
  (function () {
    var wraps = document.querySelectorAll('[data-sf-countdown]');
    if (!wraps.length) return;
    function sweep() {
      wraps.forEach(function (w) {
        var t = w.querySelector('.sf-timer');
        if (t && new Date(t.dataset.ends).getTime() <= Date.now()) w.style.display = 'none';
      });
    }
    sweep();
    setInterval(sweep, 1000);
  })();
</script>
@endsection
