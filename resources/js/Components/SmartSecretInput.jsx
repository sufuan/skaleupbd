import { useEffect, useState } from 'react';
import { Eye, EyeOff, Lock, RotateCcw } from 'lucide-react';
import { t } from '@/lib/i18n';

/**
 * Unified Smart Secret Input (Step 3).
 *
 * When `saved` is true and the user has not typed a replacement value yet,
 * renders a clean shadcn-style masked value (`••••••••9f8b` when `last4` is
 * present) right inside the input box. Clicking "Replace" or focusing to type
 * switches smoothly into a fresh password input; leaving it untouched sends ""
 * so the backend preserves the existing encrypted secret.
 */
export default function SmartSecretInput({
    value = '',
    onChange,
    saved = false,
    last4 = null,
    placeholder = '',
    disabled = false,
    id,
    name,
    className = 'inp',
    style,
    ariaLabel,
}) {
    const [editing, setEditing] = useState(!saved);
    const [revealed, setRevealed] = useState(false);

    useEffect(() => {
        if (saved && String(value || '') === '') {
            setEditing(false);
            setRevealed(false);
        }
    }, [saved, value]);

    const showingMask = Boolean(saved) && !editing && String(value || '') === '';
    const maskedDisplay = last4 ? `••••••••${String(last4).slice(-4)}` : '••••••••••••';

    const startReplace = () => {
        if (disabled) return;
        setEditing(true);
        if (onChange) onChange('');
    };

    const cancelReplace = () => {
        setEditing(false);
        setRevealed(false);
        if (onChange) onChange('');
    };

    if (showingMask) {
        return (
            <div className="sx-secret-wrap" style={style}>
                <div
                    className="sx-secret-mask"
                    role="button"
                    tabIndex={disabled ? -1 : 0}
                    onClick={startReplace}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            startReplace();
                        }
                    }}
                >
                    <Lock size={13} className="sx-secret-ic" aria-hidden="true" />
                    <span className="sx-secret-dots">{maskedDisplay}</span>
                    <span className="sx-secret-saved">{t('Saved')}</span>
                </div>
                {!disabled && (
                    <button type="button" className="btn sx-secret-btn" onClick={startReplace}>
                        {t('Replace')}
                    </button>
                )}
            </div>
        );
    }

    return (
        <div className="sx-secret-wrap" style={style}>
            <div className="sx-secret-input-box">
                <input
                    id={id}
                    name={name}
                    className={className}
                    type={revealed ? 'text' : 'password'}
                    autoComplete="new-password"
                    disabled={disabled}
                    value={value}
                    aria-label={ariaLabel}
                    placeholder={placeholder || (saved ? t('Leave blank to keep saved secret') : '')}
                    onChange={(e) => onChange && onChange(e.target.value)}
                />
                {String(value || '').length > 0 && (
                    <button
                        type="button"
                        className="sx-secret-eye"
                        aria-label={revealed ? t('Hide value') : t('Show value')}
                        onClick={() => setRevealed((v) => !v)}
                    >
                        {revealed ? <EyeOff size={14} aria-hidden="true" /> : <Eye size={14} aria-hidden="true" />}
                    </button>
                )}
            </div>
            {saved && !disabled && (
                <button
                    type="button"
                    className="btn sx-secret-btn"
                    title={t('Keep saved secret')}
                    onClick={cancelReplace}
                >
                    <RotateCcw size={13} aria-hidden="true" />
                    <span>{t('Keep')}</span>
                </button>
            )}
        </div>
    );
}
