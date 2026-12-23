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
                    <Ext href="https://ads.tiktok.com/">{t('TikTok Ads Manager')}</Ext>{' '}
                    {t('Sign up with your email or phone number and a password, then enter the verification code TikTok sends you. If you already have an account, log in.')}
                </li>
                <li>{t('Create the advertiser account: country Bangladesh, your industry, legal business name, time zone Asia/Dhaka, phone number and currency. Click Register. Time zone, country, business name and currency cannot be changed later.')}</li>
                <li>{t('Add your billing address and tax information if TikTok asks, then choose a payment method supported in Bangladesh.')}</li>
                <li>{t('TikTok reviews the account by itself. Check the status in Account Settings. Ads run only after the account is approved.')}</li>
                <li>
                    <Ext href="https://business.tiktok.com/">{t('TikTok Business Center')}</Ext>{' '}
                    {t('Log in with the same account, choose I am an advertiser, fill in your company details and confirm. Then Accounts, Advertiser accounts: add the advertiser account you just made, or create a new one there.')}
                </li>
                <li>{t('Copy your Advertiser ID: open Ads Manager, select your ad account, and copy the long number after aadvid= in the browser address bar. In Business Center it is also beside your account in Accounts, Advertiser accounts. Paste that number in the Advertiser ID box above.')}</li>
                <li>{t('For website sales tracking, in Ads Manager open Tools, Events, click Connect data source, choose Web and create your pixel. Copy the Pixel ID and put it in Settings, Website Integration on this site.')}</li>
                <li>
                    {t('Access token: there is no token button inside Ads Manager. A TikTok Marketing API token comes only from an approved developer app. Scalenow Bd will give you its authorization link after TikTok approves our app: open the link, check the permissions, click Confirm, click Send Code, enter the code sent to your ad account email and click Confirm.')}{' '}
                    <Ext href="https://business-api.tiktok.com/portal/docs/marketing-api-authorization/v1.3">{t('TikTok Marketing API authorization')}</Ext>
                </li>
                <li>{t('Getting a token is a technical step, not a copy-paste button: it needs an approved TikTok developer app with its App ID and Secret, a redirect URL, and a server request that exchanges the one-hour auth_code for the token. You cannot get it by clicking around Ads Manager, and Scalenow Bd support will help you with this step.')}</li>
                <li>{t('Until that approval, do not buy a token from anyone. Run your ads in Ads Manager and record the spend here by hand with Add spend manually, so Ad Profit stays correct.')}</li>
                <li>
                    {t('Video tutorial (third-party, account setup only, not the access token):')}{' '}
                    <Ext href="https://www.youtube.com/watch?v=pR34FCQmFkU">{t('How To Set Up A TikTok Ads Manager and Business Center (in 2026) - YouTube')}</Ext>
                </li>
            </ol>
            <p className="adsx-help-guides">
                <Ext href="https://business-api.tiktok.com/portal/docs/marketing-api-get-started/v1.3">{t('TikTok Marketing API developer get-started guide (official)')}</Ext>
            </p>
        </Help>
    );
}
