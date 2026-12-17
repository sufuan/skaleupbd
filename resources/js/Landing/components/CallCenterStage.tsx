import { useEffect, useState } from 'react';
import {
  CheckCircle2,
  Clock,
  FileAudio,
  Info,
  Pause,
  PhoneCall,
  PhoneIncoming,
  PhoneMissed,
  PhoneOff,
  Play,
  ShieldCheck,
  XCircle,
} from 'lucide-react';
import type { Locale } from '../data/scalenowData';
import { formatCallTimer, type CallConsoleMode } from '../utils/journeyAndStages';
import { formatBdt, toBengaliDigits } from '../utils/pricing';

interface CallCenterStageProps {
  locale: Locale;
}

const RECORDING_BARS = [
  24, 42, 34, 66, 52, 84, 70, 44, 30, 58, 90, 74, 48, 36, 62, 78, 92, 60,
  40, 28, 54, 76, 64, 46, 38, 70, 86, 68, 42, 32, 50, 62, 40, 26,
];

export function CallCenterStage({ locale }: CallCenterStageProps) {
  const [mode, setMode] = useState<CallConsoleMode>('auto_call');

  // Auto-Call interactive state: timer strictly starts ONLY after customer answers
  const [autoAnswered, setAutoAnswered] = useState(false);
  const [autoSeconds, setAutoSeconds] = useState(0);
  const [autoChoice, setAutoChoice] = useState<'1' | '2' | null>(null);

  // Incoming Call interactive state
  const [incomingStatus, setIncomingStatus] = useState<'ringing' | 'answered' | 'missed'>('ringing');
  const [incomingSeconds, setIncomingSeconds] = useState(0);

  // Silent visual recording scrubber state
  const [recordingPlaying, setRecordingPlaying] = useState(true);
  const [recordingStep, setRecordingStep] = useState(11);

  // Live timer for Auto Call (runs strictly after pickup and before hangup)
  useEffect(() => {
    if (mode !== 'auto_call' || !autoAnswered || autoChoice !== null) return;
    const id = window.setInterval(() => {
      setAutoSeconds((prev) => (prev >= 59 ? 59 : prev + 1));
    }, 1000);
    return () => window.clearInterval(id);
  }, [mode, autoAnswered, autoChoice]);

  // Live timer for Incoming Call (runs strictly after answer)
  useEffect(() => {
    if (mode !== 'incoming' || incomingStatus !== 'answered') return;
    const id = window.setInterval(() => {
      setIncomingSeconds((prev) => (prev >= 59 ? 59 : prev + 1));
    }, 1000);
    return () => window.clearInterval(id);
  }, [mode, incomingStatus]);

  // Silent visual waveform progression
  useEffect(() => {
    if (mode !== 'recordings' || !recordingPlaying) return;
    if (
      typeof window !== 'undefined' &&
      window.matchMedia?.('(prefers-reduced-motion: reduce)').matches
    ) {
      return;
    }
    const id = window.setInterval(() => {
      setRecordingStep((prev) => (prev + 1) % RECORDING_BARS.length);
    }, 420);
    return () => window.clearInterval(id);
  }, [mode, recordingPlaying]);

  const handleAutoKey = (key: '1' | '2') => {
    if (!autoAnswered) {
      setAutoAnswered(true);
      setAutoSeconds(12);
    }
    setAutoChoice(key);
  };

  const resetAutoCall = () => {
    setAutoAnswered(false);
    setAutoSeconds(0);
    setAutoChoice(null);
  };

  const formattedAutoTimer =
    locale === 'bn'
      ? toBengaliDigits(formatCallTimer(autoSeconds))
      : formatCallTimer(autoSeconds);

  const formattedIncomingTimer =
    locale === 'bn'
      ? toBengaliDigits(formatCallTimer(incomingSeconds))
      : formatCallTimer(incomingSeconds);

  const recordingSeconds = Math.round((recordingStep / (RECORDING_BARS.length - 1)) * 42);
  const formattedRecordingTime =
    locale === 'bn'
      ? `${toBengaliDigits(formatCallTimer(recordingSeconds))} / ০০:৪২`
      : `${formatCallTimer(recordingSeconds)} / 00:42`;

  return (
    <section
      id="features"
      aria-labelledby="call-center-heading"
      className="relative overflow-x-clip bg-[#1A0621] py-16 sm:py-22 lg:py-28 text-white"
    >
      {/* Quiet architectural plum radial light, zero neon */}
      <div
        aria-hidden="true"
        className="pointer-events-none absolute inset-0"
        style={{
          background:
            'radial-gradient(60% 55% at 75% 32%, rgba(92, 31, 114, 0.42), transparent 72%)',
        }}
      />

      <div className="relative mx-auto max-w-[1360px] px-4 sm:px-6 lg:px-8">
        {/* Top Editorial Row */}
        <div className="grid grid-cols-1 lg:grid-cols-12 items-end gap-8 pb-10 sm:pb-12">
          <div className="lg:col-span-7">
            <div className="flex items-center gap-3 text-[13px] font-medium text-[#DFC8EC]">
              <span>
                {locale === 'bn'
                  ? 'Browser Call Center · আলাদা ফোন লাগে না'
                  : 'Browser Call Center · No separate handset needed'}
              </span>
            </div>
            <h2
              id="call-center-heading"
              className="mt-4 text-[1.95rem] sm:text-[2.65rem] lg:text-[3.1rem] font-bold leading-[1.12] tracking-[-0.025em] text-white"
            >
              {locale === 'bn'
                ? 'Call বাজবে browser-এ, customer-এর পুরো ইতিহাস সামনেই খোলা'
                : 'Calls ring right in your browser, with the buyer’s order already open'}
            </h2>
          </div>

          <div className="lg:col-span-5">
            <p className="text-[15.5px] leading-relaxed text-[#DFC8EC]">
              {locale === 'bn'
                ? 'Auto call-এ customer 1 চাপলেই confirm, 2 চাপলে cancel। Incoming call না ধরলে Missed Calls-এ জমা থাকে, আর প্রতিটা call-এর recording থাকে। Timer শুধু customer ধরার পর চলে।'
                : 'Auto-calls let buyers press 1 to confirm or 2 to cancel. Unanswered incoming calls log to Missed Calls, every call is recorded, and the timer starts only after pickup.'}
            </p>
          </div>
        </div>

        {/* Mode Selector Tabs (3 Real Modes from Pack) */}
        <div
          role="tablist"
          aria-label={locale === 'bn' ? 'Call Center মোড' : 'Call Center modes'}
          className="inline-flex flex-wrap items-center gap-2 rounded-xl border border-white/14 bg-[#250B2E] p-1.5"
        >
          {(
            [
              {
                id: 'auto_call',
                icon: PhoneCall,
                bn: 'Auto Call (1/2)',
                en: 'Auto Call (1/2)',
              },
              {
                id: 'incoming',
                icon: PhoneIncoming,
                bn: 'Incoming ও Missed Call',
                en: 'Incoming & Missed Calls',
              },
              {
                id: 'recordings',
                icon: FileAudio,
                bn: 'Call Record ও Recording',
                en: 'Call Log & Recordings',
              },
            ] as const
          ).map((tab) => {
            const Icon = tab.icon;
            const selected = mode === tab.id;
            return (
              <button
                key={tab.id}
                type="button"
                role="tab"
                aria-selected={selected}
                onClick={() => setMode(tab.id)}
                className={`inline-flex min-h-10 items-center gap-2 rounded-lg px-4 py-2 text-[13.5px] font-semibold transition-colors whitespace-nowrap focus-visible:outline-2 focus-visible:outline-white ${
                  selected
                    ? 'bg-[#411550] text-white border border-[#C9A6DF]/45'
                    : 'text-[#DFC8EC] hover:text-white hover:bg-white/6 border border-transparent'
                }`}
              >
                <Icon className="h-4 w-4 shrink-0" strokeWidth={1.9} />
                <span>{locale === 'bn' ? tab.bn : tab.en}</span>
              </button>
            );
          })}
        </div>

        {/* Interactive Acoustic Switchboard Stage */}
        <div
          data-testid="call-center-console"
          data-mode={mode}
          className="mt-6 grid grid-cols-1 lg:grid-cols-12 gap-6 rounded-2xl border border-white/14 bg-[#240A2D] p-5 sm:p-7"
        >
          {/* Left Acoustic Dialer / Live Call Field (7 cols) */}
          <div className="lg:col-span-7 flex flex-col justify-between rounded-xl border border-white/12 bg-[#17051D] p-5 sm:p-6">
            {mode === 'auto_call' && (
              <div className="animate-card-in flex h-full flex-col justify-between gap-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                  <div className="flex items-center gap-4">
                    {/* Concentric Silent Acoustic Pulse Rings */}
                    <div className="relative flex h-14 w-14 items-center justify-center rounded-2xl bg-[#411550] border border-[#C9A6DF]/35 shrink-0">
                      {autoChoice === null && (
                        <>
                          <span
                            aria-hidden="true"
                            className="animate-ring-halo absolute -inset-1.5 rounded-2xl border border-[#8CE2BF]/55"
                          />
                          <span
                            aria-hidden="true"
                            className="animate-ring-halo absolute -inset-3 rounded-2xl border border-[#C9A6DF]/30"
                            style={{ animationDelay: '550ms' }}
                          />
                        </>
                      )}
                      <PhoneCall className="h-6 w-6 text-white" strokeWidth={1.9} />
                    </div>

                    <div>
                      <div className="text-[12px] font-medium text-[#C9A6DF]">
                        {autoChoice === '1'
                          ? locale === 'bn'
                            ? 'Confirmed · 1 চাপা হয়েছে'
                            : 'Confirmed · Key 1 pressed'
                          : autoChoice === '2'
                            ? locale === 'bn'
                              ? 'Cancelled · 2 চাপা হয়েছে'
                              : 'Cancelled · Key 2 pressed'
                            : autoAnswered
                              ? locale === 'bn'
                                ? 'Customer call ধরেছেন, ভয়েস বার্তা চলছে'
                                : 'Customer answered, prompt active'
                              : locale === 'bn'
                                ? 'Customer-এর ফোনে ring হচ্ছে…'
                                : 'Ringing customer phone…'}
                      </div>
                      <div className="mt-0.5 text-[19px] font-bold text-white">
                        {locale === 'bn' ? 'রাশেদুল করিম · ০১৭১৬-XXXXXX' : 'Rashedul Karim · 01716-XXXXXX'}
                      </div>
                    </div>
                  </div>

                  {/* Call Timer strictly 00:00 until answered */}
                  <div className="text-right">
                    <div className="font-mono text-[26px] font-bold tracking-tight tabular-nums text-[#8CE2BF] leading-none">
                      {formattedAutoTimer}
                    </div>
                    <div className="mt-1 inline-flex items-center gap-1 text-[11px] text-white/60">
                      <Clock className="h-3 w-3" strokeWidth={2} />
                      <span>
                        {autoAnswered
                          ? locale === 'bn'
                            ? 'ধরার পর থেকে গণনা'
                            : 'Counting post-pickup'
                          : locale === 'bn'
                            ? 'ধরলে timer শুরু হবে'
                            : 'Starts on pickup'}
                      </span>
                    </div>
                  </div>
                </div>

                {/* Silent Visual Voice Script Caption */}
                <div className="rounded-xl border border-white/10 bg-[#23092B] p-4">
                  <div className="flex items-center justify-between gap-3">
                    <span className="font-mono text-[11px] text-[#C9A6DF]">
                      {locale === 'bn' ? 'AUTO VOICE PROMPT (নীরব প্রিভিউ)' : 'AUTO VOICE PROMPT (SILENT PREVIEW)'}
                    </span>
                    <div className="flex h-5 items-end gap-[2.5px]" aria-hidden="true">
                      {[10, 18, 14, 22, 16, 20, 12, 18].map((h, i) => (
                        <span
                          key={i}
                          className={`w-[2.5px] rounded-full ${
                            autoAnswered && autoChoice === null
                              ? 'bg-[#8CE2BF] animate-wave-bar'
                              : 'bg-[#C9A6DF]/45'
                          }`}
                          style={{ height: `${h}px`, animationDelay: `${i * 90}ms` }}
                        />
                      ))}
                    </div>
                  </div>
                  <p className="mt-2.5 text-[14.5px] leading-relaxed text-white/90">
                    {locale === 'bn'
                      ? '“আসসালামু আলাইকুম, আপনার ৳১,৮৫০ টাকার Cotton Panjabi order-টি confirm করতে ১ চাপুন, আর cancel করতে ২ চাপুন।”'
                      : '“Hello, please press 1 to confirm your ৳1,850 Cotton Panjabi COD order, or press 2 to cancel.”'}
                  </p>
                </div>

                {/* Interactive Controls: Pickup + 1 / 2 Keypad */}
                <div className="flex flex-wrap items-center gap-2.5">
                  {!autoAnswered ? (
                    <button
                      type="button"
                      onClick={() => setAutoAnswered(true)}
                      className="inline-flex min-h-11 items-center gap-2 rounded-xl bg-[#0F8A5F] px-4 py-2.5 text-[13.5px] font-semibold text-white hover:bg-[#0B6E4B] transition-colors whitespace-nowrap"
                    >
                      <PhoneCall className="h-4 w-4" strokeWidth={2} />
                      <span>{locale === 'bn' ? 'Customer ধরলো (Timer চালু)' : 'Customer answers (Start timer)'}</span>
                    </button>
                  ) : (
                    <button
                      type="button"
                      onClick={resetAutoCall}
                      className="inline-flex min-h-11 items-center gap-2 rounded-xl border border-white/18 bg-white/6 px-3.5 py-2 text-[13px] font-medium text-white/85 hover:bg-white/12 transition-colors whitespace-nowrap"
                    >
                      <span>{locale === 'bn' ? 'আবার দেখুন' : 'Replay call'}</span>
                    </button>
                  )}

                  <button
                    type="button"
                    onClick={() => handleAutoKey('1')}
                    aria-pressed={autoChoice === '1'}
                    className={`inline-flex min-h-11 items-center gap-1.5 rounded-xl border px-4 py-2.5 text-[13.5px] font-semibold transition-colors whitespace-nowrap ${
                      autoChoice === '1'
                        ? 'border-[#8CE2BF] bg-[#0F8A5F]/25 text-[#8CE2BF]'
                        : 'border-white/18 bg-white/8 text-white hover:bg-white/14'
                    }`}
                  >
                    <CheckCircle2 className="h-4 w-4" strokeWidth={2} />
                    <span>{locale === 'bn' ? '1 চাপুন · Confirm' : 'Press 1 · Confirm'}</span>
                  </button>

                  <button
                    type="button"
                    onClick={() => handleAutoKey('2')}
                    aria-pressed={autoChoice === '2'}
                    className={`inline-flex min-h-11 items-center gap-1.5 rounded-xl border px-4 py-2.5 text-[13.5px] font-semibold transition-colors whitespace-nowrap ${
                      autoChoice === '2'
                        ? 'border-[#DFC8EC] bg-[#411550] text-white'
                        : 'border-white/18 bg-white/8 text-white hover:bg-white/14'
                    }`}
                  >
                    <XCircle className="h-4 w-4" strokeWidth={2} />
                    <span>{locale === 'bn' ? '2 চাপুন · Cancel' : 'Press 2 · Cancel'}</span>
                  </button>
                </div>
              </div>
            )}

            {mode === 'incoming' && (
              <div className="animate-card-in flex h-full flex-col justify-between gap-6">
                <div className="flex flex-wrap items-center justify-between gap-4">
                  <div className="flex items-center gap-4">
                    <div className="relative flex h-14 w-14 items-center justify-center rounded-2xl bg-[#411550] border border-[#8CE2BF]/40 shrink-0">
                      {incomingStatus === 'ringing' && (
                        <span
                          aria-hidden="true"
                          className="animate-ring-halo absolute -inset-2 rounded-2xl border border-[#8CE2BF]/60"
                        />
                      )}
                      {incomingStatus === 'missed' ? (
                        <PhoneMissed className="h-6 w-6 text-[#DFC8EC]" strokeWidth={1.9} />
                      ) : (
                        <PhoneIncoming className="h-6 w-6 text-[#8CE2BF]" strokeWidth={1.9} />
                      )}
                    </div>

                    <div>
                      <div className="text-[12px] font-medium text-[#8CE2BF]">
                        {incomingStatus === 'ringing'
                          ? locale === 'bn'
                            ? 'Browser-এ incoming call বাজছে…'
                            : 'Incoming call ringing in browser…'
                          : incomingStatus === 'answered'
                            ? locale === 'bn'
                              ? 'কথা চলছে, Order তথ্য সামনেই খোলা'
                              : 'Connected, order details open'
                            : locale === 'bn'
                              ? 'Missed Calls তালিকায় জমা হয়েছে'
                              : 'Logged automatically to Missed Calls'}
                      </div>
                      <div className="mt-0.5 text-[19px] font-bold text-white">
                        {locale === 'bn' ? 'তানভীর আহমেদ · ০১৮১৯-XXXXXX' : 'Tanvir Ahmed · 01819-XXXXXX'}
                      </div>
                    </div>
                  </div>

                  <div className="font-mono text-[24px] font-bold tabular-nums text-[#8CE2BF]">
                    {formattedIncomingTimer}
                  </div>
                </div>

                {incomingStatus === 'missed' ? (
                  <div className="rounded-xl border border-[#C9A6DF]/35 bg-[#2A0D35] p-4">
                    <div className="flex items-center justify-between text-[12px] font-semibold text-[#DFC8EC]">
                      <span className="inline-flex items-center gap-1.5">
                        <PhoneMissed className="h-4 w-4" strokeWidth={2} />
                        {locale === 'bn' ? 'Missed Calls তালিকা (১টি নতুন)' : 'Missed Calls Queue (1 new)'}
                      </span>
                      <span className="font-mono">JUST NOW</span>
                    </div>
                    <p className="mt-2 text-[14px] text-white/90">
                      {locale === 'bn'
                        ? 'তানভীর আহমেদ (Order #SN-4998): এক click-এ আবার callback করা যাবে।'
                        : 'Tanvir Ahmed (Order #SN-4998): ready for one-click callback from the desk.'}
                    </p>
                  </div>
                ) : (
                  <div className="rounded-xl border border-white/10 bg-[#23092B] p-4 text-[14px] text-white/85">
                    {locale === 'bn'
                      ? 'Call ধরার আগেই customer-এর নাম, ঠিকানা, আগের ৫টি delivered parcel আর বর্তমান #SN-4998 order ডানে খুলে গেছে।'
                      : 'Before you even pick up, the buyer’s name, address, 5 past delivered parcels, and active order #SN-4998 open on the right.'}
                  </div>
                )}

                <div className="flex flex-wrap items-center gap-2.5">
                  <button
                    type="button"
                    onClick={() => {
                      setIncomingStatus('answered');
                      setIncomingSeconds(1);
                    }}
                    className="inline-flex min-h-11 items-center gap-2 rounded-xl bg-[#0F8A5F] px-4 py-2.5 text-[13.5px] font-semibold text-white hover:bg-[#0B6E4B] transition-colors whitespace-nowrap"
                  >
                    <PhoneCall className="h-4 w-4" strokeWidth={2} />
                    <span>{locale === 'bn' ? 'Call ধরুন' : 'Answer in browser'}</span>
                  </button>

                  <button
                    type="button"
                    onClick={() => {
                      setIncomingStatus('missed');
                      setIncomingSeconds(0);
                    }}
                    className="inline-flex min-h-11 items-center gap-2 rounded-xl border border-white/18 bg-white/8 px-4 py-2.5 text-[13.5px] font-semibold text-white hover:bg-white/14 transition-colors whitespace-nowrap"
                  >
                    <PhoneOff className="h-4 w-4" strokeWidth={2} />
                    <span>{locale === 'bn' ? 'না ধরলে (Missed Call)' : 'Simulate Missed Call'}</span>
                  </button>
                </div>
              </div>
            )}

            {mode === 'recordings' && (
              <div className="animate-card-in flex h-full flex-col justify-between gap-6">
                <div className="flex items-center justify-between gap-3">
                  <div>
                    <div className="text-[12px] font-medium text-[#C9A6DF]">
                      {locale === 'bn' ? 'প্রতিটা call-এর record ও recording' : 'Every call logged & recorded'}
                    </div>
                    <div className="mt-0.5 text-[18px] font-bold text-white">
                      {locale === 'bn' ? 'Order #SN-4792 · সালমা খাতুন' : 'Order #SN-4792 · Salma Khatun'}
                    </div>
                  </div>
                  <span className="font-mono text-[13px] font-semibold text-[#8CE2BF] tabular-nums">
                    {formattedRecordingTime}
                  </span>
                </div>

                {/* Silent Visual Waveform Scrubber */}
                <div className="rounded-xl border border-white/12 bg-[#23092B] p-4">
                  <div className="flex items-center gap-3">
                    <button
                      type="button"
                      onClick={() => setRecordingPlaying((p) => !p)}
                      aria-label={
                        recordingPlaying
                          ? locale === 'bn'
                            ? 'Waveform থামান'
                            : 'Pause visual waveform'
                          : locale === 'bn'
                            ? 'Waveform চালান'
                            : 'Play visual waveform'
                      }
                      className="inline-flex h-10 w-10 items-center justify-center rounded-lg bg-[#411550] text-white hover:bg-[#571D6B] shrink-0"
                    >
                      {recordingPlaying ? (
                        <Pause className="h-4 w-4" strokeWidth={2} />
                      ) : (
                        <Play className="h-4 w-4" strokeWidth={2} />
                      )}
                    </button>

                    <div
                      className="flex flex-1 h-12 items-center gap-[3px] overflow-hidden"
                      aria-hidden="true"
                    >
                      {RECORDING_BARS.map((height, idx) => {
                        const isPlayed = idx <= recordingStep;
                        return (
                          <span
                            key={idx}
                            className={`flex-1 rounded-full transition-colors duration-200 ${
                              isPlayed ? 'bg-[#8CE2BF]' : 'bg-white/20'
                            }`}
                            style={{ height: `${Math.round(height * 0.48)}px` }}
                          />
                        );
                      })}
                    </div>
                  </div>
                  <div className="mt-2.5 flex items-center justify-between text-[11.5px] text-white/60">
                    <span>
                      {locale === 'bn' ? 'Outbound Confirmation · 1 চেপে Confirmed' : 'Outbound Confirmation · Key 1 Confirmed'}
                    </span>
                    <span className="font-mono">SAVED</span>
                  </div>
                </div>

                <div className="grid grid-cols-2 gap-3 text-[12.5px]">
                  <div className="rounded-lg border border-white/10 bg-white/5 px-3 py-2.5">
                    <div className="text-white/60">{locale === 'bn' ? 'Call ধরেছেন' : 'Answered after'}</div>
                    <div className="mt-0.5 font-mono font-semibold text-white">
                      {locale === 'bn' ? '৭ সেকেন্ড রিং' : '7s ring'}
                    </div>
                  </div>
                  <div className="rounded-lg border border-white/10 bg-white/5 px-3 py-2.5">
                    <div className="text-white/60">{locale === 'bn' ? 'বিলকৃত সময়' : 'Talk duration'}</div>
                    <div className="mt-0.5 font-mono font-semibold text-[#8CE2BF]">
                      {locale === 'bn' ? '০০:৪২ (ধরার পর)' : '00:42 (post-pickup)'}
                    </div>
                  </div>
                </div>
              </div>
            )}
          </div>

          {/* Right Live Caller Context Panel (5 cols): Order & History Open Side-by-Side */}
          <div className="lg:col-span-5 rounded-xl bg-white p-5 sm:p-6 text-[#1C0823] flex flex-col justify-between">
            <div>
              <div className="flex items-center justify-between border-b border-[#EFE8F4] pb-3">
                <span className="text-[12px] font-semibold text-[#411550]">
                  {locale === 'bn' ? 'Call-এর সাথে খোলা Customer কার্ড' : 'Live Customer Card on Call'}
                </span>
                <span className="font-mono text-[12px] font-bold text-[#1C0823]">
                  {mode === 'incoming' ? '#SN-4998' : mode === 'recordings' ? '#SN-4792' : '#SN-5104'}
                </span>
              </div>

              <div className="mt-4">
                <div className="text-[17px] font-bold text-[#1C0823]">
                  {mode === 'incoming'
                    ? locale === 'bn'
                      ? 'তানভীর আহমেদ'
                      : 'Tanvir Ahmed'
                    : mode === 'recordings'
                      ? locale === 'bn'
                        ? 'সালমা খাতুন'
                        : 'Salma Khatun'
                      : locale === 'bn'
                        ? 'রাশেদুল করিম'
                        : 'Rashedul Karim'}
                </div>
                <div className="mt-1 text-[13px] text-[#5B4566]">
                  {mode === 'incoming'
                    ? locale === 'bn'
                      ? 'উত্তরা সেক্টর ১১, ঢাকা'
                      : 'Uttara Sector 11, Dhaka'
                    : locale === 'bn'
                      ? 'বনশ্রী ব্লক সি, ঢাকা'
                      : 'Banasree Block C, Dhaka'}
                </div>
              </div>

              <div className="mt-4 space-y-2.5 border-y border-[#EFE8F4] py-3.5 text-[13px]">
                <div className="flex items-center justify-between">
                  <span className="text-[#5B4566]">{locale === 'bn' ? 'পণ্য' : 'Item'}</span>
                  <span className="font-semibold">
                    {mode === 'incoming' ? 'Linen Shirt · M (×2)' : 'Cotton Panjabi · L'}
                  </span>
                </div>
                <div className="flex items-center justify-between">
                  <span className="text-[#5B4566]">{locale === 'bn' ? 'COD পরিমাণ' : 'COD amount'}</span>
                  <span className="font-mono font-bold text-[#411550] tabular-nums">
                    {formatBdt(mode === 'incoming' ? 2250 : 1850, locale)}
                  </span>
                </div>
                <div className="flex items-center justify-between">
                  <span className="text-[#5B4566]">{locale === 'bn' ? 'নিজের courier ইতিহাস' : 'Own courier history'}</span>
                  <span className="inline-flex items-center gap-1 font-mono font-semibold text-[#0B6E4B] tabular-nums">
                    <ShieldCheck className="h-3.5 w-3.5" strokeWidth={2} />
                    {locale === 'bn' ? '৫/৫ · ১০০%' : '5/5 · 100%'}
                  </span>
                </div>
                <div className="flex items-center justify-between">
                  <span className="text-[#5B4566]">{locale === 'bn' ? 'বর্তমান Status' : 'Live Status'}</span>
                  <span
                    className={`font-semibold ${
                      mode === 'auto_call' && autoChoice === '2'
                        ? 'text-[#411550]'
                        : 'text-[#0B6E4B]'
                    }`}
                  >
                    {mode === 'auto_call'
                      ? autoChoice === '1'
                        ? 'Ready to Ship'
                        : autoChoice === '2'
                          ? 'Cancelled'
                          : 'Pending Call'
                      : 'Ready to Ship'}
                  </span>
                </div>
              </div>
            </div>

            <div className="mt-4 text-[12px] text-[#5B4566]">
              {locale === 'bn'
                ? 'আলাদা মোবাইল হাতে নিয়ে নম্বর খুঁজে ডায়াল করার ঝামেলা নাই, এক স্ক্রিনেই call আর order।'
                : 'No searching numbers on a separate phone, calling and order details stay together.'}
            </div>
          </div>
        </div>

        {/* Honest Limitation Line (Pack Mandatory Transparency) */}
        <div className="mt-6 flex items-start sm:items-center gap-3 border-t border-white/12 pt-5 text-[13.5px] text-[#DFC8EC]">
          <Info className="h-4.5 w-4.5 text-[#8CE2BF] shrink-0 mt-0.5 sm:mt-0" strokeWidth={1.9} />
          <p>
            {locale === 'bn'
              ? 'সৎভাবে জানিয়ে রাখি: Call Center সুবিধা Growth ও Enterprise pack-এ আছে। Call-এর minute আর নিজের নম্বর আলাদা করে নিতে হয়।'
              : 'Upfront transparency: Call Center is included in Growth and Enterprise packs. Call minutes and your own phone number are obtained separately.'}
          </p>
        </div>
      </div>
    </section>
  );
}
