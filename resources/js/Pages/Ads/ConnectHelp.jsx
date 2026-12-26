import { useState } from 'react';
import { t } from '@/lib/i18n';
import { ChevronDown, ExternalLink, HelpCircle } from 'lucide-react';

const Ext = ({ href, children }) => (
    <a href={href} target="_blank" rel="noreferrer" className="adsx-help-link">
        <span>{children}</span>
        <ExternalLink size={12} strokeWidth={2.2} aria-hidden="true" />
    </a>
);

function Help({ title, children, defaultOpen = false }) {
    const [open, setOpen] = useState(defaultOpen);
    return (
        <div className="adsx-help">
            <button type="button" className="adsx-help-head" onClick={() => setOpen(!open)} aria-expanded={open}>
                <HelpCircle size={16} strokeWidth={2} aria-hidden="true" />
                <span>{title}</span>
                <ChevronDown size={16} strokeWidth={2} className={open ? 'adsx-help-chev open' : 'adsx-help-chev'} aria-hidden="true" />
            </button>
            {open && <div className="adsx-help-body">{children}</div>}
        </div>
    );
}

export function MetaTokenHelp({ defaultOpen = false }) {
    return (
        <Help title={t('How to get your Meta advertising access token')} defaultOpen={defaultOpen}>
            <p>
                <b>{t('What it is')}</b>
                <br />
                {t('A long private code from Meta that lets Scalenow Bd read your ad results. It cannot create, change or pay for ads.')}
            </p>
            <p>
                <b>{t('Why we need it')}</b>
                <br />
                {t('So we can show your real ad costs and campaign results, and include your ad costs in your profit on the dashboard.')}
            </p>
            <p>
                <b>{t('Where to get it, step by step')}</b>
            </p>
            <ol>
                <li>
                    {t('Go to')} <Ext href="https://developers.facebook.com/apps">{t('Meta for Developers')}</Ext>{' '}
                    {t('and log in with the Facebook account that runs your ads. If asked, register as a developer (it is free and quick).')}
                </li>
                <li>
                    {t('Click Create app. Choose the use case about creating and managing ads (Marketing API). If Meta asks for an app type, pick Business. Connect it to your business portfolio if asked. Name it anything, like "My Scalenow Bd reports".')}
                </li>
                <li>
                    {t('Open')} <Ext href="https://business.facebook.com/settings/system-users">{t('Business Settings, System users')}</Ext>.{' '}
                    {t('Click Add to create a system user. It is a helper account that only exists to read reports.')}
                </li>
                <li>
                    {t('With the system user selected, click Assign assets, choose Ad accounts, tick your ad account and allow at least viewing performance. Save.')}
                </li>
                <li>
                    {t('Click Assign assets again, choose Apps, tick the app you created and give it access. Save. The system user needs both your ad account and your app.')}
                </li>
                <li>
                    {t('Click Generate new token, pick the app you created, tick ads_read, and generate. Choose "never expires" if Meta offers it.')}
                </li>
                <li>
                    {t('Copy the token and paste it in the Access token box above, then click Find my ad accounts. Your ad accounts appear by name — pick this shop\'s one and everything syncs by itself. No account ID to copy. Your accounts live in')}{' '}
                    <Ext href="https://business.facebook.com/settings/ad-accounts">{t('Business Settings, Ad accounts')}</Ext>{'.'}
                </li>
            </ol>
            <p>
                <b>{t('What it looks like')}</b>
                <br />
                {t('A long string of letters and numbers, often starting with "EAA". Usually more than 100 characters.')}
            </p>
            <div className="adsx-help-mistakes">
                <b>{t('Common mistakes')}</b>
                <br />
                {t('Copying only part of the token. Forgetting to tick ads_read. Not assigning both the ad account and the app to the system user (those go in their own fields below).')}
            </div>
            <p>
                <b>{t('If an option is missing')}</b>
                <br />
                {t('Meta changes its screens, so labels may differ. If you cannot see System users, make sure you are an admin of a business portfolio in')}{' '}
                <Ext href="https://business.facebook.com/settings">{t('Business Settings')}</Ext>.{' '}
                {t('Meta may also ask you to verify your business or review your app before some features work. Follow Meta prompts; Scalenow Bd cannot skip these.')}
            </p>
            <p className="adsx-help-guides">
                {t('Official guides:')}{' '}
                <Ext href="https://developers.facebook.com/docs/marketing-api/get-started">{t('Marketing API: Get started')}</Ext> ·{' '}
                <Ext href="https://developers.facebook.com/docs/marketing-api/system-users">{t('System users')}</Ext>
            </p>
        </Help>
    );
}

