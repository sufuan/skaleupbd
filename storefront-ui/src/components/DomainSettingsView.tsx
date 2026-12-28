import { useState, useEffect } from 'react';
import { Check, ChevronDown, ChevronUp, ExternalLink, Globe, Info, ShieldCheck } from 'lucide-react';
import type { Language, StoreConfig } from '../types/store';
import { sanitizeSubdomain } from '../utils/storeConfigEngine';

interface DomainSettingsViewProps {
  config: StoreConfig;
  uiLanguage: Language;
  onUpdateDomain: (patch: Partial<StoreConfig['domain']>) => void;
  onVisitWebsite: () => void;
}

export function DomainSettingsView({
  config,
  uiLanguage,
  onUpdateDomain,
  onVisitWebsite,
}: DomainSettingsViewProps) {
  const isBn = uiLanguage === 'bn';
  const [subdomainDraft, setSubdomainDraft] = useState(config.domain.subdomain);
  const [customDomainDraft, setCustomDomainDraft] = useState(config.domain.customDomain);
  const [advancedOpen, setAdvancedOpen] = useState(Boolean(config.domain.customDomain));
  const [urlUpdated, setUrlUpdated] = useState(false);
  const [customSaved, setCustomSaved] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    setSubdomainDraft(config.domain.subdomain);
    setCustomDomainDraft(config.domain.customDomain);
  }, [config.domain.subdomain, config.domain.customDomain]);

  const fullUrl = `${config.domain.subdomain}.${config.domain.baseDomain}`;

  const handleUpdateSubdomain = () => {
    const clean = sanitizeSubdomain(subdomainDraft);
    if (clean.length < 3) {
      setError(
        isBn
          ? 'সাবডোমেইনে কমপক্ষে ৩টি ইংরেজি অক্ষর বা সংখ্যা থাকতে হবে।'
          : 'Subdomain must be at least 3 letters or numbers.'
      );
      return;
    }
    setError('');
    setSubdomainDraft(clean);
    onUpdateDomain({ subdomain: clean });
    setUrlUpdated(true);
    window.setTimeout(() => setUrlUpdated(false), 2200);
  };

  const handleSaveCustomDomain = () => {
    const clean = customDomainDraft.trim().toLowerCase().replace(/^https?:\/\//, '').replace(/\/.*$/, '');
    setCustomDomainDraft(clean);
    onUpdateDomain({
      customDomain: clean,
      customDomainVerified: clean.includes('.') && clean.length >= 4,
    });
    setCustomSaved(true);
    window.setTimeout(() => setCustomSaved(false), 2200);
  };

  return (
    <div className="h-full overflow-y-auto builder-scroll bg-slate-50 p-6 lg:p-10">
      <div className="max-w-3xl mx-auto space-y-6">
        <div>
          <h1 className="text-xl font-bold text-slate-900">
            {isBn ? 'ডোমেইন সেটিংস' : 'Domain Settings'}
          </h1>
          <p className="text-sm text-slate-600 mt-1">
            {isBn
              ? 'আপনার স্টোরের ফ্রি সাবডোমেইন কনফিগার করুন অথবা কাস্টম ডোমেইন যুক্ত করুন।'
              : 'Configure your storefront visibility, free Scalenow subdomain, or custom domain.'}
          </p>
        </div>

        {/* Status notice banner */}
        <div
          className={`rounded-xl border px-4 py-3 flex items-center justify-between gap-4 ${
            config.domain.visible
              ? 'bg-emerald-50/70 border-emerald-200 text-emerald-900'
              : 'bg-amber-50 border-amber-200 text-amber-900'
          }`}
        >
          <div className="flex items-center gap-2.5 text-sm">
            <Globe className="w-4 h-4 shrink-0" />
            <span>
              {config.domain.visible ? (
                <>
                  {isBn ? 'আপনার স্টোর লাইভ আছে: ' : 'Your store is live at '}
                  <strong className="font-semibold">{fullUrl}</strong>
                </>
              ) : isBn ? (
                'আপনার ওয়েবসাইট বর্তমানে গ্রাহকদের জন্য লুকানো আছে।'
              ) : (
                'Your storefront is currently hidden from public visitors.'
              )}
            </span>
          </div>

          <button
            type="button"
            onClick={onVisitWebsite}
            className="inline-flex items-center gap-1.5 text-xs font-semibold underline underline-offset-2 whitespace-nowrap shrink-0"
          >
            <span>{isBn ? 'প্রিভিউ দেখুন' : 'Open preview'}</span>
            <ExternalLink className="w-3.5 h-3.5" />
          </button>
        </div>

        {/* Website Visibility Setup */}
        <section className="bg-white rounded-xl border border-slate-200 p-5 flex items-center justify-between gap-4">
          <div>
            <h2 className="text-sm font-semibold text-slate-900">
              {isBn ? 'ওয়েবসাইট ভিজিবিলিটি সেটআপ' : 'Website Visibility Setup'}
            </h2>
            <p className="text-xs text-slate-500 mt-1">
              {isBn
                ? 'বন্ধ থাকলে ক্রেতারা ওয়েবসাইট দেখতে পারবেন না, তবে আপনি বিল্ডারে এডিট করতে পারবেন।'
                : 'When turned off, your storefront will not be accessible to shoppers while you continue editing.'}
            </p>
          </div>

          <div className="flex items-center gap-2.5 shrink-0">
            <span className="text-xs font-medium text-slate-600">
              {config.domain.visible
                ? isBn
                  ? 'দৃশ্যমান'
                  : 'Visible'
                : isBn
                ? 'লুকানো'
                : 'Hidden'}
            </span>
            <button
              type="button"
              role="switch"
              aria-checked={config.domain.visible}
              aria-label="Website Visibility"
              onClick={() => onUpdateDomain({ visible: !config.domain.visible })}
              className={`relative w-11 h-6 rounded-full transition-colors ${
                config.domain.visible ? 'bg-teal-600' : 'bg-slate-300'
              }`}
            >
              <span
                className={`block w-4 h-4 bg-white rounded-full shadow-xs transition-transform ${
                  config.domain.visible ? 'translate-x-6' : 'translate-x-1'
                }`}
              />
            </button>
          </div>
        </section>

        {/* Free Subdomain Card */}
        <section className="bg-white rounded-xl border border-slate-200 p-5 space-y-4">
          <div className="flex items-center justify-between gap-2">
            <div>
              <div className="flex items-center gap-2">
                <h2 className="text-sm font-semibold text-slate-900">
                  {isBn ? 'ফ্রি সাবডোমেইন তৈরি করুন' : 'Create Subdomain for Your Website'}
                </h2>
                <span className="text-[11px] font-semibold text-teal-700">
                  {isBn ? '· ফ্রি' : '· Free'}
                </span>
              </div>
              <p className="text-xs text-slate-500 mt-0.5">
                {isBn
                  ? 'আপনার দোকানের নাম অনুযায়ী সহজ একটি সাবডোমেইন দিন।'
                  : 'Choose a memorable URL for your storefront on Scalenow.'}
              </p>
            </div>
          </div>

          <div className="flex flex-col sm:flex-row gap-2.5">
            <div className="flex-1 flex items-center rounded-lg border border-slate-300 bg-white overflow-hidden focus-within:border-teal-600 focus-within:ring-2 focus-within:ring-teal-600/15">
              <label htmlFor="subdomain-input" className="sr-only">
                Subdomain
              </label>
              <input
                id="subdomain-input"
                type="text"
                value={subdomainDraft}
                onChange={(e) => setSubdomainDraft(e.target.value)}
                onKeyDown={(e) => {
                  if (e.key === 'Enter') handleUpdateSubdomain();
                }}
                placeholder="yourshop"
                className="flex-1 px-3 py-2 text-sm text-slate-900 focus:outline-none min-w-0"
              />
              <span className="px-3 py-2 bg-slate-50 border-l border-slate-200 text-xs font-mono text-slate-500 whitespace-nowrap">
                .{config.domain.baseDomain}
              </span>
            </div>

            <button
              type="button"
              onClick={handleUpdateSubdomain}
              className="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-lg bg-teal-700 text-white text-xs font-semibold hover:bg-teal-800 transition-colors whitespace-nowrap shrink-0"
            >
              {urlUpdated && <Check className="w-3.5 h-3.5" />}
              <span>
                {urlUpdated
                  ? isBn
                    ? 'আপডেট হয়েছে'
                    : 'Updated'
                  : isBn
                  ? 'URL আপডেট করুন'
                  : 'Update URL'}
              </span>
            </button>
          </div>

          {error && <p className="text-xs text-rose-600">{error}</p>}

          {/* URL Preview Row */}
          <div className="rounded-lg bg-slate-50 border border-slate-200 px-3.5 py-2.5 flex items-center justify-between gap-3">
            <div className="text-xs text-slate-600 truncate">
              <span className="text-slate-500 mr-1.5">
                {isBn ? 'URL প্রিভিউ:' : 'URL Preview:'}
              </span>
              <span className="font-mono font-semibold text-slate-900">https://{fullUrl}</span>
            </div>

            <span
              className={`inline-flex items-center gap-1 text-xs font-semibold whitespace-nowrap shrink-0 ${
                config.domain.visible ? 'text-emerald-700' : 'text-slate-500'
              }`}
            >
              <ShieldCheck className="w-3.5 h-3.5" />
              <span>
                {config.domain.visible
                  ? isBn
                    ? 'লাইভ'
                    : 'Live'
                  : isBn
                  ? 'ড্রাফট'
                  : 'Hidden'}
              </span>
            </span>
          </div>
        </section>

        {/* Advanced Settings (Custom Domain) */}
        <section className="bg-white rounded-xl border border-slate-200 overflow-hidden">
          <button
            type="button"
            onClick={() => setAdvancedOpen((v) => !v)}
            aria-expanded={advancedOpen}
            className="w-full px-5 py-3.5 flex items-center justify-between text-xs font-semibold text-slate-700 hover:bg-slate-50 transition-colors"
          >
            <span>{isBn ? 'অ্যাডভান্সড সেটিংস (কাস্টম ডোমেইন)' : 'Advanced Settings (Custom Domain)'}</span>
            {advancedOpen ? (
              <ChevronUp className="w-4 h-4 text-slate-400" />
            ) : (
              <ChevronDown className="w-4 h-4 text-slate-400" />
            )}
          </button>

          {advancedOpen && (
            <div className="px-5 pb-5 pt-2 border-t border-slate-100 space-y-4">
              <div className="flex items-start gap-2.5 rounded-lg bg-slate-50 border border-slate-200 p-3 text-xs text-slate-600">
                <Info className="w-4 h-4 text-slate-400 shrink-0 mt-0.5" />
                <div>
                  <p className="font-semibold text-slate-800">
                    {isBn ? 'DNS সেটআপ নির্দেশনা (ডেমো প্রিভিউ)' : 'DNS Connection Guide (Mock Preview)'}
                  </p>
                  <p className="mt-1">
                    {isBn
                      ? `আপনার ডোমেইন প্রোভাইডারে একটি CNAME রেকর্ড যুক্ত করুন যা ${config.domain.baseDomain || 'scalenowbd.com'}-এ নির্দেশ করবে।`
                      : 'Add a CNAME record at your domain registrar pointing your hostname to '}
                    <code className="font-mono text-slate-900">{config.domain.baseDomain || 'scalenowbd.com'}</code>.
                  </p>
                </div>
              </div>

              <div className="flex flex-col sm:flex-row gap-2.5">
                <label htmlFor="custom-domain-input" className="sr-only">
                  Custom Domain
                </label>
                <input
                  id="custom-domain-input"
                  type="text"
                  value={customDomainDraft}
                  onChange={(e) => setCustomDomainDraft(e.target.value)}
                  placeholder="shop.yourdomain.com"
                  className="flex-1 px-3 py-2 rounded-lg border border-slate-300 text-sm text-slate-900 focus:outline-none focus:border-teal-600"
                />
                <button
                  type="button"
                  onClick={handleSaveCustomDomain}
                  className="inline-flex items-center justify-center gap-1.5 px-4 py-2 rounded-lg bg-slate-900 text-white text-xs font-semibold hover:bg-slate-800 transition-colors whitespace-nowrap shrink-0"
                >
                  {customSaved && <Check className="w-3.5 h-3.5" />}
                  <span>
                    {customSaved
                      ? isBn
                        ? 'সংরক্ষিত'
                        : 'Saved'
                      : isBn
                      ? 'কাস্টম ডোমেইন সংযুক্ত করুন'
                      : 'Connect Domain'}
                  </span>
                </button>
              </div>

              {config.domain.customDomain && (
                <p className="text-xs text-slate-600">
                  {isBn ? 'সংযুক্ত কাস্টম ডোমেইন: ' : 'Configured custom domain: '}
                  <strong className="font-mono text-slate-900">{config.domain.customDomain}</strong>{' '}
                  ·{' '}
                  <span className="text-teal-700 font-medium">
                    {config.domain.customDomainVerified
                      ? isBn
                        ? 'DNS প্রস্তুত (মক)'
                        : 'Ready (Mock DNS Verified)'
                      : isBn
                      ? 'যাচাই অপেক্ষমাণ'
                      : 'Pending Verification'}
                  </span>
                </p>
              )}
            </div>
          )}
        </section>
      </div>
    </div>
  );
}
