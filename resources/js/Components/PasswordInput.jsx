import { forwardRef, useState } from 'react';
import { Eye, EyeOff } from 'lucide-react';
import { t } from '@/lib/i18n';

/**
 * Reusable password / secret input with a clean Eye / EyeOff visibility toggle.
 * Preserves any caller className, style, ref, and input props without changing layout.
 */
const PasswordInput = forwardRef(function PasswordInput(
    { className = '', style, wrapperClassName = '', wrapperStyle, ...props },
    ref,
) {
    const [visible, setVisible] = useState(false);

    return (
        <div
            className={wrapperClassName}
            style={{ position: 'relative', display: 'flex', alignItems: 'center', width: '100%', ...wrapperStyle }}
        >
            <input
                {...props}
                ref={ref}
                type={visible ? 'text' : 'password'}
                className={className}
                style={{ width: '100%', paddingRight: 38, ...style }}
            />
            <button
                type="button"
                onClick={() => setVisible((v) => !v)}
                aria-label={visible ? t('Hide password') : t('Show password')}
                title={visible ? t('Hide password') : t('Show password')}
                style={{
                    position: 'absolute',
                    right: 8,
                    top: '50%',
                    transform: 'translateY(-50%)',
                    display: 'inline-flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    width: 28,
                    height: 28,
                    borderRadius: 6,
                    border: 'none',
                    background: 'transparent',
                    color: 'var(--mut, #6b7280)',
                    cursor: 'pointer',
                    padding: 0,
                }}
            >
                {visible ? <EyeOff size={16} aria-hidden="true" /> : <Eye size={16} aria-hidden="true" />}
            </button>
        </div>
    );
});

export default PasswordInput;
