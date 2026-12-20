# Scalenow Bd — নিজের ওয়েবসাইট (Custom Laravel / অন্য কোড) কানেক্ট করার API

আপনার নিজের ওয়েবসাইটে অর্ডার এলেই সেটা Scalenow Bd-এর একই Order List-এ ঢুকবে।
WordPress/WooCommerce হলে এই ডকুমেন্ট লাগবে না — ড্যাশবোর্ড থেকে এক ক্লিকে কানেক্ট হয়।
এটা শুধু নিজের কোডে বানানো ওয়েবসাইটের (Laravel, Node, PHP, যেকোনো) জন্য।

## ১. আগে যা লাগবে

ড্যাশবোর্ডে **Storefront → Connect Website** পেজে যান:

1. **Connection key** তৈরি করুন (`sk_...`) — পুরোটা একবারই দেখায়, কপি করে আপনার সাইটের `.env`-এ রাখুন। কখনো ব্রাউজারের কোডে (JavaScript-এ) রাখবেন না, শুধু সার্ভারে।
2. একই পেজে আপনার **Business ID** দেখানো আছে (যেমন `your-shop-xxxx`)।
3. অর্ডারের স্ট্যাটাস আপনার সাইটে ফেরত পেতে চাইলে **Webhook address** বসান (আপনার সাইটের একটি POST URL) এবং সেখানে দেখানো **webhook secret** (`whsec_...`) সার্ভারে রাখুন।

প্রতিটি রিকোয়েস্টে হেডার:

```
x-api-key: sk_আপনার_কী
businessId: আপনার-business-id
Content-Type: application/json
Accept: application/json
```

বেস URL: `https://scalenowbd.com`

## ২. অর্ডার পাঠানো — `POST /api/external/v1/orders`

```json
{
  "externalRef": "SHOP-1001",
  "customerName": "Rahim Uddin",
  "customerNumber": "01712345678",
  "customerAddress": "House 1, Mirpur, Dhaka",
  "district": "Dhaka",
  "area": "Mirpur",
  "orderSource": "My Laravel Shop",
  "deliveryCharge": 60,
  "discount": 0,
  "advance": 0,
  "note": "সন্ধ্যায় ডেলিভারি",
  "products": [
    { "externalId": "77", "sku": "PJ-001", "name": "Panjabi", "quantity": 2, "price": 500 },
    { "name": "Gift wrap", "quantity": 1, "price": 50 }
  ]
}
```

নিয়মগুলো সহজ করে:

- **`externalRef` অবশ্যই পাঠান** — আপনার সাইটের অর্ডার নম্বর। একই `externalRef` আবার পাঠালে দ্বিতীয় অর্ডার তৈরি হবে না, দ্বিতীয় point-ও কাটবে না; আগের অর্ডারটাই ফেরত আসবে। তাই নেটওয়ার্ক সমস্যায় নিশ্চিন্তে আবার পাঠাতে পারেন। (চাইলে `x-idempotency-key` হেডারও পাঠাতে পারেন, একই কাজ।)
- **প্রোডাক্ট লিংক:** লাইনে `externalId` (আপনার সাইটের প্রোডাক্ট আইডি, ড্যাশবোর্ডে ম্যাচ করা থাকলে) অথবা `sku` অথবা `productId` (Scalenow Bd-এর আইডি) — যেকোনো একটা থাকলেই প্রোডাক্ট লিংক হবে, স্টক মিলবে। ভ্যারিয়েন্ট থাকলে `variantId` বা `variantName` পাঠান।
- **দাম:** লিংক করা প্রোডাক্টের দাম Scalenow Bd-এর ক্যাটালগ থেকেই বসে — আপনার সাইট থেকে পাঠানো `price` বদলে দিলেও (বা কেউ টেম্পার করলেও) অর্ডারের টাকা বদলাবে না। লিংক ছাড়া লাইন (যেমন Gift wrap) আপনার পাঠানো দামেই থাকে।
- **`deliveryCharge` না পাঠালে** দোকানের সেটিংসের চার্জ বসবে (ঢাকার ভেতরে/বাইরে জেলা অনুযায়ী)। স্পষ্ট করে `0` পাঠালে ফ্রি ডেলিভারি।
- `webStatus: "incomplete"` পাঠালে অর্ডার Incomplete হিসেবে ঢুকবে; না পাঠালে Pending।
- **১টি নতুন অর্ডার = ১ point।** ডুপ্লিকেটে point কাটে না।

সফল উত্তর (`201`):

```json
{ "success": true, "statusCode": 201, "message": "Order created",
  "data": { "orderId": 123, "invoice": "INV-123", "externalRef": "SHOP-1001", "paused": false } }
```

