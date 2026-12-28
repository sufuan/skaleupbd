@extends('storefront.layout')
@php $pageTitle = 'Order Confirmed · ' . $order->invoice_no; @endphp
@section('content')
<style>
.sf-ok-card{max-width:640px;margin:28px auto;background:#fff;border:1px solid #e2e8f0;border-radius:18px;overflow:hidden;box-shadow:0 12px 32px -16px rgba(15,23,42,.15)}
.sf-ok-head{padding:28px 24px 22px;text-align:center;background:linear-gradient(180deg,#f8fafc 0%,#fff 100%);border-bottom:1px solid #e2e8f0}
.sf-ok-badge{width:54px;height:54px;border-radius:999px;background:#dcfce7;color:#15803d;font-size:26px;font-weight:800;display:inline-flex;align-items:center;justify-content:center;margin-bottom:12px}
.sf-ok-head h1{margin:0 0 6px;font-size:1.4rem;color:#0f172a}
.sf-ok-head p{margin:0;color:#475569;font-size:.92rem}
.sf-ord-strip{margin:16px auto 0;max-width:420px;background:#f8fafc;border:1px dashed #cbd5e1;border-radius:12px;padding:12px 14px;display:flex;align-items:center;justify-content:space-between;gap:10px}
.sf-ord-no{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:1.1rem;font-weight:800;color:#0f172a}
.sf-copy-btn{border:1px solid #cbd5e1;background:#fff;color:#0f172a;border-radius:8px;padding:6px 11px;font-size:.78rem;font-weight:700;cursor:pointer}
.sf-ok-body{padding:22px 24px;display:grid;gap:18px}
.sf-ok-meta{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px;font-size:.86rem}
.sf-ok-lbl{font-size:.74rem;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:#64748b;margin-bottom:2px}
.sf-ok-items{border:1px solid #e2e8f0;border-radius:12px;overflow:hidden}
.sf-ok-items-head{padding:10px 14px;background:#f8fafc;border-bottom:1px solid #e2e8f0;font-size:.82rem;font-weight:700;color:#334155}
.sf-ok-row{display:flex;justify-content:space-between;gap:12px;padding:11px 14px;border-bottom:1px solid #f1f5f9;font-size:.9rem}
.sf-ok-row:last-child{border-bottom:0}
.sf-ok-sum{padding:12px 14px;background:#fcfcfd;border-top:1px solid #e2e8f0;display:grid;gap:6px;font-size:.88rem}
.sf-ok-sum-row{display:flex;justify-content:space-between;color:#475569}
.sf-ok-sum-grand{display:flex;justify-content:space-between;padding-top:8px;margin-top:4px;border-top:1px solid #e2e8f0;font-size:1rem;font-weight:800;color:#0f172a}
.sf-ok-actions{display:flex;flex-wrap:wrap;gap:10px;justify-content:center;padding:4px 0 6px}
.sf-act-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:11px 18px;border-radius:11px;font-size:.88rem;font-weight:700;text-decoration:none;border:1px solid #cbd5e1;background:#fff;color:#0f172a;cursor:pointer}
.sf-act-primary{background:var(--sf-accent,#0f766e);color:#fff;border-color:transparent}
.sf-act-dark{background:#0f172a;color:#fff;border-color:transparent}
@media(max-width:560px){.sf-ok-meta{grid-template-columns:1fr}}
</style>

<section class="sf-ok-card">
  <div class="sf-ok-head">
    <div class="sf-ok-badge">✓</div>
    <h1>অর্ডার সফলভাবে গ্রহণ করা হয়েছে!</h1>
    <p>ধন্যবাদ {{ $order->customer_name }}! আমাদের প্রতিনিধি শীঘ্রই কল করে আপনার অর্ডারটি নিশ্চিত করবেন।</p>
    <div class="sf-ord-strip">
      <div style="text-align:left">
        <div class="sf-ok-lbl">অর্ডার / ইনভয়েস নম্বর</div>
        <div class="sf-ord-no" id="sf-ord-no">{{ $order->invoice_no }}</div>
      </div>
      <button type="button" class="sf-copy-btn" onclick="navigator.clipboard&&navigator.clipboard.writeText('{{ $order->invoice_no }}');this.textContent='কপি হয়েছে ✓';">কপি করুন</button>
    </div>
  </div>

  <div class="sf-ok-body">
    <div class="sf-ok-meta">
      <div>
        <div class="sf-ok-lbl">ক্রেতার নাম ও মোবাইল</div>
        <div><strong>{{ $order->customer_name }}</strong></div>
        <div style="color:#475569">{{ $order->customer_phone }}</div>
      </div>
      <div>
        <div class="sf-ok-lbl">তারিখ ও স্ট্যাটাস</div>
        <div><strong>{{ $order->created_at?->timezone('Asia/Dhaka')->format('d M Y, h:i A') }}</strong></div>
        <div style="color:#047857;font-weight:700">{{ $order->status }} · Cash on Delivery</div>
      </div>
      @if(!empty($deliveryAddress))
      <div style="grid-column:1/-1">
        <div class="sf-ok-lbl">ডেলিভারি ঠিকানা</div>
        <div>{{ $deliveryAddress }}</div>
        @if(!empty($order->delivery_note))
          <div style="color:#475569;margin-top:4px"><strong>নোট:</strong> {{ $order->delivery_note }}</div>
        @endif
      </div>
      @endif
    </div>

    <div class="sf-ok-items">
      <div class="sf-ok-items-head">আপনার অর্ডারকৃত পণ্যসমূহ</div>
      @foreach($order->items as $i)
      <div class="sf-ok-row">
        <div>
          <strong>{{ $i->name }}</strong>
          @if(!empty($i->variant_name))
            <span style="color:#64748b;font-size:.82rem"> ({{ $i->variant_name }})</span>
          @endif
          <div style="color:#64748b;font-size:.8rem">৳{{ number_format((float) $i->price) }} × {{ (int) $i->qty }}</div>
        </div>
        <strong style="white-space:nowrap">৳{{ number_format((float) $i->price * (int) $i->qty) }}</strong>
      </div>
      @endforeach
      <div class="sf-ok-sum">
        <div class="sf-ok-sum-row"><span>পণ্যের মোট দাম</span><span>৳{{ number_format((float) $order->subtotal) }}</span></div>
        @if((float) ($order->discount ?? 0) > 0)
          <div class="sf-ok-sum-row"><span>ডিসকাউন্ট</span><span>-৳{{ number_format((float) $order->discount) }}</span></div>
        @endif
        <div class="sf-ok-sum-row"><span>ডেলিভারি চার্জ</span><span>৳{{ number_format((float) $order->delivery_charge) }}</span></div>
        <div class="sf-ok-sum-grand"><span>সর্বমোট (ক্যাশ অন ডেলিভারি)</span><span>৳{{ number_format((float) $order->grand_total) }}</span></div>
      </div>
    </div>

    <div class="sf-ok-actions">
      <a class="sf-act-btn sf-act-dark" href="{{ $invoiceUrl }}" target="_blank" rel="noreferrer">ইনভয়েস ডাউনলোড করুন (PDF)</a>
      <a class="sf-act-btn sf-act-primary" href="{{ $trackUrl }}">অর্ডার ট্র্যাক করুন</a>
      <a class="sf-act-btn" href="/">আবার শপিং করুন</a>
    </div>
  </div>
</section>
@endsection

@section('scripts')
@if($purchaseEventId)
<script>
window.sfTrack('Purchase',{currency:'BDT',value:{{ (float) $order->grand_total }},content_ids:@js($order->items->pluck('product_id')->map(fn ($id) => (string) $id)->values()->all()),content_type:'product',order_id:@js($order->invoice_no)}, @js($purchaseEventId));
</script>
@endif
@endsection
