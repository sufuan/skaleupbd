import {
  LEGAL_FOOTER,
  NAV_ITEMS,
  ROUTES,
  type BilingualText,
  type Locale,
} from '../data/scalenowData';
import { BrandLogo } from './BrandLogo';

interface FooterProps {
  locale: Locale;
  onRouteClick: (href: string, label: BilingualText) => void;
  onOpenRegister: () => void;
}

export function Footer({ locale, onRouteClick, onOpenRegister }: FooterProps) {
  const handleNav = (
    event: React.MouseEvent<HTMLAnchorElement>,
    href: string,
    label: BilingualText,
  ) => {
    event.preventDefault();
    if (href === ROUTES.register) {
      onOpenRegister();
      return;
    }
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
    <footer className="bg-[#120418] text-white border-t border-white/10">
      <div className="mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8 py-12 sm:py-16">
        <div className="grid grid-cols-1 md:grid-cols-12 gap-10 items-start">
          {/* Left Exact Verbatim Legal Text (Latin Script Only, Unmodified) */}
          <div className="md:col-span-6 space-y-4">
            <BrandLogo inverted />
            <address
              data-testid="footer-legal"
              className="not-italic text-[13.5px] leading-relaxed text-[#DFC8EC] space-y-1 max-w-[54ch]"
              style={{ fontFamily: 'var(--font-en)' }}
            >
              <div className="font-semibold text-white">{LEGAL_FOOTER.brand}</div>
              <div>{LEGAL_FOOTER.address}</div>
              <div>{LEGAL_FOOTER.phone}</div>
              <div className="pt-2 text-white/70">{LEGAL_FOOTER.copyright}</div>
            </address>
          </div>

          {/* Middle Section Links */}
          <div className="md:col-span-3">
            <div className="text-[12.5px] font-semibold text-white/60">
              {locale === 'bn' ? 'নেভিগেশন' : 'Navigation'}
            </div>
            <ul className="mt-3 space-y-2.5 text-[14px]">
              {NAV_ITEMS.map((item) => (
                <li key={item.id}>
                  <a
                    href={item.href}
                    onClick={(e) => handleNav(e, item.href, item.label)}
                    className="text-[#DFC8EC] hover:text-white transition-colors"
                  >
                    {item.label[locale]}
                  </a>
                </li>
              ))}
            </ul>
          </div>

          {/* Right Action & Legal Links */}
          <div className="md:col-span-3">
            <div className="text-[12.5px] font-semibold text-white/60">
              {locale === 'bn' ? 'অ্যাকাউন্ট ও নীতিমালা' : 'Account & Legal'}
            </div>
            <ul className="mt-3 space-y-2.5 text-[14px]">
              <li>
                <a
                  href={ROUTES.register}
                  onClick={(e) =>
                    handleNav(e, ROUTES.register, { bn: 'দোকান খুলুন', en: 'Open your shop' })
                  }
                  className="text-[#8CE2BF] hover:text-white font-semibold transition-colors"
                >
                  {locale === 'bn' ? 'দোকান খুলুন' : 'Open your shop'}
                </a>
              </li>
              <li>
                <a
                  href={ROUTES.pricing}
                  onClick={(e) => {
                    e.preventDefault();
                    document.querySelector('#packages')?.scrollIntoView({ behavior: 'smooth' });
                  }}
                  className="text-[#DFC8EC] hover:text-white transition-colors"
                >
                  {locale === 'bn' ? 'Package ও দাম' : 'Packages & Pricing'}
                </a>
              </li>
              <li>
                <a
                  href={ROUTES.login}
                  onClick={(e) =>
                    handleNav(e, ROUTES.login, { bn: 'Admin Log in', en: 'Admin Log in' })
                  }
                  className="text-[#DFC8EC] hover:text-white transition-colors"
                >
                  Log in
                </a>
              </li>
              <li>
                <a
                  href={ROUTES.privacy}
                  onClick={(e) =>
                    handleNav(e, ROUTES.privacy, { bn: 'Privacy Policy', en: 'Privacy Policy' })
                  }
                  className="text-[#DFC8EC] hover:text-white transition-colors"
                >
                  Privacy Policy
                </a>
              </li>
            </ul>
          </div>
        </div>
      </div>
    </footer>
  );
}
