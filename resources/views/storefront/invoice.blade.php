<!DOCTYPE html>
<html lang="bn">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Invoice {{ $order->invoice_no }} - {{ $brand['name'] }}</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root { --accent: {{ $brand['color'] }}; }
* { box-sizing: border-box; }
body { margin: 0; background: #f1f5f9; color: #0f172a; font-family: 'Plus Jakarta Sans', 'Hind Siliguri', sans-serif; padding: 24px 14px 48px; }
.bar { max-width: 780px; margin: 0 auto 14px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; }
.btn { display: inline-flex; align-items: center; gap: 6px; padding: 10px 16px; border-radius: 10px; font-size: 13px; font-weight: 700; text-decoration: none; cursor: pointer; border: 1px solid #cbd5e1; background: #fff; color: #0f172a; }
.btn-primary { background: var(--accent); color: #fff; border-color: transparent; }
.btn:hover { opacity: .92; }
.sheet { max-width: 780px; margin: 0 auto; background: #fff; border-radius: 16px; border: 1px solid #e2e8f0; box-shadow: 0 10px 30px -15px rgba(15,23,42,.15); overflow: hidden; }
.head { padding: 26px 28px; border-bottom: 1px solid #e2e8f0; display: flex; flex-wrap: wrap; justify-content: space-between; gap: 18px; }
.brand-row { display: flex; align-items: center; gap: 12px; }
.logo { width: 44px; height: 44px; border-radius: 10px; object-fit: cover; border: 1px solid #e2e8f0; }
.logo-fb { width: 44px; height: 44px; border-radius: 10px; background: var(--accent); color: #fff; font-weight: 800; font-size: 16px; display: inline-flex; align-items: center; justify-content: center; }
.shop-name { margin: 0; font-size: 20px; font-weight: 800; color: #0f172a; }
.muted { color: #64748b; font-size: 12.5px; line-height: 1.5; }
.inv-meta { text-align: right; }
.inv-tag { display: inline-block; font-size: 11px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; color: var(--accent); background: #f8fafc; border: 1px solid #e2e8f0; padding: 3px 9px; border-radius: 999px; margin-bottom: 6px; }
.inv-no { font-size: 19px; font-weight: 800; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; color: #0f172a; }
.grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 18px; padding: 22px 28px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; }
.box-title { font-size: 11px; font-weight: 800; text-transform: uppercase; letter-spacing: .06em; color: #64748b; margin: 0 0 6px; }
.box-val { font-size: 13.5px; font-weight: 600; color: #0f172a; margin: 0 0 3px; }
.body { padding: 24px 28px; }
table { width: 100%; border-collapse: collapse; font-size: 13.5px; }
th { text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .05em; color: #64748b; padding: 10px 8px; border-bottom: 2px solid #e2e8f0; }
td { padding: 12px 8px; border-bottom: 1px solid #f1f5f9; vertical-align: top; }
.num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
.totals { margin-top: 18px; margin-left: auto; max-width: 300px; font-size: 13.5px; }
.tot-row { display: flex; justify-content: space-between; padding: 5px 0; color: #475569; font-variant-numeric: tabular-nums; }
.tot-grand { display: flex; justify-content: space-between; padding: 10px 0 0; margin-top: 6px; border-top: 2px solid #0f172a; font-size: 16px; font-weight: 800; color: #0f172a; font-variant-numeric: tabular-nums; }
.foot { padding: 18px 28px; border-top: 1px solid #e2e8f0; display: flex; flex-wrap: wrap; justify-content: space-between; gap: 10px; font-size: 12px; color: #64748b; background: #fcfcfd; }
.pill { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 700; background: #ecfdf5; color: #047857; }
@media (max-width: 600px) {
  .grid { grid-template-columns: 1fr; }
  .inv-meta { text-align: left; }
}
@media print {
  body { background: #fff; padding: 0; }
  .bar { display: none !important; }
  .sheet { box-shadow: none; border: 0; border-radius: 0; max-width: none; }
}
</style>
</head>
<body>
<div class="bar">
  <a href="{{ $confirmUrl }}" class="btn">← অর্ডার কনফার্মেশন</a>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a href="{{ $trackUrl }}" class="btn">অর্ডার ট্র্যাক করুন</a>
    <button type="button" class="btn btn-primary" onclick="window.print()">ইনভয়েস ডাউনলোড / প্রিন্ট (PDF)</button>
  </div>
</div>

<article class="sheet">
  <header class="head">
    <div class="brand-row">
      @if($brand['logo'])
        <img src="{{ $brand['logo'] }}" alt="{{ $brand['name'] }}" class="logo">
      @else
        <div class="logo-fb">{{ mb_strtoupper(mb_substr($brand['name'], 0, 2)) }}</div>
      @endif
      <div>
        <h1 class="shop-name">{{ $brand['name'] }}</h1>
        <div class="muted">
          {{ $host }}
          @if(!empty($contact['phone'])) · {{ $contact['phone'] }} @endif
          @if(!empty($contact['address']))<br>{{ $contact['address'] }}@endif
        </div>
      </div>
    </div>
    <div class="inv-meta">
      <div class="inv-tag">Customer Invoice</div>
      <div class="inv-no">{{ $order->invoice_no }}</div>
      <div class="muted" style="margin-top:4px">
        তারিখ: {{ $order->created_at?->timezone('Asia/Dhaka')->format('d M Y, h:i A') }}
      </div>
    </div>
  </header>

  <section class="grid">
    <div>
      <p class="box-title">ক্রেতার তথ্য (Bill &amp; Ship To)</p>
      <p class="box-val">{{ $order->customer_name }}</p>
      <p class="muted" style="margin:0 0 4px">মোবাইল: {{ $order->customer_phone }}</p>
      @if(!empty($deliveryAddress))
        <p class="muted" style="margin:0">{{ $deliveryAddress }}</p>
      @endif
      @if(!empty($order->delivery_note))
        <p class="muted" style="margin:6px 0 0;color:#0f172a"><strong>নোট:</strong> {{ $order->delivery_note }}</p>
      @endif
    </div>
    <div>
      <p class="box-title">অর্ডারের বিবরণ (Order Summary)</p>
      <p class="muted" style="margin:0 0 6px">স্ট্যাটাস: <span class="pill">{{ $order->status }}</span></p>
      <p class="muted" style="margin:0 0 4px">পেমেন্ট মাধ্যম: <strong style="color:#0f172a">Cash on Delivery (COD)</strong></p>
      <p class="muted" style="margin:0">মোট পরিশোধযোগ্য: <strong style="color:#0f172a">৳{{ number_format((float) $order->grand_total) }}</strong></p>
    </div>
  </section>

  <section class="body">
    <table>
      <thead>
        <tr>
          <th style="width:36px">#</th>
          <th>পণ্যের বিবরণ (Item)</th>
          <th class="num">পরিমাণ</th>
          <th class="num">একক দাম</th>
          <th class="num">মোট</th>
        </tr>
      </thead>
      <tbody>
        @foreach($order->items as $idx => $it)
        <tr>
          <td class="muted">{{ $idx + 1 }}</td>
          <td>
            <strong>{{ $it->name }}</strong>
            @if(!empty($it->variant_name))
              <div class="muted">ভ্যারিয়েন্ট: {{ $it->variant_name }}</div>
            @endif
          </td>
          <td class="num">{{ (int) $it->qty }}</td>
          <td class="num">৳{{ number_format((float) $it->price) }}</td>
          <td class="num"><strong>৳{{ number_format((float) $it->price * (int) $it->qty) }}</strong></td>
        </tr>
        @endforeach
      </tbody>
    </table>

    <div class="totals">
      <div class="tot-row"><span>পণ্যের মোট দাম (Subtotal)</span><span>৳{{ number_format((float) $order->subtotal) }}</span></div>
      @if((float) ($order->discount ?? 0) > 0)
        <div class="tot-row"><span>ডিসকাউন্ট (Discount)</span><span>-৳{{ number_format((float) $order->discount) }}</span></div>
      @endif
      <div class="tot-row"><span>ডেলিভারি চার্জ (Delivery)</span><span>৳{{ number_format((float) $order->delivery_charge) }}</span></div>
      <div class="tot-grand"><span>সর্বমোট (COD)</span><span>৳{{ number_format((float) $order->grand_total) }}</span></div>
    </div>
  </section>

  <footer class="foot">
    <span>আমাদের সাথে শপিং করার জন্য ধন্যবাদ।</span>
    <span>Invoice #{{ $order->invoice_no }}</span>
  </footer>
</article>
</body>
</html>
