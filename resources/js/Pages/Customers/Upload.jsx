import { useRef, useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    AlertTriangle,
    ArrowLeft,
    CheckCircle2,
    Download,
    FileSpreadsheet,
    Upload,
    X,
} from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { parseCustomerCsvPreview } from '@/lib/step10Modules';

const SAMPLE_PREVIEW_CSV = [
    'Name,Phone,Address,District',
    'Tahmid Rahman,01712345678,"House 12, Banani Road 4",Dhaka',
    'Maliha Chowdhury,01819223344,"Agrabad C/A",Chattogram',
    ',01911223344,"Mirpur 11, Block B",Dhaka',
    'Invalid Number Row,0123456,"Uttara Sector 4",Dhaka',
    'Duplicate Tahmid,+8801712345678,"Gulshan 1",Dhaka',
].join('\n');

export default function CustomerUpload({ history = [] }) {
    const form = useForm({ file: null });
    const inputRef = useRef(null);
    const [dragOver, setDragOver] = useState(false);
    const [preview, setPreview] = useState(null);
    const [previewName, setPreviewName] = useState('');
    const [uploadDone, setUploadDone] = useState('');

    const inspectFile = (file) => {
        if (!file) {
            form.setData('file', null);
            setPreview(null);
            setPreviewName('');
            return;
        }
        form.setData('file', file);
        setPreviewName(file.name);
        setUploadDone('');
        const reader = new FileReader();
        reader.onload = () => {
            const text = typeof reader.result === 'string' ? reader.result : '';
            setPreview(parseCustomerCsvPreview(text));
        };
        reader.readAsText(file);
    };

    const loadSamplePreview = () => {
        const blob = new Blob([SAMPLE_PREVIEW_CSV], { type: 'text/csv' });
        const sampleFile = new File([blob], 'sample_customers_check.csv', { type: 'text/csv' });
        form.setData('file', sampleFile);
        setPreviewName(sampleFile.name);
        setPreview(parseCustomerCsvPreview(SAMPLE_PREVIEW_CSV));
        setUploadDone('');
    };

    const clearSelection = () => {
        form.setData('file', null);
        setPreview(null);
        setPreviewName('');
        if (inputRef.current) inputRef.current.value = '';
    };

    const submit = (e) => {
        e.preventDefault();
        if (!form.data.file) return;
        form.post('/customers/upload', {
            forceFormData: true,
            onSuccess: () => {
                setUploadDone(
                    preview
                        ? t('Import submitted: :valid ready, :skipped skipped with errors.', {
                            valid: preview.validCount,
                            skipped: preview.errorCount + preview.duplicateCount,
                        })
                        : t('Customer CSV uploaded.'),
                );
                form.reset();
                setPreview(null);
                setPreviewName('');
            },
        });
    };

    return (
        <AppLayout title={t('Bulk Upload Customers')}>
            <Head title={t('Bulk Upload Customers')} />
            <div className="sn-page cust-page">
                <div className="sn-page-head">
                    <div>
                        <div style={{ marginBottom: 8 }}>
                            <Link href="/customers" className="sn-btn sn-btn-sm">
                                <ArrowLeft size={14} strokeWidth={2} /> {t('Customer List')}
                            </Link>
                        </div>
                        <h1 className="sn-page-title">{t('Bulk Upload Customers')}</h1>
                        <p className="sn-page-sub">
                            {t('Upload a CSV file to import customers fast. Every row is checked for valid BD phone numbers and duplicates before import — no silent errors.')}
                        </p>
                    </div>
                    <div className="cust-head-actions">
                        <a className="sn-btn" href="/customers/sample-csv" style={{ textDecoration: 'none' }}>
                            <Download size={15} /> {t('Download Sample CSV')}
                        </a>
                    </div>
                </div>

                {uploadDone && <div className="hrm-inline-ok">{uploadDone}</div>}

                <form onSubmit={submit} className="sn-card hrm-section-card">
                    <div
                        className={`cust-dropzone${dragOver ? ' drag' : ''}${form.data.file ? ' has-file' : ''}`}
                        onClick={() => inputRef.current?.click()}
                        onDragOver={(e) => { e.preventDefault(); setDragOver(true); }}
                        onDragLeave={() => setDragOver(false)}
                        onDrop={(e) => {
                            e.preventDefault();
                            setDragOver(false);
                            const f = e.dataTransfer.files?.[0];
                            if (f) inspectFile(f);
                        }}
                    >
                        <span className="cust-drop-ic">
                            <FileSpreadsheet size={24} strokeWidth={1.8} />
                        </span>
                        <div className="cust-drop-title">
                            {previewName || t('Drag and drop your CSV / Excel file here, or click to select')}
                        </div>
                        <div className="cust-drop-sub">
                            {t('Columns: Name, Phone, Address - duplicate phone numbers are skipped automatically')}
                        </div>
                        <input
                            ref={inputRef}
                            type="file"
                            accept=".csv,.txt"
                            style={{ display: 'none' }}
                            onChange={(e) => inspectFile(e.target.files?.[0] || null)}
                        />
                    </div>

                    <div className="cust-upload-actions">
                        <button
                            className="sn-btn sn-btn-primary"
                            type="submit"
                            disabled={!form.data.file || form.processing || (preview && preview.validCount === 0)}
                        >
                            <Upload size={15} /> {t('Upload & Import')}
                        </button>
                        {!preview && (
                            <button type="button" className="sn-btn" onClick={loadSamplePreview}>
                                {t('Test row error preview')}
                            </button>
                        )}
                        {form.data.file && (
                            <button type="button" className="sn-btn" onClick={clearSelection}>
                                <X size={14} /> {t('Clear file')}
                            </button>
                        )}
                    </div>

                    {preview && (
                        <div className="cust-csv-preview">
                            <div className="cust-csv-summary">
                                <span className="hrm-chip green">
                                    <CheckCircle2 size={12} /> {t(':count ready to import', { count: preview.validCount })}
                                </span>
                                {preview.errorCount > 0 && (
                                    <span className="hrm-chip red">
                                        <AlertCircle size={12} /> {t(':count rows with errors', { count: preview.errorCount })}
                                    </span>
                                )}
                                {preview.duplicateCount > 0 && (
                                    <span className="hrm-chip amber">
                                        <AlertTriangle size={12} /> {t(':count duplicate phones skipped', { count: preview.duplicateCount })}
                                    </span>
                                )}
                            </div>

                            <div className="cust-tbl-desktop">
                                <table className="sn-table cust-table">
                                    <thead>
                                        <tr>
                                            <th className="num">{t('Row')}</th>
                                            <th>{t('Name')}</th>
                                            <th>{t('Phone')}</th>
                                            <th>{t('Address')}</th>
                                            <th>{t('Validation')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {preview.rows.slice(0, 20).map((r) => (
                                            <tr key={r.rowNumber} className={r.status !== 'valid' ? 'cust-row-err' : ''}>
                                                <td className="num sn-mono">#{r.rowNumber}</td>
                                                <td>{r.name || <span className="cust-muted">({t('empty')})</span>}</td>
                                                <td className="sn-mono">{r.phone || <span className="cust-muted">({t('empty')})</span>}</td>
                                                <td className="cust-muted">{[r.address, r.district].filter(Boolean).join(', ') || '—'}</td>
                                                <td>
                                                    {r.status === 'valid' ? (
                                                        <span className="hrm-chip green"><CheckCircle2 size={12} /> {t('Valid')}</span>
                                                    ) : (
                                                        <span className={`hrm-chip ${r.status === 'duplicate' ? 'amber' : 'red'}`}>
                                                            {r.errors.map((err) => t(err)).join(' · ')}
                                                        </span>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="cust-mob-list">
                                {preview.rows.slice(0, 20).map((r) => (
                                    <div key={r.rowNumber} className="cust-mob-card">
                                        <div className="cust-mob-top">
                                            <b>#{r.rowNumber} · {r.name || t('empty')}</b>
                                            <span className={`hrm-chip ${r.status === 'valid' ? 'green' : r.status === 'duplicate' ? 'amber' : 'red'}`}>
                                                {r.status === 'valid' ? t('Valid') : t(r.errors[0])}
                                            </span>
                                        </div>
                                        <div className="cust-mob-foot">
                                            <span className="sn-mono">{r.phone || '—'}</span>
                                            <span>{r.district || r.address || '—'}</span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </form>

                <div className="sn-card cust-list-card">
                    <div className="hrm-payroll-head">
                        <div>
                            <h4>{t('Upload History')}</h4>
                            <p>{t('Recent CSV imports and how many rows were imported or skipped.')}</p>
                        </div>
                    </div>

                    <div className="cust-tbl-desktop">
                        <table className="sn-table cust-table">
                            <thead>
                                <tr>
                                    <th>{t('Date')}</th>
                                    <th>{t('File')}</th>
                                    <th className="num">{t('Imported')}</th>
                                    <th className="num">{t('Skipped')}</th>
                                    <th>{t('Status')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {history.map((h) => (
                                    <tr key={h.id}>
                                        <td className="sn-mono cust-muted">{h.date}</td>
                                        <td style={{ fontWeight: 600 }}>{h.file}</td>
                                        <td className="num sn-mono" style={{ color: 'var(--ok)', fontWeight: 600 }}>{h.imported}</td>
                                        <td className="num sn-mono">{h.skipped}</td>
                                        <td><span className="hrm-chip green">{t(h.status)}</span></td>
                                    </tr>
                                ))}
                                {history.length === 0 && (
                                    <tr>
                                        <td colSpan={5} className="hrm-empty-cell">{t('No uploads yet')}</td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    <div className="cust-mob-list">
                        {history.map((h) => (
                            <div key={h.id} className="cust-mob-card">
                                <div className="cust-mob-top">
                                    <b>{h.file}</b>
                                    <span className="hrm-chip green">{t(h.status)}</span>
                                </div>
                                <div className="cust-mob-foot">
                                    <span className="sn-mono">{h.date}</span>
                                    <span className="sn-mono">
                                        {t('Imported')}: <b>{h.imported}</b> · {t('Skipped')}: <b>{h.skipped}</b>
                                    </span>
                                </div>
                            </div>
                        ))}
                        {history.length === 0 && (
                            <div className="cust-empty-inline">{t('No uploads yet')}</div>
                        )}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
