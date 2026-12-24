import { Link } from '@inertiajs/react';
import { Settings } from 'lucide-react';
import { t } from '@/lib/i18n';

/**
 * Clean, single unobtrusive shortcut button linking a module page directly to
 * its relevant Settings section (Note 45). Keeps each module's own design intact.
 */
export default function ModuleSettingsShortcut({
    href,
    label = 'Settings',
    className = 'sn-btn sn-btn-sm',
}) {
    return (
        <Link href={href} className={className} title={t(label)}>
            <Settings size={14} strokeWidth={1.9} aria-hidden="true" />
            <span>{t(label)}</span>
        </Link>
    );
}
