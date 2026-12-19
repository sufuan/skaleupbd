import { CheckCircle2, TrendingDown } from 'lucide-react';
import { t } from '@/lib/i18n';
import { calculateSmsMetrics } from '@/lib/step10Modules';

export const fmt = (n) => '৳' + Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 2 });
export const fmtNum = (n) => Number(n || 0).toLocaleString('en-IN');

export function Verdict({ profit }) {
    return Number(profit) > 0 ? (
        <span className="hrm-chip green">
            <CheckCircle2 size={12} strokeWidth={2.2} /> {t('Profit made')}
        </span>
    ) : (
        <span className="hrm-chip amber">
            <TrendingDown size={12} strokeWidth={2.2} /> {t('Not much profit - next time send to a smaller audience')}
        </span>
    );
}

/** SMS parts, mirroring SmsService::parts (GSM 160/153, Unicode 70/67). */
export function smsParts(body) {
    return calculateSmsMetrics(body).parts;
}
