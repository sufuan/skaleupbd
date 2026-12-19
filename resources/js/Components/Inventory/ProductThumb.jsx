import { useState } from 'react';
import { Package } from 'lucide-react';

export function resolveImgSrc(src) {
    if (!src) return '';
    const s = String(src).trim();
    if (!s) return '';
    if (s.startsWith('http://') || s.startsWith('https://') || s.startsWith('/') || s.startsWith('data:') || s.startsWith('blob:')) {
        return s;
    }
    return '/storage/' + s;
}

export default function ProductThumb({ src, alt = '', size = 42, className = '', statusTone = null }) {
    const [failed, setFailed] = useState(false);
    const resolved = resolveImgSrc(src);

    return (
        <div
            className={`inv-thumb ${statusTone ? `is-${statusTone}` : ''} ${className}`}
            style={{ width: size, height: size }}
        >
            {resolved && !failed ? (
                <img
                    src={resolved}
                    alt={alt}
                    loading="lazy"
                    onError={() => setFailed(true)}
                />
            ) : (
                <span className="inv-thumb-empty" aria-hidden="true">
                    <Package size={Math.max(15, Math.round(size * 0.44))} strokeWidth={1.8} />
                </span>
            )}
            {statusTone === 'bad' && <span className="inv-thumb-dot is-bad" aria-hidden="true" />}
            {statusTone === 'warn' && <span className="inv-thumb-dot is-warn" aria-hidden="true" />}
        </div>
    );
}
