import { useEffect, useState } from 'react';
import { ROUTES, PACKAGES, configureLandingData } from '../Landing/data/scalenowData';
import { router } from '@inertiajs/react';
import '../Landing/landing.css';
import { Header } from '../Landing/components/Header';
import { Hero } from '../Landing/components/Hero';
import { PainScenes } from '../Landing/components/PainScenes';
import { OrderJourney } from '../Landing/components/OrderJourney';
import { CallCenterStage } from '../Landing/components/CallCenterStage';
import { AiReplyStage } from '../Landing/components/AiReplyStage';
import { WebsiteDoors } from '../Landing/components/WebsiteDoors';
import { CourierVault } from '../Landing/components/CourierVault';
import { ProfitAndAds } from '../Landing/components/ProfitAndAds';
import { AllFeaturesGrid } from '../Landing/components/AllFeaturesGrid';
import { StartStepsSection } from '../Landing/components/StartStepsSection';
import { PackagesSection } from '../Landing/components/PackagesSection';
import { FaqSection } from '../Landing/components/FaqSection';
import { FinalCtaSection } from '../Landing/components/FinalCtaSection';
import { Footer } from '../Landing/components/Footer';
import { RegisterStudio } from '../Landing/components/RegisterStudio';
import { RouteNotice } from '../Landing/components/RouteNotice';

export default function Landing({packs=[],onboardingFee,pointsPerOrder,platformPayment=[],paymentInstructions=''}) {
  configureLandingData(packs,onboardingFee,pointsPerOrder);
  const [locale, setLocale] = useState('bn');
  const [routeNotice, setRouteNotice] = useState(null);
  const [selectedPackId, setSelectedPackId] = useState(()=>PACKAGES.find(p=>p.id==='growth-basic')?.id || PACKAGES[0]?.id || 'growth-basic');
  const [registerOpen, setRegisterOpen] = useState(false);
  const [prefillShopName, setPrefillShopName] = useState('');

  useEffect(() => {
    document.documentElement.lang = locale;
  }, [locale]);

  useEffect(() => {
    if (!routeNotice) return;
    const timeout = window.setTimeout(() => setRouteNotice(null), 4200);
    return () => window.clearTimeout(timeout);
  }, [routeNotice]);

  const openRegisterStudio = (packId, shopName) => {
    if (packId) setSelectedPackId(packId);
    if (typeof shopName === 'string') setPrefillShopName(shopName);
    setRegisterOpen(true);
  };

  const handleRouteClick = (href, label) => {
    if (href === ROUTES.register) {
      openRegisterStudio();
      return;
    }
    if (href === ROUTES.pricing) {
      const target = document.querySelector('#packages');
      if (target) {
        target.scrollIntoView({ behavior: 'smooth' });
        return;
      }
    }
    if(href && href.startsWith('/')){ router.visit(href); return; }
    setRouteNotice({ href, label });
  };

  return (
    <div data-locale={locale} className="scalenow-landing min-h-screen bg-[#FCFBFD] text-[#1C0823]">
      <Header
        locale={locale}
        onLocaleChange={setLocale}
        onRouteClick={handleRouteClick}
      />
      <main>
        <Hero locale={locale} onRouteClick={handleRouteClick} />
        <PainScenes locale={locale} />
        <OrderJourney locale={locale} />
        <CallCenterStage locale={locale} />
        <AiReplyStage locale={locale} />
        <WebsiteDoors locale={locale} />
        <CourierVault locale={locale} />
        <ProfitAndAds locale={locale} />
        <AllFeaturesGrid locale={locale} />
        <StartStepsSection
          locale={locale}
          selectedPackId={selectedPackId}
          onOpenRegister={(packId) => openRegisterStudio(packId)}
        />
        <PackagesSection
          locale={locale}
          selectedPackId={selectedPackId}
          onSelectPack={setSelectedPackId}
          onOpenRegister={(packId) => openRegisterStudio(packId)}
        />
        <FaqSection locale={locale} />
        <FinalCtaSection
          locale={locale}
          onLaunchRegister={(shopName) => openRegisterStudio(selectedPackId, shopName)}
        />
      </main>
      <Footer
        locale={locale}
        onRouteClick={handleRouteClick}
        onOpenRegister={() => openRegisterStudio(selectedPackId)}
      />
      <RegisterStudio
        open={registerOpen}
        locale={locale}
        initialPackId={selectedPackId}
        initialShopName={prefillShopName}
        onboardingFee={typeof onboardingFee === 'number' ? onboardingFee : undefined}
        platformPayment={platformPayment}
        paymentInstructions={paymentInstructions}
        onClose={() => setRegisterOpen(false)}
        onPackSync={setSelectedPackId}
      />
      <RouteNotice
        notice={routeNotice}
        locale={locale}
        onDismiss={() => setRouteNotice(null)}
      />
    </div>
  );
}
