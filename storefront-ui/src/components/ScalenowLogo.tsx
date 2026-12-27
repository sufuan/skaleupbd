interface ScalenowLogoProps {
  size?: 'sm' | 'md';
  showSubtitle?: boolean;
}

export function ScalenowLogo({ size = 'md' }: ScalenowLogoProps) {
  const iconSize = size === 'sm' ? 'w-7 h-7' : 'w-8 h-8';
  const textSize = size === 'sm' ? 'text-sm' : 'text-base';

  return (
    <span className="inline-flex items-center gap-2.5 whitespace-nowrap shrink-0 select-none">
      <span
        className={`${iconSize} rounded-lg bg-slate-900 text-white inline-flex items-center justify-center shrink-0`}
        aria-hidden="true"
      >
        <svg viewBox="0 0 24 24" className="w-4 h-4" fill="none" stroke="currentColor" strokeWidth="2.2">
          <path d="M4 17L10 11L14 15L20 7" strokeLinecap="round" strokeLinejoin="round" />
          <path d="M15 7H20V12" strokeLinecap="round" strokeLinejoin="round" />
        </svg>
      </span>
      <span className={`${textSize} font-bold tracking-tight text-slate-900`}>
        Scalenow
      </span>
    </span>
  );
}
