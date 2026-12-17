import { useEffect, useState } from 'react';
import { ArrowRight, Menu, X } from 'lucide-react';
import {
  HEADER_COPY,
  NAV_ITEMS,
  ROUTES,
  type BilingualText,
  type Locale,
} from '../data/scalenowData';
import { BrandLogo } from './BrandLogo';

interface HeaderProps {
  locale: Locale;
  onLocaleChange: (next: Locale) => void;
  onRouteClick: (href: string, label: BilingualText) => void;
}

export function Header({ locale, onLocaleChange, onRouteClick }: HeaderProps) {
  const [scrolled, setScrolled] = useState(false);
  const [mobileMenuOpen, setMobileMenuOpen] = useState(false);

  useEffect(() => {
    const handleScroll = () => {
      setScrolled(window.scrollY > 20);
    };
    handleScroll();
    window.addEventListener('scroll', handleScroll, { passive: true });
    return () => window.removeEventListener('scroll', handleScroll);
  }, []);

  const handleLinkClick = (
    event: React.MouseEvent<HTMLAnchorElement>,
    href: string,
    label: BilingualText,
  ) => {
    event.preventDefault();
    setMobileMenuOpen(false);

    if (href.startsWith('#')) {
      const target = document.querySelector(href);
      if (target) {
        target.scrollIntoView({ behavior: 'smooth' });
        return;
      }
    }

    onRouteClick(href, label);
  };

  return (
    <header
      className={`sticky top-0 z-50 w-full transition-[background-color,border-color,box-shadow] duration-200 ${
        scrolled
          ? 'bg-white/92 backdrop-blur-md border-b border-[#411550]/12 shadow-[0_6px_24px_-16px_rgba(28,8,35,0.22)]'
          : 'bg-[#FCFBFD]/85 backdrop-blur-sm border-b border-transparent'
      }`}
    >
      <div
        className={`mx-auto flex max-w-[1360px] items-center justify-between gap-6 lg:gap-8 px-4 sm:px-6 lg:px-8 transition-[height] duration-200 ${
          scrolled ? 'h-14 lg:h-16' : 'h-14 lg:h-[74px]'
        }`}
      >
        {/* Zone 1: Brand Wordmark */}
        <a
          href="#top"
          onClick={(e) => {
            e.preventDefault();
            window.scrollTo({ top: 0, behavior: 'smooth' });
            setMobileMenuOpen(false);
          }}
          className="focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#411550] rounded-lg"
          aria-label="Scalenow Bd Home"
        >
          <BrandLogo compact={scrolled} />
        </a>

        {/* Zone 2: Desktop Navigation Links */}
        <nav
          aria-label={locale === 'bn' ? 'প্রধান মেনু' : 'Primary navigation'}
          className="hidden lg:flex items-center gap-7"
        >
          {NAV_ITEMS.map((item) => (
            <a
              key={item.id}
              href={item.href}
              onClick={(e) => handleLinkClick(e, item.href, item.label)}
              className="group relative py-1 text-[15px] font-medium text-[#3B2545] hover:text-[#411550] transition-colors whitespace-nowrap shrink-0 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#411550] rounded"
            >
              {item.label[locale]}
              <span
                aria-hidden="true"
                className="absolute inset-x-0 -bottom-0.5 h-[1.5px] origin-left scale-x-0 bg-[#411550] transition-transform duration-200 group-hover:scale-x-100"
              />
            </a>
          ))}
        </nav>

        {/* Zone 3: Language Switch + Log in + Primary CTA */}
        <div className="hidden lg:flex items-center gap-5 shrink-0">
          <div
            role="group"
            aria-label={locale === 'bn' ? 'ভাষা নির্বাচন' : 'Language switcher'}
            className="inline-flex items-center rounded-lg border border-[#411550]/15 bg-[#F4EEF8]/70 p-0.5"
          >
            <button
              type="button"
              onClick={() => onLocaleChange('bn')}
              aria-pressed={locale === 'bn'}
              className={`px-2.5 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap shrink-0 focus-visible:outline-2 focus-visible:outline-[#411550] ${
                locale === 'bn'
                  ? 'bg-[#411550] text-white'
                  : 'text-[#4A3554] hover:text-[#1C0823]'
              }`}
            >
              বাংলা
            </button>
            <button
              type="button"
              onClick={() => onLocaleChange('en')}
              aria-pressed={locale === 'en'}
              className={`px-2.5 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap shrink-0 focus-visible:outline-2 focus-visible:outline-[#411550] ${
                locale === 'en'
                  ? 'bg-[#411550] text-white'
                  : 'text-[#4A3554] hover:text-[#1C0823]'
              }`}
            >
              EN
            </button>
          </div>

          <a
            href={ROUTES.login}
            onClick={(e) => handleLinkClick(e, ROUTES.login, HEADER_COPY.login)}
            className="text-[14px] font-semibold text-[#3B2545] hover:text-[#411550] transition-colors whitespace-nowrap shrink-0 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#411550] rounded"
          >
            {HEADER_COPY.login[locale]}
          </a>

          <a
            href={ROUTES.register}
            onClick={(e) => handleLinkClick(e, ROUTES.register, HEADER_COPY.openShop)}
            className="btn-plum-sweep inline-flex items-center gap-2 rounded-lg bg-[#411550] px-4 py-2.5 text-[14px] font-semibold text-white hover:bg-[#571D6B] shadow-[0_8px_20px_-8px_rgba(65,21,80,0.55)] whitespace-nowrap shrink-0 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#411550]"
          >
            <span>{HEADER_COPY.openShop[locale]}</span>
            <ArrowRight className="h-4 w-4 shrink-0" strokeWidth={2} />
          </a>
        </div>

        {/* Mobile Controls (compact <= 56px total bar height) */}
        <div className="flex lg:hidden items-center gap-2 shrink-0">
          <div
            role="group"
            aria-label={locale === 'bn' ? 'ভাষা নির্বাচন' : 'Language switcher'}
            className="inline-flex items-center rounded-lg border border-[#411550]/15 bg-[#F4EEF8]/80 p-0.5"
          >
            <button
              type="button"
              onClick={() => onLocaleChange('bn')}
              aria-pressed={locale === 'bn'}
              className={`px-2 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap shrink-0 ${
                locale === 'bn' ? 'bg-[#411550] text-white' : 'text-[#4A3554]'
              }`}
            >
              বাং
            </button>
            <button
              type="button"
              onClick={() => onLocaleChange('en')}
              aria-pressed={locale === 'en'}
              className={`px-2 py-1 text-xs font-semibold rounded-md transition-colors whitespace-nowrap shrink-0 ${
                locale === 'en' ? 'bg-[#411550] text-white' : 'text-[#4A3554]'
              }`}
            >
              EN
            </button>
          </div>

          <button
            type="button"
            onClick={() => setMobileMenuOpen((open) => !open)}
            aria-expanded={mobileMenuOpen}
            aria-controls="mobile-nav-drawer"
            aria-label={
              mobileMenuOpen ? HEADER_COPY.menuClose[locale] : HEADER_COPY.menuOpen[locale]
            }
            className="inline-flex h-11 w-11 items-center justify-center rounded-lg border border-[#411550]/15 bg-white text-[#1C0823] hover:bg-[#FAF7FC] focus-visible:outline-2 focus-visible:outline-[#411550]"
          >
            {mobileMenuOpen ? (
              <X className="h-5 w-5" strokeWidth={1.9} />
            ) : (
              <Menu className="h-5 w-5" strokeWidth={1.9} />
            )}
          </button>
        </div>
      </div>

      {/* Mobile Dropdown Navigation */}
      {mobileMenuOpen && (
        <div
          id="mobile-nav-drawer"
          className="lg:hidden border-t border-[#411550]/10 bg-white px-4 pb-5 pt-3 shadow-[0_20px_40px_-20px_rgba(28,8,35,0.28)]"
        >
          <nav
            aria-label={locale === 'bn' ? 'মোবাইল মেনু' : 'Mobile navigation'}
            className="flex flex-col divide-y divide-[#411550]/8"
          >
            {NAV_ITEMS.map((item) => (
              <a
                key={item.id}
                href={item.href}
                onClick={(e) => handleLinkClick(e, item.href, item.label)}
                className="flex min-h-12 items-center justify-between py-2.5 text-[16px] font-medium text-[#1C0823] hover:text-[#411550]"
              >
                <span>{item.label[locale]}</span>
                <ArrowRight className="h-4 w-4 text-[#411550]/50" strokeWidth={1.8} />
              </a>
            ))}
          </nav>

          <div className="mt-4 grid grid-cols-2 gap-3 pt-2">
            <a
              href={ROUTES.login}
              onClick={(e) => handleLinkClick(e, ROUTES.login, HEADER_COPY.login)}
              className="flex min-h-12 items-center justify-center rounded-lg border border-[#411550]/20 bg-[#FAF7FC] px-4 text-[15px] font-semibold text-[#411550]"
            >
              {HEADER_COPY.login[locale]}
            </a>
            <a
              href={ROUTES.register}
              onClick={(e) => handleLinkClick(e, ROUTES.register, HEADER_COPY.openShop)}
              className="flex min-h-12 items-center justify-center gap-1.5 rounded-lg bg-[#411550] px-4 text-[15px] font-semibold text-white"
            >
              <span>{HEADER_COPY.openShop[locale]}</span>
              <ArrowRight className="h-4 w-4" strokeWidth={2} />
            </a>
          </div>
        </div>
      )}
    </header>
  );
}
