import { useEffect, useMemo, useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowRight,
    Check,
    CheckCircle2,
    Clock,
    Coins,
    Copy,
    ExternalLink,
    FileText,
    Info,
    Lock,
    MessageSquare,
    Package,
    PhoneCall,
    Printer,
    Receipt,
    Send,
    ShieldAlert,
    Sparkles,
    Wallet,
    XCircle,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import '@/../css/finance-ui.css';
import { Alert, AlertDescription, AlertTitle } from '@/Components/shadcn/alert';
import { Badge } from '@/Components/shadcn/badge';
import { Button } from '@/Components/shadcn/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/Components/shadcn/dialog';
import { Input } from '@/Components/shadcn/input';
import { Label } from '@/Components/shadcn/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/Components/shadcn/table';
import { Tabs, TabsList, TabsTrigger } from '@/Components/shadcn/tabs';
import { t } from '@/lib/i18n';
import { tk, toLocaleDigits } from '@/lib/money';
import {
    computeDaysLeft,
    computePackTotal,
    normalizeLedgerKind,
    validateManualClaimSubmission,
} from '@/lib/step11Modules';

const fmtNum = (n) => toLocaleDigits(Number(n || 0).toLocaleString('en-IN'));

const KIND_META = {
    purchase: { label: 'Pack purchase', variant: 'success' },
    deduct: { label: 'Order', variant: 'secondary' },
    reset: { label: 'Cycle reset', variant: 'warning' },
    refund: { label: 'Refund', variant: 'destructive' },
    manual_credit: { label: 'Manual credit', variant: 'success' },
    adjust: { label: 'Adjustment', variant: 'secondary' },
};

const CLAIM_META = {
    pending_payment: { label: 'Waiting for your payment', variant: 'warning', Icon: Clock },
    pending_review: { label: 'Waiting for confirmation', variant: 'default', Icon: Clock },
    approved: { label: 'Approved', variant: 'success', Icon: CheckCircle2 },
    rejected: { label: 'Not approved', variant: 'destructive', Icon: XCircle },
};

const METHOD_LABEL_MAP = {
    bkash: 'bKash',
    nagad: 'Nagad',
    rocket: 'Rocket',
    bank: 'Bank',
};

function normalizeMethodOption(raw) {
    const val = String(raw || '').trim();
    if (!val) return null;
    const key = val.toLowerCase();
    return {
        value: METHOD_LABEL_MAP[key] || val,
        label: METHOD_LABEL_MAP[key] || val,
    };
}

function ClaimBreakdown({ claim }) {
    return (
        <div className="rounded-xl border border-border bg-muted/40 p-3.5 space-y-2 text-sm">
            <div className="flex items-center justify-between gap-3">
                <span className="text-muted-foreground">
                    {claim.pack_name} ({fmtNum(claim.pack_credits)} {t('points')})
                </span>
                <span className="font-semibold tabular-nums text-foreground">{tk(claim.amount_bdt)}</span>
            </div>
            {Number(claim.onboarding_fee_bdt) > 0 && (
                <div className="flex items-center justify-between gap-3">
                    <span className="text-muted-foreground">{t('Onboarding fee (one-time)')}</span>
                    <span className="font-semibold tabular-nums text-foreground">{tk(claim.onboarding_fee_bdt)}</span>
                </div>
            )}
            <div className="flex items-center justify-between gap-3 border-t border-border pt-2 text-base font-bold text-foreground">
                <span>{t('Total to pay')}</span>
                <span className="tabular-nums text-primary">{tk(claim.total_bdt)}</span>
            </div>
        </div>
    );
}

function CopyNumberRow({ item }) {
    const [copied, setCopied] = useState(false);

    const copy = async () => {
        try {
            if (navigator.clipboard?.writeText) {
                await navigator.clipboard.writeText(String(item.number || ''));
            }
            setCopied(true);
            setTimeout(() => setCopied(false), 1800);
        } catch {
            setCopied(false);
        }
    };

    return (
        <div className="flex items-center justify-between gap-2 rounded-lg border border-border bg-card px-3 py-2">
            <div className="min-w-0 flex items-center gap-2 flex-wrap">
                <span className="text-xs font-semibold text-foreground">{item.label}</span>
                <code className="rounded bg-muted px-2 py-0.5 text-xs font-mono font-semibold text-primary tabular-nums">
                    {item.number}
                </code>
            </div>
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={copy}
                aria-label={`${t('Copy')} ${item.label}`}
                className="shrink-0"
            >
                {copied ? <Check className="h-3.5 w-3.5 text-emerald-600" /> : <Copy className="h-3.5 w-3.5" />}
                <span>{copied ? t('Copied') : t('Copy')}</span>
            </Button>
        </div>
    );
}

function PendingClaimCard({ claim, paymentInstructions, platformPayment }) {
    const methodOptions = useMemo(() => {
        const list = Array.isArray(platformPayment) ? platformPayment : [];
        const mapped = list
            .map((p) => normalizeMethodOption(p.method || p.label))
            .filter(Boolean);
        if (mapped.length === 0) {
            return [
                { value: 'bKash', label: 'bKash' },
                { value: 'Nagad', label: 'Nagad' },
            ];
        }
        const seen = new Set();
        return mapped.filter((item) => {
            if (seen.has(item.value)) return false;
            seen.add(item.value);
            return true;
        });
    }, [platformPayment]);

    const form = useForm({
        method: methodOptions[0]?.value || 'bKash',
        sender_number: '',
        trx_id: '',
    });
    const [localErrors, setLocalErrors] = useState({});

    useEffect(() => {
        const validValues = methodOptions.map((m) => m.value);
        if (validValues.length > 0 && !validValues.includes(form.data.method)) {
            form.setData('method', validValues[0]);
        }
    }, [methodOptions]);

    const submit = (e) => {
        e.preventDefault();
        const check = validateManualClaimSubmission(form.data);
        if (!check.ok) {
            setLocalErrors(check.errors);
            return;
        }
        setLocalErrors({});
        form.post(`/billing/claims/${claim.id}/submit`, { preserveScroll: true });
    };

    if (claim.status === 'pending_review') {
        return (
            <Card className="border-primary/30 bg-secondary/20" aria-live="polite">
                <CardHeader className="pb-3">
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex items-start gap-3">
                            <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary">
                                <Clock className="h-5 w-5" />
                            </div>
                            <div>
                                <CardTitle>{t('Payment submitted, waiting for confirmation')}</CardTitle>
                                <CardDescription className="mt-0.5">
                                    {t('We verify payments manually and add your points as soon as our team confirms.')}
                                </CardDescription>
                            </div>
                        </div>
                        <Badge variant="default">{t('Waiting for confirmation')}</Badge>
                    </div>
                </CardHeader>
                <CardContent className="grid grid-cols-1 gap-4 md:grid-cols-2">
                    <ClaimBreakdown claim={claim} />
                    <div className="rounded-xl border border-border bg-card p-3.5 space-y-2.5 text-sm">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                                {t('Submitted payment details')}
                            </span>
                            <Badge variant="secondary" className="gap-1 text-[11px]">
                                <Lock className="h-3 w-3" />
                                <span>{t('Locked')}</span>
                            </Badge>
                        </div>
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-muted-foreground">{t('Payment method')}</span>
                            <span className="font-semibold text-foreground">{claim.method || '-'}</span>
                        </div>
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-muted-foreground">{t('Sender number')}</span>
                            <span className="font-semibold tabular-nums text-foreground">{claim.sender_number || '-'}</span>
                        </div>
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-muted-foreground">{t('Transaction ID (TrxID)')}</span>
                            <code className="rounded bg-muted px-2 py-0.5 text-xs font-mono font-semibold text-foreground">
                                {claim.trx_id || '-'}
                            </code>
                        </div>
                        <p className="border-t border-border pt-2 text-xs text-muted-foreground leading-relaxed">
                            {t('Your TrxID has been submitted and locked for review. Contact support if you need help.')}
                        </p>
                    </div>
                </CardContent>
            </Card>
        );
    }

    return (
        <Card className="border-amber-500/40 bg-card shadow-sm" aria-live="polite">
            <CardHeader className="border-b border-border pb-4">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex items-start gap-3">
                        <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl fin-warn-bg">
                            <Wallet className="h-5 w-5" />
                        </div>
                        <div>
                            <CardTitle>{t('Complete your pending payment')}</CardTitle>
                            <CardDescription className="mt-0.5">
                                {t('Send the exact total below via bKash, Nagad, or Bank and submit your TrxID so our team can approve and credit your points.')}
                            </CardDescription>
                        </div>
                    </div>
                    <Badge variant="warning">{t('Waiting for your payment')}</Badge>
                </div>
            </CardHeader>

            <CardContent className="pt-5 grid grid-cols-1 gap-5 lg:grid-cols-2">
                <div className="space-y-4">
                    <div className="flex items-center gap-2 text-sm font-semibold text-foreground">
                        <span className="flex h-6 w-6 items-center justify-center rounded-full bg-primary text-primary-foreground text-xs font-bold">
                            {toLocaleDigits(1)}
                        </span>
                        <span>{t('Amount & payment numbers')}</span>
                    </div>

                    <ClaimBreakdown claim={claim} />

                    {Array.isArray(platformPayment) && platformPayment.length > 0 && (
                        <div className="space-y-2">
                            <div className="text-xs font-semibold text-muted-foreground">
                                {t('Pay to these numbers (Personal)')}
                            </div>
                            <div className="space-y-2">
                                {platformPayment.map((n) => (
                                    <CopyNumberRow key={n.method || n.label} item={n} />
                                ))}
                            </div>
                        </div>
                    )}

                    {paymentInstructions ? (
                        <div className="rounded-lg border border-border bg-muted/40 px-3 py-2.5 text-xs text-muted-foreground leading-relaxed whitespace-pre-line">
                            {paymentInstructions}
                        </div>
                    ) : null}

                    <div className="rounded-xl border border-primary/20 bg-secondary/40 p-3.5 text-xs text-muted-foreground leading-relaxed">
                        {t('Send the amount manually to the number above and submit your TrxID on the right. Platform Admin will review and approve your request so the balance is credited to your account.')}
                    </div>
                </div>

                <form onSubmit={submit} className="rounded-xl border border-border bg-muted/20 p-4 space-y-4" noValidate>
                    <div className="flex items-center gap-2 text-sm font-semibold text-foreground">
                        <span className="flex h-6 w-6 items-center justify-center rounded-full bg-primary text-primary-foreground text-xs font-bold">
                            {toLocaleDigits(2)}
                        </span>
                        <span>{t('Submit your manual payment TrxID')}</span>
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="bill-method">{t('Payment method')}</Label>
                        <select
                            id="bill-method"
                            value={form.data.method}
                            onChange={(e) => {
                                form.setData('method', e.target.value);
                                setLocalErrors((p) => ({ ...p, method: '' }));
                            }}
                            className="flex h-10 w-full rounded-lg border border-input bg-card px-3 py-2 text-sm text-foreground shadow-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                        >
                            {methodOptions.map((m) => (
                                <option key={m.value} value={m.value}>
                                    {t(m.label)}
                                </option>
                            ))}
                        </select>
                        {(localErrors.method || form.errors.method) && (
                            <p className="text-xs text-destructive">{t(localErrors.method || form.errors.method)}</p>
                        )}
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="bill-sender">{t('Your mobile number (the one you paid from)')}</Label>
                        <Input
                            id="bill-sender"
                            type="tel"
                            inputMode="numeric"
                            value={form.data.sender_number}
                            onChange={(e) => {
                                form.setData('sender_number', e.target.value);
                                setLocalErrors((p) => ({ ...p, sender_number: '' }));
                            }}
                            placeholder="01XXXXXXXXX"
                            required
                        />
                        {(localErrors.sender_number || form.errors.sender_number) && (
                            <p className="text-xs text-destructive">
                                {t(localErrors.sender_number || form.errors.sender_number)}
                            </p>
                        )}
                    </div>

                    <div className="space-y-1.5">
                        <Label htmlFor="bill-trx">{t('Transaction ID (TrxID)')}</Label>
                        <Input
                            id="bill-trx"
                            type="text"
                            value={form.data.trx_id}
                            onChange={(e) => {
                                form.setData('trx_id', e.target.value);
                                setLocalErrors((p) => ({ ...p, trx_id: '' }));
                            }}
                            placeholder="e.g. BK8X94M2Q1"
                            required
                        />
                        {(localErrors.trx_id || form.errors.trx_id) && (
                            <p className="text-xs text-destructive">{t(localErrors.trx_id || form.errors.trx_id)}</p>
                        )}
                    </div>

                    <Button type="submit" className="w-full" disabled={form.processing}>
                        <Send className="h-4 w-4" />
                        <span>{form.processing ? t('Submitting...') : t('Submit payment details')}</span>
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

function ReceiptModal({ claim, onClose }) {
    if (!claim) return null;
    const meta = CLAIM_META[claim.status] || { label: claim.status, variant: 'secondary' };

    return (
        <Dialog open={!!claim} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="sm:max-w-md print:shadow-none print:border-0">
                <DialogHeader>
                    <div className="text-[11px] font-bold uppercase tracking-widest text-primary">SCALENOW BD</div>
                    <DialogTitle>{t('Payment Request Receipt')}</DialogTitle>
                    <DialogDescription>
                        {t('Request ID')} #{toLocaleDigits(claim.id)}
                    </DialogDescription>
                </DialogHeader>

                <div className="space-y-4 text-sm">
                    <div className="grid grid-cols-3 gap-2 rounded-xl border border-border bg-muted/40 p-3">
                        <div>
                            <div className="text-[11px] text-muted-foreground">{t('Request ID')}</div>
                            <div className="font-semibold text-foreground">#{toLocaleDigits(claim.id)}</div>
                        </div>
                        <div>
                            <div className="text-[11px] text-muted-foreground">{t('Date')}</div>
                            <div className="font-medium text-foreground text-xs">{claim.when || '-'}</div>
                        </div>
                        <div>
                            <div className="text-[11px] text-muted-foreground">{t('Status')}</div>
                            <Badge variant={meta.variant} className="mt-0.5">
                                {t(meta.label)}
                            </Badge>
                        </div>
                    </div>

                    <div className="space-y-2 rounded-xl border border-border p-3.5">
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-muted-foreground">
                                {claim.pack_name}
                                {claim.pack_credits ? ` (${fmtNum(claim.pack_credits)} ${t('points')})` : ''}
                            </span>
                            <span className="font-semibold tabular-nums">{tk(claim.amount_bdt)}</span>
                        </div>
                        {Number(claim.onboarding_fee_bdt) > 0 && (
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-muted-foreground">{t('Onboarding fee (one-time)')}</span>
                                <span className="font-semibold tabular-nums">{tk(claim.onboarding_fee_bdt)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between gap-2 border-t border-border pt-2 font-bold text-base">
                            <span>{t('Total paid')}</span>
                            <span className="tabular-nums text-primary">{tk(claim.total_bdt)}</span>
                        </div>
                    </div>

                    {(claim.method || claim.sender_number || claim.trx_id) && (
                        <div className="grid grid-cols-1 gap-1.5 rounded-xl border border-border bg-muted/20 p-3 text-xs">
                            {claim.method && (
                                <div className="flex items-center justify-between">
                                    <span className="text-muted-foreground">{t('Method')}</span>
                                    <span className="font-semibold text-foreground">{claim.method}</span>
                                </div>
                            )}
                            {claim.sender_number && (
                                <div className="flex items-center justify-between">
                                    <span className="text-muted-foreground">{t('Sender')}</span>
                                    <span className="font-semibold tabular-nums text-foreground">{claim.sender_number}</span>
                                </div>
                            )}
                            {claim.trx_id && (
                                <div className="flex items-center justify-between">
                                    <span className="text-muted-foreground">TrxID</span>
                                    <code className="rounded bg-muted px-1.5 py-0.5 font-mono text-foreground">{claim.trx_id}</code>
                                </div>
                            )}
                        </div>
                    )}

                    {claim.admin_note && (
                        <Alert variant="default">
                            <Info className="h-4 w-4 shrink-0" />
                            <AlertDescription>
                                <span className="font-semibold">{t('Team note')}:</span> {claim.admin_note}
                            </AlertDescription>
                        </Alert>
                    )}
                </div>

                <DialogFooter className="print:hidden">
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('Close')}
                    </Button>
                    <Button type="button" onClick={() => window.print()}>
                        <Printer className="h-4 w-4" />
                        <span>{t('Print receipt')}</span>
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function Index({
    balance = 0,
    pointsPerOrder = 1,
    threshold = 50,
    blocked = false,
    low = false,
    pendingApproval = false,
    rejectedApproval = false,
    pack = null,
    packs = [],
    balancesOverview = null,
    onboardingFee = 0,
    firstPurchase = true,
    paymentInstructions = '',
    platformPayment = [],
    openClaim = null,
    pastClaims = [],
    pastClaimsTotal = 0,
    preselectedPackId = null,
    ledger = { data: [], current_page: 1, last_page: 1 },
}) {
    const safePacks = Array.isArray(packs) ? packs : [];
    const safePastClaims = Array.isArray(pastClaims) ? pastClaims : [];
    const safeLedger = ledger && Array.isArray(ledger.data) ? ledger : { data: [], current_page: 1, last_page: 1 };

    const [cartPack, setCartPack] = useState(null);
    const [receiptClaim, setReceiptClaim] = useState(null);
    const [ledgerFilter, setLedgerFilter] = useState('all');

    const pages = useMemo(() => {
        const arr = [];
        for (let p = 1; p <= (safeLedger.last_page || 1); p += 1) arr.push(p);
        return arr;
    }, [safeLedger.last_page]);

    const lastRejected =
        !openClaim && safePastClaims.length > 0 && safePastClaims[0].status === 'rejected'
            ? safePastClaims[0]
            : null;

    const expiryDate = pack
        ? pack.validity_type === 'yearly_wallet'
            ? pack.wallet_expires_at
            : pack.cycle_end
        : null;
    const daysLeft = useMemo(() => computeDaysLeft(expiryDate), [expiryDate]);

    const filteredLedger = useMemo(() => {
        if (ledgerFilter === 'all') return safeLedger.data;
        return safeLedger.data.filter((row) => {
            const k = normalizeLedgerKind(row.kind);
            if (ledgerFilter === 'deduct') return k === 'deduct';
            if (ledgerFilter === 'credits') return k === 'purchase' || k === 'manual_credit' || k === 'refund';
            return true;
        });
    }, [safeLedger.data, ledgerFilter]);

    useEffect(() => {
        if (preselectedPackId && !openClaim) {
            const el = document.getElementById(`pack-row-${preselectedPackId}`);
            if (el) el.scrollIntoView({ block: 'center', behavior: 'smooth' });
        }
    }, [preselectedPackId, openClaim]);

    const buy = (packId) => router.post('/billing/claims', { pack_id: packId }, { preserveScroll: true });

    const cartTotals = cartPack
        ? computePackTotal(cartPack.price_bdt, onboardingFee, firstPurchase)
        : { packPrice: 0, onboardingFee: 0, total: 0 };

    const balanceState = blocked || Number(balance) <= 0 ? 'zero' : low ? 'low' : 'healthy';

    const scrollToPacks = () => {
        document.getElementById('billing-packs')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    const pointRuleText =
        Number(pointsPerOrder) === 1
            ? t('1 point is deducted per new unique order. Cancelled or returned orders do not refund points.')
            : `${toLocaleDigits(pointsPerOrder)} ${t('points are deducted per new unique order. Cancelled or returned orders do not refund points.')}`;

    return (
        <AppLayout>
            <Head title={t('Points & Billing')} />

            <div className="fin-ui w-full space-y-5">
                {/* Page Header */}
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div className="min-w-0">
                        <h1 className="text-xl sm:text-2xl font-bold tracking-tight text-foreground">
                            {t('Points & Billing')}
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">{pointRuleText}</p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2 shrink-0">
                        <Button asChild variant="outline" size="sm">
                            <Link href="/pricing">
                                <span>{t('See full pricing')}</span>
                                <ExternalLink className="h-3.5 w-3.5" />
                            </Link>
                        </Button>
                        {!openClaim && (
                            <Button type="button" size="sm" onClick={scrollToPacks}>
                                <Coins className="h-4 w-4" />
                                <span>{pack ? t('Top Up / Change Pack') : t('Choose a Pack')}</span>
                            </Button>
                        )}
                    </div>
                </div>

                {/* Status Banners */}
                {pendingApproval ? (
                    <Alert variant="info">
                        <Info className="h-5 w-5 text-primary shrink-0 mt-0.5" />
                        <div>
                            <AlertTitle>{t('Your account is under review')}</AlertTitle>
                            <AlertDescription>
                                {t('You can buy a points pack now so your shop is ready to take orders the moment our team approves your account.')}
                            </AlertDescription>
                        </div>
                    </Alert>
                ) : rejectedApproval ? (
                    <Alert variant="destructive">
                        <XCircle className="h-5 w-5 shrink-0 mt-0.5" />
                        <div>
                            <AlertTitle>{t('Account not approved')}</AlertTitle>
                            <AlertDescription>
                                {t('Your shop application was not approved. Please contact Scalenow Bd support for help.')}
                            </AlertDescription>
                        </div>
                    </Alert>
                ) : blocked ? (
                    <Alert variant="destructive" className="items-center justify-between flex-col sm:flex-row gap-3">
                        <div className="flex items-start gap-3">
                            <Lock className="h-5 w-5 shrink-0 mt-0.5" />
                            <div>
                                <AlertTitle>{t('Your shop is view-only right now (0 points left).')}</AlertTitle>
                                <AlertDescription>
                                    {t('New orders and edits are paused until you top up. All your past orders, customers, and products stay completely safe.')}
                                </AlertDescription>
                            </div>
                        </div>
                        {!openClaim && (
                            <Button type="button" size="sm" onClick={scrollToPacks} className="shrink-0">
                                {t('Top Up Now')}
                            </Button>
                        )}
                    </Alert>
                ) : null}

                {!pendingApproval && !rejectedApproval && !blocked && low && (
                    <Alert variant="warning" className="items-center justify-between flex-col sm:flex-row gap-3">
                        <div className="flex items-start gap-3">
                            <AlertTriangle className="h-5 w-5 shrink-0 mt-0.5" />
                            <div>
                                <AlertTitle>{t('Points are running low.')}</AlertTitle>
                                <AlertDescription>
                                    {t('Top up soon so your orders never pause. Your warning threshold is')} {fmtNum(threshold)}{' '}
                                    {t('points')}.
                                </AlertDescription>
                            </div>
                        </div>
                        {!openClaim && (
                            <Button type="button" variant="outline" size="sm" onClick={scrollToPacks} className="shrink-0 bg-card">
                                {t('Choose a Pack')}
                            </Button>
                        )}
                    </Alert>
                )}

                {lastRejected && (
                    <Alert variant="destructive">
                        <ShieldAlert className="h-5 w-5 shrink-0 mt-0.5" />
                        <div className="space-y-1">
                            <AlertTitle>{t('Your last payment request was not approved.')}</AlertTitle>
                            {lastRejected.admin_note && (
                                <AlertDescription className="font-medium">
                                    {t('Our note')}: {lastRejected.admin_note}
                                </AlertDescription>
                            )}
                            <AlertDescription>
                                {t('Pick a pack below to start a new payment request with the correct TrxID.')}
                            </AlertDescription>
                        </div>
                    </Alert>
                )}

                {/* Hero Plum Summary Card */}
                <section className="fin-hero-plum text-white rounded-2xl p-5 sm:p-6 shadow-md">
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                        <div className="rounded-xl border border-white/15 bg-white/10 p-4 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                    {t('POINTS BALANCE')}
                                </span>
                                <span className="rounded-full bg-white/20 px-2.5 py-0.5 text-[11px] font-semibold text-white">
                                    {balanceState === 'zero'
                                        ? t('View-only block')
                                        : balanceState === 'low'
                                            ? t('Running low')
                                            : t('Active')}
                                </span>
                            </div>
                            <div className="text-3xl sm:text-4xl font-extrabold tabular-nums tracking-tight">
                                {fmtNum(balance)}
                            </div>
                            <div className="flex items-center justify-between text-xs text-white/80">
                                <span>{t('points left')}</span>
                                <span>
                                    {t('Warning at')} {fmtNum(threshold)}
                                </span>
                            </div>
                        </div>

                        <div className="rounded-xl border border-white/15 bg-white/10 p-4 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                    {t('CURRENT PACK')}
                                </span>
                                {daysLeft !== null && (
                                    <span className="inline-flex items-center gap-1 rounded-full bg-white/20 px-2.5 py-0.5 text-[11px] font-semibold text-white">
                                        <Clock className="h-3 w-3" />
                                        <span>
                                            {toLocaleDigits(daysLeft)} {daysLeft === 1 ? t('day left') : t('days left')}
                                        </span>
                                    </span>
                                )}
                            </div>
                            <div className="text-xl font-bold tracking-tight">
                                {pack ? pack.name : t('No pack yet')}
                            </div>
                            <div className="text-xs text-white/85 space-y-1">
                                {pack && (pack.validity_type === 'monthly' || pack.validity_type === 'custom') && pack.cycle_end ? (
                                    <div>
                                        {t('Points reset on')} {toLocaleDigits(pack.cycle_end)}
                                    </div>
                                ) : null}
                                {pack && pack.validity_type === 'yearly_wallet' && pack.wallet_expires_at ? (
                                    <div>
                                        {t('Wallet valid until')} {toLocaleDigits(pack.wallet_expires_at)}
                                    </div>
                                ) : null}
                                {!pack && Number(balance) <= 0 ? <div>{t('Buy a pack below to start taking orders')}</div> : null}
                                {!pack && Number(balance) > 0 ? <div>{t('Points added by the Scalenow Bd team')}</div> : null}
                                {pack && ((pack.feature_labels && pack.feature_labels.length > 0) || (pack.custom_features && pack.custom_features.length > 0)) && (
                                    <div className="inline-flex items-center gap-1.5 text-white/90 pt-0.5">
                                        <Sparkles className="h-3.5 w-3.5 shrink-0" />
                                        <span className="line-clamp-2">
                                            {[...(pack.feature_labels || []), ...(pack.custom_features || [])].join(', ')}
                                        </span>
                                    </div>
                                )}
                            </div>
                        </div>

                        <div className="rounded-xl border border-white/15 bg-white/10 p-4 flex flex-col justify-between gap-2">
                            <div className="flex items-center justify-between gap-2">
                                <span className="text-[11px] font-semibold uppercase tracking-wider text-white/80">
                                    {t('POINT RULE')}
                                </span>
                                <Coins className="h-4 w-4 text-white/80" />
                            </div>
                            <div className="text-xl font-bold tracking-tight">
                                {fmtNum(pointsPerOrder)}{' '}
                                {Number(pointsPerOrder) === 1 ? t('point per order') : t('points per order')}
                            </div>
                            <div className="text-xs text-white/85 leading-relaxed">
                                {t('Counted once per unique order. Cancelled or returned orders do not refund points.')}
                            </div>
                        </div>
                    </div>
                </section>

                {/* Cross-Module Linked Balances (Points + SMS Wallet + Call Center) */}
                {balancesOverview && (
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <Card>
                            <CardContent className="p-4 flex items-center justify-between gap-3">
                                <div className="flex items-center gap-3 min-w-0">
                                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary">
                                        <MessageSquare className="h-5 w-5" />
                                    </div>
                                    <div className="min-w-0">
                                        <div className="text-xs font-medium text-muted-foreground">{t('SMS Wallet')}</div>
                                        <div className="text-lg font-bold tabular-nums text-foreground">
                                            {tk(balancesOverview.sms_bdt)}
                                        </div>
                                    </div>
                                </div>
                                <Button asChild variant="outline" size="sm" className="shrink-0">
                                    <Link href="/marketing/sms">{t('Manage SMS')}</Link>
                                </Button>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardContent className="p-4 flex items-center justify-between gap-3">
                                <div className="flex items-center gap-3 min-w-0">
                                    <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-primary">
                                        <PhoneCall className="h-5 w-5" />
                                    </div>
                                    <div className="min-w-0">
                                        <div className="text-xs font-medium text-muted-foreground">{t('Call Center Balance')}</div>
                                        {balancesOverview.call_center_enabled ? (
                                            <div className="text-lg font-bold tabular-nums text-foreground">
                                                {tk(balancesOverview.call_balance_bdt)}
                                                <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                    ({fmtNum(balancesOverview.call_minutes)} {t('min')})
                                                </span>
                                            </div>
                                        ) : (
                                            <div className="text-xs font-medium text-muted-foreground mt-0.5">
                                                {t('Available in Growth and Enterprise packs')}
                                            </div>
                                        )}
                                    </div>
                                </div>
                                <Button asChild variant="outline" size="sm" className="shrink-0">
                                    <Link href={balancesOverview.call_center_enabled ? '/call-center' : '/pricing'}>
                                        {balancesOverview.call_center_enabled ? t('Open Call Center') : t('View Packs')}
                                    </Link>
                                </Button>
                            </CardContent>
                        </Card>
                    </div>
                )}

                {/* Pending / Under Review Claim Box */}
                {openClaim && (
                    <PendingClaimCard
                        claim={openClaim}
                        paymentInstructions={paymentInstructions}
                        platformPayment={platformPayment}
                    />
                )}

                {/* Main Two-Column Grid */}
                <div className="grid grid-cols-1 gap-5 xl:grid-cols-12 items-start">
                    {/* Left: Packs + Past Claims */}
                    <div className="xl:col-span-6 space-y-5">
                        <Card id="billing-packs">
                            <CardHeader>
                                <div className="flex items-start justify-between gap-3">
                                    <div>
                                        <CardTitle>{openClaim ? t('Available packs') : t('Choose a points pack')}</CardTitle>
                                        <CardDescription className="mt-1">
                                            {t('Manual payment via bKash, Nagad, or Bank. Submit TrxID and our team approves your points.')}
                                        </CardDescription>
                                    </div>
                                    <Package className="h-5 w-5 text-primary shrink-0" />
                                </div>
                            </CardHeader>

                            <CardContent className="space-y-4">
                                <Alert variant="info">
                                    <Info className="h-4 w-4 shrink-0 text-primary" />
                                    <AlertDescription>
                                        {t('A monthly pack replaces your current points balance when approved. Leftover points do not carry over.')}
                                    </AlertDescription>
                                </Alert>

                                {!firstPurchase && Number(onboardingFee) > 0 && (
                                    <Alert variant="warning">
                                        <Sparkles className="h-4 w-4 shrink-0" />
                                        <AlertDescription>
                                            {t('A one-time onboarding fee of')} <strong>{tk(onboardingFee)}</strong>{' '}
                                            {t('applies to your first purchase.')}
                                        </AlertDescription>
                                    </Alert>
                                )}

                                <div className="space-y-3">
                                    {safePacks.map((p) => {
                                        const totals = computePackTotal(p.price_bdt, onboardingFee, firstPurchase);
                                        const isCurrent = pack && Number(pack.id) === Number(p.id);
                                        const isPreselected =
                                            preselectedPackId && Number(preselectedPackId) === Number(p.id) && !openClaim;
                                        const allFeats = [...(p.feature_labels || []), ...(p.custom_features || [])];

                                        return (
                                            <div
                                                key={p.id}
                                                id={`pack-row-${p.id}`}
                                                className={`rounded-xl border p-4 transition-colors flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between ${
                                                    isPreselected
                                                        ? 'border-primary ring-2 ring-primary/20 bg-secondary/30'
                                                        : isCurrent
                                                            ? 'border-primary/50 bg-secondary/20'
                                                            : 'border-border bg-card hover:border-primary/30'
                                                }`}
                                            >
                                                <div className="space-y-1.5 min-w-0">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span className="text-base font-bold text-foreground">{p.name}</span>
                                                        {isCurrent && <Badge variant="default">{t('Current')}</Badge>}
                                                        <Badge variant="outline">
                                                            {p.validity_type === 'custom'
                                                                ? `${t('Custom')} - ${toLocaleDigits(p.validity_days || 30)} ${t('days')}`
                                                                : p.validity_type === 'monthly'
                                                                    ? t('Monthly')
                                                                    : t('Yearly wallet')}
                                                        </Badge>
                                                    </div>

                                                    <div className="flex flex-wrap items-center gap-2 text-sm text-foreground">
                                                        <span className="font-semibold tabular-nums text-primary">
                                                            {fmtNum(p.credits)} {t('points')}
                                                        </span>
                                                        <span className="text-muted-foreground">/</span>
                                                        <span className="text-xs text-muted-foreground tabular-nums">
                                                            {tk(p.rate)} / {t('order')}
                                                        </span>
                                                    </div>

                                                    {allFeats.length > 0 && (
                                                        <div className="flex flex-wrap gap-1.5 pt-0.5">
                                                            {allFeats.map((feat, idx) => (
                                                                <span
                                                                    key={`${p.id}-f-${idx}`}
                                                                    className="inline-flex items-center gap-1 rounded-md bg-muted px-2 py-0.5 text-[11px] font-medium text-foreground"
                                                                >
                                                                    <Check className="h-3 w-3 text-primary" />
                                                                    <span>{feat}</span>
                                                                </span>
                                                            ))}
                                                        </div>
                                                    )}
                                                </div>

                                                <div className="flex sm:flex-col items-center sm:items-end justify-between gap-2 shrink-0 border-t sm:border-t-0 border-border pt-3 sm:pt-0">
                                                    <div className="sm:text-right">
                                                        <div className="text-lg font-extrabold tabular-nums text-foreground">
                                                            {tk(p.price_bdt)}
                                                        </div>
                                                        {totals.onboardingFee > 0 && (
                                                            <div className="text-[11px] text-muted-foreground tabular-nums">
                                                                {t('Total')}: <b>{tk(totals.total)}</b> ({t('incl.')}{' '}
                                                                {tk(totals.onboardingFee)})
                                                            </div>
                                                        )}
                                                    </div>
                                                    {!openClaim && (
                                                        <Button type="button" size="sm" onClick={() => setCartPack(p)}>
                                                            {t('Buy')}
                                                        </Button>
                                                    )}
                                                </div>
                                            </div>
                                        );
                                    })}

                                    {safePacks.length === 0 && (
                                        <div className="rounded-xl border border-dashed border-border p-8 text-center text-muted-foreground space-y-2">
                                            <Package className="mx-auto h-6 w-6 opacity-60" />
                                            <p className="text-sm">{t('No packs are on sale right now.')}</p>
                                        </div>
                                    )}
                                </div>

                                {openClaim && (
                                    <Alert variant="info">
                                        <Info className="h-4 w-4 shrink-0 text-primary" />
                                        <AlertDescription>
                                            {t('You already have a payment request in progress. Finish it above before starting another.')}
                                        </AlertDescription>
                                    </Alert>
                                )}

                                {!openClaim && Array.isArray(platformPayment) && platformPayment.length > 0 && (
                                    <div className="rounded-xl border border-border bg-muted/30 p-3.5 space-y-2.5">
                                        <div className="text-xs font-semibold text-muted-foreground">
                                            {t('Pay to these numbers (Personal)')}
                                        </div>
                                        <div className="space-y-2">
                                            {platformPayment.map((n) => (
                                                <CopyNumberRow key={n.method || n.label} item={n} />
                                            ))}
                                        </div>
                                        {paymentInstructions ? (
                                            <p className="text-xs text-muted-foreground leading-relaxed whitespace-pre-line">
                                                {paymentInstructions}
                                            </p>
                                        ) : null}
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        {safePastClaims.length > 0 && (
                            <Card>
                                <CardHeader>
                                    <div className="flex items-start justify-between gap-3">
                                        <div>
                                            <CardTitle>{t('Your payment requests')}</CardTitle>
                                            <CardDescription className="mt-1">
                                                {t('Manual top-up history and team approval status.')}
                                            </CardDescription>
                                        </div>
                                        <Receipt className="h-5 w-5 text-primary shrink-0" />
                                    </div>
                                </CardHeader>

                                <CardContent className="space-y-2.5">
                                    {safePastClaims.map((c) => {
                                        const meta = CLAIM_META[c.status] || {
                                            label: c.status,
                                            variant: 'secondary',
                                            Icon: FileText,
                                        };
                                        return (
                                            <div
                                                key={c.id}
                                                className="rounded-xl border border-border bg-card p-3.5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between"
                                            >
                                                <div className="space-y-1 min-w-0">
                                                    <div className="flex flex-wrap items-center gap-1.5 text-sm">
                                                        <span className="font-semibold text-foreground">{c.pack_name}</span>
                                                        <span className="text-muted-foreground">-</span>
                                                        <span className="font-bold tabular-nums text-foreground">
                                                            {tk(c.total_bdt)}
                                                        </span>
                                                        {Number(c.onboarding_fee_bdt) > 0 && (
                                                            <span className="text-[11px] text-muted-foreground">
                                                                ({t('pack')} {tk(c.amount_bdt)} + {t('onboarding')}{' '}
                                                                {tk(c.onboarding_fee_bdt)})
                                                            </span>
                                                        )}
                                                    </div>
                                                    <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                                        <span>{c.when}</span>
                                                        {c.method && <span>{c.method}</span>}
                                                        {c.trx_id && (
                                                            <code className="rounded bg-muted px-1.5 py-0.5 font-mono text-[11px] text-foreground">
                                                                {c.trx_id}
                                                            </code>
                                                        )}
                                                    </div>
                                                    {c.status === 'rejected' && c.admin_note && (
                                                        <div className="text-xs text-destructive pt-0.5">
                                                            <strong>{t('Reason')}:</strong> {c.admin_note}
                                                        </div>
                                                    )}
                                                </div>

                                                <div className="flex items-center justify-between sm:justify-end gap-2 shrink-0">
                                                    <Badge variant={meta.variant}>{t(meta.label)}</Badge>
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() => setReceiptClaim(c)}
                                                    >
                                                        <FileText className="h-3.5 w-3.5" />
                                                        <span>{t('Receipt')}</span>
                                                    </Button>
                                                </div>
                                            </div>
                                        );
                                    })}

                                    {pastClaimsTotal > safePastClaims.length && (
                                        <p className="pt-1 text-center text-xs text-muted-foreground">
                                            {t('Showing the latest :shown of :total payment requests', {
                                                shown: safePastClaims.length,
                                                total: pastClaimsTotal,
                                            })}
                                        </p>
                                    )}
                                </CardContent>
                            </Card>
                        )}
                    </div>

                    {/* Right: Points History */}
                    <div className="xl:col-span-6">
                        <Card>
                            <CardHeader className="gap-3">
                                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                                    <div>
                                        <CardTitle>{t('Points history')}</CardTitle>
                                        <CardDescription className="mt-1">
                                            {t('Every point deducted per order and every approved top-up.')}
                                        </CardDescription>
                                    </div>
                                    <Tabs value={ledgerFilter} onValueChange={setLedgerFilter}>
                                        <TabsList aria-label={t('Filter history')}>
                                            <TabsTrigger value="all">{t('All')}</TabsTrigger>
                                            <TabsTrigger value="deduct">{t('Orders')}</TabsTrigger>
                                            <TabsTrigger value="credits">{t('Top-ups')}</TabsTrigger>
                                        </TabsList>
                                    </Tabs>
                                </div>
                            </CardHeader>

                            <CardContent className="space-y-4">
                                {/* Desktop Table */}
                                <div className="hidden md:block rounded-xl border border-border overflow-hidden">
                                    <Table>
                                        <TableHeader>
                                            <TableRow>
                                                <TableHead>{t('When')}</TableHead>
                                                <TableHead>{t('What')}</TableHead>
                                                <TableHead className="text-right">{t('Points')}</TableHead>
                                                <TableHead className="text-right">{t('Balance')}</TableHead>
                                            </TableRow>
                                        </TableHeader>
                                        <TableBody>
                                            {filteredLedger.map((r) => {
                                                const nk = normalizeLedgerKind(r.kind);
                                                const meta = KIND_META[nk] || { label: r.kind, variant: 'secondary' };
                                                const isNeg = Number(r.amount) < 0;
                                                return (
                                                    <TableRow key={r.id}>
                                                        <TableCell className="text-xs text-muted-foreground whitespace-nowrap">
                                                            {r.when}
                                                        </TableCell>
                                                        <TableCell>
                                                            <div className="flex flex-col items-start gap-1">
                                                                <Badge variant={meta.variant}>{t(meta.label)}</Badge>
                                                                {(r.invoice || r.note) && (
                                                                    <span className="text-xs text-muted-foreground">
                                                                        {r.invoice ? `${t('Order')} ${r.invoice}` : r.note}
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </TableCell>
                                                        <TableCell
                                                            className={`text-right font-semibold tabular-nums whitespace-nowrap ${
                                                                isNeg ? 'text-destructive' : 'text-emerald-700 dark:text-emerald-400'
                                                            }`}
                                                        >
                                                            {Number(r.amount) > 0 ? '+' : ''}
                                                            {fmtNum(r.amount)}
                                                        </TableCell>
                                                        <TableCell className="text-right font-semibold tabular-nums whitespace-nowrap">
                                                            {fmtNum(r.balance_after)}
                                                        </TableCell>
                                                    </TableRow>
                                                );
                                            })}
                                            {filteredLedger.length === 0 && (
                                                <TableRow>
                                                    <TableCell colSpan={4}>
                                                        <div className="py-8 text-center text-muted-foreground space-y-2">
                                                            <Coins className="mx-auto h-6 w-6 opacity-60" />
                                                            <p className="text-sm">{t('No points activity recorded yet.')}</p>
                                                        </div>
                                                    </TableCell>
                                                </TableRow>
                                            )}
                                        </TableBody>
                                    </Table>
                                </div>

                                {/* Mobile Cards */}
                                <div className="md:hidden space-y-2.5">
                                    {filteredLedger.map((r) => {
                                        const nk = normalizeLedgerKind(r.kind);
                                        const meta = KIND_META[nk] || { label: r.kind, variant: 'secondary' };
                                        const isNeg = Number(r.amount) < 0;
                                        return (
                                            <div key={r.id} className="rounded-xl border border-border bg-card p-3 space-y-2">
                                                <div className="flex items-center justify-between gap-2">
                                                    <Badge variant={meta.variant}>{t(meta.label)}</Badge>
                                                    <span
                                                        className={`text-sm font-bold tabular-nums ${
                                                            isNeg ? 'text-destructive' : 'text-emerald-700 dark:text-emerald-400'
                                                        }`}
                                                    >
                                                        {Number(r.amount) > 0 ? '+' : ''}
                                                        {fmtNum(r.amount)} {t('pts')}
                                                    </span>
                                                </div>
                                                <div className="text-xs text-foreground">
                                                    {r.invoice ? `${t('Order')} ${r.invoice}` : r.note || '-'}
                                                </div>
                                                <div className="flex items-center justify-between text-[11px] text-muted-foreground pt-1 border-t border-border">
                                                    <span>{r.when}</span>
                                                    <span>
                                                        {t('Balance')}: <b className="text-foreground">{fmtNum(r.balance_after)}</b>
                                                    </span>
                                                </div>
                                            </div>
                                        );
                                    })}
                                    {filteredLedger.length === 0 && (
                                        <div className="rounded-xl border border-dashed border-border p-8 text-center text-muted-foreground space-y-2">
                                            <Coins className="mx-auto h-6 w-6 opacity-60" />
                                            <p className="text-sm">{t('No points activity recorded yet.')}</p>
                                        </div>
                                    )}
                                </div>

                                {safeLedger.last_page > 1 && ledgerFilter === 'all' && (
                                    <div className="flex flex-wrap items-center justify-center gap-1.5 pt-2">
                                        {pages.map((p) => (
                                            <Button
                                                key={p}
                                                type="button"
                                                size="sm"
                                                variant={p === safeLedger.current_page ? 'default' : 'outline'}
                                                onClick={() => router.get('/billing', { page: p }, { preserveScroll: true })}
                                            >
                                                {toLocaleDigits(p)}
                                            </Button>
                                        ))}
                                    </div>
                                )}
                            </CardContent>
                        </Card>
                    </div>
                </div>
            </div>

            {/* Pack Purchase Confirmation Dialog */}
            <Dialog open={!!cartPack} onOpenChange={(open) => !open && setCartPack(null)}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('Confirm your points pack')}</DialogTitle>
                        <DialogDescription>
                            {t('Review the amount, then create your manual payment request.')}
                        </DialogDescription>
                    </DialogHeader>

                    {cartPack && (
                        <div className="space-y-4">
                            <div className="rounded-xl border border-border bg-muted/40 p-3.5 space-y-2 text-sm">
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-muted-foreground">
                                        {cartPack.name} ({fmtNum(cartPack.credits)} {t('points')})
                                    </span>
                                    <span className="font-semibold tabular-nums">{tk(cartTotals.packPrice)}</span>
                                </div>
                                {cartTotals.onboardingFee > 0 && (
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="text-muted-foreground">{t('Onboarding fee (one-time)')}</span>
                                        <span className="font-semibold tabular-nums">{tk(cartTotals.onboardingFee)}</span>
                                    </div>
                                )}
                                <div className="flex items-center justify-between gap-2 border-t border-border pt-2 text-base font-bold">
                                    <span>{t('Total to pay')}</span>
                                    <span className="tabular-nums text-primary">{tk(cartTotals.total)}</span>
                                </div>
                            </div>

                            <Alert variant="info">
                                <Info className="h-4 w-4 shrink-0 text-primary" />
                                <AlertDescription>
                                    {t('No automatic charge. Next, you will see our bKash/Nagad numbers and submit your TrxID.')}
                                </AlertDescription>
                            </Alert>
                        </div>
                    )}

                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setCartPack(null)}>
                            {t('Cancel')}
                        </Button>
                        <Button
                            type="button"
                            onClick={() => {
                                if (!cartPack) return;
                                const id = cartPack.id;
                                setCartPack(null);
                                buy(id);
                            }}
                        >
                            <span>{t('Proceed to Pay')}</span>
                            <ArrowRight className="h-4 w-4" />
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Printable Receipt Dialog */}
            <ReceiptModal claim={receiptClaim} onClose={() => setReceiptClaim(null)} />
        </AppLayout>
    );
}
