Scalenow Bd: Finance মডিউল ফরেনসিক অডিট ও Reports প্রস্তুতি রিপোর্ট

তারিখ: ২০২৬-১২-২৫
স্কোপ: Module 11 (Finance: Dashboard, Accounts & Bank, Income & Expense, Cash Flow) + পুরো কোডবেসের ক্রস-মডিউল টাকা-পয়সার প্রবাহ (Orders, POS, Delivery/Courier, Purchase/Suppliers, Inventory/COGS, Marketing/SMS, Ads, HRM/Payroll, Call Center) + Module 15 (Reports) প্রস্তুতি।

CAUTION

হিসাবের ঝুঁকি (কোটি টাকার লেনদেনের আগে বাধ্যতামূলক ফিক্স): পুরো কোডবেস স্ক্যান করে ১০টি P0 (গুরুতর হিসাব ও টাকা গরমিলের বাগ), ৭টি P1 (ডাবল-কাউন্টিং, সিকিউরিটি ও Accounts অকার্যকর বাগ), ৭টি P2 (প্রিসিশন, টাইমজোন ও পারফরম্যান্স বাগ) এবং ৪টি গ্লোবাল CSS/UI ধ্বংসের কারণ পাওয়া গেছে। এগুলো ফিক্স না করে রিয়েল ব্যবসায়িক লেনদেন চালালে ক্যাশ ব্যালেন্স, কুরিয়ার পাওনা, সাপ্লায়ার বাকি ও লাভ-ক্ষতির হিসাব নিশ্চিতভাবে এলোমেলো হবে।

