import { useEffect, useRef, useState } from 'react';
import { ArrowRight, Layers } from 'lucide-react';
import {
  HERO_COPY,
  ROUTES,
  type BilingualText,
  type Locale,
} from '../data/scalenowData';
import {
  HERO_BEATS,
  getNextBeat,
  type HeroBeatId,
} from '../utils/heroSimulation';
import { HeroCommandDesk } from './HeroCommandDesk';

interface HeroProps {
  locale: Locale;
  onRouteClick: (href: string, label: BilingualText) => void;
}

export function Hero({ locale, onRouteClick }: HeroProps) {
  const [activeBeat, setActiveBeat] = useState<HeroBeatId>('new_order');
  const [isPlaying, setIsPlaying] = useState(true);
  const sectionRef = useRef<HTMLElement | null>(null);

  // Respect prefers-reduced-motion on initial mount
  useEffect(() => {
    if (typeof window === 'undefined' || !window.matchMedia) return;
    const reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (reduced) {
      setIsPlaying(false);
    }
  }, []);

  // Auto-advance the living dashboard cycle smoothly every 4.8s
  useEffect(() => {
    if (!isPlaying) return;
    const timer = window.setInterval(() => {
      setActiveBeat((prev) => getNextBeat(prev));
    }, 4800);
    return () => window.clearInterval(timer);
  }, [isPlaying]);

  // Subtle desktop pointer ambient plum light (compositor-safe CSS variables)
  const handlePointerMove = (event: React.PointerEvent<HTMLElement>) => {
    const el = sectionRef.current;
    if (!el || event.pointerType !== 'mouse') return;
    const rect = el.getBoundingClientRect();
    el.style.setProperty('--mx', `${Math.round(event.clientX - rect.left)}px`);
    el.style.setProperty('--my', `${Math.round(event.clientY - rect.top)}px`);
  };

  const handleSelectBeat = (beat: HeroBeatId) => {
    setActiveBeat(beat);
  };

  const handleActionClick = (
    event: React.MouseEvent<HTMLAnchorElement>,
    href: string,
    label: BilingualText,
  ) => {
    event.preventDefault();
    onRouteClick(href, label);
  };

  const activeBeatDef =
    HERO_BEATS.find((beat) => beat.id === activeBeat) ?? HERO_BEATS[0];

  return (
    <section
      id="top"
      ref={sectionRef}
      onPointerMove={handlePointerMove}
      className="relative overflow-x-clip bg-[#FCFBFD] pt-6 pb-14 sm:pt-9 sm:pb-18 lg:pt-10 lg:pb-20"
      style={
        {
          '--mx': '65%',
          '--my': '30%',
        } as React.CSSProperties
      }
    >
      {/* Subtle architectural millimeter grid with soft radial fade */}
      <div
        aria-hidden="true"
        className="bg-architectural-grid pointer-events-none absolute inset-0 [mask-image:radial-gradient(ellipse_78%_70%_at_52%_36%,#000_45%,transparent_100%)]"
      />

      {/* Desktop cursor-following subtle plum sheen */}
      <div
        aria-hidden="true"
        className="pointer-events-none hidden lg:block absolute inset-0"
        style={{
          background:
            'radial-gradient(620px circle at var(--mx) var(--my), rgba(65, 21, 80, 0.06), transparent 65%)',
        }}
      />

      <div className="relative mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        <div className="grid grid-cols-1 lg:grid-cols-[minmax(0,5.2fr)_minmax(0,6.8fr)] items-center gap-9 lg:gap-10 xl:gap-12">
          {/* Left Editorial Column */}
          <div className="flex flex-col">
            {/* Unboxed editorial kicker with architectural hairline */}
            <div className="flex items-center gap-3 text-[13px] sm:text-[14px] font-medium text-[#5A3F68]">
              <span>{HERO_COPY.kicker[locale]}</span>
            </div>

            {/* Monumental Hero Headline */}
            <h1 className="mt-4 text-[2.1rem] sm:text-[2.85rem] lg:text-[3rem] xl:text-[3.4rem] font-bold leading-[1.12] tracking-[-0.025em] text-[#1C0823]">
              <span className="block">{HERO_COPY.headlineTop[locale]}</span>
              <span className="mt-1 block text-[#411550]">
                {HERO_COPY.headlineAccent[locale]}
              </span>
            </h1>

            {/* Crisp One-Sentence Meaning */}
            <p className="mt-4 max-w-[46ch] text-[15.5px] sm:text-[17px] leading-[1.65] text-[#463251]">
              {HERO_COPY.subline[locale]}
            </p>

            {/* Primary & Secondary Action Buttons */}
            <div className="mt-6 flex flex-wrap items-center gap-3.5">
              <a
                href={ROUTES.register}
                onClick={(e) =>
                  handleActionClick(e, ROUTES.register, HERO_COPY.primaryCta)
                }
                className="btn-plum-sweep inline-flex min-h-12 items-center justify-center gap-2.5 rounded-xl bg-[#411550] px-6 py-3 text-[15.5px] font-semibold text-white hover:bg-[#571D6B] shadow-[0_14px_30px_-12px_rgba(65,21,80,0.6)] whitespace-nowrap shrink-0 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#411550]"
              >
                <span>{HERO_COPY.primaryCta[locale]}</span>
                <ArrowRight className="h-4.5 w-4.5 shrink-0" strokeWidth={2} />
              </a>

              <a
                href={ROUTES.pricing}
                onClick={(e) =>
                  handleActionClick(e, ROUTES.pricing, HERO_COPY.secondaryCta)
                }
                className="inline-flex min-h-12 items-center justify-center gap-2 rounded-xl border border-[#411550]/25 bg-white px-5 py-3 text-[15.5px] font-semibold text-[#411550] hover:border-[#411550]/50 hover:bg-[#FAF7FC] transition-colors whitespace-nowrap shrink-0 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#411550]"
              >
                <Layers className="h-4 w-4 shrink-0" strokeWidth={1.9} />
                <span>{HERO_COPY.secondaryCta[locale]}</span>
              </a>
            </div>

            {/* Honest Unboxed Micro-Note (no orphan leading dot on mobile wrap) */}
            <ul className="mt-4 flex flex-wrap items-center gap-x-4 gap-y-1.5 text-[13px] font-medium text-[#5A4566]">
              {HERO_COPY.honestLine[locale].map((item, idx) => (
                <li
                  key={item}
                  className={`inline-flex items-center ${
                    idx > 0
                      ? 'sm:before:content-["·"] sm:before:mr-4 sm:before:text-[#411550]/35'
                      : ''
                  }`}
                >
                  {item}
                </li>
              ))}
            </ul>

            {/* Interactive 4-Stage Live Story Controller */}
            <div className="mt-7 border-t border-[#411550]/12 pt-4">
              <div className="mb-2.5 flex items-center justify-between gap-2 text-[12.5px] text-[#5E4769]">
                <span className="font-medium">{HERO_COPY.liveControlHint[locale]}</span>
              </div>

              <div
                role="tablist"
                aria-label={
                  locale === 'bn'
                    ? 'ড্যাশবোর্ডের লাইভ ধাপ'
                    : 'Live dashboard scenarios'
                }
                className="grid grid-cols-2 sm:grid-cols-4 lg:grid-cols-2 gap-2"
              >
                {HERO_BEATS.map((beat) => {
                  const isActive = beat.id === activeBeat;
                  return (
                    <button
                      key={beat.id}
                      type="button"
                      role="tab"
                      aria-selected={isActive}
                      onClick={() => handleSelectBeat(beat.id)}
                      className={`group relative overflow-hidden rounded-xl border px-3.5 py-2.5 text-left transition-colors duration-200 focus-visible:outline-2 focus-visible:outline-[#411550] ${
                        isActive
                          ? 'border-[#411550]/45 bg-[#F4EEF8] text-[#1C0823]'
                          : 'border-[#411550]/12 bg-white text-[#4E3A59] hover:border-[#411550]/30 hover:bg-[#FAF7FC]'
                      }`}
                    >
                      {isActive && isPlaying && (
                        <span
                          key={`${beat.id}-bar`}
                          aria-hidden="true"
                          className="animate-beat-progress absolute inset-x-0 top-0 h-[2.5px] bg-[#411550]"
                        />
                      )}
                      {isActive && !isPlaying && (
                        <span
                          aria-hidden="true"
                          className="absolute inset-x-0 top-0 h-[2.5px] bg-[#411550]"
                        />
                      )}

                      <div className="flex items-center justify-between gap-2">
                        <span className="text-[13.5px] font-semibold whitespace-nowrap">
                          {beat.label[locale]}
                        </span>
                        <span className="font-mono text-[11px] text-[#411550]/65 tabular-nums">
                          {beat.index}
                        </span>
                      </div>
                    </button>
                  );
                })}
              </div>

              <p className="mt-2.5 text-[13.5px] leading-relaxed text-[#4E3A59]">
                {activeBeatDef.caption[locale]}
              </p>
            </div>
          </div>

          {/* Right Living Product Desk Column */}
          <div>
            <HeroCommandDesk
              locale={locale}
              activeBeat={activeBeat}
              isPlaying={isPlaying}
              onTogglePlay={() => setIsPlaying((playing) => !playing)}
              onNextBeat={() => setActiveBeat((prev) => getNextBeat(prev))}
              onSelectBeat={handleSelectBeat}
            />
          </div>
        </div>
      </div>
    </section>
  );
}
