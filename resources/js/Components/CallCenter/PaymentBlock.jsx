import { useState } from 'react';
import { router } from '@inertiajs/react';
import { t } from '@/lib/i18n';
import { AlertBox, ConfirmDialog, HelpTip, Icon } from './Primitives';
import { isValidBdPhone, money, normalizeBdPhone } from './helpers';

export function PendingPaymentAlert({ payment }) {
    if (!payment) return null;
    return (
        <AlertBox tone="wr" icon="clock">
            <b>{t('Admin is reviewing')}</b>
            <div className="cc2-sm">
                {payment.title} · {money(payment.amount)} · {payment.method} · {payment.trx_id}
                <br />
                {t('Usually active within 24 hours.')}
            </div>
        </AlertBox>
    );
}

export function RejectedPaymentAlert({ payment }) {
    if (!payment) return null;
    return (
        <AlertBox tone="er" icon="alert">
            <b>{t('Payment rejected')}</b>
            <div className="cc2-sm">
                {payment.reject_reason || t('Please check your payment details and submit again.')}
            </div>
        </AlertBox>
    );
}

/**
 * Unified manual payment block (bKash / Nagad) used identically across:
 *  - Step 1: Call Package (`package`)
 *  - Step 2: Own Call Number (`number`)
 *  - Step 4 / Settings: Minutes Top-up (`minutes`)
 *  - Settings / Overdue: Monthly Fee Renewal (`renewal`)
 */
export default function PaymentBlock({ kind, title, amount, payload = {}, paymentNumbers = {}, onCancel, onSubmitted, notify }) {
    const [method, setMethod] = useState('bKash');
    const [fromNumber, setFromNumber] = useState('');
    const [trxId, setTrxId] = useState('');
    const [errors, setErrors] = useState({});
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [busy, setBusy] = useState(false);

    const sendTo = method === 'Nagad'
        ? (paymentNumbers.Nagad || '01911-000000')
        : (paymentNumbers.bKash || '01711-000000');

    const copyNumber = async () => {
        try {
            await navigator.clipboard.writeText(sendTo);
        } catch {
            const ta = document.createElement('textarea');
            ta.value = sendTo;
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); } catch { /* ignore */ }
            ta.remove();
        }
        notify?.(t('Copied'));
    };

    const validateAndAsk = () => {
        const nextErr = {};
        if (!isValidBdPhone(fromNumber)) {
            nextErr.from_number = t('Enter a valid 11 digit number');
        }
        if (trxId.trim().length < 6) {
            nextErr.trx_id = t('Enter the transaction ID');
        }
        setErrors(nextErr);
        if (Object.keys(nextErr).length === 0) {
            setConfirmOpen(true);
        }
    };

    const submit = () => {
        setBusy(true);
        router.post(
            '/call-center/payments',
            {
                kind,
                method,
                from_number: normalizeBdPhone(fromNumber),
                trx_id: trxId.trim().toUpperCase(),
                ...payload,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setConfirmOpen(false);
                    setFromNumber('');
                    setTrxId('');
                    setErrors({});
                    onSubmitted?.();
                },
                onError: (serverErrors) => {
                    setConfirmOpen(false);
                    setErrors(serverErrors || {});
                },
                onFinish: () => setBusy(false),
            }
        );
    };

    return (
        <div className="cc2-paybox">
            <div className="cc2-row cc2-spb">
                <b>{t('Make payment')}: {title}</b>
                <span className="cc2-b6">{money(amount)}</span>
            </div>

            <p className="cc2-sm cc2-mut" style={{ marginTop: 6 }}>
                {t('Send money to')}: <b style={{ color: 'var(--cc-fg)' }}>{sendTo}</b>{' '}
                <button type="button" className="cc2-link cc2-sm" onClick={copyNumber}>
                    <Icon name="copy" size={13} /> {t('Copy')}
                </button>
            </p>

            <div className="cc2-seg" style={{ marginTop: 10 }} role="group" aria-label={t('Payment method')}>
                <button
                    type="button"
                    className={method === 'bKash' ? 'on' : ''}
                    onClick={() => setMethod('bKash')}
                >
                    bKash
                </button>
                <button
                    type="button"
                    className={method === 'Nagad' ? 'on' : ''}
                    onClick={() => setMethod('Nagad')}
                >
                    Nagad
                </button>
            </div>

            <label className="cc2-f" htmlFor={`pay-from-${kind}`}>{t('Your sending number')}</label>
            <input
                id={`pay-from-${kind}`}
                className="cc2-inp"
                type="tel"
                inputMode="tel"
                value={fromNumber}
                onChange={(e) => {
                    setFromNumber(e.target.value);
                    if (errors.from_number) setErrors((p) => ({ ...p, from_number: null }));
                }}
                placeholder="01XXXXXXXXX"
                aria-invalid={!!errors.from_number}
            />
            {errors.from_number ? <div className="cc2-err" role="alert">{errors.from_number}</div> : null}

            <label className="cc2-f" htmlFor={`pay-trx-${kind}`}>
                {t('Transaction ID')}{' '}
                <HelpTip text={t('The code in the SMS after you send money.')} />
            </label>
            <input
                id={`pay-trx-${kind}`}
                className="cc2-inp"
                type="text"
                autoCapitalize="characters"
                value={trxId}
                onChange={(e) => {
                    setTrxId(e.target.value);
                    if (errors.trx_id) setErrors((p) => ({ ...p, trx_id: null }));
                }}
                placeholder="8K4M2P9X1Q"
                aria-invalid={!!errors.trx_id}
            />
            {errors.trx_id ? <div className="cc2-err" role="alert">{errors.trx_id}</div> : null}

            <div className="cc2-row" style={{ marginTop: 16 }}>
                <button type="button" className="cc2-btn lg" disabled={busy} onClick={validateAndAsk}>
                    {t('Submit payment')}
                </button>
                {onCancel ? (
                    <button type="button" className="cc2-btn out" disabled={busy} onClick={onCancel}>
                        {t('Cancel')}
                    </button>
                ) : null}
            </div>

            {confirmOpen ? (
                <ConfirmDialog
                    title={t('Submit payment?')}
                    confirmLabel={t('Yes, submit')}
                    busy={busy}
                    onCancel={() => setConfirmOpen(false)}
                    onConfirm={submit}
                    body={(
                        <>
                            {t('You are paying')} <b>{money(amount)}</b> {t('for')}: {title}
                            <br />
                            <span className="cc2-xs">{method} · {normalizeBdPhone(fromNumber)} · {trxId.trim().toUpperCase()}</span>
                        </>
                    )}
                />
            ) : null}
        </div>
    );
}
