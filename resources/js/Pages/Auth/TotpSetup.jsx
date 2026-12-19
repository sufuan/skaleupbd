import OtpBoxes from '@/Components/Auth/OtpBoxes';
import GuestLayout from '@/Layouts/GuestLayout';
import { t } from '@/lib/i18n';
import { Head, Link, useForm } from '@inertiajs/react';
import { Check, Copy, QrCode, ShieldCheck } from 'lucide-react';
import { createElement, useMemo, useState } from 'react';

const SAFE_SVG_TAGS = new Set(['path', 'rect', 'circle', 'line', 'polyline', 'polygon', 'g']);
const SAFE_SVG_ATTRS = new Set([
    'd', 'x', 'y', 'width', 'height', 'rx', 'ry', 'cx', 'cy', 'r',
    'x1', 'y1', 'x2', 'y2', 'points', 'fill', 'stroke', 'stroke-width',
    'stroke-linecap', 'stroke-linejoin', 'transform', 'fill-rule', 'clip-rule', 'opacity',
]);

function attrToReactProp(name) {
    return name.replace(/-([a-z])/g, (_, ch) => ch.toUpperCase());
}

/**
 * Safely parse server-provided QR SVG into React elements with an explicit
 * tag and attribute allowlist (avoids dangerouslySetInnerHTML).
 */
function parseSafeQrSvg(rawSvg) {
    if (!rawSvg || typeof rawSvg !== 'string' || typeof DOMParser === 'undefined') return null;
    try {
        const doc = new DOMParser().parseFromString(rawSvg, 'image/svg+xml');
        const svgEl = doc.querySelector('svg');
        if (!svgEl || doc.querySelector('parsererror')) return null;

        const viewBox = svgEl.getAttribute('viewBox') || '0 0 200 200';
        const walk = (node, keyPrefix) => {
            const out = [];
            Array.from(node.children || []).forEach((el, idx) => {
                const tag = el.tagName?.toLowerCase();
                if (!SAFE_SVG_TAGS.has(tag)) return;
                const props = { key: `${keyPrefix}-${idx}` };
                Array.from(el.attributes || []).forEach((attr) => {
                    const lower = attr.name.toLowerCase();
                    if (!SAFE_SVG_ATTRS.has(lower)) return;
                    const val = attr.value || '';
                    if (/javascript:|url\(/i.test(val)) return;
                    props[attrToReactProp(lower)] = val;
                });
                const children = walk(el, `${keyPrefix}-${idx}`);
                out.push(createElement(tag, props, children.length ? children : null));
            });
            return out;
        };

        const children = walk(svgEl, 'qr');
        if (!children.length) return null;
        return { viewBox, children };
    } catch {
        return null;
    }
}

export default function TotpSetup({ secret = '', qrSvg = '' }) {
    const { data, setData, post, processing, errors } = useForm({ code: '' });
    const [copied, setCopied] = useState(false);

    const parsedQr = useMemo(() => parseSafeQrSvg(qrSvg), [qrSvg]);

    const copySecret = () => {
        if (!secret) return;
        navigator.clipboard?.writeText(secret).then(() => {
            setCopied(true);
            setTimeout(() => setCopied(false), 1800);
        }).catch(() => {});
    };

    const submit = (e) => {
        e.preventDefault();
        post(route('totp.setup.confirm'));
    };

    return (
        <GuestLayout>
            <Head title={t('Set up two-factor login')} />
            <h1 className="sn-auth-title">{t('Set up two-factor login')}</h1>
            <p className="sn-auth-sub">
                {t('Open Google Authenticator on your phone, scan this code, then type the 6-digit code the app shows.')}
            </p>

            <div className="sn-qr-wrap">
                {parsedQr ? (
                    <svg
                        viewBox={parsedQr.viewBox}
                        width={184}
                        height={184}
                        role="img"
                        aria-label={t('Two-factor QR code')}
                        style={{ display: 'block', maxWidth: '100%', height: 'auto' }}
                    >
                        {parsedQr.children}
                    </svg>
                ) : (
                    <div className="sn-qr-placeholder">
                        <QrCode size={42} />
                        <span>{t('QR preview unavailable. Enter the secret key below in your authenticator app.')}</span>
                    </div>
                )}
            </div>

            {secret && (
                <>
                    <p className="sm mut" style={{ textAlign: 'center', margin: '14px 0 4px' }}>
                        {t('Cannot scan? Type this key in the app:')}
                    </p>
                    <div className="sn-secret-row">
                        <span className="sn-secret-text">{secret}</span>
                        <button
                            type="button"
                            className="btn xs"
                            onClick={copySecret}
                            style={{ flexShrink: 0, display: 'inline-flex', alignItems: 'center', gap: 4 }}
                        >
                            {copied ? <Check size={13} /> : <Copy size={13} />}
                            <span>{copied ? t('Copied') : t('Copy')}</span>
                        </button>
                    </div>
                </>
            )}

            <form onSubmit={submit} style={{ marginTop: 18 }}>
                <div className="sn-auth-field">
                    <label className="sn-auth-lbl" htmlFor="code">{t('6-digit code')}</label>
                    <OtpBoxes
                        idPrefix="code"
                        value={data.code}
                        onChange={(val) => setData('code', val)}
                        length={6}
                    />
                    {errors.code && <div className="sn-auth-err" style={{ textAlign: 'center' }}>{errors.code}</div>}
                </div>

                <button
                    type="submit"
                    className="sn-auth-submit"
                    disabled={processing || data.code.length !== 6}
                >
                    <ShieldCheck size={17} />
                    <span>{processing ? t('Enabling...') : t('Turn on two-factor login')}</span>
                </button>
            </form>

            <p className="sn-auth-foot">
                <Link href={route('logout')} method="post" as="button" className="sn-auth-link">
                    {t('Log out')}
                </Link>
            </p>
        </GuestLayout>
    );
}
