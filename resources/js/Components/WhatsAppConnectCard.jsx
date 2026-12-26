import React, { useState } from 'react';
import { useForm, router, Link } from '@inertiajs/react';
import { t } from '../lib/i18n';
import { confirmDialog } from '../lib/confirm';
import SmartSecretInput from './SmartSecretInput';

/**
 * Seller-own-token WhatsApp Direct Cloud API card (Settings > API Connection > Messaging Channels).
 * Shown ONLY when seller_settings.whatsapp_direct_enabled is true for this shop.
 * Reuses existing Settings card/form/button classes (zero visual redesign).
 */
export default function WhatsAppConnectCard({ whatsappDirect }) {
    if (!whatsappDirect?.enabled) return null;

    const acc = whatsappDirect.account || null;
    const isConnected = acc?.status === 'connected';
    const needsAttention = acc?.status === 'needs_attention';

    const form = useForm({
        app_id: acc?.app_id || '',
        waba_id: acc?.waba_id || '',
        phone_number_id: acc?.phone_number_id || '',
        access_token: '',
        app_secret: '',
        consent: Boolean(acc),
    });

    const [testRecipient, setTestRecipient] = useState('');
    const [testing, setTesting] = useState(false);
    const [subscribing, setSubscribing] = useState(false);
    const [testReport, setTestReport] = useState(null);
    const [subMsg, setSubMsg] = useState(null);
    const [copied, setCopied] = useState('');

    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';

    const copyText = (key, val) => {
        if (!val) return;
        navigator.clipboard?.writeText(val);
        setCopied(key);
        setTimeout(() => setCopied(''), 2000);
    };

    const runTest = async () => {
        setTesting(true);
        setTestReport(null);
        try {
            const res = await fetch('/settings/whatsapp/test', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ test_recipient: testRecipient }),
            });
            const json = await res.json();
            setTestReport(json.report || { overall_ok: false, checks: { error: { status: 'fail', label: 'Error', detail: json.message || 'Test failed' } } });
            router.reload({ only: ['whatsappDirect'], preserveScroll: true });
        } catch {
            setTestReport({ overall_ok: false, checks: { error: { status: 'fail', label: 'Network', detail: 'Could not reach server.' } } });
        } finally {
            setTesting(false);
        }
    };

    const runSubscribe = async () => {
        setSubscribing(true);
        setSubMsg(null);
        try {
            const res = await fetch('/settings/whatsapp/subscribe', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            const json = await res.json();
            setSubMsg({ ok: Boolean(json.ok), text: json.detail || (json.ok ? 'Subscribed' : 'Failed') });
            router.reload({ only: ['whatsappDirect'], preserveScroll: true });
        } catch {
            setSubMsg({ ok: false, text: 'Request failed.' });
        } finally {
            setSubscribing(false);
        }
    };

    const disconnect = async () => {
        if (!(await confirmDialog(t('Disconnect WhatsApp? Your chat history will be kept, and automated replies will stop.')))) return;
        router.delete('/settings/whatsapp', { preserveScroll: true });
    };

    return (
        <div className="card setx-card" id="whatsapp-direct-card">
            <div className="flex" style={{ alignItems: 'center', justifyContent: 'space-between', gap: 10, flexWrap: 'wrap' }}>
                <div>
                    <h3>{t('WhatsApp Cloud API (Direct)')}</h3>
                    <div className="card-sub">
                        আপনার নিজের Meta App ও WhatsApp Business Account (WABA) যুক্ত করুন। · Connect your own Meta App & WABA directly.
                    </div>
                </div>
                <div className="flex" style={{ gap: 8, alignItems: 'center', flexWrap: 'wrap' }}>
                    <Link href="/help/whatsapp-setup" className="btn">
                        {t('Setup Guide')}
                    </Link>
                    <span className={`pill ${isConnected ? 'green' : needsAttention ? 'red' : 'amber'}`}>
                        {isConnected ? t('Connected') : needsAttention ? t('Needs Attention') : acc?.status === 'disconnected' ? t('Disconnected') : t('Pending Setup')}
                    </span>
                </div>
            </div>

            {needsAttention && (
                <div className="rule-card" style={{ marginTop: 10, borderColor: 'var(--bad)' }}>
                    <div className="b" style={{ color: 'var(--bad)' }}>WhatsApp কানেকশন পুনরায় যাচাই দরকার · Reconnect required</div>
                    <div className="sm mut">আপনার System User Token বা WABA সাবস্ক্রিপশন কাজ করছে না। নতুন টোকেন বসিয়ে Save ও Test Connection চাপুন।</div>
                </div>
            )}

            <div className="rule-card" style={{ marginTop: 10 }}>
                <div className="sm">
                    <strong>গুরুত্বপূর্ণ (Dedicated Number):</strong> এই নম্বরটি শুধু WhatsApp Cloud API-এর জন্য ব্যবহৃত হবে। ফোনের সাধারণ WhatsApp অ্যাপে ব্যবহার করা যাবে না। Meta সরাসরি আপনার WABA কার্ড থেকে টেমপ্লেট চার্জ কাটবে।
                </div>
                <div className="sm mut" style={{ marginTop: 4 }}>
                    This number must be dedicated to the Cloud API (not used in the WhatsApp phone app). Meta bills template charges directly to your WABA payment method.
                </div>
            </div>

            {acc && (
                <div className="rule-card" style={{ marginTop: 10 }}>
                    <div className="b">Meta Webhook Configuration (কপি করে Meta-তে বসান)</div>
                    <div className="frow" style={{ marginTop: 8 }}>
                        <label className="fl">Callback URL</label>
                        <div className="flex" style={{ gap: 8 }}>
                            <input className="inp" readOnly value={acc.callback_url || ''} />
                            <button type="button" className="btn" onClick={() => copyText('url', acc.callback_url)}>
                                {copied === 'url' ? 'Copied' : 'Copy'}
                            </button>
                        </div>
                    </div>
                    <div className="frow">
                        <label className="fl">Verify Token</label>
                        <div className="flex" style={{ gap: 8 }}>
                            <input className="inp" readOnly value={acc.verify_token || ''} />
                            <button type="button" className="btn" onClick={() => copyText('vt', acc.verify_token)}>
                                {copied === 'vt' ? 'Copied' : 'Copy'}
                            </button>
                        </div>
                    </div>
                    {acc.display_phone_number && (
                        <div className="sm mut" style={{ marginTop: 6 }}>
                            Number: <strong>{acc.display_phone_number}</strong>
                            {acc.verified_name ? ` · ${acc.verified_name}` : ''}
                            {acc.quality_rating ? ` · Quality: ${acc.quality_rating}` : ''}
                            {acc.messaging_limit_tier ? ` · Tier: ${acc.messaging_limit_tier}` : ''}
                        </div>
                    )}
                </div>
            )}

            <form
                style={{ marginTop: 12 }}
                onSubmit={(e) => {
                    e.preventDefault();
                    form.post('/settings/whatsapp/connect', {
                        preserveScroll: true,
                        onSuccess: () => {
                            form.setData('access_token', '');
                            form.setData('app_secret', '');
                        },
                    });
                }}
            >
                <div className="setx-form2">
                    <div className="frow">
                        <label className="fl">Phone Number ID</label>
                        <input className="inp" value={form.data.phone_number_id} onChange={(e) => form.setData('phone_number_id', e.target.value)} placeholder="e.g. 106540352242922" />
                        {form.errors.phone_number_id && <div className="sm" style={{ color: 'var(--bad)' }}>{form.errors.phone_number_id}</div>}
                    </div>
                    <div className="frow">
                        <label className="fl">WABA ID (WhatsApp Business Account ID)</label>
                        <input className="inp" value={form.data.waba_id} onChange={(e) => form.setData('waba_id', e.target.value)} placeholder="e.g. 102290129340398" />
                        {form.errors.waba_id && <div className="sm" style={{ color: 'var(--bad)' }}>{form.errors.waba_id}</div>}
                    </div>
                </div>

                <div className="setx-form2">
                    <div className="frow">
                        <label className="fl">Meta App ID (Optional, shared with Messenger)</label>
                        <input className="inp" value={form.data.app_id} onChange={(e) => form.setData('app_id', e.target.value)} placeholder="e.g. 1868393160858315" />
                        {form.errors.app_id && <div className="sm" style={{ color: 'var(--bad)' }}>{form.errors.app_id}</div>}
                    </div>
                    <div className="frow">
                        <label className="fl">App Secret</label>
                        <SmartSecretInput
                            value={form.data.app_secret}
                            onChange={(v) => form.setData('app_secret', v)}
                            saved={Boolean(acc?.secret_last4)}
                            last4={acc?.secret_last4 || null}
                            placeholder="Paste Meta App Secret"
                        />
                        {form.errors.app_secret && <div className="sm" style={{ color: 'var(--bad)' }}>{form.errors.app_secret}</div>}
                    </div>
                </div>

                <div className="frow">
                    <label className="fl">Permanent System User Access Token</label>
                    <SmartSecretInput
                        value={form.data.access_token}
                        onChange={(v) => form.setData('access_token', v)}
                        saved={Boolean(acc?.token_last4)}
                        last4={acc?.token_last4 || null}
                        placeholder="Paste permanent System User token"
                    />
                    {form.errors.access_token && <div className="sm" style={{ color: 'var(--bad)' }}>{form.errors.access_token}</div>}
                    <div className="sm mut" style={{ marginTop: 4 }}>
                        টোকেন এনক্রিপ্টেড অবস্থায় সংরক্ষিত থাকে। টোকেন ফাঁস হলে Meta Business Settings থেকে সাথে সাথে Revoke করা যাবে।
                    </div>
                </div>

                <label style={{ display: 'flex', alignItems: 'flex-start', gap: 8, marginTop: 10, fontSize: 13, cursor: 'pointer' }}>
                    <input type="checkbox" checked={Boolean(form.data.consent)} onChange={(e) => form.setData('consent', e.target.checked)} style={{ marginTop: 3 }} />
                    <span>
                        আমি সম্মতি দিচ্ছি যে Scalenow Bd আমার পক্ষ থেকে WhatsApp মেসেজ পড়া ও পাঠানোর জন্য এই টোকেনটি এনক্রিপ্টেড অবস্থায় সংরক্ষণ করবে। (I consent to Scalenow Bd storing this encrypted token to read and send WhatsApp messages on my shop&apos;s behalf.)
                    </span>
                </label>
                {form.errors.consent && <div className="sm" style={{ color: 'var(--bad)', marginTop: 4 }}>{form.errors.consent}</div>}

                <div className="flex mt16" style={{ gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                    {acc && acc.status !== 'disconnected' && (
                        <button type="button" className="btn" onClick={disconnect}>{t('Disconnect')}</button>
                    )}
                    <span className="spacer" />
                    <button type="submit" className="btn pri" disabled={form.processing}>
                        {form.processing ? t('Saving...') : acc ? t('Save / Reconnect') : t('Save Credentials')}
                    </button>
                </div>
            </form>

            {acc && (
                <div className="rule-card" style={{ marginTop: 14 }}>
                    <div className="b">Connection Diagnostics (৫টি যাচাই / 5-Check Test)</div>
                    <div className="flex" style={{ gap: 8, marginTop: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                        <input
                            className="inp"
                            style={{ maxWidth: 260 }}
                            value={testRecipient}
                            onChange={(e) => setTestRecipient(e.target.value)}
                            placeholder="Optional test phone (e.g. 8801315775550)"
                        />
                        <button type="button" className="btn pri" disabled={testing} onClick={runTest}>
                            {testing ? 'Testing...' : 'Test Connection'}
                        </button>
                        <button type="button" className="btn" disabled={subscribing} onClick={runSubscribe}>
                            {subscribing ? 'Subscribing...' : 'Subscribe WABA'}
                        </button>
                    </div>
                    {subMsg && (
                        <div className="sm" style={{ marginTop: 8, color: subMsg.ok ? 'var(--ok)' : 'var(--bad)' }}>{subMsg.text}</div>
                    )}
                    {testReport?.checks && (
                        <div style={{ marginTop: 10, display: 'grid', gap: 6 }}>
                            {Object.entries(testReport.checks).map(([k, item]) => (
                                <div key={k} className="sm" style={{ display: 'flex', gap: 8, alignItems: 'baseline' }}>
                                    <span className={`pill ${item.status === 'pass' ? 'green' : item.status === 'fail' ? 'red' : 'amber'}`}>
                                        {item.status.toUpperCase()}
                                    </span>
                                    <strong>{item.label}:</strong>
                                    <span className="mut">{item.detail}</span>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
