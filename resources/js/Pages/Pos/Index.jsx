import { useEffect, useMemo, useRef, useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';

// POS - the shop counter (owner order 2026-12-08). Built for
// non-technical shop staff: tap a product, tap + / -, one giant
// green button. A counter sale is a normal order (source POS), so
// offline and online sales share ONE inventory and ONE ledger.

const tk = (n) => `৳${Number(n || 0).toLocaleString('en-IN')}`;
const num = (n) => Number(n || 0).toLocaleString('en-IN');

export default function Index({ products = [], paymentMethods = [], today = { count: 0, total: 0 }, recent = [], sale = null }) {
    const [cart, setCart] = useState([]);
    const [query, setQuery] = useState('');
    const [variantOf, setVariantOf] = useState(null);
    const [scan, setScan] = useState('');
    const [scanMsg, setScanMsg] = useState(null);
    const scanRef = useRef(null);
    const audioRef = useRef(null);
    const msgTimer = useRef(null);
    const form = useForm({ items: [], discount: 0, payment_method: 'Cash', customer_name: '', customer_phone: '' });

    const shown = useMemo(() => {
        const q = query.trim().toLowerCase();
        if (!q) return products;
        return products.filter((p) => p.name.toLowerCase().includes(q) || (p.sku || '').toLowerCase().includes(q) || (p.barcode || '').toLowerCase().includes(q));
    }, [products, query]);

    const addLine = (p, v) => {
        const key = v ? `${p.id}-${v.id}` : `${p.id}`;
        const max = v ? v.available : p.available;
        setCart((c) => {
            const line = c.find((l) => l.key === key);
            if (line) {
                if (line.qty >= max) return c;
                return c.map((l) => (l.key === key ? { ...l, qty: l.qty + 1 } : l));
            }
            if (max <= 0) return c;
            return [...c, {
                key, product_id: p.id, variant_id: v ? v.id : null,
                name: p.name, variant_name: v ? v.name : null,
                price: v ? v.price : p.price, qty: 1, max,
            }];
        });
    };

    const tapProduct = (p) => {
        if (p.variants && p.variants.length > 0) { setVariantOf(p); return; }
        addLine(p, null);
    };

    // ---- Barcode scanning (owner order 2026-12-09) ----
    // A USB scanner types the code and presses Enter, so the whole
    // system is: one always-ready input + Enter. Match order: the
    // product's Barcode field, then a variant's SKU, then the
    // product's own SKU - so a packet barcode, a printed variant
    // label and a printed SKU label all work at the same counter.
    const beep = (kind) => {
        try {
            audioRef.current = audioRef.current || new (window.AudioContext || window.webkitAudioContext)();
            const ctx = audioRef.current;
            if (ctx.state === 'suspended') ctx.resume();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            gain.gain.value = 0.12;
            osc.frequency.value = kind === 'success' ? 880 : kind === 'warn' ? 520 : 180;
            osc.type = kind === 'failed' ? 'sawtooth' : 'sine';
            osc.connect(gain); gain.connect(ctx.destination);
            osc.start(); osc.stop(ctx.currentTime + (kind === 'failed' ? 0.25 : 0.12));
        } catch (e) { /* sound is a bonus - the message line still speaks */ }
    };

    const flash = (kind, text) => {
        setScanMsg({ kind, text });
        if (msgTimer.current) clearTimeout(msgTimer.current);
        msgTimer.current = setTimeout(() => setScanMsg(null), 4000);
    };

    const resolveScan = (raw) => {
        const code = (raw || '').trim().toLowerCase();
        if (!code) return false;
        let hit = null;
        for (const p of products) {
            if ((p.barcode || '').trim().toLowerCase() === code) { hit = { p, v: null }; break; }
        }
        if (!hit) {
            for (const p of products) {
                const v = (p.variants || []).find((x) => (x.sku || '').trim().toLowerCase() === code);
                if (v) { hit = { p, v }; break; }
            }
        }
        if (!hit) {
            for (const p of products) {
                if ((p.sku || '').trim().toLowerCase() === code) { hit = { p, v: null }; break; }
            }
        }
        if (!hit) {
            beep('failed');
            flash('error', `${t('No product found for code')}: ${raw.trim()}`);
            return true;
        }
        const { p, v } = hit;
        if (!v && p.variants && p.variants.length > 0) {
            setVariantOf(p);
            flash('info', `${p.name} - ${t('choose size / colour')}`);
            return true;
        }
        const max = v ? v.available : p.available;
        const key = v ? `${p.id}-${v.id}` : `${p.id}`;
        const line = cart.find((l) => l.key === key);
        if (max <= 0 || (line && line.qty >= max)) {
            beep('warn');
            flash('warn', `${t('Out of stock')}: ${p.name}${v ? ` - ${v.name}` : ''}`);
            return true;
        }
        addLine(p, v);
        beep('success');
        flash('ok', `${t('Added')}: ${p.name}${v ? ` - ${v.name}` : ''}`);
        return true;
    };

    // Keep the scan box ready: on load, and again whenever the
    // variant chooser closes, so the next scan lands without a click.
    useEffect(() => { if (!variantOf) scanRef.current?.focus(); }, [variantOf]);

    const setQty = (key, qty) => setCart((c) => c
        .map((l) => (l.key === key ? { ...l, qty: Math.max(0, Math.min(qty, l.max)) } : l))
        .filter((l) => l.qty > 0));

    const subtotal = cart.reduce((s, l) => s + l.price * l.qty, 0);
    const discount = Math.min(Number(form.data.discount) || 0, subtotal);
    const total = subtotal - discount;

    const complete = () => {
        if (cart.length === 0 || form.processing) return;
        form.transform((d) => ({
            ...d,
            discount,
            items: cart.map((l) => ({ product_id: l.product_id, variant_id: l.variant_id, qty: l.qty })),
        }));
        form.post('/pos', { onSuccess: () => setCart([]) });
    };

    const card = { border: '1px solid var(--border, #E7DEF0)', borderRadius: 14, background: 'var(--card, #fff)' };

    return (
        <AppLayout>
            <Head title={t('POS')} />
            <div style={{ maxWidth: 1240, margin: '0 auto' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 14, flexWrap: 'wrap', marginBottom: 14 }}>
                    <h3 style={{ fontSize: 24, margin: 0 }}>{t('POS - Counter Sale')}</h3>
                    <div style={{ marginLeft: 'auto', background: '#F6F1FA', border: '1px solid #E7DEF0', borderRadius: 10, padding: '8px 14px', fontSize: 15 }}>
                        {t("Today's counter sales")}: <b>{num(today.count)}</b> · <b>{tk(today.total)}</b>
                    </div>
                </div>

                {sale && (
                    <div style={{ background: '#EAF7EE', border: '2px solid #15803D', borderRadius: 14, padding: '18px 20px', marginBottom: 16, display: 'flex', alignItems: 'center', gap: 16, flexWrap: 'wrap' }}>
                        <div>
                            <div style={{ fontSize: 22, fontWeight: 800, color: '#15803D' }}>{t('Sale completed')}</div>
                            <div style={{ fontSize: 16 }}>{t('Invoice')} <b>{sale.invoice}</b> · {num(sale.items)} {t('items')} · <b>{tk(sale.total)}</b></div>
                        </div>
                        <div style={{ marginLeft: 'auto', display: 'flex', gap: 10 }}>
                            <a className="btn" href={`/orders/${sale.id}/invoice`} target="_blank" rel="noreferrer" style={{ fontSize: 16, padding: '10px 18px' }}>{t('Print Receipt')}</a>
                            <Link className="btn pri" href="/pos" style={{ fontSize: 16, padding: '10px 18px' }}>{t('New Sale')}</Link>
                        </div>
                    </div>
                )}

                <div style={{ display: 'grid', gridTemplateColumns: 'minmax(0,1fr) minmax(0,380px)', gap: 16, alignItems: 'start' }} className="pos-grid">
                    <div>
                        <div style={{ border: '2px solid #411550', background: '#F6F1FA', borderRadius: 14, padding: 12, marginBottom: 12 }}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="#411550" strokeWidth="2" strokeLinecap="round"><path d="M4 7V5a2 2 0 0 1 2-2h2" /><path d="M16 3h2a2 2 0 0 1 2 2v2" /><path d="M20 17v2a2 2 0 0 1-2 2h-2" /><path d="M8 21H6a2 2 0 0 1-2-2v-2" /><line x1="7" y1="8" x2="7" y2="16" /><line x1="10.5" y1="8" x2="10.5" y2="16" /><line x1="14" y1="8" x2="14" y2="16" /><line x1="17" y1="8" x2="17" y2="16" /></svg>
                                <input
                                    ref={scanRef}
                                    className="fld"
                                    style={{ flex: 1, fontSize: 19, padding: '13px 14px', background: '#fff' }}
                                    placeholder={t('Scan barcode here...')}
                                    value={scan}
                                    onChange={(e) => setScan(e.target.value)}
                                    onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); resolveScan(scan); setScan(''); } }}
                                />
                            </div>
                            <div style={{ marginTop: 8, fontSize: 15, fontWeight: 600, minHeight: 22, color: scanMsg ? (scanMsg.kind === 'ok' ? '#15803D' : scanMsg.kind === 'error' ? '#B42318' : scanMsg.kind === 'warn' ? '#B54708' : '#411550') : 'var(--muted)' }}>
                                {scanMsg ? scanMsg.text : t('Scanner ready - scan a product barcode, or type the code and press Enter.')}
                            </div>
                        </div>
                        <input
                            className="fld"
                            style={{ width: '100%', fontSize: 18, padding: '14px 16px', marginBottom: 14 }}
                            placeholder={t('Search product by name or code...')}
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); if (resolveScan(query)) setQuery(''); } }}
                        />
                        {shown.length === 0 && (
                            <div style={{ ...card, padding: 22, fontSize: 16, color: 'var(--muted)' }}>
                                {products.length === 0 ? t('No products yet. Add products in Inventory first.') : t('No product matches your search.')}
                            </div>
                        )}
                        <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill,minmax(160px,1fr))', gap: 12 }}>
                            {shown.map((p) => {
                                const out = p.variants.length === 0 && p.available <= 0;
                                return (
                                    <button
                                        key={p.id}
                                        type="button"
                                        disabled={out}
                                        onClick={() => tapProduct(p)}
                                        style={{
                                            ...card, padding: 12, textAlign: 'left', cursor: out ? 'not-allowed' : 'pointer',
                                            opacity: out ? 0.5 : 1, display: 'flex', flexDirection: 'column', gap: 6, minHeight: 150,
                                        }}
                                    >
                                        {p.image
                                            ? <img src={p.image} alt="" style={{ width: '100%', height: 74, objectFit: 'cover', borderRadius: 8 }} />
                                            : <div style={{ height: 74, borderRadius: 8, background: '#F6F1FA', color: '#411550', display: 'flex', alignItems: 'center', justifyContent: 'center', fontSize: 30, fontWeight: 800 }}>{(p.name || '?').slice(0, 1)}</div>}
                                        <div style={{ fontWeight: 700, fontSize: 15, lineHeight: 1.25 }}>{p.name}</div>
                                        <div style={{ fontSize: 19, fontWeight: 800, color: '#411550' }}>{tk(p.price)}</div>
                                        <div style={{ fontSize: 13, color: out ? '#B42318' : 'var(--muted)', marginTop: 'auto' }}>
                                            {p.variants.length > 0 ? t('Tap to choose size / colour') : out ? t('Out of stock') : `${t('Stock')}: ${num(p.available)}`}
                                        </div>
                                    </button>
                                );
                            })}
                        </div>

                        {recent.length > 0 && (
                            <div style={{ ...card, padding: '14px 16px', marginTop: 16 }}>
                                <div style={{ fontWeight: 700, fontSize: 15, marginBottom: 8 }}>{t("Today's sales")}</div>
                                {recent.map((r) => (
                                    <div key={r.id} style={{ display: 'flex', gap: 10, fontSize: 14.5, padding: '5px 0', borderTop: '1px solid var(--border, #EFEAF5)' }}>
                                        <Link href={`/orders/${r.id}`} style={{ fontWeight: 600 }}>{r.invoice}</Link>
                                        <span style={{ color: 'var(--muted)' }}>{num(r.items)} {t('items')}</span>
                                        <span style={{ marginLeft: 'auto', fontWeight: 700 }}>{tk(r.total)}</span>
                                        <span style={{ color: 'var(--muted)' }}>{r.at}</span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    <div style={{ ...card, padding: 16, position: 'sticky', top: 12, minWidth: 0 }}>
                        <div style={{ fontWeight: 800, fontSize: 18, marginBottom: 10 }}>{t('Bill')}</div>
                        {cart.length === 0 && <div style={{ fontSize: 15, color: 'var(--muted)', padding: '10px 0 16px' }}>{t('Tap a product to add it to the bill.')}</div>}
                        {cart.map((l) => (
                            <div key={l.key} style={{ borderTop: '1px solid var(--border, #EFEAF5)', padding: '10px 0' }}>
                                <div style={{ display: 'flex', gap: 8, alignItems: 'flex-start' }}>
                                    <div style={{ flex: 1 }}>
                                        <div style={{ fontWeight: 600, fontSize: 15, lineHeight: 1.3 }}>{l.name}{l.variant_name ? ` - ${l.variant_name}` : ''}</div>
                                        <div style={{ fontSize: 13, color: 'var(--muted)' }}>{tk(l.price)} × {num(l.qty)}</div>
                                    </div>
                                    <div style={{ fontWeight: 800, fontSize: 16 }}>{tk(l.price * l.qty)}</div>
                                    <button type="button" aria-label={t('Remove')} onClick={() => setQty(l.key, 0)} style={{ border: 'none', background: 'none', color: '#B42318', fontSize: 20, cursor: 'pointer', lineHeight: 1, padding: 2 }}>×</button>
                                </div>
                                <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginTop: 8 }}>
                                    <button type="button" onClick={() => setQty(l.key, l.qty - 1)} style={{ width: 44, height: 44, borderRadius: 10, border: '1px solid var(--border, #E7DEF0)', background: '#F6F1FA', fontSize: 24, fontWeight: 700, cursor: 'pointer' }}>−</button>
                                    <div style={{ fontSize: 19, fontWeight: 800, minWidth: 34, textAlign: 'center' }}>{num(l.qty)}</div>
                                    <button type="button" onClick={() => setQty(l.key, l.qty + 1)} disabled={l.qty >= l.max} style={{ width: 44, height: 44, borderRadius: 10, border: '1px solid var(--border, #E7DEF0)', background: '#F6F1FA', fontSize: 24, fontWeight: 700, cursor: l.qty >= l.max ? 'not-allowed' : 'pointer', opacity: l.qty >= l.max ? 0.4 : 1 }}>+</button>
                                    <span style={{ fontSize: 12.5, color: 'var(--muted)' }}>{t('Stock')}: {num(l.max)}</span>
                                </div>
                            </div>
                        ))}

                        <div style={{ borderTop: '2px solid var(--border, #E7DEF0)', marginTop: 12, paddingTop: 12, display: 'grid', gap: 10 }}>
                            <div style={{ display: 'grid', gridTemplateColumns: 'minmax(0,1fr) minmax(0,1fr)', gap: 8 }}>
                                <input className="fld" style={{ width: '100%', minWidth: 0, fontSize: 15, padding: '10px 12px' }} placeholder={t('Customer name (if any)')} value={form.data.customer_name} onChange={(e) => form.setData('customer_name', e.target.value)} />
                                <input className="fld" style={{ width: '100%', minWidth: 0, fontSize: 15, padding: '10px 12px' }} placeholder={t('Mobile (if any)')} value={form.data.customer_phone} onChange={(e) => form.setData('customer_phone', e.target.value)} />
                            </div>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                <label style={{ fontSize: 15, flex: 1 }}>{t('Discount')}</label>
                                <input className="fld" type="number" min="0" style={{ width: 120, fontSize: 15, padding: '10px 12px', textAlign: 'right' }} value={form.data.discount} onChange={(e) => form.setData('discount', e.target.value)} />
                            </div>
                            <div>
                                <div style={{ fontSize: 14, color: 'var(--muted)', marginBottom: 6 }}>{t('Payment by')}</div>
                                <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                                    {paymentMethods.map((m) => (
                                        <button
                                            key={m}
                                            type="button"
                                            onClick={() => form.setData('payment_method', m)}
                                            style={{
                                                padding: '10px 16px', borderRadius: 999, fontSize: 15, fontWeight: 700, cursor: 'pointer',
                                                border: form.data.payment_method === m ? '2px solid #411550' : '1px solid var(--border, #E7DEF0)',
                                                background: form.data.payment_method === m ? '#411550' : '#fff',
                                                color: form.data.payment_method === m ? '#fff' : 'inherit',
                                            }}
                                        >{t(m)}</button>
                                    ))}
                                </div>
                            </div>
                            <div style={{ display: 'flex', fontSize: 15 }}><span style={{ flex: 1, color: 'var(--muted)' }}>{t('Subtotal')}</span><b>{tk(subtotal)}</b></div>
                            {discount > 0 && <div style={{ display: 'flex', fontSize: 15 }}><span style={{ flex: 1, color: 'var(--muted)' }}>{t('Discount')}</span><b>− {tk(discount)}</b></div>}
                            <div style={{ display: 'flex', fontSize: 21, fontWeight: 800 }}><span style={{ flex: 1 }}>{t('Total')}</span><span>{tk(total)}</span></div>
                            <button
                                type="button"
                                disabled={cart.length === 0 || form.processing}
                                onClick={complete}
                                style={{
                                    width: '100%', padding: '18px 12px', borderRadius: 12, border: 'none', fontSize: 20, fontWeight: 800,
                                    background: cart.length === 0 ? '#C9C2D4' : '#15803D', color: '#fff',
                                    cursor: cart.length === 0 ? 'not-allowed' : 'pointer',
                                }}
                            >
                                {form.processing ? t('Saving...') : `${t('Complete Sale')} · ${tk(total)}`}
                            </button>
                            {form.errors.items && <div style={{ fontSize: 14, color: '#B42318' }}>{form.errors.items}</div>}
                        </div>
                    </div>
                </div>
            </div>

            {variantOf && (
                <div style={{ position: 'fixed', inset: 0, background: 'rgba(20,10,30,.45)', display: 'flex', alignItems: 'center', justifyContent: 'center', zIndex: 60, padding: 16 }} onClick={() => setVariantOf(null)}>
                    <div style={{ ...card, padding: 18, width: 'min(440px, 100%)' }} onClick={(e) => e.stopPropagation()}>
                        <div style={{ fontWeight: 800, fontSize: 18, marginBottom: 4 }}>{variantOf.name}</div>
                        <div style={{ fontSize: 14, color: 'var(--muted)', marginBottom: 12 }}>{t('Choose size / colour')}</div>
                        <div style={{ display: 'grid', gap: 8 }}>
                            {variantOf.variants.map((v) => (
                                <button
                                    key={v.id}
                                    type="button"
                                    disabled={v.available <= 0}
                                    onClick={() => { addLine(variantOf, v); setVariantOf(null); }}
                                    style={{ display: 'flex', alignItems: 'center', gap: 10, padding: '14px 16px', borderRadius: 10, border: '1px solid var(--border, #E7DEF0)', background: '#fff', fontSize: 16, cursor: v.available <= 0 ? 'not-allowed' : 'pointer', opacity: v.available <= 0 ? 0.5 : 1 }}
                                >
                                    <b style={{ flex: 1, textAlign: 'left' }}>{v.name}</b>
                                    <span>{tk(v.price)}</span>
                                    <span style={{ color: 'var(--muted)', fontSize: 13 }}>{v.available <= 0 ? t('Out of stock') : `${t('Stock')}: ${num(v.available)}`}</span>
                                </button>
                            ))}
                        </div>
                        <button type="button" className="btn" style={{ marginTop: 14, width: '100%', padding: '12px' }} onClick={() => setVariantOf(null)}>{t('Cancel')}</button>
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