১. কেন Finance-এর ৪টি পেজের ডিজাইন পুরোপুরি ভেঙে গেছে (UI/CSS Root Cause)
১.১ প্রতিটি টেবিল (Recent money movements সহ) ১০০% আনস্টাইলড
প্রভাবিত ফাইল: Dashboard.jsx, Accounts.jsx, IncomeExpense.jsx, CashFlow.jsx.
কারণ: সব Finance পেজ <table className="table"> ব্যবহার করেছে, কিন্তু design-system.css শুধু table.sn-table / table.tbl স্টাইল করে। আর app.css-এ Tailwind পরে লোড হওয়ায় .table মানে হয়ে গেছে শুধু display: table; (কোনো width: 100%, কোনো padding, কোনো বর্ডার, কোনো হেডার ব্যাকগ্রাউন্ড এবং .num ডানদিকে অ্যালাইনমেন্ট নেই)।
১.২ প্রাইমারি বেগুনি বাটন, ঘোস্ট বাটন ও স্মল বাটন সব ভেঙে গেছে
skaleup.css-এর :root:not([data-theme="dark"]) .btn:not(.pri) রুলটির specificity (0,4,0) হওয়ায় Finance-এর .btn.primary (0,3,0)-কে ওভাররাইড করে সব প্রাইমারি বাটনকে ফ্যাকাশে হালকা রঙের করে দিয়েছে।
.btn.ghost, .btn.sm, .fin-icon-btn, .fin-modal-overlay, .fin-inline-form, .fin-wizard-card, .muted ক্লাসগুলো CSS-এ নেই। ফলে টেবিলের Edit/Void বাটন ৩৮px বিশাল হয়ে সারি ভেঙে ফেলছে, আর EntrySheet.jsx মডাল সেন্টারের বদলে ৯০px নিচে নেমে নিচের Save বাটন কেটে ফেলছে।
@tailwindcss/forms ও .fin-field select { background: var(--bg) } সংঘর্ষে সব ড্রপডাউনের অ্যারো চিহ্ন মুছে গেছে এবং ফোকাসে বেগুনির বদলে নীল বর্ডার দেখায়।
অফ-ব্র্যান্ড #6B21A8 ও গ্রেডিয়েন্ট বারের বদলে পুরো Finance মডিউলকে পরিষ্কার #411550 shadcn/ui ডিজাইনে আনা হবে।
১.৩ বাংলা ট্রান্সলেশন ৮৫% অনুপস্থিত
Finance-এর ৫টি JSX ফাইল ও ব্যাকএন্ড মিলিয়ে ২১৫+ টি টেক্সট কী bn.json-এ নেই। ফলে বাংলা চালু করলেও ড্যাশবোর্ড, অ্যাকাউন্ট, আয়-ব্যয় ও ক্যাশ ফ্লো বেশিরভাগ ইংরেজিতে দেখায়। পাশাপাশি EntrySheet.jsx-এর সংখ্যা ফরম্যাটার বাংলা ডিজিট ব্যবহার করে না।
২. কেন প্রতিটি পেজ ফাংশনালি কাজ করছে না (পেজভিত্তিক বাগ)
২.১ Accounts & Bank (Accounts.jsx) কেন কাজ করে না
অফ-স্ক্রিন ইনলাইন ফর্ম: Add account বা Edit ক্লিক করলে ফর্মটি পেজের অন্য অংশে চুপচাপ খুলে যায়, কোনো মডাল বা স্ক্রল হয় না, তাই বাটন অকার্যকর মনে হয়।
ভ্যালিডেশন এরর দেখায় না: addForm.errors বা editForm.errors কোথাও রেন্ডার হয় না। দশমিক টাকা (step="1") বা ভুল ইনপুটে ফর্ম চুপচাপ ব্যর্থ হয়।
Setup Wizard ধাপ ১-এর পর গায়েব হয়ে যায়: Dashboard.jsx-এ প্রথম Cash অ্যাকাউন্ট সেভ করলেই accounts.length > 0 হয়ে উইজার্ড বন্ধ হয়ে যায়; bKash বা Bank যোগ করার ধাপ ২ ও ৩-এ আর যাওয়া যায় না।
ডিলিট, ওপেনিং ব্যালেন্স এডিট ও ব্যাংক তথ্য নেই: routes/web.php-এ অ্যাকাউন্ট ডিলিট করার রাউট নেই (আর finance_transactions.account_id টেবিলে cascadeOnDelete() থাকায় সরাসরি ডিলিট করলে লেজার মুছে যাওয়ার ঝুঁকি আছে)। ব্যাংক অ্যাকাউন্ট নম্বর, ব্রাঞ্চ, রাউটিং বা বিকাশ/নগদ নম্বর রাখার কোনো ফিল্ড নেই।
বন্ধ অ্যাকাউন্টে স্টেল সিলেকশন: অ্যাকাউন্ট Inactive করলে EntrySheet-এ পুরনো ID আটকে থাকে এবং সাবমিট করলে এরর দেয়। ১টি অ্যাকাউন্ট থাকলে Transfer ফর্ম একই অ্যাকাউন্ট ফ্রম/টু হিসেবে নিয়ে ব্যর্থ হয়।
২.২ Income & Expense (IncomeExpense.jsx)
এন্ট্রি এডিট সাবমিটই হয় না (L82-89): এডিট ফর্ম x.date_full (2026-12-25)-এর বদলে x.date (25 Dec) বসায়, ফলে <input type="date" required> খালি হয়ে সাবমিট আটকে দেয়।
লক করা সিস্টেম এন্ট্রিতেও Edit/Void বাটন দেখায় (L379): Payroll, Purchase, Courier এন্ট্রিতে ক্লিক করলে ব্যর্থ এরর দেয়।
মোবাইলে Categories ট্যাব সম্পূর্ণ গায়েব (L535): .fin-table-wrap মোবাইলে display: none কিন্তু Categories ট্যাবের কোনো মোবাইল কার্ড নেই।
মাস/তারিখ ফিল্টার নেই ও Purchase খরচ ভুলভাবে যোগ হয়: এই পেজ শুধু চলতি মাস দেখায় এবং source = 'purchase' (সাপ্লায়ার পেমেন্ট) মোট খরচে ঢুকিয়ে ফেলে, অথচ Finance Dashboard ও P&L তা বাদ দেয় (ফলে ২ পেজের খরচ কখনো মেলে না)।
২.৩ Cash Flow (CashFlow.jsx)
রানিং ব্যালেন্স পুরো ভুল (P0-2): FinanceController.php-এ যেকোনো একটি এন্ট্রি Void করলেই তার আগের প্রতিটি সারির Running Balance চিরতরে ±amount ভুল হয়ে যায়।
ইন্টারনাল ট্রান্সফারে Cash In / Cash Out ফুলে ওঠে (P1-4): ক্যাশ থেকে ব্যাংকে ৳৫,০০,০০০ ট্রান্সফার করলে ৭ দিনের Cash In-এ +৳৫ লাখ আর Cash Out-এ +৳৫ লাখ দুটোই বেড়ে যায়!
৭ দিনের চার্ট উল্টো দেখায় (L124-195): বাম দিকে আজ আর ডান দিকে ৬ দিন আগে দেখায়; ৳০ দিনের জন্যও লাল-সবুজ বার আঁকে; Ledger ট্যাবেও ভুল সাবটাইটেল সহ চার্ট দেখায়।
purchase ও warranty লেবেল নেই: টেবিলে কাঁচা ইংরেজি "purchase" / "warranty" দেখায়।
স্টাফ পারমিশন লিক: finance_access = 'entry' স্টাফও ৭ দিনের মোট টাকা, চার্ট ও Lock previous month বাটন দেখতে পায়।
৩. কোটি টাকার হিসাবে ধরা পড়া ১০টি P0 (Critical) ব্যাকএন্ড বাগ
কোড	অবস্থান	সমস্যা ও আর্থিক ক্ষতি
P0-1	FinanceAccount.php	balance() মেথডে voided_at বাদ দিলেও reversal_of বাদ দেয়নি -> Void করা এন্ট্রি দ্বিগুণ বিয়োগ হয়ে মাইনাস ব্যালেন্স দেয়।
P0-2	FinanceController.php	cashflow() রানিং ব্যালেন্সে Void ও Reversal দ্বিগুণ হিসাব হয় -> একটি Void হলেই আগের পুরো লেজারের ব্যালেন্স ভুল।
P0-3	FinanceController.php	deposit বা withdrawal-এ একই অ্যাকাউন্ট দিলে বা to_account_id খালি থাকলে একপাশে টাকা তৈরি বা গায়েব হয়ে যায় (Free money bug)।
P0-4	FinanceService.php	void()-এ lockForUpdate() নেই (একসাথে দুই ক্লিকে ডাবল রিভার্সাল), monthLocked() চেক নেই (লক করা মাসের এন্ট্রিও Void হয়ে যায়), এবং transfer_pair_id-এ business_id ফিল্টার নেই।
P0-5	PosService.php, FinanceService.php	POS-এর ৪টি বড় বাগ: (১) ক্যাশ বা স্প্লিট POS বিক্রি সবই ভুল করে ১টি mobile (bKash) অ্যাকাউন্টে ঢোকে, ক্যাশ ড্রয়ারে নয়। (২) বাকির টাকা কালেক্ট করলে আগের দিনের ক্যাশ Void হয়ে আজকের তারিখে চলে আসে (আগের দিনের Daily Closing নষ্ট হয়)। (৩) POS রিটার্ন বন্ধ মাসের অর্ডার সরাসরি এডিট করে বন্ধ মাসের P&L বদলে দেয়। (৪) নষ্ট পণ্য (restock=false) রিটার্নে COGS শূন্য হয়ে লাভ বেশি দেখায়।
P0-6	SettlementService.php, FinanceService.php	কুরিয়ার সেটেলমেন্টের ৭টি বড় বাগ: (১) Statement Upload (matchUpload) আগে সেটেল হওয়া পার্সেল থাকলেও পুরো $paidTotal আবার Finance-এ যোগ করে (ডাবল পোস্টিং)। (২) API pullSettlements()-এ কোনো transaction/lock নেই, আর Steadfast-এর Unpaid পেআউট পরে Paid হলে চিরতরে স্কিপ হয়ে Finance-এ ৳০ থেকে যায়। (৩) Finance থেকে ম্যানুয়াল courier_payout দিলে কুরিয়ার লেজার আপডেট হয় না -> পরে আবার ডাবল কাউন্ট হয়। (৪) কুরিয়ারের চার্জ রেট বদলালে আগের সব মাসের P&L ও পাওনা বদলে যায় (কোনো per-order চার্জ স্ন্যাপশট নেই)। (৫) হ্যান্ড-ডেলিভারি অর্ডারের ডেলিভারি চার্জকেও P&L কুরিয়ার খরচ হিসেবে কেটে নেয়। (৬) POS বাকির অর্ডার কুরিয়ার লেজারে "Manual Settled" হিসেবে ঢুকে পড়ে। (৭) Upload তারিখ UTC ব্যবহার করে (রাত ১২টা-৬টায় আগের দিনে পোস্ট হয়)।
P0-7	PurchaseController.php, PurchaseService.php	পারচেজ ও সাপ্লায়ারের ৭টি বাগ: (১) সাপ্লায়ারের আগের ক্রেডিট থাকলেও store() পুরো বিল আবার পেমেন্ট করে (ডাবল পেমেন্ট)। (২) বিল তৈরি আর পেমেন্ট আলাদা ট্রানজ্যাকশন; Finance অ্যাকাউন্ট না থাকলে পেমেন্ট না করেই "Purchase created" দেখায়। (৩) payPurchase() / paySupplier()-এ lockForUpdate() ও আসল idempotency নেই (uniqid() ব্যবহার করা)। (৪) বন্ধ/Inactive অ্যাকাউন্ট থেকে টাকা কাটতে দেয়। (৫) ভাউচারে সবসময় "Cash" প্রিন্ট হয় (purchase_payments-এ account_id নেই)। (৬) রিসিভ করার সময় নষ্ট (qty_damaged) পণ্য সাপ্লায়ারের পাওনা কমায় না বা লস বুক করে না। (৭) Quick Stock কোনো টাকা বা সাপ্লায়ার এন্ট্রি ছাড়াই স্টক ভ্যালু বাড়ায়।
P0-8	FinanceController.php, FinanceService.php	ভ্যারিয়েন্ট প্রোডাক্টের স্টক product_variants-এ থাকে, কিন্তু Finance Dashboard শুধু products.stock_qty * cost গুণ করে -> ভ্যারিয়েন্ট ইনভেন্টরির ভ্যালু ৳০ দেখায়! একইভাবে itemUnitCost() ভ্যারিয়েন্ট ও কম্বো প্রোডাক্টের ক্রয়মূল্য চেক করে না।
P0-9	FinanceService.php	syncOrderAdvance, syncOrderDeliveryMoney, syncCourierPayment যেকোনো Exception চুপচাপ গিলে ফেলে (catch Throwable). মাস লক বা DB এরর হলে অর্ডার/কুরিয়ার সেভ হয় কিন্তু Finance-এ টাকা ঢোকে না, কেউ টেরও পায় না।
P0-10	SettingsController.php, OrderController.php, OrderService.php	(১) ডিলিট করা অর্ডার Restore করলে Advance টাকা Finance-এ ফিরে আসে না। (২) Delivered অর্ডার এডিট করলে cod_received আপডেট হয় না। (৩) সরাসরি Delivered অর্ডার তৈরি করলে cod_received পোস্ট হয় না। (৪) Advance রিফান্ডের পর Cancel অর্ডার আবার Reopen করলে COD থেকে রিফান্ড করা Advance আবার বিয়োগ হয়।
৪. পুরো কোডবেস জুড়ে মিসিং লিংক, ডাবল-কাউন্টিং ও সিকিউরিটি ফিক্স (P1 / P2)
৪.১ কোথায় টাকা যাচ্ছে কিন্তু Finance-এ আসছে না (অথবা ডাবল কাউন্ট হচ্ছে)
Meta Ads ডাবল-কাউন্টিং ও ডাটা লস (FinanceService.php, MetaAdsService.php): Finance থেকে ম্যানুয়ালি Ad খরচ লিখলে এবং Meta Sync চালু থাকলে একই অ্যাড খরচ দুইবার কাটা পড়ে। বর্তমান USD রেট দিয়ে পুরনো সব মাসের খরচ পাল্টে যায়, আর ৯০ দিনের আগের Meta ডেটা মুছে যায়।
Inventory Damage / Wastage (StockService.php): স্টক নষ্ট হলে stock_ledgers-এ লস থাকে কিন্তু Finance P&L-এ কোনো ক্ষতি (Expense/Loss) বুক হয় না।
Marketing / SMS খরচ (SmsWalletService.php): SMS ওয়ালেট রিচার্জ বা ক্যাম্পেইন SMS খরচ (পয়সা লেজার) Finance P&L-এ যুক্ত নেই, অথচ P&L-এর বিবরণে "SMS" লেখা আছে।
Warranty Refund (InventoryOpsController.php): রিফান্ডের সময় অর্ডার ডিসকাউন্ট, quantity ও variant বাদ দেয় এবং ক্লেইম Reopen করলে Finance খরচ Void হয় না।
HRM / Payroll (PayrollService.php): 'বেতন' ক্যাটাগরির নাম বদলালে পে-রোল Uncategorised হয়ে যায়; এবং পেমেন্ট করা পে-রোল Void/সংশোধন করার কোনো উপায় নেই।
Call Center ও Platform Points/Billing: সেলার যে টাকা Scalenow-কে পয়েন্ট প্যাক বা কল মিনিটের জন্য দেয়, তা সেলারের নিজস্ব Finance খরচে (optional বা auto) দেখার ব্যবস্থা নেই।
৪.২ পারমিশন, অডিট ফাইন্ডিং (Q3-002, Q3-003) ও প্রিসিশন
Entry-only স্টাফ পারমিশন ফাঁক: storeAccount, updateAccount, closeMonth, dailyClose, exportCsv, incomeExpense, cashflow-এ canSeeBalances() চেক না থাকায় entry স্টাফ ব্যালেন্স, চার্ট ও ডেইলি ক্লোজিংয়ের আসল ক্যাশ ব্যালেন্স জেনে ফেলতে পারে।
Q3-002 (Open): FinanceController.php-এ !$canSee হলেও ব্যালেন্সসহ accountsPayload() ডাবল কল।
Q3-003 (Open): FinanceController.php-এ stalePayouts সব Delivered অর্ডার মেমোরিতে লোড করে + is_history=false নেই + updated_at ও Dhaka/UTC ৬ ঘণ্টার ভুল + UI-তে লেখা "over 5 days" কিন্তু কোডে 7 days।
Float vs Paisa/BCMath ও Scale: কোটি টাকার হিসাবে PHP float যোগফল বাদ দিয়ে integer paisa / bcmath ও SQL SUM() অ্যাগ্রিগেশন ব্যবহার করতে হবে। finance_transactions ও অন্যান্য মানি টেবিলের decimal(14,2) সামঞ্জস্য রাখতে হবে।
CSV Injection ও BOM: FinanceController.php ও ReportsController.php-এ CsvSafe::cell() ও UTF-8 BOM যোগ করতে হবে যাতে বাংলা Excel-এ ভেঙে না যায়।
টাইমজোন (Asia/Dhaka): EntrySheet.jsx (toISOString()), SettlementService::matchUpload() (now()->toDateString()), SettlementService::pullSettlements(), FinanceController::dashboard() (subDays(7)), CallBalance::spentTodayPaisa() — সব জায়গায় Asia/Dhaka নিশ্চিত করতে হবে।
৫. নেক্সট মডিউল: Reports (Module 15) এর সাথে ফর্মুলা গরমিল ও প্রস্তুতি
৫.১ একই দোকানের টাকা একেক পেজে একেক রকম দেখায় (Cross-Module Drift)
তারিখের ভিত্তি (Date Basis) অমিল: Finance P&L ও Product Report ধরে COALESCE(delivered_at, updated_at), কিন্তু Order Report, Customer Report, Dashboard Overview/Earnings, Ads এবং SMS Report ধরে created_at। ফলে "এই মাস"-এ দুই পেজে বিক্রি কখনো মেলে না।
SMS Marketing Report বাগ (SmsAttributionService.php): committedCharge()-এর বদলে কাস্টমারের delivery_charge বিয়োগ করে এবং is_history = false ফিল্টার নেই।
Customer Details Report বাগ (CustomersController.php): is_history = false নেই, itemUnitCost() ব্যবহার করে না, ডিসকাউন্ট বাদ দেয় না, আর রিটার্ন হওয়া qty = 0 লাইনকে max(1, qty) দিয়ে বানানো বিক্রি ও খরচ দেখায়!
Courier Report ওয়েব বনাম CSV অমিল (ReportsController.php): ওয়েব স্ক্রিন দেখায় delivered / (delivered + returned) (যেমন ৮০%), আর CSV ডাউনলোড দেয় delivered / sent (যেমন ৪০%)!
Call Report লিগ্যাসি টেবিল পড়ে (ReportsController.php): নতুন M8 Call Center-এর call_evidence টেবিল না পড়ে পুরনো call_logs পড়ে, ফলে কল সেন্টারের কল ০ দেখায়।
Dashboard Team বনাম Reports Team অমিল: Dashboard Team updated_at-এ ফিল্টার করে (কুরিয়ার ওয়েবহুক এলেই পুরনো অর্ডার আজকের স্টাফের নামে গুনে ফেলে)।
Reports UI ভুল লেবেল ও ফুটার গণনা: Customer.jsx-এ "Per active customer" (আসলে per delivered order), Pl.jsx-এ Salary লাইন আলাদা না হয়ে Other expenses-এ ঢুকে থাকে, এবং step12Modules.js রাউন্ড করা শতকরা থেকে গড় বের করে ফুটারে অমিল তৈরি করে।
৫.২ Reports মডিউলের প্রস্তুতি (Module 15 Blueprint)

