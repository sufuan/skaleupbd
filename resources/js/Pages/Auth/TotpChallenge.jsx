import OtpBoxes from '@/Components/Auth/OtpBoxes';
import GuestLayout from '@/Layouts/GuestLayout';
import { t } from '@/lib/i18n';
import { Head, Link, useForm } from '@inertiajs/react';
import { Clock, ShieldCheck } from 'lucide-react';

export default function TotpChallenge() {
    const { data, setData, post, processing, errors } = useForm({ code: '' });

    const submit = (e) => {
        e.preventDefault();
        post(route('totp.challenge.verify'));
    };

    return (
        <GuestLayout>
            <Head title={t('Two-factor check')} />
            <h1 className="sn-auth-title">{t('Two-factor check')}</h1>
            <p className="sn-auth-sub">
                {t('Type the 6-digit code from your Google Authenticator app.')}
            </p>

            <form onSubmit={submit}>
                <div className="sn-auth-field">
                    <label className="sn-auth-lbl" htmlFor="code">{t('6-digit code')}</label>
                    <OtpBoxes
                        idPrefix="code"
                        value={data.code}
                        onChange={(val) => setData('code', val)}
                        length={6}
                    />
                    {errors.code && <div className="sn-auth-err" style={{ textAlign: 'center' }}>{errors.code}</div>}
                </div>

                <button
                    type="submit"
                    className="sn-auth-submit"
                    disabled={processing || data.code.length !== 6}
                >
                    <ShieldCheck size={17} />
                    <span>{processing ? t('Verifying...') : t('Verify and continue')}</span>
                </button>
            </form>

            <div className="sn-manual-pay" style={{ marginTop: 18 }}>
                <div className="sn-manual-pay-title">
                    <Clock size={15} />
                    <span>{t('Code not working?')}</span>
                </div>
                <ol>
                    <li>{t('Check that your phone date and time are set to Automatic.')}</li>
                    <li>{t('Wait for the next 30-second code and enter all 6 digits.')}</li>
                    <li>{t('If you lost your phone, contact Scalenow Bd support to reset 2FA.')}</li>
                </ol>
            </div>

            <p className="sn-auth-foot">
                <Link href={route('logout')} method="post" as="button" className="sn-auth-link">
                    {t('Log out')}
                </Link>
            </p>
        </GuestLayout>
    );
}
