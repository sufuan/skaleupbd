import { useMemo, useRef, useState } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Button, Card, EmptyState, PageHeader, StatCard, Tabs } from '@/Components/UI/DesignSystem';
import { fmtInt } from '@/Pages/Orders/ui';
import { t } from '@/lib/i18n';
import { toLocaleDigits } from '@/lib/money';
import {
    ArrowLeft,
    Camera,
    CheckCircle2,
    ChevronLeft,
    ChevronRight,
    CopyCheck,
    Download,
    History,
    Keyboard,
    ScanBarcode,
    Volume2,
    XCircle,
} from 'lucide-react';

const MODES = [
    ['shipping', 'Scan To Shipping'],
    ['delivery', 'Scan To Delivery'],
    ['return', 'Scan To Return'],
    ['rts', 'Scan To RTS'],
];

const RETURN_TAGS = [
    'Returned with Delivery Charge',
    'Customer Fraud',
    'Courier Fraud',
    'Parcel Check & Return Without Delivery Charge',
];

const FILTERS = ['All Status', 'Success', 'Failed', 'Duplicate'];
const VOLUMES = ['Low', 'Med', 'High'];

export default function Scan({ todayEvents = [] }) {
    const isPlatformAdmin = !!usePage().props.auth?.user?.is_platform_admin;
    const [mode, setMode] = useState('shipping');
    const [inputMode, setInputMode] = useState('keyboard');
    const [code, setCode] = useState('');
    const [manualCode, setManualCode] = useState('');
    const [returnTag, setReturnTag] = useState(RETURN_TAGS[0]);
    const [log, setLog] = useState([]);
    const [filter, setFilter] = useState('All Status');
    const [volume, setVolume] = useState('High');
    const [allBiz, setAllBiz] = useState(false);
    const [cameraNote, setCameraNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [lastResult, setLastResult] = useState(null);
    const inputRef = useRef(null);
    const manualRef = useRef(null);
    const videoRef = useRef(null);
    const audioRef = useRef(null);

    const csrf = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
    const modeLabel = MODES.find((m) => m[0] === mode)?.[1] || '';

    const beep = (kind) => {
        try {
            audioRef.current = audioRef.current || new (window.AudioContext || window.webkitAudioContext)();
            const ctx = audioRef.current;
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            gain.gain.value = volume === 'Low' ? 0.03 : volume === 'Med' ? 0.08 : 0.15;
            osc.frequency.value = kind === 'success' ? 880 : kind === 'duplicate' ? 520 : 180;
            osc.type = kind === 'failed' ? 'sawtooth' : 'sine';
            osc.connect(gain);
            gain.connect(ctx.destination);
            osc.start();
            osc.stop(ctx.currentTime + 0.15);
        } catch {
            // Audio feedback should never block scanning
        }
    };

    const applyScan = async (scanCode, scanType) => {
        const at = new Date().toLocaleTimeString('en-US', {
            hour: '2-digit',
            minute: '2-digit',
            timeZone: 'Asia/Dhaka',
        });
        setBusy(true);
        try {
            const res = await fetch('/delivery/scan', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    code: scanCode,
                    type: scanType,
                    return_tag: scanType === 'return' ? returnTag : null,
                    all_biz: isPlatformAdmin && allBiz,
                }),
            });
            const data = await res.json();
            const kind = data.ok ? 'success' : data.duplicate ? 'duplicate' : 'failed';
            beep(kind);
            setLog((l) => [{ code: scanCode, invoice: data.invoice, note: data.note, kind, at }, ...l]);
            setLastResult({ kind, note: data.note, invoice: data.invoice, code: scanCode, at });
            return data.ok;
        } catch {
            beep('failed');
            setLog((l) => [{ code: scanCode, invoice: undefined, note: 'Network error', kind: 'failed', at }, ...l]);
            setLastResult({ kind: 'failed', note: 'Network error', invoice: undefined, code: scanCode, at });
            return false;
        } finally {
            setBusy(false);
        }
    };

    const submit = async (e) => {
        e.preventDefault();
        const value = (code || inputRef.current?.value || '').trim();
        if (!value) return;
        setCode('');
        if (inputRef.current) inputRef.current.value = '';
        inputRef.current?.focus();
        await applyScan(value, mode);
    };

    const submitManual = async () => {
        const value = (manualRef.current?.value ?? manualCode).trim();
        if (!value) {
            setLastResult({ kind: 'failed', note: 'Type or scan a code first', invoice: undefined, code: '', at: '' });
            return;
        }
        setManualCode('');
        if (manualRef.current) manualRef.current.value = '';
        await applyScan(value, mode);
        inputRef.current?.focus();
    };

    const startCamera = async () => {
        setInputMode('camera');
        setCameraNote('');
        try {
            if (!('BarcodeDetector' in window)) {
                setCameraNote('This browser cannot scan with the camera — use a USB scanner or type the code.');
                return;
            }
            const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
            if (videoRef.current) {
                videoRef.current.srcObject = stream;
                videoRef.current.play();
                const detector = new window.BarcodeDetector();
                const tick = async () => {
                    if (!videoRef.current || !videoRef.current.srcObject) return;
                    try {
                        const codes = await detector.detect(videoRef.current);
                        if (codes.length) {
                            const value = codes[0].rawValue;
                            stream.getTracks().forEach((tr) => tr.stop());
                            videoRef.current.srcObject = null;
                            setInputMode('keyboard');
                            await applyScan(value, mode);
                            return;
                        }
                    } catch {
                        // continue loop
                    }
                    setTimeout(tick, 400);
                };
                tick();
            }
        } catch {
            setCameraNote('Camera could not be opened — use a USB scanner or type the code.');
        }
    };

    const session = useMemo(() => ({
        unique: new Set(log.map((l) => l.invoice || l.code)).size,
        success: log.filter((l) => l.kind === 'success').length,
        failed: log.filter((l) => l.kind === 'failed').length,
        duplicate: log.filter((l) => l.kind === 'duplicate').length,
    }), [log]);

    const allEntries = useMemo(() => [
        ...log,
        ...(todayEvents || []).map((e) => ({
            code: e.code,
            invoice: undefined,
            note: e.note || e.result,
            kind: e.result === 'success' ? 'success' : e.result === 'duplicate' ? 'duplicate' : 'failed',
            at: e.at,
        })),
    ], [log, todayEvents]);

    const shownEntries = filter === 'All Status'
        ? allEntries
        : allEntries.filter((e) => e.kind === filter.toLowerCase());

    const exportResult = () => {
        const rows = [
            ['Time', 'Code', 'Invoice', 'Result', 'Note'],
            ...allEntries.map((e) => [e.at, e.code, e.invoice || '', e.kind, (e.note || '').replaceAll(',', ';')]),
        ];
        const blob = new Blob([rows.map((r) => r.join(',')).join('\n')], { type: 'text/csv' });
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = 'scan-results.csv';
        a.click();
        URL.revokeObjectURL(a.href);
    };

    const shiftMode = (dir) => {
        const idx = MODES.findIndex((m) => m[0] === mode);
        const next = MODES[(idx + dir + MODES.length) % MODES.length];
        setMode(next[0]);
    };

    const alertTone = lastResult
        ? (lastResult.kind === 'success' ? 'is-ok' : lastResult.kind === 'duplicate' ? 'is-warn' : 'is-bad')
        : '';

    return (
        <AppLayout title={t('Logistics Scanner Console')}>
            <Head title={t('Scan To Update')} />
            <div className="dlv-pg">
                <PageHeader
                    title={t('Logistics Scanner Console')}
                    subtitle={t('Scan order barcodes or invoices to perform high-speed state changes')}
                    action={(
                        <>
                            <Link href="/delivery/parcels" className="sn-btn sn-btn-sm">
                                <ArrowLeft size={14} aria-hidden="true" />
                                <span>{t('Courier Management')}</span>
                            </Link>
                            <Button
                                variant="secondary"
                                size="sm"
                                onClick={() => document.getElementById('scanLog')?.scrollIntoView({ behavior: 'smooth' })}
                            >
                                <History size={14} aria-hidden="true" />
                                <span>{t('Scan History')}</span>
                            </Button>
                            <Button variant="primary" size="sm" onClick={exportResult}>
                                <Download size={14} aria-hidden="true" />
                                <span>{t('Export Result')}</span>
                            </Button>
                        </>
                    )}
                />

                {/* Mode Tabs + Prev/Next */}
                <div className="flex items-center gap-2 min-w-0">
                    <button
                        type="button"
                        className="sn-btn sn-btn-sm shrink-0"
                        onClick={() => shiftMode(-1)}
                        aria-label={t('Previous')}
                    >
                        <ChevronLeft size={15} aria-hidden="true" />
                    </button>
                    <div className="flex-1 min-w-0">
                        <Tabs
                            items={MODES.map(([key, label]) => ({ key, label: t(label) }))}
                            active={mode}
                            onChange={setMode}
                        />
                    </div>
                    <button
                        type="button"
                        className="sn-btn sn-btn-sm shrink-0"
                        onClick={() => shiftMode(1)}
                        aria-label={t('Next')}
                    >
                        <ChevronRight size={15} aria-hidden="true" />
                    </button>
                </div>

                {/* Main Grid */}
                <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,1fr)_310px] gap-4 items-start">
                    <div className="space-y-4 min-w-0">
                        <Card
                            title={(
                                <span className="inline-flex items-center gap-2">
                                    <ScanBarcode size={18} style={{ color: 'var(--sn-acc)' }} aria-hidden="true" />
                                    <span>{t(modeLabel)}</span>
                                </span>
                            )}
                            action={(
                                <div className="ord-mode-seg">
                                    <button
                                        type="button"
                                        className={`ord-mode-btn ${inputMode === 'keyboard' ? 'is-on' : ''}`}
                                        onClick={() => setInputMode('keyboard')}
                                    >
                                        <Keyboard size={13} aria-hidden="true" />
                                        <span>{t('Keyboard scanner')}</span>
                                    </button>
                                    <button
                                        type="button"
                                        className={`ord-mode-btn ${inputMode === 'camera' ? 'is-on' : ''}`}
                                        onClick={startCamera}
                                    >
                                        <Camera size={13} aria-hidden="true" />
                                        <span>{t('Use phone camera')}</span>
                                    </button>
                                </div>
                            )}
                        >
                            <div className="rounded-[10px] border border-[var(--line)] bg-[var(--track-bg)] p-3.5">
                                <div className="text-[12px] text-[var(--mut)] mb-2">
                                    {t('Click input to activate scanner or type manually')}
                                </div>
                                <form onSubmit={submit}>
                                    <input
                                        ref={inputRef}
                                        className="sn-input sn-mono"
                                        style={{ fontSize: 16, padding: '12px 14px' }}
                                        placeholder={t('Scan or type invoice number')}
                                        value={code}
                                        onChange={(e) => setCode(e.target.value)}
                                        autoFocus
                                    />
                                </form>
                            </div>

                            {mode === 'return' && (
                                <div className="dlv-field mt-3.5">
                                    <label>{t('Returned stock handling')}</label>
                                    <select
                                        className="sn-select"
                                        value={returnTag}
                                        onChange={(e) => setReturnTag(e.target.value)}
                                    >
                                        {RETURN_TAGS.map((x) => <option key={x} value={x}>{t(x)}</option>)}
                                    </select>
                                </div>
                            )}

                            {cameraNote && (
                                <div className="dlv-alert is-bad mt-3 text-[12.5px]">{t(cameraNote)}</div>
                            )}

                            <video
                                ref={videoRef}
                                style={{
                                    width: '100%',
                                    maxWidth: 420,
                                    borderRadius: 12,
                                    marginTop: 12,
                                    display: inputMode === 'camera' ? 'block' : 'none',
                                }}
                                muted
                                playsInline
                            />

                            <div className="flex flex-wrap items-center gap-2.5 mt-3.5">
                                <span className="text-[11.5px] font-bold tracking-wide uppercase text-[var(--mut)]">
                                    {t('Manual Override')}:
                                </span>
                                <input
                                    ref={manualRef}
                                    className="sn-input sn-mono flex-1 min-w-[180px]"
                                    placeholder={t('Enter invoice # manually...')}
                                    value={manualCode}
                                    onChange={(e) => setManualCode(e.target.value)}
                                    onInput={(e) => setManualCode(e.target.value)}
                                    onKeyDown={(e) => { if (e.key === 'Enter') submitManual(); }}
                                />
                                <Button variant="primary" disabled={busy} onClick={submitManual}>
                                    {busy ? t('Working...') : t('Submit')}
                                </Button>
                            </div>

                            {lastResult && (
                                <div role="status" className={`dlv-alert ${alertTone} mt-3.5`}>
                                    <span>
                                        {lastResult.kind === 'success'
                                            ? t('Done')
                                            : lastResult.kind === 'duplicate'
                                                ? t('Already done')
                                                : t('Failed')}
                                        {lastResult.invoice || lastResult.code ? ` — ${lastResult.invoice || lastResult.code}` : ''}:{' '}
                                        {t(lastResult.note)}
                                    </span>
                                    {lastResult.at && (
                                        <span className="sn-num text-[12px] opacity-80 shrink-0">
                                            {toLocaleDigits(lastResult.at)}
                                        </span>
                                    )}
                                </div>
                            )}
                        </Card>

                        <div className="rounded-[12px] border border-dashed border-[var(--line-strong)] bg-[var(--card)] p-4">
                            <div className="font-bold text-[13.5px] text-[var(--ink)]">
                                {t('Scanner Instructions & Shortcuts')}
                            </div>
                            <ul className="mt-2 pl-5 list-disc text-[12.5px] text-[var(--mut)] space-y-1">
                                <li>{t('For barcode hardware scanners, keep this page open and focused. No input click is necessary.')}</li>
                                <li>{t('Toggle between camera scan and keyboard scan modes using the selector buttons above.')}</li>
                                <li>{t('Change the beep volume with the Low / Med / High buttons under the summary.')}</li>
                            </ul>
                        </div>
                    </div>

                    {/* Session KPI Column */}
                    <div className="space-y-2.5">
                        <div className="text-[11px] font-bold uppercase tracking-wider text-[var(--mut)] px-0.5">
                            {t('Scan Session Summary')}
                        </div>
                        <StatCard
                            label={t('Unique Parcels')}
                            value={<span className="sn-num">{fmtInt(session.unique)}</span>}
                            icon={ScanBarcode}
                        />
                        <StatCard
                            label={t('Successful Updates')}
                            value={<span className="sn-num text-[var(--ok)]">{fmtInt(session.success)}</span>}
                            icon={CheckCircle2}
                        />
                        <StatCard
                            label={t('Failed Attempts')}
                            value={<span className="sn-num text-[var(--bad)]">{fmtInt(session.failed)}</span>}
                            icon={XCircle}
                        />
                        <StatCard
                            label={t('Duplicate / Already Updated')}
                            value={<span className="sn-num text-[var(--warn)]">{fmtInt(session.duplicate)}</span>}
                            icon={CopyCheck}
                        />
                    </div>
                </div>

                {/* Controls Strip */}
                <div className="flex flex-wrap items-center gap-2.5">
                    {isPlatformAdmin && (
                        <div className="pill-box">
                            <span className="text-[12.5px] font-semibold">{t('Search all businesses')}</span>
                            <button
                                type="button"
                                className={`switch ${allBiz ? 'on' : ''}`}
                                onClick={() => setAllBiz(!allBiz)}
                                aria-label={t('Search all businesses')}
                            />
                        </div>
                    )}

                    <div className="pill-box">
                        <Volume2 size={15} className="text-[var(--mut)]" aria-hidden="true" />
                        <div className="ord-mode-seg">
                            {VOLUMES.map((v) => (
                                <button
                                    key={v}
                                    type="button"
                                    className={`ord-mode-btn ${volume === v ? 'is-on' : ''}`}
                                    onClick={() => setVolume(v)}
                                >
                                    {t(v)}
                                </button>
                            ))}
                        </div>
                    </div>

                    <div className="pill-box sm:ml-auto">
                        <span className="text-[11px] font-bold uppercase tracking-wide text-[var(--mut)]">{t('Filter')}</span>
                        <select
                            className="sn-select"
                            style={{ width: 165 }}
                            value={filter}
                            onChange={(e) => setFilter(e.target.value)}
                        >
                            {FILTERS.map((f) => <option key={f} value={f}>{t(f)}</option>)}
                        </select>
                    </div>
                </div>

                {/* Scan Activity Log */}
                <div id="scanLog">
                    <Card
                        title={t('Scan Activity Log')}
                        subtitle={log.length > 0 ? t(log[0].note) : t('Ready to scan')}
                    >
                        {shownEntries.length === 0 ? (
                            <EmptyState
                                icon={ScanBarcode}
                                title={t('No items scanned yet')}
                                description={t('Scan a parcel invoice or tracking barcode above to see live scan results here.')}
                            />
                        ) : (
                            <div className="divide-y divide-[var(--line)]">
                                {shownEntries.map((l, i) => (
                                    <div key={`${l.code}-${i}`} className="flex flex-wrap items-center justify-between gap-2 py-2.5">
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <span className="sn-mono font-extrabold text-[13px] text-[var(--ink)]">
                                                {l.invoice || l.code}
                                            </span>
                                            <span
                                                className={`ord-chip ${
                                                    l.kind === 'success'
                                                        ? 'is-ok'
                                                        : l.kind === 'duplicate'
                                                            ? 'is-warn'
                                                            : 'is-bad'
                                                }`}
                                            >
                                                {t(l.kind === 'success' ? 'Done' : l.kind === 'duplicate' ? 'Duplicate' : 'Failed')}
                                            </span>
                                        </div>
                                        <span className="text-[12.5px] font-medium text-[var(--ink)] flex-1 min-w-[160px]">
                                            {t(l.note)}
                                        </span>
                                        <span className="sn-num text-[12px] text-[var(--mut)] shrink-0">
                                            {toLocaleDigits(l.at)}
                                        </span>
                                    </div>
                                ))}
                            </div>
                        )}
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