### Point শেষ হয়ে গেলে — অর্ডার হারায় না (`202`)

আপনার সাইটের অর্ডার কখনো আটকানো হয় না। Point শূন্য থাকলে অর্ডারটা নিরাপদে **paused** হয়ে থাকে, আর দোকান top-up করলেই নিজে থেকে Order List-এ ঢুকে যায় (তখনই ১ point কাটে)। উত্তর:

```json
{ "success": true, "statusCode": 202,
  "message": "Order received and paused because the shop has run out of points...",
  "data": { "orderId": null, "invoice": null, "externalRef": "SHOP-1001", "paused": true } }
```

`202` পেলে কাস্টমারকে স্বাভাবিক "অর্ডার হয়েছে" দেখান। একই অর্ডার অন্য `externalRef` দিয়ে আবার পাঠাবেন না।

অন্য উত্তর: `401` ভুল key, `404` ভুল Business ID, `403` দোকান সক্রিয় নয় / key-তে পারমিশন নেই, `422` ভুল ফোন নম্বর বা অন্য দোকানের `productId`।

## ৩. স্ট্যাটাস জানা — `GET /api/external/v1/orders/{externalRef}`

```json
{ "success": true, "statusCode": 200,
  "data": { "orderId": 123, "invoice": "INV-123", "status": "Shipped",
            "courierName": "Pathao", "trackingNumber": "P123456", "updatedAt": "..." } }
```

Point শূন্য থাকলে `503` আসবে (top-up-এর পর আবার চেষ্টা করুন); paused অর্ডারের স্ট্যাটাস `Paused` দেখাবে।

## ৪. Webhook — স্ট্যাটাস বদলালেই আপনার সাইটে খবর

Connect পেজে webhook address বসানো থাকলে অর্ডার **Processing / Shipped / Delivered / Returned / Cancelled** হলেই আমরা আপনার URL-এ POST করি:

হেডার: `X-Skale-Event` (`order.confirmed`, `order.shipped`, `order.delivered`, `order.returned`, `order.cancelled`, এছাড়া `stock.updated`, `webhook.test`), `X-Skale-Event-Id`, `X-Skale-Timestamp`, `X-Skale-Signature`, `X-Skale-Delivery-Attempt`

বডি:

```json
{ "id": "uuid", "event": "order.shipped", "occurredAt": "2026-12-20T10:00:00Z",
  "businessId": "আপনার-business-id",
  "data": { "orderId": 123, "invoice": "INV-123", "externalRef": "SHOP-1001",
            "status": "Shipped", "courier": "Pathao", "trackingNumber": "P123456" } }
```

**Signature যাচাই অবশ্যই করুন:** `X-Skale-Signature` = HMAC-SHA256, secret = আপনার webhook secret, মেসেজ = `"{X-Skale-Timestamp}.{raw body}"` (হুবহু raw body, JSON আবার বানাবেন না)। Timestamp ৫ মিনিটের বেশি পুরোনো হলে বাদ দিন। সফল হলে `200` ফেরত দিন; না দিলে আমরা বাড়তে থাকা বিরতিতে আবার চেষ্টা করি। একই `X-Skale-Event-Id` দুইবার এলে একবারই কাজ করুন।

## ৫. প্রোডাক্ট ও স্টক (ঐচ্ছিক)

- `POST /api/external/v1/products` — `{"products":[{"externalId":"77","sku":"PJ-001","name":"Panjabi","price":500}]}` (একবারে ১০০টা; SKU মিললে নিজে থেকে ম্যাচ হয়, বাকিগুলো ড্যাশবোর্ডে ম্যাচ করতে হয়। Webhook/connection সেট করা থাকতে হবে।)
- `POST /api/external/v1/stock/check` — `{"items":[{"externalId":"77"}]}` → প্রতিটার `available` স্টক (ম্যাচ না হলে `null`)।

Point শূন্য থাকলে দুটোই `503`।

## ৬. Laravel উদাহরণ

`.env`: `SCALENOW_URL=https://scalenowbd.com`, `SCALENOW_KEY=sk_...`, `SCALENOW_BUSINESS_ID=...`, `SCALENOW_WEBHOOK_SECRET=whsec_...`

