@extends('storefront.layout')
@php $pageTitle = 'Track Order'; @endphp

@section('content')
<section class="sf-card" style="max-width:560px;margin:24px auto;padding:24px">
  <h1 style="margin:0 0 8px;font-size:1.35rem">অর্ডার ট্র্যাক করুন / Track Order</h1>
  <p style="margin:0 0 18px;color:#555;font-size:.92rem">আপনার ইনভয়েস নম্বর এবং অর্ডার করার সময় দেওয়া মোবাইল নম্বর দিন।</p>

  @if($error)
    <div class="sf-err" style="margin-bottom:14px">{{ $error }}</div>
  @endif

  <form method="POST" action="/track" style="display:grid;gap:12px">
    @csrf
    <div>
      <label for="tr-inv" style="display:block;font-weight:600;margin-bottom:4px">ইনভয়েস নম্বর (Invoice No)</label>
      <input id="tr-inv" name="invoice_no" value="{{ $invoice }}" required placeholder="e.g. INV-1001" style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px">
    </div>
    <div>
      <label for="tr-phone" style="display:block;font-weight:600;margin-bottom:4px">মোবাইল নম্বর (Mobile)</label>
      <input id="tr-phone" name="phone" type="tel" value="{{ $phone }}" required placeholder="01XXXXXXXXX" style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px">
    </div>
    <button type="submit" class="sf-btn">অর্ডার দেখুন</button>
  </form>

  @if($result)
    <div style="margin-top:20px;padding-top:18px;border-top:1px solid #e2e8f0">
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px">
        <strong>{{ $result['invoice_no'] }}</strong>
        <span style="padding:4px 10px;border-radius:999px;background:#f1f5f9;font-weight:700;font-size:.85rem">{{ $result['status'] }}</span>
      </div>
      @if($result['created_at'])<p style="margin:0 0 8px;color:#64748b;font-size:.85rem">তারিখ: {{ $result['created_at'] }}</p>@endif
      @if($result['courier'] || $result['tracking_id'])
        <p style="margin:0 0 10px;font-size:.9rem">কুরিয়ার: <strong>{{ $result['courier'] ?: 'Courier' }}</strong> @if($result['tracking_id']) · Tracking: <code>{{ $result['tracking_id'] }}</code>@endif</p>
      @endif
      <ul style="margin:0 0 12px;padding-left:18px;font-size:.92rem">
        @foreach($result['items'] as $it)
          <li>{{ $it['name'] }}@if($it['variant']) ({{ $it['variant'] }})@endif × {{ $it['qty'] }} — ৳{{ number_format($it['price'] * $it['qty']) }}</li>
        @endforeach
      </ul>
      <div style="font-weight:700">মোট (COD): ৳{{ number_format($result['grand_total']) }}</div>
    </div>
  @endif

  <p style="margin:18px 0 0;font-size:.9rem"><a href="/">← দোকানে ফিরে যান</a></p>
</section>
@endsection
