import { useEffect, useState } from 'react';
import { FileDown, PackageSearch, Truck, X } from 'lucide-react';
import type { Language } from '../types/store';

interface TrackResult {
  found: boolean;
  invoice_no?: string;
  status?: string;
  created_at?: string;
  grand_total?: number;
  delivery_charge?: number;
  district?: string;
  courier?: string;
  tracking_id?: string;
  invoice_url?: string;
  items?: Array<{ name: string; variant: string; qty: number; price: number }>;
  message?: string;
}

interface Props {
  csrf: string;
  lang: Language;
  primary: string;
  onClose: () => void;
}

const fmt = (n: number) => `৳${Math.round(n).toLocaleString('en-US')}`;

export function OrderTrackModal({ csrf, lang, primary, onClose }: Props) {
  const isBn = lang === 'bn';
  const [invoiceNo, setInvoiceNo] = useState('');
  const [phone, setPhone] = useState('');
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [result, setResult] = useState<TrackResult | null>(null);

  useEffect(() => {
    const onKey = (e: KeyboardEvent) => e.key === 'Escape' && onClose();
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [onClose]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setLoading(true);
    setError('');
    setResult(null);
    try {
      const res = await fetch('/track', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-TOKEN': csrf,
        },
        body: JSON.stringify({ invoice_no: invoiceNo.trim(), phone: phone.trim() }),
      });
      const json = (await res.json().catch(() => ({}))) as TrackResult;
      if (!res.ok || !json.found) {
        setError(
          json.message ||
            (isBn
              ? 'এই ইনভয়েস ও মোবাইল নম্বরে কোনো অর্ডার পাওয়া যায়নি।'
              : 'No order found matching this invoice and phone number.')
        );
      } else {
        setResult(json);
      }
    } catch {
      setError(isBn ? 'সংযোগে সমস্যা হয়েছে, আবার চেষ্টা করুন।' : 'Network error, please try again.');
    } finally {
      setLoading(false);
    }
  };

  return (
    <div
      className="fixed inset-0 z-[100] bg-slate-950/50 flex items-end sm:items-center justify-center p-0 sm:p-4"
      role="dialog"
      aria-modal="true"
      onClick={onClose}
    >
      <div
        onClick={(e) => e.stopPropagation()}
        className="w-full sm:max-w-md bg-white rounded-t-2xl sm:rounded-2xl max-h-[90vh] overflow-y-auto shadow-2xl"
      >
        <div className="px-5 py-4 border-b border-slate-200 flex items-center justify-between">
          <div className="flex items-center gap-2">
            <PackageSearch className="w-4 h-4" style={{ color: primary }} />
            <h2 className="text-sm font-bold text-slate-900">
              {isBn ? 'অর্ডার ট্র্যাক করুন' : 'Track Your Order'}
            </h2>
          </div>
          <button
            type="button"
            onClick={onClose}
            aria-label="Close"
            className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-500 hover:bg-slate-100"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="p-5 space-y-4">
          <form onSubmit={handleSubmit} className="space-y-3">
            <div>
              <label className="block text-xs font-semibold text-slate-700 mb-1" htmlFor="tr-inv">
                {isBn ? 'ইনভয়েস নম্বর' : 'Invoice Number'}
              </label>
              <input
                id="tr-inv"
                value={invoiceNo}
                onChange={(e) => setInvoiceNo(e.target.value)}
                required
                placeholder="e.g. ORD-2612-0001"
                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 outline-none focus:border-slate-900"
              />
            </div>
            <div>
              <label className="block text-xs font-semibold text-slate-700 mb-1" htmlFor="tr-ph">
                {isBn ? 'মোবাইল নম্বর' : 'Mobile Number'}
              </label>
              <input
                id="tr-ph"
                type="tel"
                value={phone}
                onChange={(e) => setPhone(e.target.value)}
                required
                placeholder="01XXXXXXXXX"
                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-900 outline-none focus:border-slate-900"
              />
            </div>
            <button
              type="submit"
              disabled={loading}
              className="w-full py-2.5 rounded-xl text-xs font-bold text-white disabled:opacity-60"
              style={{ backgroundColor: primary }}
            >
              {loading
                ? isBn
                  ? 'খোঁজা হচ্ছে…'
                  : 'Searching…'
                : isBn
                ? 'অর্ডার স্ট্যাটাস দেখুন'
                : 'Check Order Status'}
            </button>
          </form>

          {error && (
            <p className="rounded-lg bg-rose-50 text-rose-700 text-xs font-semibold px-3 py-2.5">
              {error}
            </p>
          )}

          {result && result.found && (
            <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-3">
              <div className="flex items-center justify-between gap-2">
                <span className="text-sm font-bold text-slate-900">{result.invoice_no}</span>
                <span
                  className="px-2.5 py-1 rounded-full text-[11px] font-bold text-white"
                  style={{ backgroundColor: primary }}
                >
                  {result.status}
                </span>
              </div>
              {result.created_at && (
                <p className="text-[11px] text-slate-500">{result.created_at}</p>
              )}
              {(result.courier || result.tracking_id) && (
                <div className="flex items-center gap-2 text-xs text-slate-700 bg-white rounded-lg border border-slate-200 px-3 py-2">
                  <Truck className="w-4 h-4 shrink-0" style={{ color: primary }} />
                  <span>
                    {result.courier || 'Courier'}
                    {result.tracking_id ? ` · ${result.tracking_id}` : ''}
                  </span>
                </div>
              )}
              {result.items && result.items.length > 0 && (
                <ul className="space-y-1 text-xs text-slate-700 border-t border-slate-200 pt-2">
                  {result.items.map((it, i) => (
                    <li key={i} className="flex justify-between gap-2 tabular-nums">
                      <span className="truncate">
                        {it.name}
                        {it.variant ? ` (${it.variant})` : ''} × {it.qty}
                      </span>
                      <span className="font-semibold shrink-0">{fmt(it.price * it.qty)}</span>
                    </li>
                  ))}
                </ul>
              )}
              <div className="flex justify-between text-sm font-bold text-slate-900 border-t border-slate-200 pt-2 tabular-nums">
                <span>{isBn ? 'সর্বমোট (COD)' : 'Total (COD)'}</span>
                <span>{fmt(result.grand_total ?? 0)}</span>
              </div>
              {result.invoice_url && (
                <a
                  href={result.invoice_url}
                  target="_blank"
                  rel="noreferrer"
                  className="w-full py-2 px-3 rounded-xl border border-slate-300 bg-white text-slate-800 text-xs font-bold inline-flex items-center justify-center gap-1.5 hover:bg-slate-50 transition-colors"
                >
                  <FileDown className="w-3.5 h-3.5" />
                  <span>{isBn ? 'ইনভয়েস ডাউনলোড করুন' : 'Download Invoice'}</span>
                </a>
              )}
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