export function MetaPixelHelp({ defaultOpen = false }) {
    return (
        <Help title={t('How to get your Pixel ID, Conversions API token and Test Event Code')} defaultOpen={defaultOpen}>
            <p>
                <b>{t('What it is')}</b>
                <br />
                {t('The Pixel ID tells Meta which dataset your shop sales belong to. The Conversions API token lets Scalenow Bd send confirmed purchases to Meta from our server, so your ads learn which ads bring real orders.')}
            </p>
            <p>
                <b>{t('Where to get it, step by step')}</b>
            </p>
            <ol>
                <li>
                    {t('Open')} <Ext href="https://business.facebook.com/events_manager">{t('Meta Events Manager')}</Ext>{' '}
                    {t('and choose the business portfolio you run ads from.')}
                </li>
                <li>
                    {t('Click Connect data sources (or the green + button), choose Web, give the pixel a name like your shop name, then click Create. If Meta asks how to connect, close that window. Scalenow Bd does the rest. If you already have a pixel, use that one, do not create a new one.')}
                </li>
                <li>
                    {t('Select your pixel on the left, open the Settings tab, and copy the 15-16 digit Pixel ID (sometimes called Dataset ID). Paste it in the Pixel / Dataset ID box above.')}
                </li>
                <li>
                    {t('On the same Settings page, scroll to Conversions API and click Generate access token. Copy the long token at once and paste it in the Access token box above. Meta shows it only once.')}
                </li>
                <li>
                    {t('Open the Test Events tab in Events Manager and copy the code that starts with TEST (like TEST12345). Paste it in the Test Event Code box above, save, then click Send Test Event here. The event should appear in Test Events within a few seconds.')}
                </li>
            </ol>
            <div className="adsx-help-mistakes">
                <b>{t('Common mistakes')}</b>
                <br />
                {t('Creating a second pixel when one already runs your ads. Copying the token late, after Meta hides it. Using a pixel from a different business portfolio than your ad account. If Generate access token is missing, give yourself Full control of the pixel in')}{' '}
                <Ext href="https://business.facebook.com/settings/data-sources">{t('Business Settings, Data sources')}</Ext>.
            </div>
            <p className="adsx-help-guides">
                {t('Official guide:')}{' '}
                <Ext href="https://www.facebook.com/business/help/952192354843755">{t('Meta Events Manager help')}</Ext>
            </p>
        </Help>
    );
}

export function TikTokAdsHelp({ defaultOpen = false }) {
    return (
        <Help title={t('How to set up TikTok Ads and get your Advertiser ID')} defaultOpen={defaultOpen}>
            <ol>
                <li>
                    <Ext href="https://ads.tiktok.com">{t('Go to TikTok Ads Manager')}</Ext>
                    {' — '}
                    {t('Log in. If you do not have an ad account yet, create one there first.')}
                </li>
                <li>
                    <Ext href="https://business.tiktok.com">{t('Go to TikTok Business Center and log in')}</Ext>
                    {' — '}
                    {t('Use the same account.')}
                </li>
                <li>
                    {t('Copy your Advertiser ID. On the Business Center select page, it is the long number under your advertiser account name, like in the picture below. In Ads Manager, it is also the number after aadvid= in the browser address bar.')}
                    <img
                        src="/images/help/tiktok-business-center-advertiser-id.jpg"
                        alt={t('TikTok Business Center select page: the Advertiser ID is under the advertiser account name')}
                        style={{ display: 'block', width: '100%', maxWidth: 560, marginTop: 8, borderRadius: 8, border: '1px solid #e5e7eb' }}
                        loading="lazy"
                    />
                </li>
                <li>
                    {t('Get your Access Token. There is no token button in Ads Manager or Business Center. A token comes only from an approved TikTok developer app, after you authorize it. Do it in this order:')}
                    <ol>
                        <li>
                            <Ext href="https://business-api.tiktok.com/portal">{t('Go to the TikTok developer portal')}</Ext>
                            {' — '}
                            {t('Log in with the same account, then click Become a Developer.')}
                            <img src="/images/help/tiktok-developer-portal.jpg" alt={t('TikTok developer portal: click Become a Developer')} style={{ display: 'block', width: '100%', maxWidth: 560, marginTop: 8, borderRadius: 8, border: '1px solid #e5e7eb' }} loading="lazy" />
                        </li>
                        <li>
                            <Ext href="https://business-api.tiktok.com/portal/developer/register">{t('Developer registration, Step 1 Business Information')}</Ext>
                            {' — '}
                            {t('Fill in First Name and Last Name. In Communication Email write your company email, click Send Code, and write the Verification Code TikTok emails you. In Phone choose +880, write your phone number, click Send Code, and write the Verification Code TikTok sends by SMS. Choose your company type: Technology Company, Direct Advertiser, or Agency. Then click Next.')}
                            <img src="/images/help/tiktok-developer-register.jpg" alt={t('TikTok developer registration Step 1 Business Information form')} style={{ display: 'block', width: '100%', maxWidth: 560, marginTop: 8, borderRadius: 8, border: '1px solid #e5e7eb' }} loading="lazy" />
                        </li>
                        <li>
                            {t('Registration Step 2 Additional Information comes after Step 1. Fill in what TikTok asks there and submit. Until registration is finished, the create app form does not open.')}
                        </li>
                        <li>
                            <Ext href="https://business-api.tiktok.com/portal/apps">{t('My Apps')}</Ext>
                            {' — '}
                            {t('After registration, create your app here and submit it. TikTok reviews the app; the token comes only after TikTok approves it.')}
                            <img src="/images/help/tiktok-my-apps.jpg" alt={t('TikTok My Apps page: create your app here')} style={{ display: 'block', width: '100%', maxWidth: 560, marginTop: 8, borderRadius: 8, border: '1px solid #e5e7eb' }} loading="lazy" />
                        </li>
                        <li>
                            {t('After approval, authorize the app with your Advertiser ID from step 3. TikTok gives a short auth_code. That auth_code is exchanged for the Access Token.')}
                        </li>
                    </ol>
                </li>
                <li>{t('Come back here. Paste the Advertiser ID and the Access Token in the boxes above and save.')}</li>
            </ol>
        </Help>
    );
}
