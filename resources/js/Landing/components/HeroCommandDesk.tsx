import { useState } from 'react';
import {
  CheckCircle2,
  MessageSquare,
  Pause,
  PhoneCall,
  Play,
  ShieldAlert,
  ShieldCheck,
  SkipForward,
  Truck,
  UserCheck,
  XCircle,
} from 'lucide-react';
import { COURIERS, type Locale } from '../data/scalenowData';
import {
  HERO_BEATS,
  SIMULATED_ORDERS,
  deriveCallModuleState,
  deriveOrderStatus,
  getSuccessRatePercent,
  type CallKeyChoice,
  type HeroBeatId,
} from '../utils/heroSimulation';
import { formatBdt, toBengaliDigits } from '../utils/pricing';

interface HeroCommandDeskProps {
  locale: Locale;
  activeBeat: HeroBeatId;
  isPlaying: boolean;
  onTogglePlay: () => void;
  onNextBeat: () => void;
  onSelectBeat: (beat: HeroBeatId) => void;
}

const WAVE_BAR_HEIGHTS = [14, 24, 18, 28, 16, 26, 20, 14, 22, 18];

export function HeroCommandDesk({
  locale,
  activeBeat,
  isPlaying,
  onTogglePlay,
  onNextBeat,
  onSelectBeat,
}: HeroCommandDeskProps) {
  const [manualCallKey, setManualCallKey] = useState<CallKeyChoice>(null);
  const [humanTakeover, setHumanTakeover] = useState(false);

  const currentBeatDef =
    HERO_BEATS.find((beat) => beat.id === activeBeat) ?? HERO_BEATS[0];
  const callState = deriveCallModuleState(activeBeat, manualCallKey);

  const handleCallKeyClick = (key: '1' | '2') => {
    setManualCallKey((prev) => (prev === key ? null : key));
    onSelectBeat('call_center');
  };

  const renderEventIcon = () => {
    switch (activeBeat) {
      case 'new_order':
        return <Truck className="h-4 w-4 text-[#C9A6DF] shrink-0" strokeWidth={1.9} />;
      case 'success_rate':
        return <ShieldCheck className="h-4 w-4 text-[#8CE2BF] shrink-0" strokeWidth={1.9} />;
      case 'call_center':
        return <PhoneCall className="h-4 w-4 text-[#8CE2BF] shrink-0" strokeWidth={1.9} />;
      case 'ai_reply':
        return <MessageSquare className="h-4 w-4 text-[#C9A6DF] shrink-0" strokeWidth={1.9} />;
    }
  };

  const liveEventText =
    activeBeat === 'call_center' && manualCallKey === '2'
      ? locale === 'bn'
        ? 'Auto call: customer 2 চেপে #SN-4821 cancel করেছেন, ডেলিভারি খরচ বাঁচলো'
        : 'Auto-call: customer pressed 2 to cancel #SN-4821, delivery fee saved'
      : currentBeatDef.eventBanner[locale];

  return (
    <div
      data-testid="hero-command-desk"
      data-active-beat={activeBeat}
      className="relative w-full"
    >
      {/* Architectural corner registration lines (desktop) */}
      <div
        aria-hidden="true"
        className="pointer-events-none hidden sm:block absolute -top-2.5 -left-2.5 h-5 w-5 border-t border-l border-[#411550]/35"
      />
      <div
        aria-hidden="true"
        className="pointer-events-none hidden sm:block absolute -bottom-2.5 -right-2.5 h-5 w-5 border-b border-r border-[#411550]/35"
      />

      {/* Obsidian-Plum Command Frame */}
      <div className="rounded-2xl bg-[#1C0823] p-2 sm:p-3 shadow-[0_30px_76px_-26px_rgba(28,8,35,0.5)] border border-[#411550]/45">
        {/* Top Command Bar */}
        <div className="flex flex-wrap items-center justify-between gap-2 px-2 pb-2.5 pt-1 text-white">
          <div className="flex items-center gap-2.5 min-w-0">
            <span
              className="text-[13px] font-semibold tracking-tight text-white whitespace-nowrap"
              style={{ fontFamily: 'var(--font-en)' }}
            >
              Scalenow Bd
            </span>
            <span aria-hidden="true" className="text-white/30">
              /
            </span>
            <span className="text-[12px] text-[#DFC8EC] whitespace-nowrap truncate">
              Order Desk · COD
            </span>
          </div>

          <div className="flex items-center gap-3 shrink-0">
            <span className="hidden xl:inline text-[11px] text-white/55 tracking-wide whitespace-nowrap">
              {COURIERS.join(' · ')}
            </span>

            <div className="flex items-center gap-1">
              <button
                type="button"
                onClick={onTogglePlay}
                aria-label={
                  isPlaying
                    ? locale === 'bn'
                      ? 'লাইভ ডেমো থামান'
                      : 'Pause live desk simulation'
                    : locale === 'bn'
                      ? 'লাইভ ডেমো চালান'
                      : 'Play live desk simulation'
                }
                className="inline-flex h-8 w-8 items-center justify-center rounded-md border border-white/15 bg-white/8 text-white/90 hover:bg-white/15 transition-colors focus-visible:outline-2 focus-visible:outline-white"
              >
                {isPlaying ? (
                  <Pause className="h-3.5 w-3.5" strokeWidth={2} />
                ) : (
                  <Play className="h-3.5 w-3.5" strokeWidth={2} />
                )}
              </button>
              <button
                type="button"
                onClick={onNextBeat}
                aria-label={
                  locale === 'bn' ? 'পরবর্তী ধাপ দেখুন' : 'Next live desk stage'
                }
                className="inline-flex h-8 w-8 items-center justify-center rounded-md border border-white/15 bg-white/8 text-white/90 hover:bg-white/15 transition-colors focus-visible:outline-2 focus-visible:outline-white"
              >
                <SkipForward className="h-3.5 w-3.5" strokeWidth={2} />
              </button>
            </div>
          </div>
        </div>

        {/* Live Choreographed Event Strip */}
        <div
          key={`${activeBeat}-${manualCallKey ?? 'auto'}`}
          className="animate-card-in mb-2.5 flex items-center justify-between gap-3 rounded-xl bg-[#2A0D35] border border-white/12 px-3 py-2"
        >
          <div className="flex items-center gap-2.5 min-w-0">
            {renderEventIcon()}
            <p className="text-[12.5px] sm:text-[13px] font-medium text-white leading-snug truncate">
              {liveEventText}
            </p>
          </div>
          <span
            className="font-mono text-[11px] text-[#C9A6DF] tabular-nums whitespace-nowrap shrink-0"
            aria-hidden="true"
          >
            {currentBeatDef.index}/04
          </span>
        </div>

        {/* Main White Order Ledger Surface (nested radius 12px inside 16px frame) */}
        <div className="rounded-xl bg-white border border-[#E7DCEF] overflow-hidden">
          {/* Ledger Column Headers */}
          <div className="grid grid-cols-[minmax(0,1.45fr)_minmax(0,0.95fr)_auto] sm:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)_82px_108px] items-center gap-2 border-b border-[#EFE8F4] bg-[#FAF7FC] px-3 sm:px-4 py-2 text-[11px] font-semibold text-[#5E4769]">
            <span>{locale === 'bn' ? 'Order ও Customer' : 'Order & Customer'}</span>
            <span>{locale === 'bn' ? 'Courier Success Rate' : 'Courier Success'}</span>
            <span className="hidden sm:block text-right">
              {locale === 'bn' ? 'মোট টাকা' : 'COD Total'}
            </span>
            <span className="text-right">Status</span>
          </div>

          {/* Live Order Rows */}
          <div className="divide-y divide-[#F1EAF6]">
            {SIMULATED_ORDERS.map((order) => {
              const rate = getSuccessRatePercent(order.deliveredCount, order.totalParcels);
              const isHighRate = rate >= 75;
              const derivedStatus = deriveOrderStatus(order, activeBeat, manualCallKey);
              const isSpotlight = order.id === currentBeatDef.spotlightOrderId;
              const ratioText =
                locale === 'bn'
                  ? `${toBengaliDigits(order.deliveredCount)}/${toBengaliDigits(order.totalParcels)} · ${toBengaliDigits(rate)}%`
                  : `${order.deliveredCount}/${order.totalParcels} · ${rate}%`;

              const rowTargetBeat: HeroBeatId =
                order.id === '#SN-4819'
                  ? 'success_rate'
                  : order.id === '#SN-4820'
                    ? 'ai_reply'
                    : activeBeat === 'new_order'
                      ? 'call_center'
                      : 'new_order';

              return (
                <button
                  key={order.id}
                  type="button"
                  onClick={() => onSelectBeat(rowTargetBeat)}
                  className={`w-full text-left grid grid-cols-[minmax(0,1.45fr)_minmax(0,0.95fr)_auto] sm:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)_82px_108px] items-center gap-2 px-3 sm:px-4 py-2.5 transition-colors duration-200 focus-visible:outline-2 focus-visible:outline-inset focus-visible:outline-[#411550] ${
                    isSpotlight ? 'bg-[#F5EDF9]' : 'bg-white hover:bg-[#FCF9FE]'
                  }`}
                >
                  {/* Order & Customer */}
                  <div className="min-w-0">
                    <div className="flex items-center gap-1.5 min-w-0">
                      <span className="font-mono text-[11.5px] font-semibold text-[#411550] tabular-nums shrink-0">
                        {order.id}
                      </span>
                      <span className="text-[13px] font-semibold text-[#1C0823] truncate">
                        {order.customer[locale]}
                      </span>
                    </div>
                    <div className="mt-0.5 flex items-center gap-1.5 text-[11.5px] text-[#644D70] truncate">
                      <span className="truncate">{order.item}</span>
                      <span aria-hidden="true" className="text-[#B7A1C3]">
                        ·
                      </span>
                      <span className="hidden md:inline truncate">{order.channel}</span>
                      <span className="sm:hidden font-mono tabular-nums font-medium text-[#1C0823]">
                        {formatBdt(order.amountBdt, locale)}
                      </span>
                    </div>
                  </div>

                  {/* Courier Success Rate Bar */}
                  <div className="min-w-0">
                    <div className="flex items-center gap-1.5">
                      {isHighRate ? (
                        <ShieldCheck
                          className="h-3.5 w-3.5 text-[#0F8A5F] shrink-0"
                          strokeWidth={2}
                        />
                      ) : (
                        <ShieldAlert
                          className="h-3.5 w-3.5 text-[#411550] shrink-0"
                          strokeWidth={2}
                        />
                      )}
                      <span
                        className={`font-mono text-[11.5px] font-semibold tabular-nums whitespace-nowrap ${
                          isHighRate ? 'text-[#0B6E4B]' : 'text-[#411550]'
                        }`}
                      >
                        {ratioText}
                      </span>
                    </div>
                    <div className="mt-1.5 h-1.5 w-full max-w-[116px] overflow-hidden rounded-full bg-[#EFE7F4]">
                      <div
                        className={`h-full rounded-full transition-transform duration-500 origin-left ${
                          isHighRate ? 'bg-[#0F8A5F]' : 'bg-[#411550]/65'
                        }`}
                        style={{ transform: `scaleX(${Math.max(0.08, rate / 100)})` }}
                      />
                    </div>
                  </div>

                  {/* Amount (desktop/tablet) */}
                  <div className="hidden sm:block text-right font-mono text-[12.5px] font-semibold text-[#1C0823] tabular-nums whitespace-nowrap">
                    {formatBdt(order.amountBdt, locale)}
                  </div>

                  {/* Status + Courier */}
                  <div className="text-right min-w-0">
                    <div
                      className={`text-[12px] font-semibold whitespace-nowrap ${
                        derivedStatus === 'Ready to Ship' || derivedStatus === 'Delivered'
                          ? 'text-[#0B6E4B]'
                          : derivedStatus === 'Hold' || derivedStatus === 'Cancelled'
                            ? 'text-[#411550]'
                            : 'text-[#3B2545]'
                      }`}
                    >
                      {derivedStatus}
                    </div>
                    <div className="text-[11px] text-[#6F587B] whitespace-nowrap">
                      {order.courier}
                    </div>
                  </div>
                </button>
              );
            })}
          </div>

          {/* Honest Own-Data Footer Strip inside Ledger */}
          <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[#EFE8F4] bg-[#FAF7FC] px-3 sm:px-4 py-2 text-[11.5px] text-[#5B4566]">
            <span>
              {locale === 'bn'
                ? 'Success rate আপনার নিজের courier account-এর data'
                : 'Success rate comes from your own courier account'}
            </span>
            <span className="font-medium text-[#411550]">
              {locale === 'bn'
                ? 'অন্য seller-এর সঙ্গে শেয়ার হয় না'
                : 'Never shared with other sellers'}
            </span>
          </div>
        </div>

        {/* Integrated Dual Live Activity Dock (Interactive Browser Call + AI Inbox) */}
        <div className="mt-2.5 grid grid-cols-1 sm:grid-cols-2 gap-2.5">
          {/* Dock 1: Interactive Browser Call Center Module */}
          <div
            className={`rounded-xl border p-3 transition-[border-color,background-color] duration-200 ${
              activeBeat === 'call_center'
                ? 'border-[#8CE2BF]/60 bg-[#2A0D35]'
                : 'border-white/10 bg-[#230A2D]'
            }`}
          >
            <div className="flex items-center justify-between gap-2">
              <div className="flex items-center gap-2 min-w-0">
                <div className="relative flex h-7 w-7 items-center justify-center rounded-lg bg-[#411550] text-white shrink-0">
                  {callState.phase !== 'standby' && (
                    <span
                      aria-hidden="true"
                      className="animate-ring-halo absolute inset-0 rounded-lg border border-[#8CE2BF]"
                    />
                  )}
                  <PhoneCall className="h-3.5 w-3.5" strokeWidth={2} />
                </div>
                <div className="min-w-0">
                  <div className="text-[12px] font-semibold text-white whitespace-nowrap truncate">
                    Browser Call Center
                  </div>
                  <div className="text-[11px] text-[#C8B2D6] whitespace-nowrap truncate">
                    Auto call · #SN-4821
                  </div>
                </div>
              </div>

              <span className="font-mono text-[12px] font-semibold tabular-nums text-[#8CE2BF] shrink-0">
                {locale === 'bn'
                  ? toBengaliDigits(callState.timerText)
                  : callState.timerText}
              </span>
            </div>

            {/* Voice Waveform + Order Context */}
            <div className="mt-2.5 flex items-center justify-between gap-3 rounded-lg bg-[#190620] px-2.5 py-2 border border-white/8">
              <div className="min-w-0">
                <div className="text-[12px] font-medium text-white truncate">
                  {locale === 'bn' ? 'আরিফুর রহমান' : 'Arifur Rahman'}
                </div>
                <div className="text-[11px] text-white/65 truncate">
                  {locale === 'bn'
                    ? 'ধানমন্ডি · ৳১,৪৫০ COD'
                    : 'Dhanmondi · ৳1,450 COD'}
                </div>
              </div>

              {/* Crisp Audio Bars */}
              <div
                aria-hidden="true"
                className="flex h-6 items-end gap-[2.5px] shrink-0"
              >
                {WAVE_BAR_HEIGHTS.map((height, idx) => (
                  <span
                    key={idx}
                    className={`w-[2.5px] rounded-full ${
                      callState.phase === 'confirmed'
                        ? 'bg-[#8CE2BF] animate-wave-bar'
                        : callState.phase === 'ringing' || callState.phase === 'cancelled'
                          ? 'bg-[#C9A6DF] animate-wave-bar'
                          : 'bg-white/25'
                    }`}
                    style={{
                      height: `${Math.round(height * 0.72)}px`,
                      animationDelay: `${idx * 85}ms`,
                    }}
                  />
                ))}
              </div>
            </div>

            {/* Interactive Auto-Call 1/2 Test Buttons */}
            <div className="mt-2.5 grid grid-cols-2 gap-1.5">
              <button
                type="button"
                onClick={() => handleCallKeyClick('1')}
                aria-pressed={callState.keyPressed === '1'}
                className={`inline-flex items-center justify-center gap-1.5 rounded-lg border px-2 py-1.5 text-[11px] font-semibold transition-colors whitespace-nowrap focus-visible:outline-2 focus-visible:outline-white ${
                  callState.keyPressed === '1'
                    ? 'border-[#8CE2BF]/60 bg-[#0F8A5F]/25 text-[#8CE2BF]'
                    : 'border-white/15 bg-white/6 text-white/80 hover:bg-white/12'
                }`}
              >
                <CheckCircle2 className="h-3.5 w-3.5 shrink-0" strokeWidth={2} />
                <span>{locale === 'bn' ? '1 · Confirm' : '1 · Confirm'}</span>
              </button>

              <button
                type="button"
                onClick={() => handleCallKeyClick('2')}
                aria-pressed={callState.keyPressed === '2'}
                className={`inline-flex items-center justify-center gap-1.5 rounded-lg border px-2 py-1.5 text-[11px] font-semibold transition-colors whitespace-nowrap focus-visible:outline-2 focus-visible:outline-white ${
                  callState.keyPressed === '2'
                    ? 'border-[#DFC8EC]/60 bg-[#411550] text-white'
                    : 'border-white/15 bg-white/6 text-white/80 hover:bg-white/12'
                }`}
              >
                <XCircle className="h-3.5 w-3.5 shrink-0" strokeWidth={2} />
                <span>{locale === 'bn' ? '2 · Cancel' : '2 · Cancel'}</span>
              </button>
            </div>
          </div>

          {/* Dock 2: Live AI Inventory Reply Module with Human Takeover Toggle */}
          <div
            className={`rounded-xl border p-3 transition-[border-color,background-color] duration-200 ${
              activeBeat === 'ai_reply'
                ? 'border-[#C9A6DF]/65 bg-[#2A0D35]'
                : 'border-white/10 bg-[#230A2D]'
            }`}
          >
            <div className="flex items-center justify-between gap-2">
              <div className="flex items-center gap-2 min-w-0">
                <div className="flex h-7 w-7 items-center justify-center rounded-lg bg-[#411550] text-white shrink-0">
                  <MessageSquare className="h-3.5 w-3.5" strokeWidth={2} />
                </div>
                <div className="min-w-0">
                  <div className="text-[12px] font-semibold text-white whitespace-nowrap truncate">
                    AI Page Inbox
                  </div>
                  <div className="text-[11px] text-[#C8B2D6] whitespace-nowrap truncate">
                    {humanTakeover
                      ? locale === 'bn'
                        ? 'আপনি নিজে chat নিয়েছেন'
                        : 'Human agent active'
                      : locale === 'bn'
                        ? 'আসল stock থেকে উত্তর'
                        : 'Live stock verified'}
                  </div>
                </div>
              </div>
              <button
                type="button"
                onClick={() => {
                  setHumanTakeover((prev) => !prev);
                  onSelectBeat('ai_reply');
                }}
                aria-pressed={humanTakeover}
                className={`inline-flex items-center gap-1 rounded-md border px-2 py-1 text-[10.5px] font-semibold transition-colors whitespace-nowrap shrink-0 focus-visible:outline-2 focus-visible:outline-white ${
                  humanTakeover
                    ? 'border-[#8CE2BF]/55 bg-[#0F8A5F]/25 text-[#8CE2BF]'
                    : 'border-white/15 bg-white/6 text-[#DFC8EC] hover:bg-white/12'
                }`}
              >
                <UserCheck className="h-3 w-3 shrink-0" strokeWidth={2} />
                <span>
                  {humanTakeover
                    ? locale === 'bn'
                      ? 'AI চালু'
                      : 'Resume AI'
                    : locale === 'bn'
                      ? 'নিজে ঢুকুন'
                      : 'Take over'}
                </span>
              </button>
            </div>

            {/* Compact Live Chat Thread */}
            <div className="mt-2.5 space-y-1.5 text-[11.5px] leading-snug">
              <div className="rounded-lg bg-white/8 px-2.5 py-1.5 text-white/85">
                {locale === 'bn'
                  ? '“Cotton Panjabi L size আছে? ঢাকায় delivery কত?”'
                  : '“Is Cotton Panjabi size L in stock? Dhaka delivery?”'}
              </div>
              <div className="rounded-lg bg-[#411550]/85 border border-[#C9A6DF]/25 px-2.5 py-1.5 text-white">
                {humanTakeover
                  ? locale === 'bn'
                    ? '“আপনি এখন সরাসরি customer-কে reply দিচ্ছেন, AI থামানো আছে।”'
                    : '“You are replying directly to this customer, AI is paused.”'
                  : locale === 'bn'
                    ? '“L size ১৪ পিস আছে। ৳১,৪৫০ + ৳৭০ delivery = ৳১,৫২০। ঠিকানা দিলেই order নেবো।”'
                    : '“14 pcs of size L in stock. ৳1,450 + ৳70 delivery = ৳1,520. Share address to confirm.”'}
              </div>
            </div>

            <div className="mt-2 flex items-center justify-between gap-2 text-[10.5px] text-white/60">
              <span>
                {locale === 'bn'
                  ? 'বানিয়ে বলে না · Approve ছাড়া নিয়ম চালু হয় না'
                  : 'No guessing · Rules need seller approval'}
              </span>
              <span className="font-mono text-[#8CE2BF] tabular-nums whitespace-nowrap shrink-0">
                {locale === 'bn' ? 'Stock: ১৪' : 'Stock: 14'}
              </span>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