Finance ঠিক করার সময়ই আমরা একটি Single Source of Truth (FinanceService + নতুন InventoryValuationService + পরে ReportsService) তৈরি করবো যাতে Dashboard, Finance ও Reports — সব জায়গায় একই ফর্মুলা ও এক টাকাও অমিল না থাকে। Module 15-এ থাকবে:

ফ্লেক্সিবল ডেট রেঞ্জ ও পিরিয়ড তুলনা: Today, Yesterday, 7d, 30d, This Month, Last Month, Quarter, Year, Custom From-To + আগের সময়ের সাথে % তুলনা।
মাল্টি-টিয়ার Profit & Loss Statement: Revenue → COGS → Gross Profit → Delivery & RTO Loss → Contribution Margin → Category-wise Operating Expenses (Ad, Salary, Packaging, Rent, SMS, Warranty, Damage, Other) → Net Profit + মাসিক ট্রেন্ড।
Cash Flow Statement ও Account Reconciliation: Operating vs Financing Cash Flow (Internal Transfer বাদে), Opening + In − Out = Closing, এবং Business Financial Position (Cash + Inventory Valuation + Courier Receivable + POS Dues − Supplier Payables − Customer Advances)।
Courier COD Reconciliation ও Aging (0-7d, 8-15d, 16-30d, 31+d) + জেলা/কুরিয়ার অনুযায়ী RTO লস।
Supplier Payable Aging (Current, 1-30d, 31-60d, 60+d) ও Damaged-on-Receive রিপোর্ট।
Customer Receivable / POS Due Aging (কুরিয়ার COD থেকে আলাদা)।
Product Profitability (ভ্যারিয়েন্টসহ, RTO লসসহ, cost=0 ওয়ার্নিং) + Inventory Valuation (ভ্যারিয়েন্টসহ, ক্যাটাগরি ও ব্রাঞ্চভিত্তিক)।
Optional NBR VAT/Tax Summary + CSV (CsvSafe + BOM), Excel (.xlsx via PhpSpreadsheet, অলরেডি ইনস্টল আছে) ও প্রিন্ট A4 PDF।
Open Audit Findings: Q0-002 (public/.htaccess, public/favicon.ico) এবং Q8-005 (Landing.jsx <Head> ও Vite manualChunks দিয়ে ৩৩৩ চাঙ্ক কমানো)।
৬. Finance মডিউল বাস্তবায়নের ধাপে ধাপে প্ল্যান (অনুমোদন সাপেক্ষে)
ধাপ ১ (ডাটাবেজ ও অ্যাকাউন্টিং ইঞ্জিন ফাউন্ডেশন):
নন-ডেস্ট্রাক্টিভ অ্যাডিটিভ মাইগ্রেশন: finance_accounts-এ bank_name, account_number, branch_name, routing_number, note (nullable); orders-এ committed_courier_charge স্ন্যাপশট কলাম (যাতে ভবিষ্যতে কুরিয়ার রেট বদলালেও পুরনো P&L না বদলায়); purchase_payments-এ account_id, note; finance_transactions.account_id cascade-এর বদলে safe-delete সুরক্ষা (যেকোনো ট্রানজ্যাকশন থাকলে অ্যাকাউন্ট ডিলিট ব্লক হয়ে শুধু Deactivate হবে)।
P0-1 থেকে P0-10 এবং P1 সব ব্যাকএন্ড ফিক্স (lockForUpdate(), monthLocked() এনফোর্সমেন্ট, POS প্রতিটি পেমেন্ট লেগ আলাদা সঠিক Cash/bKash/Bank অ্যাকাউন্টে পোস্ট + Due Collection নতুন তারিখে ইনক্রিমেন্টাল এন্ট্রি, Courier matchUpload/pullSettlements ডাবল-পোস্ট ও Unpaid-to-Paid ফিক্স, Purchase ক্রেডিট ও রেস ফিক্স, InventoryValuationService, itemUnitCost ভ্যারিয়েন্ট/কম্বো সাপোর্ট, Q3-002, Q3-003, entry-স্টাফ পারমিশন লিক ফিক্স, Asia/Dhaka টাইমজোন ও CsvSafe + BOM)।
ধাপ ২ (সম্পূর্ণ নতুন shadcn/ui #411550 Finance UI + ১০০% বাংলা/EN i18n):
৪টি পেজ (Finance Dashboard, Accounts & Bank, Income & Expense, Cash Flow) + EntrySheet মডাল সম্পূর্ণ নতুন প্রফেশনাল shadcn/ui ডিজাইনে তৈরি (কোনো আনস্টাইলড .table, ভাঙা .btn.primary, হারানো select অ্যারো বা অফ-স্ক্রিন ফর্ম থাকবে না)।
Accounts & Bank-এ Add/Edit মডাল, ব্যাংক/মোবাইল নম্বর প্রদর্শন, Quick Active/Inactive, Safe Delete (লেনদেন না থাকলে), Opening Balance এডিট, Validation Error প্রদর্শন এবং ৩-ধাপ Setup Wizard ঠিক করা।
Income & Expense-এ মাস/তারিখ ফিল্টার, সাপ্লায়ার পেমেন্ট (source='purchase') আলাদা ট্যাব/টগল যাতে P&L-এর সাথে ১০০% মেলে, Edit Modal (date_full ফিক্স), মোবাইলে Categories কার্ড।
Cash Flow-এ সঠিক ক্রোনোলজিক্যাল ৭-দিনের চার্ট (ট্রান্সফার বাদ দিয়ে আসল ক্যাশ ইন/আউট), সঠিক Running Balance, ডেট রেঞ্জ ও সার্চ, এবং Full Reconciliation Summary।
সব ২১৫+ কী bn.json-এ যুক্ত করে EN ও বাংলা ১০০% ডাইনামিক + বাংলা সংখ্যা ফরম্যাটিং।
ধাপ ৩ (ফাইনান্সিয়াল রিকনসিলিয়েশন টেস্ট সুইট + সিমুলেশন ডিপ্লয় ও স্ক্রিনশট ভেরিফিকেশন):
এন্ড-টু-এন্ড কোটি-টাকা অ্যাকিউরেসি PHPUnit টেস্ট (Order + Advance + Courier + Return + POS Split/Due/Return + Purchase Credit/Payment + Damage + Ads + SMS + Payroll + Void + Month Lock -> প্রতিটি অ্যাকাউন্ট ব্যালেন্স ও P&L ১ পয়সা পর্যন্ত মিলিয়ে প্রমাণ)।
Simulation সার্ভারে ডিপ্লয়, রিয়েল ডামি ডেটা সিড, এবং Desktop (1366px) ও Mobile (390px) স্ক্রিনশট তুলে ভিজ্যুয়াল যাচাই।