```php
// অর্ডার তৈরি হওয়ার পর (আপনার checkout controller / job-এ)
use Illuminate\Support\Facades\Http;

$res = Http::timeout(15)->withHeaders([
        'x-api-key' => env('SCALENOW_KEY'),
        'businessId' => env('SCALENOW_BUSINESS_ID'),
    ])->post(env('SCALENOW_URL').'/api/external/v1/orders', [
        'externalRef' => 'SHOP-'.$order->id,
        'customerName' => $order->customer_name,
        'customerNumber' => $order->customer_phone,
        'customerAddress' => $order->customer_address,
        'district' => $order->district,
        'deliveryCharge' => (float) $order->delivery_charge,
        'products' => $order->items->map(fn ($i) => [
            'externalId' => (string) $i->product_id,
            'sku' => $i->product->sku,
            'name' => $i->name,
            'quantity' => $i->qty,
            'price' => (float) $i->price,
        ])->all(),
    ]);

if ($res->status() === 201 || $res->status() === 200) {
    $order->update(['scalenow_invoice' => $res->json('data.invoice')]);
} elseif ($res->status() === 202) {
    // Point শেষ: অর্ডার paused আছে, top-up হলেই ঢুকবে। কাস্টমারকে স্বাভাবিক সফল দেখান।
    $order->update(['scalenow_paused' => true]);
} else {
    // পরে আবার চেষ্টা করার জন্য queue-তে রাখুন — একই externalRef, তাই ডুপ্লিকেট হবে না।
    RetryScalenowOrder::dispatch($order->id)->delay(now()->addMinutes(5));
}
```

Webhook রিসিভার (CSRF থেকে এই route বাদ দিতে হবে):

```php
Route::post('/scalenow/hook', function (\Illuminate\Http\Request $r) {
    $ts = (string) $r->header('X-Skale-Timestamp');
    $sig = (string) $r->header('X-Skale-Signature');
    $expected = hash_hmac('sha256', $ts.'.'.$r->getContent(), env('SCALENOW_WEBHOOK_SECRET'));
    if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300 || ! hash_equals($expected, $sig)) {
        return response('bad signature', 401);
    }
    $data = $r->json('data');
    if (str_starts_with((string) $r->json('event'), 'order.') && ! empty($data['externalRef'])) {
        Order::where('id', str_replace('SHOP-', '', $data['externalRef']))
            ->update(['status' => $data['status'], 'tracking_number' => $data['trackingNumber'] ?? null]);
    }
    return response('ok');
});
```

## ৭. Node (Express) উদাহরণ

```js
// অর্ডার পাঠানো
const res = await fetch(`${process.env.SCALENOW_URL}/api/external/v1/orders`, {
  method: 'POST',
  headers: {
    'x-api-key': process.env.SCALENOW_KEY,
    'businessId': process.env.SCALENOW_BUSINESS_ID,
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  },
  body: JSON.stringify({
    externalRef: `SHOP-${order.id}`,
    customerName: order.customerName,
    customerNumber: order.customerPhone,
    customerAddress: order.customerAddress,
    district: order.district,
    deliveryCharge: order.deliveryCharge,
    products: order.items.map(i => ({
      externalId: String(i.productId), sku: i.sku, name: i.name,
      quantity: i.qty, price: i.price,
    })),
  }),
});
const body = await res.json();
// 201/200 = ঢুকেছে (200 = আগেই ছিল), 202 = point শেষ, paused আছে, হারায়নি
if (![200, 201, 202].includes(res.status)) { /* পরে একই externalRef দিয়ে retry করুন */ }
```

```js
// Webhook রিসিভার — raw body লাগবে, তাই express.raw
import crypto from 'node:crypto';

app.post('/scalenow/hook', express.raw({ type: 'application/json' }), (req, res) => {
  const ts = req.header('X-Skale-Timestamp') ?? '';
  const sig = req.header('X-Skale-Signature') ?? '';
  const expected = crypto.createHmac('sha256', process.env.SCALENOW_WEBHOOK_SECRET)
    .update(`${ts}.${req.body.toString('utf8')}`).digest('hex');
  if (!/^\d+$/.test(ts) || Math.abs(Date.now() / 1000 - Number(ts)) > 300 ||
      !crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(sig))) {
    return res.status(401).send('bad signature');
  }
  const { event, data } = JSON.parse(req.body.toString('utf8'));
  if (event.startsWith('order.') && data?.externalRef) {
    // data.externalRef ধরে আপনার অর্ডারের status / trackingNumber আপডেট করুন
  }
  res.send('ok');
});
```

## ৮. মনে রাখুন

- Key আর webhook secret শুধু সার্ভারে; ফাঁস হলে Connect পেজ থেকে নতুন key বানান (পুরোনোটা বন্ধ হয়ে যাবে)।
- দাম, স্টক, ডেলিভারি চার্জের শেষ কথা Scalenow Bd-এর সার্ভার — ব্রাউজার থেকে আসা সংখ্যায় ভরসা করবেন না, নিজের সার্ভারের অর্ডার থেকেই পাঠান।
- অর্ডার পাঠানো ব্যর্থ হলে (নেটওয়ার্ক) একই `externalRef` দিয়ে আবার পাঠান — ডুপ্লিকেট বা বাড়তি point কখনো হবে না।
