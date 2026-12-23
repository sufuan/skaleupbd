import React, { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, usePage } from '@inertiajs/react';
import { ExternalLink, ArrowLeft } from 'lucide-react';

/**
 * Step 5: Seller Instruction Page for connecting a TikTok Business Account (/help/tiktok-setup).
 * Strictly zero internal transport names and zero clutter; reuses existing AppLayout & card classes.
 */
export default function TikTokSetup({ officialUrls = {}, channelsUrl = '/settings?group=api&tab=channels' }) {
    const appLocale = usePage().props?.locale === 'en' ? 'en' : 'bn';
    const [lang, setLang] = useState(appLocale);
    const bn = lang === 'bn';

    const steps = [
        {
            n: 1,
            titleBn: 'আপনার TikTok অ্যাকাউন্টটি Business Account-এ সুইচ করুন',
            titleEn: 'Switch your TikTok account to a Business Account',
            bodyBn: 'TikTok মোবাইল অ্যাপে যান > Profile > Menu (≡) > Settings and privacy > Account > Switch to Business Account নির্বাচন করে আপনার দোকানের ক্যাটাগরি বেছে নিন।',
            bodyEn: 'Open the TikTok app > Profile > Menu (≡) > Settings and privacy > Account > Switch to Business Account and pick your shop category.',
            url: officialUrls.tiktok_business_help,
            btnBn: 'TikTok Business পাতা খুলুন',
            btnEn: 'Open TikTok Business',
        },
        {
            n: 2,
            titleBn: 'TikTok Business Center-এ যুক্ত করুন (DM অনুমতির জন্য)',
            titleEn: 'Link to TikTok for Business / Business Center (for DM replies)',
            bodyBn: 'DM রিপ্লাই চালু করতে আপনার Business Account-টি TikTok Business Center-এর সাথে যুক্ত করে ভেরিফিকেশন/Advanced Access সম্পন্ন করুন। কমেন্ট ম্যানেজমেন্ট এর আগেই কাজ করে।',
            bodyEn: 'To enable DM replies, link your Business Account to TikTok Business Center and complete Business verification / Advanced Access. Comment management works even before that.',
            url: officialUrls.business_center,
            btnBn: 'TikTok Business Center খুলুন',
            btnEn: 'Open Business Center',
        },
        {
            n: 3,
            titleBn: 'Direct Messages সবার জন্য (Everyone) চালু রাখুন',
            titleEn: 'Set Direct messages to Everyone',
            bodyBn: 'TikTok অ্যাপে Settings and privacy > Privacy > Direct messages-এ গিয়ে Everyone নির্বাচন করুন, যাতে কাস্টমাররা আপনাকে সরাসরি মেসেজ করতে পারে।',
            bodyEn: 'In TikTok Settings and privacy > Privacy > Direct messages, select Everyone so customers can message your shop directly.',
            url: officialUrls.tiktok_settings_privacy,
            btnBn: 'TikTok Privacy Settings',
            btnEn: 'TikTok Privacy Settings',
        },
        {
            n: 4,
            titleBn: 'Scalenow Bd-এর Messaging Channels-এ সংযোগ যাচাই করুন',
            titleEn: 'Connect and verify status in Scalenow Bd Messaging Channels',
            bodyBn: 'Settings > API Connection > Messaging Channels পাতায় গিয়ে TikTok কার্ডে আপনার অ্যাকাউন্টের নামসহ সবুজ Connected অবস্থা দেখুন। এরপর অন্য একটি TikTok অ্যাকাউন্ট থেকে মেসেজ বা কমেন্ট করে ইনবক্সে যাচাই করুন।',
            bodyEn: 'Open Settings > API Connection > Messaging Channels and check the green Connected status with your TikTok username. Then send a message or comment from another TikTok account to test in Inbox.',
            internalUrl: channelsUrl,
            btnBn: 'Messaging Channels-এ যান',
            btnEn: 'Go to Messaging Channels',
        },
    ];

    const troubleshooting = [
        {
            issueBn: 'কাস্টমারের DM-এ উত্তর যাচ্ছে না',
            issueEn: 'Replies to customer DMs are not sending',
            fixBn: 'আপনার TikTok অ্যাকাউন্টটি Business Account-এ সুইচ করা আছে কিনা এবং Business Center / Advanced Access সম্পন্ন হয়েছে কিনা দেখুন।',
            fixEn: 'Confirm your TikTok account is switched to a Business Account and Business Center / Advanced Access is active.',
        },
        {
            issueBn: 'দোকান থেকে আগে মেসেজ পাঠানো যাচ্ছে না',
            issueEn: 'Cannot send the first message to a customer',
            fixBn: 'TikTok-এর নিয়ম অনুযায়ী কাস্টমার আগে মেসেজ পাঠালে তবেই দোকান উত্তর দিতে পারে।',
            fixEn: 'By TikTok rules, the customer must send the first message before the shop can reply.',
        },
        {
            issueBn: 'সংযোগ বিচ্ছিন্ন বা Reconnect দেখাচ্ছে',
            issueEn: 'Status shows Disconnected or Reconnect required',
            fixBn: 'TikTok পাসওয়ার্ড বদলালে বা অনুমতি বাতিল হলে পুনরায় কানেক্ট করলেই ইনবক্স ও কমেন্ট আবার চালু হবে।',
            fixEn: 'If your TikTok password changed or permissions were revoked, reconnect from Messaging Channels to restore Inbox and Comments.',
        },
    ];

    return (
        <AppLayout title={bn ? 'TikTok সেটআপ গাইড' : 'TikTok Setup Guide'}>
            <Head title={bn ? 'TikTok সেটআপ গাইড' : 'TikTok Setup Guide'} />

            <div className="card setx-card" style={{ marginBottom: 14 }}>
                <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                    <div>
                        <h3 style={{ margin: 0 }}>
                            {bn ? 'TikTok (DM ও কমেন্ট) কানেক্ট গাইড' : 'TikTok (DM & Comments) Setup Guide'}
                        </h3>
                        <div className="card-sub">
                            {bn
                                ? 'আপনার দোকানের TikTok অ্যাকাউন্ট যুক্ত করে ইনবক্স ও কমেন্ট পরিচালনার সহজ নির্দেশিকা।'
                                : 'Step-by-step guide to connect your shop’s TikTok account for Inbox DMs and Comments.'}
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
                        <div className="sm mut" style={{ marginTop: 8, lineHeight: 1.6 }}>{bn ? s.bodyBn : s.bodyEn}</div>
                    </div>
                ))}
            </div>

            <div className="card setx-card" style={{ marginTop: 14 }}>
                <h3>{bn ? 'সাধারণ সমস্যা ও সমাধান' : 'Troubleshooting'}</h3>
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
