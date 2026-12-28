import { useEffect, useMemo, useRef, useState } from 'react';
import { ImagePlus, Link2, RotateCcw, Trash2, UploadCloud } from 'lucide-react';
import { t } from '@/lib/i18n';
import { resolveImgSrc } from './ProductThumb';

export default function PhotoUploadField({
    imageFile,
    onImageChange,
    currentImage = null,
    removeImage = false,
    onToggleRemove = null,
    gallery = [],
    onGalleryChange = null,
    galleryFiles = [],
    onGalleryFilesChange = null,
    forEdit = false,
}) {
    const [dragOver, setDragOver] = useState(false);
    const [galleryUrl, setGalleryUrl] = useState('');
    const fileInputRef = useRef(null);
    const galleryInputRef = useRef(null);

    const galleryFilePreviews = useMemo(() => {
        return (galleryFiles || []).map((f) => {
            try {
                return { file: f, url: URL.createObjectURL(f) };
            } catch {
                return { file: f, url: '' };
            }
        });
    }, [galleryFiles]);

    useEffect(() => {
        return () => {
            for (const p of galleryFilePreviews) {
                if (p.url) {
                    try { URL.revokeObjectURL(p.url); } catch {}
                }
            }
        };
    }, [galleryFilePreviews]);

    const filePreviewUrl = useMemo(() => {
        if (!imageFile || typeof imageFile === 'string') return '';
        try {
            return URL.createObjectURL(imageFile);
        } catch {
            return '';
        }
    }, [imageFile]);

    useEffect(() => {
        return () => {
            if (filePreviewUrl) {
                try { URL.revokeObjectURL(filePreviewUrl); } catch {}
            }
        };
    }, [filePreviewUrl]);

    const activePreview = filePreviewUrl || (!removeImage ? resolveImgSrc(currentImage) : '');

    const handleFileDrop = (e) => {
        e.preventDefault();
        setDragOver(false);
        const f = e.dataTransfer?.files?.[0];
        if (f && f.type.startsWith('image/')) {
            onImageChange(f);
            if (onToggleRemove) onToggleRemove(false);
        }
    };

    const addGalleryUrl = () => {
        const clean = galleryUrl.trim();
        if (!clean || !onGalleryChange) return;
        onGalleryChange([...(gallery || []), clean]);
        setGalleryUrl('');
    };

    const handleGalleryFiles = (files) => {
        if (!files?.length) return;
        const validFiles = Array.from(files).filter((f) => f && f.type && f.type.startsWith('image/'));
        if (validFiles.length === 0) return;
        if (onGalleryFilesChange) {
            onGalleryFilesChange([...(galleryFiles || []), ...validFiles].slice(0, 10));
        }
    };

    return (
        <div className="inv-photo-wrap space-y-4">
            <div
                className={`inv-dropzone ${dragOver ? 'is-drag' : ''} ${activePreview ? 'has-preview' : ''}`}
                onDragOver={(e) => { e.preventDefault(); setDragOver(true); }}
                onDragLeave={() => setDragOver(false)}
                onDrop={handleFileDrop}
                onClick={() => fileInputRef.current?.click()}
                role="button"
                tabIndex={0}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' || e.key === ' ') {
                        e.preventDefault();
                        fileInputRef.current?.click();
                    }
                }}
            >
                <input
                    ref={fileInputRef}
                    type="file"
                    accept="image/*"
                    className="hidden"
                    onChange={(e) => {
                        const f = e.target.files?.[0] || null;
                        onImageChange(f);
                        if (f && onToggleRemove) onToggleRemove(false);
                    }}
                />

                {activePreview ? (
                    <div className="inv-dz-preview" onClick={(e) => e.stopPropagation()}>
                        <img src={activePreview} alt={t('Product photo preview')} className="inv-dz-img" />
                        <div className="inv-dz-info">
                            <div className="inv-dz-title">
                                {imageFile?.name ? imageFile.name : t('Current product photo')}
                            </div>
                            <div className="inv-dz-sub">
                                {imageFile?.size
                                    ? `${Math.max(1, Math.round(imageFile.size / 1024))} KB · ${t('Ready to upload')}`
                                    : t('Click Replace to pick a new PNG or JPG (up to 5MB)')}
                            </div>
                            <div className="inv-dz-btns">
                                <button
                                    type="button"
                                    className="sn-btn sm"
                                    onClick={() => fileInputRef.current?.click()}
                                >
                                    <UploadCloud size={13} aria-hidden="true" />
                                    <span>{t('Replace Photo')}</span>
                                </button>
                                {imageFile ? (
                                    <button
                                        type="button"
                                        className="sn-btn sm"
                                        onClick={() => {
                                            onImageChange(null);
                                            if (fileInputRef.current) fileInputRef.current.value = '';
                                        }}
                                    >
                                        <Trash2 size={13} aria-hidden="true" />
                                        <span>{t('Clear')}</span>
                                    </button>
                                ) : (forEdit && currentImage && onToggleRemove && !removeImage) ? (
                                    <button
                                        type="button"
                                        className="sn-btn sm is-danger"
                                        onClick={() => {
                                            onImageChange(null);
                                            onToggleRemove(true);
                                        }}
                                    >
                                        <Trash2 size={13} aria-hidden="true" />
                                        <span>{t('Remove image')}</span>
                                    </button>
                                ) : null}
                            </div>
                        </div>
                    </div>
                ) : (
                    <div className="inv-dz-empty">
                        <span className="inv-dz-ic">
                            <ImagePlus size={22} strokeWidth={1.8} aria-hidden="true" />
                        </span>
                        <div className="inv-dz-title">{t('Click to upload or drag & drop')}</div>
                        <div className="inv-dz-sub">{t('Main product photo (PNG, JPG, WEBP up to 5MB)')}</div>
                    </div>
                )}
            </div>

            {forEdit && currentImage && removeImage && !imageFile && onToggleRemove && (
                <div className="inv-photo-undo">
                    <span>{t('The current photo will be removed when you save.')}</span>
                    <button type="button" className="sn-btn sm" onClick={() => onToggleRemove(false)}>
                        <RotateCcw size={12} aria-hidden="true" />
                        <span>{t('Undo')}</span>
                    </button>
                </div>
            )}

            {onGalleryChange && (
                <div className="inv-gallery-box">
                    <div className="inv-gallery-head">
                        <div>
                            <span className="inv-label" style={{ margin: 0 }}>{t('Extra Gallery Photos (Original Photos)')}</span>
                            <div className="text-[11px] text-[var(--mut)]">
                                {t('Uploaded photos here are treated as original product photos and sent by AI when customers ask for real photos.')}
                            </div>
                        </div>
                        <button
                            type="button"
                            className="sn-btn sm"
                            onClick={() => galleryInputRef.current?.click()}
                            data-testid="inv-upload-gallery-btn"
                        >
                            <ImagePlus size={12} aria-hidden="true" />
                            <span>{t('Upload Photos')}</span>
                        </button>
                        <input
                            ref={galleryInputRef}
                            type="file"
                            accept="image/jpeg,image/png,image/webp,image/gif"
                            multiple
                            className="hidden"
                            data-testid="inv-gallery-file-input"
                            onChange={(e) => {
                                handleGalleryFiles(e.target.files);
                                e.target.value = '';
                            }}
                        />
                    </div>
                    <div className="inv-gallery-url-row">
                        <div className="inv-url-inp-wrap">
                            <Link2 size={14} className="inv-url-ic" aria-hidden="true" />
                            <input
                                className="sn-input inv-url-inp"
                                placeholder="https://example.com/gallery-image.jpg"
                                value={galleryUrl}
                                onChange={(e) => setGalleryUrl(e.target.value)}
                                onKeyDown={(e) => {
                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        addGalleryUrl();
                                    }
                                }}
                            />
                        </div>
                        <button type="button" className="sn-btn" onClick={addGalleryUrl}>
                            {t('Add to Gallery')}
                        </button>
                    </div>
                    {((gallery || []).length > 0 || galleryFilePreviews.length > 0) && (
                        <div className="inv-gallery-grid">
                            {(gallery || []).map((g, i) => (
                                <div key={`saved-${i}`} className="inv-gallery-item">
                                    <img src={resolveImgSrc(g)} alt="" />
                                    <button
                                        type="button"
                                        className="inv-gallery-del"
                                        aria-label={t('Remove')}
                                        onClick={() => onGalleryChange(gallery.filter((_, j) => j !== i))}
                                    >
                                        ×
                                    </button>
                                </div>
                            ))}
                            {galleryFilePreviews.map((p, i) => (
                                <div key={`new-${i}`} className="inv-gallery-item" title={p.file?.name || ''}>
                                    <img src={p.url} alt={p.file?.name || ''} />
                                    <button
                                        type="button"
                                        className="inv-gallery-del"
                                        aria-label={t('Remove')}
                                        onClick={() => onGalleryFilesChange && onGalleryFilesChange(galleryFiles.filter((_, j) => j !== i))}
                                    >
                                        ×
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
