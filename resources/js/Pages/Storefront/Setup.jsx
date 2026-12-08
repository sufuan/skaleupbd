import { useState } from 'react';
import { Head, router } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';

// Store setup wizard (owner order 2026-12-07): the ONLY page a new
// seller reaches after approval. Two doors:
//   Build Store   -> our hosted storefront wizard (free subdomain)
//   Connect Store -> WordPress (one-click approve, no keys to copy)
//                    or Laravel / own website (connection key page)

function xsrf() {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

export default function Setup({ shopName, callCenter }) {
    const [door, setDoor] = useState(null);
    const [siteUrl, setSiteUrl] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);

    const startWoo = async () => {
        if (!siteUrl || busy) return;
        setBusy(true);
        setError(null);
        try {
            const res = await fetch('/storefront/integrations/woo/auth-start', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrf(),
                },
                body: JSON.stringify({ site_url: siteUrl }),
            });
            const json = await res.json().catch(() => ({}));
            if (res.ok && json.redirect) {
                window.location.href = json.redirect;
                return;
            }
            setError(json.message ? t(json.message) : t('Something went wrong. Please try again.'));
        } catch {
            setError(t('Something went wrong. Please try again.'));
        }
        setBusy(false);
    };

    const card = {
        border: '1px solid var(--line)', borderRadius: 14, padding: '22px 20px',
        background: 'var(--card, #fff)', flex: '1 1 300px',
    };

    return (
        <AppLayout>
            <Head title={t('Set up your store')} />
            <div style={{ maxWidth: 860, margin: '10px auto 0' }}>
                <h3 style={{ fontSize: 22, margin: '0 0 6px' }}>{t('Set up your store')}</h3>
                <p style={{ color: 'var(--muted)', fontSize: 14.5, margin: '0 0 20px', maxWidth: 640 }}>
                    {t('Welcome')}{shopName ? `, ${shopName}` : ''}. {t('Your dashboard unlocks as soon as your store is set up. Choose how you want to sell:')}
                </p>

                <div style={{ display: 'flex', gap: 14, flexWrap: 'wrap' }}>
                    <div style={card}>
                        <div style={{ fontWeight: 800, fontSize: 18, marginBottom: 6 }}>{t('Build Store')}</div>
                        <p style={{ fontSize: 14, color: 'var(--muted)', margin: '0 0 14px' }}>
                            {t('No website yet? Build your store here and get a free address like yourshop.scalenowbd.com.')}
                        </p>
                        <button className="btn pri" onClick={() => router.visit('/storefront/wizard')}>
                            {t('Build my store')}
                        </button>
                    </div>

                    <div style={card}>
                        <div style={{ fontWeight: 800, fontSize: 18, marginBottom: 6 }}>{t('Connect Store')}</div>
                        <p style={{ fontSize: 14, color: 'var(--muted)', margin: '0 0 14px' }}>
                            {t('Already have a website? Connect it and its orders will arrive here automatically.')}
                        </p>
                        <button className={door === 'connect' ? 'btn' : 'btn pri'} onClick={() => setDoor(door === 'connect' ? null : 'connect')}>
                            {t('Connect my website')}
                        </button>
                    </div>
                </div>

                <div className="card" style={{ marginTop: 16 }}>
                    <div style={{ fontWeight: 800, fontSize: 18, marginBottom: 6 }}>{t('Call Center')}</div>
                    {callCenter?.connected ? (
                        <p style={{ fontSize: 14, color: '#15803D', fontWeight: 600, margin: 0 }}>
                            {t('Your Call Center is connected')} - {callCenter.number}. {t('It unlocks with the rest of your dashboard once your store is set up.')}
                        </p>
                    ) : callCenter?.included ? (
                        <>
                            <p style={{ fontSize: 14, color: 'var(--muted)', margin: '0 0 14px' }}>
                                {t('Your pack includes the PBX Call Center. Connect it now in one click - the shared Scalenow Bd number')} ({callCenter.number}) {t('is set up for you, and calls come to your browser.')}
                            </p>
                            <button className="btn pri" onClick={() => router.post('/call-center/connect')}>
                                {t('Connect Call Center')}
                            </button>
                        </>
                    ) : (
                        <>
                            <p style={{ fontSize: 14, color: 'var(--muted)', margin: '0 0 14px' }}>
                                {t('The PBX Call Center comes with Growth packs and above. Upgrade your pack to switch on browser calling and auto order-confirmation calls.')}
                            </p>
                            <button className="btn" onClick={() => router.visit('/billing')}>
                                {t('Upgrade Package')}
                            </button>
                        </>
                    )}
                </div>

                {door === 'connect' && (
                    <div className="card" style={{ marginTop: 16 }}>
                        <div style={{ fontWeight: 700, fontSize: 16, marginBottom: 4 }}>{t('WordPress / WooCommerce')}</div>
                        <p style={{ fontSize: 14, color: 'var(--muted)', margin: '0 0 12px' }}>
                            {t('Type your store address and press Connect. We will take you to your own website - log in there and press Approve. Your store connects itself, no keys to copy.')}
                        </p>
                        <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap', alignItems: 'center' }}>
                            <input
                                className="fld"
                                type="url"
                                placeholder="https://yourstore.com"
                                value={siteUrl}
                                onChange={(e) => setSiteUrl(e.target.value)}
                                style={{ flex: '1 1 280px' }}
                            />
                            <button className="btn pri" disabled={busy || !siteUrl} onClick={startWoo}>
                                {busy ? t('Opening your website...') : t('Connect')}
                            </button>
                        </div>
                        {error && <p style={{ marginTop: 10, fontSize: 14 }}>{error}</p>}

                        <div style={{ borderTop: '1px solid var(--line)', marginTop: 18, paddingTop: 16 }}>
                            <div style={{ fontWeight: 700, fontSize: 16, marginBottom: 4 }}>{t('Laravel or my own website')}</div>
                            <p style={{ fontSize: 14, color: 'var(--muted)', margin: '0 0 12px' }}>
                                {t('Your website maker connects with a secret key. Get the key and the address on the next page.')}
                            </p>
                            <button className="btn" onClick={() => router.visit('/storefront/connect')}>
                                {t('Get my connection key')}
                            </button>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
