import { useState, useRef, useEffect } from 'react';
import { askDesignAi } from '../aiClient';
import {
  AlertCircle,
  Check,
  Crosshair,
  Loader2,
  Send,
  Sparkles,
  Undo2,
  X,
} from 'lucide-react';
import type {
  AiChatMessage,
  Language,
  SelectedElementTarget,
  StoreConfig,
} from '../types/store';

interface AiDesignAssistantProps {
  config: StoreConfig;
  uiLanguage: Language;
  open: boolean;
  onOpenChange: (open: boolean) => void;
  activeTarget: SelectedElementTarget | null;
  onClearTarget: () => void;
  onApplyAiConfig: (nextConfig: StoreConfig) => void;
  onUndoToSnapshot: (snapshot: StoreConfig) => void;
  rightDrawerOpen?: boolean;
}

function getContextualSuggestions(
  target: SelectedElementTarget | null,
  uiLanguage: Language
): string[] {
  if (!target) {
    return [
      'button ta lal koro',
      'ফন্টটা একটু বদলে দাও',
      'offer section upore nao',
      'Switch hero to Minimal',
    ];
  }
  switch (target.elementKind) {
    case 'button':
      return uiLanguage === 'bn'
        ? [
            'বাটনটার ব্যাকগ্রাউন্ড যেন কালো হয়',
            'বাটনের টেক্সট "Order Now" করো',
            'বাটনটা রাউন্ডেড পিল বানাও',
            'বাটনটার রঙ লাল করো',
          ]
        : [
            'বাটনটার ব্যাকগ্রাউন্ড যেন কালো হয়',
            'Change text to Order Now',
            'Make it pill rounded',
            'Make background red',
          ];
    case 'title':
      return [
        'শিরোনামটা আরও বড় করো',
        'টেক্সট রঙ গাঢ় সবুজ করো',
        'Make headline shorter & bolder',
      ];
    case 'subtitle':
    case 'promoTitle':
      return [
        'লেখাটা আরও আকর্ষণীয় করো',
        'রঙ গাঢ় নীল করো',
        'Reset style',
      ];
    case 'section':
      return [
        'এই সেকশনটা উপরে নাও',
        'টেমপ্লেট বদলাও',
        'ব্যাকগ্রাউন্ড হালকা ক্রিম করো',
        'সেকশনটি লুকিয়ে রাখো',
      ];
  }
}

