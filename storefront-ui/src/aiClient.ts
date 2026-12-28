import { applyAiToolCalls } from './utils/storeConfigEngine';
import { getCsrf } from './bridge';
import type { AiAppliedChange, AiToolCall, SelectedElementTarget, StoreConfig } from './types/store';

export interface AiResult {
  reply?: string;
  updatedConfig?: StoreConfig;
  appliedChanges?: AiAppliedChange[];
  didChange?: boolean;
  error?: string;
}

function summarize(config: StoreConfig): string {
  const sections = config.sectionOrder
    .map(
      (id, i) =>
        `${i + 1}. ${id} (visible=${config.sections[id].visible}, template=${config.sections[id].template}, title="${config.sections[id].texts.en.title}")`
    )
    .join('\n');
  return `font=${config.theme.fontFamily}, primary=${config.theme.primaryColor}, secondary=${config.theme.secondaryColor}\n${sections}`;
}

function readXsrfCookie(): string {
  try {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return m ? decodeURIComponent(m[1]) : '';
  } catch {
    return '';
  }
}

/** Ask the Laravel AI endpoint for whitelisted tool calls and apply them locally. */
export async function askDesignAi(
  message: string,
  config: StoreConfig,
  target: SelectedElementTarget | null
): Promise<{ ok: boolean; data: AiResult }> {
  const csrf = getCsrf();
  const xsrf = readXsrfCookie();
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  };
  if (csrf) headers['X-CSRF-TOKEN'] = csrf;
  else if (xsrf) headers['X-XSRF-TOKEN'] = xsrf;

  const res = await fetch('/storefront/ai/sfx', {
    method: 'POST',
    credentials: 'same-origin',
    headers,
    body: JSON.stringify({ message, summary: summarize(config), target }),
  });
  const json = (await res.json().catch(() => ({}))) as {
    reply?: string;
    toolCalls?: AiToolCall[];
    message?: string;
  };
  if (!res.ok) {
    return { ok: false, data: { error: json.message || 'AI request failed.' } };
  }
  const calls = Array.isArray(json.toolCalls) ? json.toolCalls : [];
  if (calls.length === 0) {
    return {
      ok: true,
      data: { reply: json.reply || '', updatedConfig: config, appliedChanges: [], didChange: false },
    };
  }
  const exec = applyAiToolCalls(config, calls);
  const fallback =
    exec.appliedChanges.length > 0
      ? exec.appliedChanges.map((c) => c.summaryEn).join('. ')
      : exec.errors[0] || 'No changes were applied.';
  return {
    ok: true,
    data: {
      reply: json.reply || fallback,
      updatedConfig: exec.nextConfig,
      appliedChanges: exec.appliedChanges,
      didChange: exec.appliedChanges.length > 0,
    },
  };
}
