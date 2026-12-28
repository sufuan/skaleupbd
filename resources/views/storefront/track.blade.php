@extends('storefront.layout')
@php $pageTitle = 'Track Order'; @endphp

@section('content')
<style>
.sf-tr-card{max-width:600px;margin:28px auto;background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:24px;box-shadow:0 10px 28px -16px rgba(15,23,42,.15)}
.sf-tr-steps{display:grid;grid-template-columns:repeat(4,1fr);gap:6px;margin:14px 0 16px}
.sf-tr-step{padding:8px 6px;border-radius:10px;text-align:center;font-size:.76rem;font-weight:700;background:#f1f5f9;color:#64748b;border:1px solid #e2e8f0}
.sf-tr-step.done{background:#ecfdf5;color:#047857;border-color:#a7f3d0}
</style>

<section class="sf-tr-card">
  <h1 style="margin:0 0 6px;font-size:1.35rem;color:#0f172a">অর্ডার ট্র্যাক করুন / Track Order</h1>
  <p style="margin:0 0 18px;color:#64748b;font-size:.9rem">আপনার অর্ডার/ইনভয়েস নম্বর এবং অর্ডার করার সময় দেওয়া মোবাইল নম্বর দিন।</p>

  @if($error)
    <div class="sf-err" style="margin-bottom:14px">{{ $error }}</div>
  @endif

  <form method="POST" action="/track" style="display:grid;gap:12px">
    @csrf
    <div>
      <label for="tr-inv" style="display:block;font-weight:700;font-size:.86rem;margin-bottom:4px">অর্ডার / ইনভয়েস নম্বর</label>
      <input id="tr-inv" name="invoice_no" value="{{ $invoice }}" required placeholder="e.g. ORD-2612-0001" style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:10px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace">
    </div>
    <div>
      <label for="tr-phone" style="display:block;font-weight:700;font-size:.86rem;margin-bottom:4px">মোবাইল নম্বর (Mobile)</label>
      <input id="tr-phone" name="phone" type="tel" value="{{ $phone }}" required placeholder="01XXXXXXXXX" style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:10px">
    </div>
    <button type="submit" class="sf-btn" style="width:100%">অর্ডার স্ট্যাটাস দেখুন</button>
  </form>

  @if($result)
    @php
      $st = strtolower((string) ($result['status'] ?? 'pending'));
      $rank = match(true) {
        str_contains($st, 'deliver') => 4,
        str_contains($st, 'ship') || str_contains($st, 'courier') => 3,
        str_contains($st, 'process') || str_contains($st, 'confirm') || str_contains($st, 'ready') => 2,
        default => 1,
      };
    @endphp
    <div style="margin-top:22px;padding-top:18px;border-top:1px solid #e2e8f0">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:6px">
        <strong style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:1.05rem">{{ $result['invoice_no'] }}</strong>
        <span style="padding:4px 12px;border-radius:999px;background:var(--sf-accent,#0f766e);color:#fff;font-weight:700;font-size:.8rem">{{ $result['status'] }}</span>
      </div>
      @if(!empty($result['created_at']))<p style="margin:0 0 10px;color:#64748b;font-size:.84rem">তারিখ: {{ $result['created_at'] }}</p>@endif

      @if(!str_contains($st, 'cancel') && !str_contains($st, 'return'))
      <div class="sf-tr-steps">
        <div class="sf-tr-step {{ $rank >= 1 ? 'done' : '' }}">১. রিসিভড</div>
        <div class="sf-tr-step {{ $rank >= 2 ? 'done' : '' }}">২. কনফার্মড</div>
        <div class="sf-tr-step {{ $rank >= 3 ? 'done' : '' }}">৩. কুরিয়ারে</div>
        <div class="sf-tr-step {{ $rank >= 4 ? 'done' : '' }}">৪. ডেলিভার্ড</div>
      </div>
      @endif

      @if(!empty($result['courier']) || !empty($result['tracking_id']))
        <p style="margin:0 0 12px;padding:10px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;font-size:.88rem">
          কুরিয়ার: <strong>{{ $result['courier'] ?: 'Courier' }}</strong>
          @if(!empty($result['tracking_id'])) · Tracking: <code>{{ $result['tracking_id'] }}</code>@endif
        </p>
      @endif

      <ul style="margin:0 0 12px;padding-left:18px;font-size:.9rem;line-height:1.7">
        @foreach($result['items'] as $it)
          <li>{{ $it['name'] }}@if(!empty($it['variant'])) ({{ $it['variant'] }})@endif × {{ $it['qty'] }} — <strong>৳{{ number_format($it['price'] * $it['qty']) }}</strong></li>
        @endforeach
      </ul>
      <div style="display:flex;justify-content:space-between;font-weight:800;font-size:.98rem;padding-top:10px;border-top:1px solid #e2e8f0">
        <span>সর্বমোট (COD)</span>
        <span>৳{{ number_format($result['grand_total']) }}</span>
      </div>

      @if(!empty($result['invoice_url']))
        <div style="margin-top:14px">
          <a href="{{ $result['invoice_url'] }}" target="_blank" rel="noreferrer" class="sf-btn" style="background:#0f172a;width:100%;text-align:center;display:inline-block">ইনভয়েস ডাউনলোড করুন (PDF)</a>
        </div>
      @endif
    </div>
  @endif

  <p style="margin:18px 0 0;font-size:.88rem"><a href="/">← দোকানে ফিরে যান</a></p>
</section>
@endsection