export function AiDesignAssistant({
  config,
  uiLanguage,
  open,
  onOpenChange,
  activeTarget,
  onClearTarget,
  onApplyAiConfig,
  onUndoToSnapshot,
  rightDrawerOpen = false,
}: AiDesignAssistantProps) {
  const [input, setInput] = useState('');
  const [loading, setLoading] = useState(false);
  const [messages, setMessages] = useState<AiChatMessage[]>([
    {
      id: 'welcome',
      role: 'assistant',
      text:
        uiLanguage === 'bn'
          ? 'আসসালামু আলাইকুম! যেকোনো সেকশন বা বাটনে ক্লিক করে তার AI আইকনে চাপুন, অথবা এখানে বাংলা, English বা Banglish-এ আপনার পরিবর্তনের কথা লিখুন।'
          : 'Hi! Click any section or button in the preview and tap its AI icon, or type here in Bangla, English, or Banglish to style your store.',
      timestamp: '',
    },
  ]);

  const scrollRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLInputElement>(null);

  useEffect(() => {
    if (open) {
      scrollRef.current?.scrollTo({
        top: scrollRef.current.scrollHeight,
        behavior: 'smooth',
      });
      const timer = window.setTimeout(() => inputRef.current?.focus(), 60);
      return () => window.clearTimeout(timer);
    }
  }, [open, messages, loading, activeTarget]);

  const sendPrompt = async (promptText: string) => {
    const trimmed = promptText.trim();
    if (!trimmed || loading) return;

    const targetBadge = activeTarget
      ? `[${uiLanguage === 'bn' ? activeTarget.labelBn : activeTarget.labelEn}] `
      : '';

    const userMsg: AiChatMessage = {
      id: `u-${Date.now()}`,
      role: 'user',
      text: `${targetBadge}${trimmed}`,
      timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
    };

    const previousSnapshot = config;
    setMessages((prev) => [...prev, userMsg]);
    setInput('');
    setLoading(true);

    try {
      const { ok: responseOk, data } = await askDesignAi(trimmed, config, activeTarget);

      if (!responseOk || data.error) {
        setMessages((prev) => [
          ...prev,
          {
            id: `e-${Date.now()}`,
            role: 'assistant',
            text: data.error || 'Could not reach the AI Design Assistant right now.',
            timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
            error: true,
          },
        ]);
        return;
      }

      if (data.didChange && data.updatedConfig) {
        onApplyAiConfig(data.updatedConfig);
      }

      setMessages((prev) => [
        ...prev,
        {
          id: `a-${Date.now()}`,
          role: 'assistant',
          text: data.reply || 'Done!',
          timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
          changes: data.appliedChanges,
          canUndo: Boolean(data.didChange && data.updatedConfig),
          previousConfigSnapshot: data.didChange ? previousSnapshot : undefined,
        },
      ]);
    } catch {
      setMessages((prev) => [
        ...prev,
        {
          id: `e-${Date.now()}`,
          role: 'assistant',
          text:
            uiLanguage === 'bn'
              ? 'সার্ভারের সাথে সংযোগ স্থাপন করা যায়নি। অনুগ্রহ করে আবার চেষ্টা করুন।'
              : 'Network error connecting to the AI assistant. Please try again.',
          timestamp: new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' }),
          error: true,
        },
      ]);
    } finally {
      setLoading(false);
    }
  };

  const handleUndoMessage = (msgId: string, snapshot: StoreConfig) => {
    onUndoToSnapshot(snapshot);
    setMessages((prev) =>
      prev.map((m) => (m.id === msgId ? { ...m, undone: true } : m))
    );
  };

  const suggestions = getContextualSuggestions(activeTarget, uiLanguage);

  const placeholder = activeTarget
    ? activeTarget.elementKind === 'button'
      ? uiLanguage === 'bn'
        ? 'যেমন: বাটনটার ব্যাকগ্রাউন্ড যেন কালো হয়...'
        : 'e.g. বাটনটার ব্যাকগ্রাউন্ড যেন কালো হয় / make it black...'
      : uiLanguage === 'bn'
      ? `${activeTarget.labelBn} কীভাবে বদলাবেন লিখুন...`
      : `Describe how to edit ${activeTarget.labelEn}...`
    : uiLanguage === 'bn'
    ? 'যেমন: button ta lal koro...'
    : 'e.g. button ta lal koro, ফন্ট বদলাও...';

  return (
    <div
      className={`fixed bottom-5 right-5 z-40 flex flex-col items-end transition-all duration-200 ${
        rightDrawerOpen ? 'lg:right-[360px]' : 'lg:right-6'
      }`}
    >
      {open && (
        <section
          aria-label="AI Design Assistant"
          className="ai-pop-in mb-3 w-[356px] max-w-[calc(100vw-2rem)] h-[476px] max-h-[72vh] rounded-2xl bg-white border border-slate-200/90 shadow-[0_20px_50px_-15px_rgba(15,23,42,0.28)] flex flex-col overflow-hidden"
        >
          {/* Header */}
          <div className="px-4 py-3 bg-slate-900 text-white flex items-center justify-between gap-3 shrink-0">
            <div className="flex items-center gap-2.5 min-w-0">
              <span className="w-7 h-7 rounded-lg bg-gradient-to-br from-teal-500 to-emerald-500 text-white inline-flex items-center justify-center shrink-0 shadow-xs">
                <Sparkles className="w-4 h-4" />
              </span>
              <div className="min-w-0">
                <h2 className="text-xs font-bold truncate">AI দিয়ে ডিজাইন করুন</h2>
                <p className="text-[11px] text-slate-300 truncate">
                  Bangla · English · Banglish
                </p>
              </div>
            </div>
            <button
              type="button"
              onClick={() => onOpenChange(false)}
              aria-label="Close AI Design Assistant"
              className="w-7 h-7 rounded-lg inline-flex items-center justify-center text-slate-300 hover:bg-white/10 hover:text-white transition-colors"
            >
              <X className="w-4 h-4" />
            </button>
          </div>

          {/* Active Selection Scope Strip */}
          {activeTarget && (
            <div
              data-testid="ai-selected-target-bar"
              className="px-3.5 py-2 bg-teal-50/90 border-b border-teal-200/80 flex items-center justify-between gap-2 shrink-0"
            >
              <div className="flex items-center gap-1.5 min-w-0">
                <Crosshair className="w-3.5 h-3.5 text-teal-700 shrink-0" />
                <span className="text-[11px] font-semibold text-teal-900 truncate">
                  {uiLanguage === 'bn' ? 'সিলেক্টেড: ' : 'Editing: '}
                  {uiLanguage === 'bn' ? activeTarget.labelBn : activeTarget.labelEn}
                </span>
              </div>
              <button
                type="button"
                onClick={onClearTarget}
                className="text-[10px] font-semibold text-teal-700 hover:text-teal-950 px-1.5 py-0.5 rounded bg-white/80 border border-teal-200 whitespace-nowrap shrink-0"
              >
                {uiLanguage === 'bn' ? 'পুরো স্টোর' : 'Whole store'}
              </button>
            </div>
          )}

          {/* Messages */}
          <div
            ref={scrollRef}
            className="flex-1 overflow-y-auto builder-scroll p-3.5 space-y-3 bg-slate-50/70"
          >
            {messages.map((msg) => (
              <div
                key={msg.id}
                className={`flex flex-col ${
                  msg.role === 'user' ? 'items-end' : 'items-start'
                }`}
              >
                <div
                  className={`max-w-[90%] rounded-2xl px-3.5 py-2.5 text-xs leading-relaxed ${
                    msg.role === 'user'
                      ? 'bg-slate-900 text-white rounded-br-sm'
                      : msg.error
                      ? 'bg-rose-50 border border-rose-200 text-rose-800 rounded-bl-sm'
                      : 'bg-white border border-slate-200/90 text-slate-800 rounded-bl-sm shadow-[0_1px_2px_rgba(15,23,42,0.03)]'
                  }`}
                >
                  {msg.error && (
                    <div className="flex items-center gap-1.5 font-semibold text-rose-700 mb-1">
                      <AlertCircle className="w-3.5 h-3.5 shrink-0" />
                      <span>Error</span>
                    </div>
                  )}
                  <p className="whitespace-pre-wrap">{msg.text}</p>

                  {msg.changes && msg.changes.length > 0 && (
                    <div className="mt-2 pt-2 border-t border-slate-100 space-y-1">
                      {msg.changes.map((c, idx) => (
                        <div
                          key={idx}
                          className="flex items-start gap-1.5 text-[11px] text-teal-800 font-medium"
                        >
                          <Check className="w-3.5 h-3.5 text-teal-600 shrink-0 mt-0.5" />
                          <span>{uiLanguage === 'bn' ? c.summaryBn : c.summaryEn}</span>
                        </div>
                      ))}
                    </div>
                  )}

                  {msg.canUndo && msg.previousConfigSnapshot && (
                    <div className="mt-2.5 pt-2 border-t border-slate-100">
                      {msg.undone ? (
                        <span className="text-[11px] font-medium text-slate-400">
                          {uiLanguage === 'bn' ? 'পরিবর্তন আনডু করা হয়েছে' : 'Change reverted'}
                        </span>
                      ) : (
                        <button
                          type="button"
                          onClick={() =>
                            handleUndoMessage(msg.id, msg.previousConfigSnapshot!)
                          }
                          className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-slate-100 hover:bg-slate-200 text-slate-800 text-[11px] font-semibold transition-colors"
                        >
                          <Undo2 className="w-3 h-3" />
                          <span>{uiLanguage === 'bn' ? 'আনডু করুন' : 'Undo change'}</span>
                        </button>
                      )}
                    </div>
                  )}
                </div>
              </div>
            ))}

            {loading && (
              <div className="flex items-center gap-2 text-xs text-slate-500 px-1">
                <Loader2 className="w-3.5 h-3.5 animate-spin text-teal-700" />
                <span>
                  {uiLanguage === 'bn'
                    ? 'ডিজাইন আপডেট হচ্ছে...'
                    : 'Applying design update...'}
                </span>
              </div>
            )}
          </div>

          {/* Context-aware quick prompts */}
          <div className="px-3 py-2 bg-white border-t border-slate-100 flex items-center gap-1.5 overflow-x-auto builder-scroll shrink-0">
            {suggestions.map((s) => (
              <button
                key={s}
                type="button"
                disabled={loading}
                onClick={() => sendPrompt(s)}
                className="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-teal-50 hover:text-teal-800 text-[11px] font-medium text-slate-700 whitespace-nowrap shrink-0 transition-colors disabled:opacity-50"
              >
                {s}
              </button>
            ))}
          </div>

          {/* Input Bar */}
          <form
            onSubmit={(e) => {
              e.preventDefault();
              sendPrompt(input);
            }}
            className="p-2.5 bg-white border-t border-slate-200 flex items-center gap-2 shrink-0"
          >
            <label htmlFor="ai-design-prompt" className="sr-only">
              Describe your design change
            </label>
            <input
              id="ai-design-prompt"
              ref={inputRef}
              type="text"
              value={input}
              disabled={loading}
              onChange={(e) => setInput(e.target.value)}
              placeholder={placeholder}
              className="flex-1 px-3 py-2 rounded-xl border border-slate-300 bg-slate-50 text-xs text-slate-900 focus:outline-none focus:bg-white focus:border-teal-600"
            />
            <button
              type="submit"
              disabled={loading || !input.trim()}
              aria-label="Send design instruction"
              className="w-9 h-9 rounded-xl bg-teal-700 text-white inline-flex items-center justify-center hover:bg-teal-800 disabled:opacity-40 transition-colors shrink-0"
            >
              <Send className="w-4 h-4" />
            </button>
          </form>
        </section>
      )}

      {/* Floating Trigger Button */}
      <button
        type="button"
        onClick={() => onOpenChange(!open)}
        className="inline-flex items-center gap-2 px-4 py-2.5 rounded-xl bg-slate-900 text-white text-xs font-bold shadow-lg hover:bg-slate-800 transition-all border border-slate-700/90"
      >
        <Sparkles className="w-4 h-4 text-teal-400" />
        <span>AI দিয়ে ডিজাইন করুন</span>
      </button>
    </div>
  );
}
