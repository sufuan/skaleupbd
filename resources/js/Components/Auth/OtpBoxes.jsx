import { useRef } from 'react';
import { getOtpSlots, normalizeOtpCode } from '@/lib/finalStepModules';
import { t } from '@/lib/i18n';

/**
 * Large 6-box OTP digit input synced to a single hidden <input name="code">
 * so existing form contracts work without change.
 */
export default function OtpBoxes({ value = '', onChange, length = 6, idPrefix = 'otp', autoFocus = true }) {
    const refs = useRef([]);
    const slots = getOtpSlots(value, length);
    const clean = normalizeOtpCode(value, length);

    const focusAt = (idx) => {
        const clamped = Math.max(0, Math.min(length - 1, idx));
        refs.current[clamped]?.focus();
    };

    const handleChange = (idx, raw) => {
        const digits = normalizeOtpCode(raw, length);
        if (!digits) {
            const nextArr = [...slots];
            nextArr[idx] = '';
            onChange(nextArr.join(''));
            return;
        }
        if (digits.length > 1) {
            onChange(digits.slice(0, length));
            focusAt(Math.min(digits.length, length - 1));
            return;
        }
        const nextArr = [...slots];
        nextArr[idx] = digits;
        const nextVal = nextArr.join('');
        onChange(nextVal);
        if (idx < length - 1) focusAt(idx + 1);
    };

    const handleKeyDown = (idx, e) => {
        if (e.key === 'Backspace') {
            if (slots[idx]) {
                e.preventDefault();
                const nextArr = [...slots];
                nextArr[idx] = '';
                onChange(nextArr.join(''));
            } else if (idx > 0) {
                e.preventDefault();
                const nextArr = [...slots];
                nextArr[idx - 1] = '';
                onChange(nextArr.join(''));
                focusAt(idx - 1);
            }
        } else if (e.key === 'ArrowLeft' && idx > 0) {
            e.preventDefault();
            focusAt(idx - 1);
        } else if (e.key === 'ArrowRight' && idx < length - 1) {
            e.preventDefault();
            focusAt(idx + 1);
        }
    };

    const handlePaste = (e) => {
        const pasted = normalizeOtpCode(e.clipboardData?.getData('text') || '', length);
        if (!pasted) return;
        e.preventDefault();
        onChange(pasted);
        focusAt(Math.min(pasted.length, length - 1));
    };

    return (
        <div>
            <input type="hidden" name="code" value={clean} />
            <div className="sn-otp-grid" role="group" aria-label={t('6-digit code')}>
                {slots.map((digit, idx) => (
                    <input
                        key={idx}
                        ref={(el) => { refs.current[idx] = el; }}
                        id={idx === 0 ? `${idPrefix}` : `${idPrefix}-${idx}`}
                        type="text"
                        inputMode="numeric"
                        autoComplete={idx === 0 ? 'one-time-code' : 'off'}
                        maxLength={length}
                        autoFocus={autoFocus && idx === 0}
                        aria-label={`${t('Digit')} ${idx + 1}`}
                        className={`sn-otp-box${digit ? ' filled' : ''}`}
                        value={digit}
                        onChange={(e) => handleChange(idx, e.target.value)}
                        onKeyDown={(e) => handleKeyDown(idx, e)}
                        onPaste={handlePaste}
                    />
                ))}
            </div>
        </div>
    );
}
