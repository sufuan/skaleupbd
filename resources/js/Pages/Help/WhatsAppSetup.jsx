import React, { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, usePage } from '@inertiajs/react';
import { ExternalLink, ArrowLeft } from 'lucide-react';

/**
 * Step 8: Seller Instruction Page for WhatsApp Cloud API (Direct).
 * Uses strictly existing AppLayout, card, rule-card, btn, and pill classes (zero visual redesign).
 * All Meta URLs come from config/whatsapp.php via controller props; zero secrets exposed.
 */
export default function WhatsAppSetup({ metaUrls = {}, graphVersion = 'v27.0', channelsUrl = '/settings?group=api&tab=channels' }) {
    const appLocale = usePage().props?.locale === 'en' ? 'en' : 'bn';
    const [lang, setLang] = useState(appLocale);
    const bn = lang === 'bn';

    const steps = [
        {
            n: 1,
            titleBn: 'Business Portfolio তৈরি বা নির্বাচন করুন',
            titleEn: 'Create or select your Meta Business Portfolio',
            bodyBn: 'Meta Business Suite-এ গিয়ে আপনার দোকানের জন্য একটি Business Portfolio তৈরি করুন বা বিদ্যমানটি নির্বাচন করুন।',
            bodyEn: 'Open Meta Business Suite and create a Business Portfolio for your shop, or pick your existing one.',
            copyBn: 'আলাদা কিছু কপি করতে হবে না — আপনার Business Portfolio-র নাম মনে রাখুন।',
            copyEn: 'Nothing to copy yet — just note your Business Portfolio name.',
            pasteBn: 'পরবর্তী ধাপগুলোতে একই Business Portfolio ব্যবহার করবেন।',
            pasteEn: 'Use the exact same Business Portfolio in all steps below.',
            url: metaUrls.business_portfolio,
            btnBn: 'Meta Business খুলুন',
            btnEn: 'Open Meta Business',
        },
        {
            n: 2,
            titleBn: 'নতুন Meta App তৈরি করুন এবং WhatsApp যোগ করুন',
            titleEn: 'Create a Business-type Meta App and add the WhatsApp product',
            bodyBn: 'Meta for Developers-এ গিয়ে Create App চাপুন, Business ধরন নির্বাচন করুন, আপনার Business Portfolio যুক্ত করুন এবং App-এর ভেতর থেকে WhatsApp প্রোডাক্ট Add করুন।',
            bodyEn: 'In Meta for Developers, click Create App, choose Business type, attach your Business Portfolio, and add the WhatsApp product.',
            copyBn: 'App-এর ওপরে থাকা App ID (সংখ্যা) নোট করে রাখুন।',
            copyEn: 'Note the numeric App ID shown at the top of your Meta App.',
            pasteBn: 'Scalenow Bd > Settings > API Connection > Messaging Channels > WhatsApp Cloud API কার্ডের App ID ঘরে বসান।',
            pasteEn: 'Paste into the App ID field in Settings > API Connection > Messaging Channels > WhatsApp Cloud API.',
            url: metaUrls.meta_developers_apps,
            btnBn: 'Meta Apps পাতা খুলুন',
            btnEn: 'Open Meta Apps',
        },
        {
            n: 3,
            titleBn: 'ডেডিকেটেড ফোন নম্বর যুক্ত ও OTP যাচাই করুন',
            titleEn: 'Add a dedicated phone number and verify with OTP',
            bodyBn: 'WhatsApp Manager > Phone Numbers-এ গিয়ে একটি আলাদা ফোন নম্বর যুক্ত করুন এবং SMS/কল OTP দিয়ে যাচাই করুন। মনে রাখবেন: এই নম্বরটি ফোনের সাধারণ WhatsApp বা WhatsApp Business অ্যাপে ব্যবহার করা যাবে না — অ্যাপে লগইন করলে Cloud API বন্ধ হয়ে যাবে।',
            bodyEn: 'In WhatsApp Manager > Phone Numbers, add a dedicated number and verify via OTP. Warning: do NOT use this number in the WhatsApp phone app — logging into the phone app stops Cloud API delivery.',
            copyBn: 'যাচাই শেষ হলে Phone Number ID ও WABA ID (WhatsApp Business Account ID) কপি করুন।',
            copyEn: 'After verification, copy the Phone Number ID and WABA ID.',
            pasteBn: 'Scalenow Bd-এর WhatsApp ফর্মের Phone Number ID ও WABA ID ঘরে বসান।',
            pasteEn: 'Paste into Phone Number ID and WABA ID in our WhatsApp form.',
            url: metaUrls.whatsapp_manager_phone_numbers,
            btnBn: 'Phone Numbers পাতা খুলুন',
            btnEn: 'Open Phone Numbers',
        },
        {
            n: 4,
            titleBn: 'WABA-তে পেমেন্ট কার্ড যুক্ত করুন',
            titleEn: 'Add a payment method to your WABA',
            bodyBn: 'Meta Billing Hub-এ গিয়ে আপনার WhatsApp Business Account-এর সাথে একটি আন্তর্জাতিক ডুয়াল কারেন্সি কার্ড যুক্ত করুন। সাধারণ ২৪ ঘণ্টার ইনবক্স রিপ্লাই ফ্রি, তবে টেমপ্লেট মেসেজের চার্জ Meta সরাসরি আপনার কার্ড থেকে কাটে।',
            bodyEn: 'In Meta Billing Hub, attach a payment card to your WABA. Standard 24-hour replies are free; Meta bills template charges directly to your card.',
            copyBn: 'কোনো কিছু কপি করতে হবে না — Billing Active নিশ্চিত করুন।',
            copyEn: 'Nothing to copy — just confirm billing is active.',
            pasteBn: 'কার্ড না থাকলে Meta error #10 বা পেমেন্ট ত্রুটি দেখাতে পারে।',
            pasteEn: 'Without a card, Meta may return error #10 or payment errors.',
            url: metaUrls.business_billing,
            btnBn: 'Meta Billing খুলুন',
            btnEn: 'Open Meta Billing',
        },
        {
            n: 5,
            titleBn: 'System User তৈরি করুন এবং Permanent Token নিন',
            titleEn: 'Create an Admin System User and generate a Permanent Token',
            bodyBn: 'Business Settings > System Users-এ গিয়ে একজন Admin System User তৈরি করুন। এরপর Assign Assets থেকে আপনার Meta App এবং আপনার WABA (Full Control) দুটিই একই Business Portfolio-র অধীনে অ্যাসাইন করুন। তারপর Generate Token চাপুন, Never Expire নির্বাচন করুন এবং দুটি অনুমতি দিন: whatsapp_business_messaging ও whatsapp_business_management।',
            bodyEn: 'In Business Settings > System Users, create an Admin System User. Assign BOTH your Meta App and your WABA (Full Control) inside the SAME Business Portfolio. Click Generate Token, select Never Expire, and grant whatsapp_business_messaging and whatsapp_business_management.',
            copyBn: 'তৈরি হওয়া স্থায়ী System User Access Token কপি করুন (এটি একবারই দেখায়)।',
            copyEn: 'Copy the generated permanent System User Access Token (shown only once).',
            pasteBn: 'Scalenow Bd-এর WhatsApp ফর্মের Permanent System User Token ঘরে বসান।',
            pasteEn: 'Paste into the Permanent System User Token field in our WhatsApp form.',
            url: metaUrls.business_settings_system_users,
            btnBn: 'System Users খুলুন',
            btnEn: 'Open System Users',
        },
        {
            n: 6,
            titleBn: 'App Secret কপি করুন',
            titleEn: 'Copy your Meta App Secret',
            bodyBn: 'আপনার Meta App-এর Settings > Basic পাতায় গিয়ে App Secret দেখুন (Show চাপুন) এবং কপি করুন। এটি দিয়ে আমাদের সার্ভার যাচাই করে প্রতিটি ওয়েবহুক সত্যিই Meta থেকে এসেছে কিনা।',
            bodyEn: 'Open your Meta App > Settings > Basic, click Show next to App Secret, and copy it. We use it to verify every incoming webhook signature from Meta.',
            copyBn: 'App Secret (পাসওয়ার্ডের মতো গোপন রাখুন)।',
            copyEn: 'App Secret (keep strictly confidential).',
            pasteBn: 'Scalenow Bd-এর WhatsApp ফর্মের App Secret ঘরে বসান।',
            pasteEn: 'Paste into the App Secret field in our WhatsApp form.',
            url: metaUrls.meta_developers_apps,
            btnBn: 'Meta App Settings খুলুন',
            btnEn: 'Open Meta App Settings',
        },
        {
            n: 7,
            titleBn: 'Scalenow Bd ফর্মে সব তথ্য বসিয়ে Save করুন',
            titleEn: 'Paste credentials into Scalenow Bd and click Save',
            bodyBn: 'Settings > API Connection > Messaging Channels পাতায় WhatsApp Cloud API (Direct) কার্ডে App ID, WABA ID, Phone Number ID, Permanent Token ও App Secret বসিয়ে সম্মতি টিক দিয়ে Save চাপুন।',
            bodyEn: 'Open Settings > API Connection > Messaging Channels, fill App ID, WABA ID, Phone Number ID, Permanent Token, and App Secret, tick consent, and click Save.',
            copyBn: 'Save করার পর কার্ডে আপনার দোকানের নিজস্ব Callback URL ও Verify Token তৈরি হবে — দুটিই কপি করুন।',
            copyEn: 'After saving, your shop-specific Callback URL and Verify Token appear on the card — copy both.',
            pasteBn: 'পরবর্তী ধাপে Meta App-এর Webhook Configuration-এ বসাবেন।',
            pasteEn: 'You will paste both into Meta Webhook Configuration in the next step.',
            internalUrl: channelsUrl,
            btnBn: 'Messaging Channels-এ যান',
            btnEn: 'Go to Messaging Channels',
        },
        {
            n: 8,
            titleBn: 'Meta App-এ Webhook যুক্ত ও Subscribe করুন',
            titleEn: 'Configure Webhook and subscribe fields in Meta App',
            bodyBn: 'Meta App > WhatsApp > Configuration পাতায় গিয়ে Callback URL ও Verify Token বসিয়ে Verify and Save চাপুন। এরপর Webhook Fields থেকে অন্তত এই ৩টি ফিল্ড Subscribe করুন: messages, message_template_status_update, message_template_quality_update।',
            bodyEn: 'In Meta App > WhatsApp > Configuration, paste your Callback URL and Verify Token, click Verify and Save, then subscribe to: messages, message_template_status_update, message_template_quality_update.',
            copyBn: 'Scalenow Bd কার্ড থেকে কপি করা Callback URL ও Verify Token।',
            copyEn: 'Callback URL and Verify Token copied from your Scalenow Bd card.',
            pasteBn: 'Meta App > WhatsApp > Configuration > Webhook।',
            pasteEn: 'Meta App > WhatsApp > Configuration > Webhook.',
            url: metaUrls.meta_developers_apps,
            btnBn: 'Meta App Configuration খুলুন',
            btnEn: 'Open Meta App Configuration',
        },
        {
            n: 9,
            titleBn: 'Meta App-টি Live মোডে চালু করুন',
            titleEn: 'Switch your Meta App to Live mode',
            bodyBn: 'Meta App-এর একদম ওপরে থাকা Development / Live সুইচটি Live-এ নিন। Development মোডে থাকলে সাধারণ কাস্টমারদের মেসেজ আসবে না।',
            bodyEn: 'Toggle the App Mode switch at the top of your Meta App from Development to Live so real customer messages are delivered.',
            copyBn: 'কিছু কপি করতে হবে না।',
            copyEn: 'Nothing to copy.',
            pasteBn: 'Live মোড চালু করতে Meta Privacy Policy URL চাইলে আপনার দোকানের /privacy-policy লিংক দিন।',
            pasteEn: 'If Meta asks for a Privacy Policy URL before going Live, enter your /privacy-policy link.',
            url: metaUrls.meta_developers_apps,
            btnBn: 'Meta App খুলুন',
            btnEn: 'Open Meta App',
        },
        {
            n: 10,
            titleBn: 'Scalenow Bd-এ ৫-ধাপের Test Connection চালান',
            titleEn: 'Run the 5-Check Test Connection in Scalenow Bd',
            bodyBn: 'Settings > API Connection > Messaging Channels পাতায় ফিরে আসুন। প্রথমে Subscribe WABA (যদি দরকার হয়) এবং তারপর Test Connection চাপুন। সবগুলো ধাপ PASS হওয়া নিশ্চিত করুন।',
            bodyEn: 'Return to Settings > API Connection > Messaging Channels. Click Subscribe WABA if needed, then run Test Connection and confirm all checks PASS.',
            copyBn: 'চাইলে নিজের একটি টেস্ট ফোন নম্বর (যেমন 8801XXXXXXXXX) দিয়ে টেস্ট মেসেজ যাচাই করতে পারেন।',
            copyEn: 'Optionally enter your own test phone number (e.g. 8801XXXXXXXXX) to verify outbound delivery.',
            pasteBn: 'Optional test phone ঘরে নম্বর বসিয়ে Test Connection চাপুন।',
            pasteEn: 'Enter the number in Optional test phone and click Test Connection.',
            internalUrl: channelsUrl,
            btnBn: 'Test Connection পাতায় যান',
            btnEn: 'Go to Test Connection',
        },
        {
            n: 11,
            titleBn: 'অন্য ফোন থেকে একটি WhatsApp মেসেজ পাঠিয়ে দেখুন',
            titleEn: 'Send a real WhatsApp message from another phone',
            bodyBn: 'অন্য একটি WhatsApp নম্বর থেকে আপনার সংযুক্ত ব্যবসায়িক নম্বরে "Hi" বা কোনো পণ্যের দাম জিজ্ঞেস করে মেসেজ পাঠান। কয়েক সেকেন্ডের মধ্যে সেটি আপনার Scalenow Bd ইনবক্সে চলে আসবে।',
            bodyEn: 'From another phone, message your connected WhatsApp number (e.g. "Hi" or a product price question). It should appear in your Scalenow Bd Inbox within seconds.',
            copyBn: 'কিছু কপি করতে হবে না।',
            copyEn: 'Nothing to copy.',
            pasteBn: 'ইনবক্সে WhatsApp ব্যাজসহ মেসেজ ও AI ড্রাফট/অটো রিপ্লাই যাচাই করুন।',
            pasteEn: 'Verify the WhatsApp badge and AI draft/auto reply in your Inbox.',
            internalUrl: '/messages',
            btnBn: 'ইনবক্স খুলুন',
            btnEn: 'Open Inbox',
        },
        {
            n: 12,
            titleBn: '(ঐচ্ছিক) অর্ডার আপডেট টেমপ্লেট তৈরি ও সিঙ্ক করুন',
            titleEn: '(Optional) Create and sync an Order Update utility template',
            bodyBn: '২৪ ঘণ্টা পার হওয়ার পরও অর্ডারের অবস্থা জানাতে চাইলে WhatsApp Manager > Message Templates-এ গিয়ে একটি UTILITY টেমপ্লেট (যেমন order_update) তৈরি করুন। Meta অনুমোদন (APPROVED) করলে আমাদের Templates প্যানেলে Sync Templates চেপে ম্যাপ করুন।',
            bodyEn: 'If you want to send order updates after the 24-hour window, create a UTILITY template (e.g. order_update) in WhatsApp Manager. Once APPROVED by Meta, click Sync Templates in our Templates panel and map it.',
            copyBn: 'টেমপ্লেটের নাম ও ভাষা (যেমন order_update, bn)।',
            copyEn: 'Template name and language (e.g. order_update, bn).',
            pasteBn: 'Scalenow Bd > Messaging Channels > WhatsApp Message Templates প্যানেল।',
            pasteEn: 'Scalenow Bd > Messaging Channels > WhatsApp Message Templates panel.',
            url: metaUrls.whatsapp_manager_templates,
            btnBn: 'Message Templates খুলুন',
            btnEn: 'Open Message Templates',
        },
    ];

    const troubleshooting = [
        {
            issueBn: 'Webhook verify failed',
            issueEn: 'Webhook verify failed',
            fixBn: 'সঠিক Callback URL ও Verify Token কপি করেছেন কিনা দেখুন; আগে Scalenow Bd ফর্ম Save না করলে Verify Token কাজ করবে না।',
            fixEn: 'Ensure you saved the Scalenow Bd form first and copied the exact shop-specific Callback URL and Verify Token.',
        },
        {
            issueBn: 'Error 190 (Token invalid / expired)',
            issueEn: 'Error 190 (Token invalid / expired)',
            fixBn: 'সাধারণ অস্থায়ী টোকেন নয়, Admin System User থেকে Never Expire টোকেন তৈরি করে Reconnect করুন।',
            fixEn: 'Generate a Never Expire token from an Admin System User (not a temporary user token) and save via Reconnect.',
        },
        {
            issueBn: 'Error #10 বা WABA read/subscribe ব্যর্থ',
            issueEn: 'Error #10 or WABA read/subscribe failed',
            fixBn: 'যে Business Portfolio-তে WABA আছে, সেই একই Portfolio-র System User-কে WABA-র Full Control দিয়ে নতুন টোকেন তৈরি করুন।',
            fixEn: 'Assign the WABA with Full Control to a System User inside the SAME Business Portfolio that owns the WABA, then regenerate the token.',
        },
        {
            issueBn: 'নম্বরে মেসেজ আসছে না',
            issueEn: 'Messages not arriving in Inbox',
            fixBn: 'Meta App Live মোডে আছে কিনা, messages ফিল্ড Subscribe আছে কিনা, এবং App Secret ঠিক আছে কিনা যাচাই করুন।',
            fixEn: 'Confirm the Meta App is in Live mode, the messages webhook field is subscribed, and the App Secret matches.',
        },
        {
            issueBn: 'Template rejected বা Quality warning',
            issueEn: 'Template rejected or Quality warning',
            fixBn: 'অর্ডার আপডেটে প্রচারমূলক কথা লিখবেন না (শুধু UTILITY রাখুন)। স্প্যাম রিপোর্ট এড়াতে শুধু সম্মতিপ্রাপ্ত কাস্টমারকে মেসেজ দিন।',
            fixEn: 'Avoid promotional wording in UTILITY templates, and message only opted-in customers to keep phone quality green.',
        },
    ];

    return (
        <AppLayout title={bn ? 'WhatsApp সেটআপ গাইড' : 'WhatsApp Setup Guide'}>
            <Head title={bn ? 'WhatsApp সেটআপ গাইড' : 'WhatsApp Setup Guide'} />

            <div className="card setx-card" style={{ marginBottom: 14 }}>
                <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                    <div>
                        <h3 style={{ margin: 0 }}>
                            {bn ? 'WhatsApp Cloud API (Direct) কানেক্ট গাইড' : 'WhatsApp Cloud API (Direct) Setup Guide'}
                        </h3>
                        <div className="card-sub">
                            {bn
                                ? `নিজের Meta App ও WABA যুক্ত করার ১২ ধাপের সম্পূর্ণ নির্দেশিকা (Graph API ${graphVersion})।`
                                : `Complete 12-step guide to connect your own Meta App & WABA (Graph API ${graphVersion}).`}
                        </div>
                    </div>
                    <div className="flex" style={{ gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                        <button type="button" className={`btn ${bn ? 'pri' : ''}`} onClick={() => setLang('bn')}>বাংলা</button>
                        <button type="button" className={`btn ${!bn ? 'pri' : ''}`} onClick={() => setLang('en')}>English</button>
                        <Link href={channelsUrl} className="btn">
                            <ArrowLeft size={14} style={{ marginRight: 4 }} />
                            {bn ? 'Messaging Channels-এ ফিরুন' : 'Back to Messaging Channels'}
                        </Link>
                    </div>
                </div>

                <div className="rule-card" style={{ marginTop: 12 }}>
                    <div className="b">{bn ? 'শুরু করার আগে জরুরি নিয়ম ও সীমা' : 'Important Rules & Limits Before You Start'}</div>
                    <ul style={{ margin: '6px 0 0', paddingLeft: 18, lineHeight: 1.65 }}>
                        <li className="sm">
                            {bn
                                ? 'ডেডিকেটেড নম্বর: যে নম্বরটি Cloud API-তে যুক্ত করবেন, সেটি ফোনের সাধারণ WhatsApp অ্যাপে ব্যবহার করা যাবে না।'
                                : 'Dedicated number: The phone number connected to Cloud API cannot be used on the WhatsApp phone app.'}
                        </li>
                        <li className="sm">
                            {bn
                                ? '২৪ ঘণ্টার নিয়ম: কাস্টমার শেষ মেসেজ দেওয়ার ২৪ ঘণ্টার মধ্যে যেকোনো সাধারণ উত্তর (AI বা স্টাফ) সম্পূর্ণ ফ্রি। ২৪ ঘণ্টা পর শুধু অনুমোদিত UTILITY টেমপ্লেট পাঠানো যায়।'
                                : '24-hour rule: Free-form AI or staff replies are allowed and free within 24 hours of the customer’s last message. After 24 hours, only approved UTILITY templates are allowed.'}
                        </li>
                        <li className="sm">
                            {bn
                                ? 'অযাচাইকৃত ব্যবসা ও খরচ: নতুন/অযাচাইকৃত Business Portfolio-তে দৈনিক মেসেজ সীমা কম থাকে। টেমপ্লেট মেসেজের চার্জ Meta সরাসরি আপনার WABA কার্ড থেকে কাটে।'
                                : 'Messaging limits & billing: Unverified businesses start with lower daily limits. Meta bills template message charges directly to your WABA payment card.'}
                        </li>
                        <li className="sm">
                            {bn
                                ? 'স্বয়ংক্রিয় উত্তর নীতি (Meta Policy): গ্রাহক সহায়তা ও অর্ডার নেওয়ার জন্য স্বয়ংক্রিয় উত্তর অনুমোদিত, তবে কাস্টমার মানুষের সাথে কথা বলতে চাইলে (handoff) সর্বদা মানব প্রতিনিধির সুযোগ রাখতে হবে — আমাদের সিস্টেম এটি স্বয়ংক্রিয়ভাবে মেনে চলে।'
                                : 'Automated reply policy: Business support and order automation are allowed, provided customers always have a clear path to a human agent — our system enforces this automatically.'}
                        </li>
                    </ul>
                </div>
            </div>

            <div style={{ display: 'grid', gap: 12 }}>
                {steps.map((s) => (
                    <div key={s.n} className="card setx-card">
                        <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                            <div className="flex" style={{ alignItems: 'center', gap: 8 }}>
                                <span className="pill green">{bn ? `ধাপ ${s.n}` : `Step ${s.n}`}</span>
                                <strong style={{ fontSize: 15 }}>{bn ? s.titleBn : s.titleEn}</strong>
                            </div>
                            {s.url ? (
                                <a href={s.url} target="_blank" rel="noreferrer" className="btn">
                                    {bn ? s.btnBn : s.btnEn}
                                    <ExternalLink size={13} style={{ marginLeft: 5 }} />
                                </a>
                            ) : s.internalUrl ? (
                                <Link href={s.internalUrl} className="btn pri">
                                    {bn ? s.btnBn : s.btnEn}
                                </Link>
                            ) : null}
                        </div>
                        <div className="sm" style={{ marginTop: 8, lineHeight: 1.6 }}>{bn ? s.bodyBn : s.bodyEn}</div>
                        <div className="rule-card" style={{ marginTop: 8 }}>
                            <div className="sm"><strong>{bn ? 'কী কপি করবেন:' : 'What to copy:'}</strong> {bn ? s.copyBn : s.copyEn}</div>
                            <div className="sm mut" style={{ marginTop: 4 }}><strong>{bn ? 'কোথায় বসাবেন:' : 'Where to paste:'}</strong> {bn ? s.pasteBn : s.pasteEn}</div>
                        </div>
                    </div>
                ))}
            </div>

            <div className="card setx-card" style={{ marginTop: 14 }}>
                <h3>{bn ? 'সাধারণ সমস্যা ও সমাধান (Troubleshooting)' : 'Troubleshooting'}</h3>
                <div style={{ overflowX: 'auto', marginTop: 10 }}>
                    <table style={{ width: '100%', borderCollapse: 'collapse' }}>
                        <thead>
                            <tr>
                                <th style={{ textAlign: 'left', padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>
                                    {bn ? 'সমস্যা' : 'Issue'}
                                </th>
                                <th style={{ textAlign: 'left', padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>
                                    {bn ? 'সমাধান' : 'Fix'}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {troubleshooting.map((row, idx) => (
                                <tr key={idx}>
                                    <td className="sm b" style={{ padding: '8px 10px', borderBottom: '1px solid var(--line)', verticalAlign: 'top' }}>
                                        {bn ? row.issueBn : row.issueEn}
                                    </td>
                                    <td className="sm" style={{ padding: '8px 10px', borderBottom: '1px solid var(--line)' }}>
                                        {bn ? row.fixBn : row.fixEn}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>

                <div className="rule-card" style={{ marginTop: 12 }}>
                    <div className="b">{bn ? 'নিরাপত্তা নোট (Token Security)' : 'Token Security Note'}</div>
                    <div className="sm mut" style={{ marginTop: 4 }}>
                        {bn
                            ? 'আপনার System User Token এবং App Secret কখনোই চ্যাট, ইমেইল বা স্ক্রিনশটে শেয়ার করবেন না। Scalenow Bd এগুলো ডাটাবেজে এনক্রিপ্ট করে রাখে এবং কখনোই পুরো মান পর্দায় দেখায় না। সন্দেহ হলে Meta System Users পাতায় পুরোনো টোকেন বাতিল করে নতুন টোকেন Save করুন।'
                            : 'Never share your System User Token or App Secret in chat, email, or screenshots. Scalenow Bd stores them encrypted in the database and never displays them back. If compromised, revoke the token in Meta System Users and save a fresh token.'}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
