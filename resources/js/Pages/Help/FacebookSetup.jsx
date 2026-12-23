import React, { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, usePage } from '@inertiajs/react';
import { ExternalLink, ArrowLeft } from 'lucide-react';

/**
 * Seller Instruction Page for connecting a Facebook Page (Messenger).
 * Strictly seller-facing: ZERO mention of internal transport names, account IDs, or secrets.
 * Uses strictly existing AppLayout, card, rule-card, btn, and pill classes (zero visual redesign).
 */
export default function FacebookSetup({ metaUrls = {}, channelsUrl = '/settings?group=api&tab=channels' }) {
    const appLocale = usePage().props?.locale === 'en' ? 'en' : 'bn';
    const [lang, setLang] = useState(appLocale);
    const bn = lang === 'bn';

    const quickSteps = [
        {
            n: 1,
            titleBn: 'আপনার Facebook পেজে Admin অ্যাক্সেস নিশ্চিত করুন',
            titleEn: 'Confirm you have Admin access to your Facebook Page',
            bodyBn: 'যে Facebook অ্যাকাউন্ট দিয়ে লগইন করবেন, সেটির আপনার দোকানের Facebook পেজে পূর্ণ নিয়ন্ত্রণ (Full Control / Admin) থাকতে হবে।',
            bodyEn: 'Make sure the Facebook account you log in with has Full Control (Admin) access to your shop’s Facebook Page.',
            url: metaUrls.facebook_pages_settings,
            btnBn: 'আমার Facebook পেজ দেখুন',
            btnEn: 'View My Facebook Pages',
        },
        {
            n: 2,
            titleBn: 'Messaging Channels-এ "Connect Facebook Page" চাপুন',
            titleEn: 'Click "Connect Facebook Page" in Messaging Channels',
            bodyBn: 'Settings > API Connection > Messaging Channels পাতায় গিয়ে Facebook Page (Messenger) কার্ডে থাকা Connect Facebook Page বাটনে চাপুন।',
            bodyEn: 'Open Settings > API Connection > Messaging Channels and click Connect Facebook Page inside the Facebook Page (Messenger) card.',
            internalUrl: channelsUrl,
            btnBn: 'Messaging Channels-এ যান',
            btnEn: 'Go to Messaging Channels',
        },
        {
            n: 3,
            titleBn: '"Marketing Connector" অনুমতির পর্দায় আপনার পেজ নির্বাচন করুন',
            titleEn: 'Select your shop Page on the "Marketing Connector" screen',
            bodyBn: 'Facebook-এর অনুমতির পর্দায় অ্যাপের নাম হিসেবে "Marketing Connector" দেখাবে — এতে চিন্তার কিছু নেই, এটি আমাদের অনুমোদিত মেসেঞ্জার সংযোগ মাধ্যম। শুধু আপনার দোকানের পেজটি নির্বাচন করে Continue চাপুন। আমরা কখনোই আপনার Ads বা বিজ্ঞাপনের কোনো অনুমতি চাই না।',
            bodyEn: 'Facebook will show the app name "Marketing Connector" — this is our approved Messenger connection tool. Select your shop’s Page and click Continue. We never request any Ads permissions.',
        },
        {
            n: 4,
            titleBn: 'সংযোগ যাচাই ও টেস্ট মেসেজ পাঠান',
            titleEn: 'Verify Connected status and send a test message',
            bodyBn: 'সফলভাবে ফিরে এলে কার্ডে আপনার পেজের নামসহ সবুজ Connected ব্যাজ দেখাবে। অন্য একটি Facebook আইডি থেকে আপনার পেজে "Hi" লিখে মেসেজ পাঠিয়ে ইনবক্সে যাচাই করুন।',
            bodyEn: 'Once redirected back, the card shows a green Connected badge with your Page name. Send a test message from another Facebook account to verify it arrives in Inbox.',
            internalUrl: '/messages',
            btnBn: 'ইনবক্স খুলুন',
            btnEn: 'Open Inbox',
        },
    ];

    const tokenSteps = [
        {
            n: 1,
            textBn: 'Meta Business Settings > System Users-এ গিয়ে একজন Admin System User তৈরি করুন এবং আপনার Facebook পেজ ও Meta App-এ অ্যাসাইন করুন।',
            textEn: 'In Meta Business Settings > System Users, create an Admin System User and assign your Facebook Page and Meta App.',
        },
        {
            n: 2,
            textBn: 'টোকেন তৈরির সময় এই ৫টি অনুমতি দিন: pages_show_list, pages_read_engagement, pages_manage_engagement, pages_manage_metadata, pages_messaging।',
            textEn: 'Grant these 5 permissions when generating the token: pages_show_list, pages_read_engagement, pages_manage_engagement, pages_manage_metadata, pages_messaging.',
        },
        {
            n: 3,
            textBn: 'Settings > API Connection > Messaging Channels > Connect with Page token কার্ডে শুধু টোকেনটি পেস্ট করুন, আপনার পেজের নাম-ছবি মিলিয়ে নিশ্চিত করুন এবং Connect চাপুন।',
            textEn: 'Paste only the token in Settings > API Connection > Messaging Channels > Connect with Page token, verify your Page name/photo, and click Connect.',
        },
    ];

    const troubleshooting = [
        {
            issueBn: 'লিস্টে আমার Facebook পেজ দেখাচ্ছে না',
            issueEn: 'My Facebook Page is not listed',
            fixBn: 'আপনার Facebook আইডিতে ওই পেজের Full Control (Admin) আছে কিনা পরীক্ষা করুন এবং আবার Connect চেষ্টা করুন।',
            fixEn: 'Verify your Facebook profile has Full Control (Admin) on that Page, then retry Connect.',
        },
        {
            issueBn: 'Reconnect required দেখাচ্ছে',
            issueEn: 'Status shows Reconnect required',
            fixBn: 'Facebook পাসওয়ার্ড বদলালে বা অনুমতি বাতিল হলে সংযোগ বিচ্ছিন্ন হতে পারে। কার্ডে থাকা Reconnect Facebook Page বাটনে চাপলেই আবার চালু হয়ে যাবে।',
            fixEn: 'Changing your Facebook password or revoking permissions can disconnect the Page. Click Reconnect Facebook Page on the card to restore it.',
        },
        {
            issueBn: 'কাস্টমার মেসেজ দিচ্ছে কিন্তু ইনবক্সে আসছে না',
            issueEn: 'Customer messages are not arriving in Inbox',
            fixBn: 'কার্ডে সবুজ Connected আছে কিনা দেখুন। Page Token পদ্ধতিতে pages_manage_metadata অনুমতি ও Webhook messages সাবস্ক্রিপশন চালু থাকতে হবে।',
            fixEn: 'Check that the card shows green Connected. For Page Token mode, pages_manage_metadata and the messages webhook subscription must be enabled.',
        },
    ];

    return (
        <AppLayout title={bn ? 'Facebook Page (Messenger) সেটআপ গাইড' : 'Facebook Page (Messenger) Setup Guide'}>
            <Head title={bn ? 'Facebook Page (Messenger) সেটআপ গাইড' : 'Facebook Page (Messenger) Setup Guide'} />

            <div className="card setx-card" style={{ marginBottom: 14 }}>
                <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                    <div>
                        <h3 style={{ margin: 0 }}>
                            {bn ? 'Facebook Page (Messenger) কানেক্ট গাইড' : 'Facebook Page (Messenger) Setup Guide'}
                        </h3>
                        <div className="card-sub">
                            {bn
                                ? 'আপনার দোকানের Facebook পেজ যুক্ত করে ইনবক্স ও AI অটো রিপ্লাই চালু করার সহজ নির্দেশিকা।'
                                : 'Step-by-step guide to connect your shop’s Facebook Page for Inbox and AI auto replies.'}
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
            </div>

            <div className="card setx-card" style={{ marginBottom: 14 }}>
                <h3>{bn ? 'পদ্ধতি ১: এক-ক্লিক Facebook Page কানেক্ট (সবচেয়ে সহজ)' : 'Method 1: One-Click Facebook Page Connect (Recommended)'}</h3>
                <div style={{ display: 'grid', gap: 10, marginTop: 10 }}>
                    {quickSteps.map((s) => (
                        <div key={s.n} className="rule-card">
                            <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 8, flexWrap: 'wrap' }}>
                                <div className="flex" style={{ alignItems: 'center', gap: 8 }}>
                                    <span className="pill green">{bn ? `ধাপ ${s.n}` : `Step ${s.n}`}</span>
                                    <strong className="sm">{bn ? s.titleBn : s.titleEn}</strong>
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
                            <div className="sm mut" style={{ marginTop: 6, lineHeight: 1.6 }}>{bn ? s.bodyBn : s.bodyEn}</div>
                        </div>
                    ))}
                </div>
            </div>

            <div className="card setx-card" style={{ marginBottom: 14 }}>
                <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                    <h3 style={{ margin: 0 }}>
                        {bn ? 'পদ্ধতি ২: নিজস্ব Page Access Token দিয়ে কানেক্ট (বিকল্প)' : 'Method 2: Connect with Own Page Access Token (Alternative)'}
                    </h3>
                    <a href={metaUrls.meta_developers_apps} target="_blank" rel="noreferrer" className="btn">
                        {bn ? 'Meta Apps খুলুন' : 'Open Meta Apps'}
                        <ExternalLink size={13} style={{ marginLeft: 5 }} />
                    </a>
                </div>
                <ol style={{ margin: '10px 0 0', paddingLeft: 20, lineHeight: 1.7 }}>
                    {tokenSteps.map((s) => (
                        <li key={s.n} className="sm">{bn ? s.textBn : s.textEn}</li>
                    ))}
                </ol>
            </div>

            <div className="card setx-card">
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
            </div>
        </AppLayout>
    );
}
