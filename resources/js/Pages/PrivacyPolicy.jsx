import { Head, Link } from '@inertiajs/react';

// Public Privacy Policy — final production version (owner order
// 2026-12-12). Same visual family as Landing/Pricing (own pv- styles).
// Covers every data flow the platform actually runs: seller accounts,
// customer orders, Facebook/Instagram/WhatsApp messaging, AI replies,
// courier integrations, browser calling with recordings, points and
// payments, storefronts, cookies and logs.

const ACCENT = '#411550';

const CSS = `
.pv-root { background:#faf8fb; color:#241a2b; min-height:100vh; display:flex; flex-direction:column; font-family:inherit; }
.pv-wrap { width:100%; max-width:880px; margin:0 auto; padding:0 20px; box-sizing:border-box; }
.pv-header { position:sticky; top:0; z-index:20; background:rgba(255,255,255,.92); backdrop-filter:blur(6px); border-bottom:1px solid #e6ddea; }
.pv-header-in { display:flex; align-items:center; gap:18px; height:66px; max-width:1120px; margin:0 auto; padding:0 20px; box-sizing:border-box; }
.pv-brand { display:flex; align-items:center; gap:10px; text-decoration:none; margin-right:auto; }
.pv-mark { width:38px; height:38px; border-radius:10px; background:${ACCENT}; color:#fff; display:flex; align-items:center; justify-content:center; font-size:19px; font-weight:700; flex:none; }
.pv-brand-name { font-size:19px; font-weight:700; color:${ACCENT}; white-space:nowrap; }
.pv-nav { display:flex; gap:26px; }
.pv-nav a { color:#4c4257; text-decoration:none; font-size:15px; font-weight:500; }
.pv-nav a:hover { color:${ACCENT}; }
.pv-login { color:${ACCENT}; text-decoration:none; font-size:15px; font-weight:600; white-space:nowrap; }
.pv-btn { display:inline-block; background:${ACCENT}; color:#fff; padding:10px 20px; border-radius:9px; font-size:15px; font-weight:600; text-decoration:none; white-space:nowrap; border:1px solid ${ACCENT}; }
.pv-btn:hover { background:#341040; }
.pv-hero { background:linear-gradient(180deg,#f3ecf7 0%,#faf8fb 100%); text-align:center; padding:56px 0 34px; }
.pv-hero h1 { font-size:38px; line-height:1.15; font-weight:800; margin:0 auto 12px; }
.pv-hero h1 span { color:${ACCENT}; }
.pv-hero p { font-size:16px; line-height:1.65; color:#5d5266; max-width:620px; margin:0 auto; }
.pv-dates { margin-top:16px; font-size:13.5px; color:#7a6d8a; }
.pv-main { padding:34px 0 64px; }
.pv-card { background:#fff; border:1px solid #e6ddea; border-radius:16px; padding:34px 38px; }
.pv-card h2 { font-size:21px; font-weight:800; margin:34px 0 10px; color:#241a2b; }
.pv-card h2:first-child { margin-top:0; }
.pv-card h3 { font-size:16px; font-weight:700; margin:20px 0 6px; }
.pv-card p, .pv-card li { font-size:15px; line-height:1.75; color:#453a52; }
.pv-card p { margin:0 0 12px; }
.pv-card ul { margin:0 0 14px; padding-left:22px; }
.pv-card li { margin-bottom:6px; }
.pv-card b, .pv-card strong { color:#241a2b; }
.pv-card a { color:${ACCENT}; }
.pv-note { background:#f6f0fa; border:1px solid #e2d4ef; border-radius:12px; padding:16px 18px; margin:18px 0; }
.pv-note p { margin:0; font-size:14.5px; }
.pv-footer { margin-top:auto; background:#fff; border-top:1px solid #e6ddea; padding:36px 0 28px; }
.pv-footer-in { max-width:1120px; margin:0 auto; padding:0 20px; box-sizing:border-box; }
.pv-footer-top { display:flex; align-items:center; gap:18px; flex-wrap:wrap; }
.pv-footer-links { display:flex; gap:24px; margin-left:auto; flex-wrap:wrap; }
.pv-footer-links a { color:#4c4257; text-decoration:none; font-size:14.5px; font-weight:500; }
.pv-footer-links a:hover { color:${ACCENT}; }
.pv-legal { margin-top:22px; font-size:13.5px; line-height:1.7; color:#7a6d8a; }
.pv-legal-name { font-weight:700; color:#241a2b; font-size:14.5px; }
.pv-copy { margin-top:8px; }
@media (max-width:640px) {
  .pv-nav, .pv-login { display:none; }
  .pv-hero h1 { font-size:30px; }
  .pv-card { padding:24px 20px; }
}
`;

export default function PrivacyPolicy() {
    return (
        <div className="pv-root">
            <Head title="Privacy Policy - Scalenow Bd" />
            <style>{CSS}</style>

            <header className="pv-header">
                <div className="pv-header-in">
                    <a className="pv-brand" href="/">
                        <span className="pv-mark">S</span>
                        <span className="pv-brand-name">Scalenow Bd</span>
                    </a>
                    <nav className="pv-nav">
                        <a href="/pricing">Pricing</a>
                        <a href="/privacy-policy">Privacy Policy</a>
                    </nav>
                    <Link className="pv-login" href="/admin/login">Log in</Link>
                    <Link className="pv-btn" href={route('register')}>Create an account</Link>
                </div>
            </header>

            <section className="pv-hero">
                <div className="pv-wrap">
                    <h1>Privacy <span>Policy</span></h1>
                    <p>How Scalenow Bd collects, uses, shares, protects and deletes information when sellers run their shops and customers place orders through our platform.</p>
                    <div className="pv-dates">Effective date: 12 December 2026 &middot; Last updated: 22 December 2026</div>
                </div>
            </section>

            <main className="pv-main">
                <div className="pv-wrap">
                    <article className="pv-card">
                        <h2>1. Who we are</h2>
                        <p>
                            Scalenow Bd is an online platform that helps Bangladeshi F-commerce sellers manage orders,
                            customer messages, inventory, courier delivery, payments and shop storefronts in one place.
                            In this policy, <b>&ldquo;Scalenow Bd&rdquo;, &ldquo;we&rdquo;, &ldquo;us&rdquo;</b> means the operator of
                            scalenowbd.com. A <b>&ldquo;seller&rdquo;</b> is a business that creates a shop account with us.
                            A <b>&ldquo;customer&rdquo;</b> is a person who messages a seller or places an order with a seller
                            through a channel connected to Scalenow Bd, such as Facebook, Instagram, WhatsApp, a seller
                            storefront or a seller website.
                        </p>
                        <p>
                            For seller account information, Scalenow Bd decides how the information is used. For customer
                            information inside a seller&rsquo;s shop, the seller decides why it is collected, and we process
                            it only to provide the service to that seller.
                        </p>

                        <h2>2. Information we collect</h2>
                        <h3>2.1 Seller account information</h3>
                        <ul>
                            <li>Name, mobile number, email address and password (stored only in hashed form).</li>
                            <li>Shop name, shop address, business details and storefront settings the seller provides.</li>
                            <li>Staff accounts a seller creates: name, mobile number, email, role and permissions.</li>
                            <li>Verification information, such as one-time codes sent by SMS or email to confirm a mobile number or email address.</li>
                        </ul>
                        <h3>2.2 Shop and order information</h3>
                        <ul>
                            <li>Products, prices, stock, images and categories a seller adds or imports.</li>
                            <li>Orders: customer name, mobile number, delivery address, district, ordered items, amounts, delivery charge, cash-on-delivery amount, order status and order history.</li>
                            <li>Customer records built from orders and conversations, including delivery success history inside that seller&rsquo;s own shop.</li>
                            <li>Point balance, package purchases, payment references such as mobile-banking transaction IDs, invoices and settlement records.</li>
                        </ul>
                        <h3>2.3 Messages and connected channels</h3>
                        <ul>
                            <li>When a seller connects a Facebook Page, Instagram account or WhatsApp number, we receive the messages customers send to that seller, the seller&rsquo;s replies, sender names and profile identifiers provided by Meta, and related conversation metadata.</li>
                            <li>When a seller connects a WooCommerce or other website, we receive orders, products and stock information from that website through its API.</li>
                            <li>Access tokens and API credentials a seller gives us to connect these channels and courier accounts. These are stored encrypted and are never shown to other sellers.</li>
                        </ul>
                        <h3>2.4 Courier and delivery information</h3>
                        <ul>
                            <li>Consignment IDs, tracking codes, pickup and delivery status, return status and courier charges returned by courier companies a seller connects, such as Pathao, Steadfast, Paperfly, Carrybee or RedX.</li>
                            <li>Delivery-history results returned by a seller&rsquo;s own courier account when the seller checks a customer&rsquo;s phone number before dispatch.</li>
                        </ul>
                        <h3>2.5 Calls</h3>
                        <ul>
                            <li>When a seller uses our browser-based calling feature, we process the phone numbers called, call time, duration, outcome and keypad responses for automated order-confirmation calls.</li>
                            <li>Call recordings are stored so the seller can review calls made from their own shop account.</li>
                        </ul>
                        <h3>2.6 Technical information</h3>
                        <ul>
                            <li>IP address, browser and device type, pages visited, actions taken in the dashboard, and error logs, used for security, abuse prevention and fixing problems.</li>
                            <li>Cookies and similar storage used to keep a user signed in, remember language and shop settings, and protect forms against forgery.</li>
                        </ul>
                        <p>We do not ask for or store full bank card numbers. Payments are confirmed through mobile-banking transaction references or payment providers, and card details, where a provider is used, stay with that provider.</p>

                        <h2>3. How we use information</h2>
                        <ul>
                            <li>To create and secure seller and staff accounts and verify mobile numbers and email addresses.</li>
                            <li>To show a seller their orders, messages, customers, inventory, reports and courier status in one dashboard.</li>
                            <li>To send orders to the courier a seller selects, track delivery and returns, print invoices and packing slips, and reconcile cash-on-delivery settlements.</li>
                            <li>To reply to customers on a seller&rsquo;s behalf where the seller has enabled automated replies, and to help the seller confirm orders by message or phone call.</li>
                            <li>To calculate point deductions, package balances and billing records.</li>
                            <li>To prevent fraud, fake orders, account abuse and unauthorised access, including rate limiting and login protection.</li>
                            <li>To maintain, debug and improve the platform, and to respond to support requests.</li>
                            <li>To comply with legal obligations and lawful requests from authorities in Bangladesh.</li>
                        </ul>
                        <p>We do not sell personal information. We do not use a seller&rsquo;s customer list to market our own products to those customers, and one seller can never see another seller&rsquo;s customers, orders or messages.</p>

                        <h2>4. Automated and AI-assisted replies</h2>
                        <p>
                            Sellers may enable automated replies for customer messages. To generate accurate replies,
                            recent conversation messages, encrypted conversation summaries, shop policies, live product
                            prices and stock levels may be processed by an AI service provider under our instructions.
                            Automated replies are generated strictly for that seller&rsquo;s shop only. Sellers can
                            review conversations, edit conversation summaries, inspect why the AI replied, and turn
                            automation off at any time. Customer messages and summaries are never used by us to train
                            public AI models.
                        </p>

                        <h2>5. How information is shared</h2>
                        <p>We share information only where it is needed to run the service:</p>
                        <ul>
                            <li><b>Courier companies</b> a seller connects receive the recipient name, phone, address, parcel details and cash-on-delivery amount needed to deliver that seller&rsquo;s orders.</li>
                            <li><b>Meta platforms</b> (Facebook, Instagram, WhatsApp) receive and deliver messages between customers and the seller&rsquo;s connected Page, account or number, under Meta&rsquo;s own terms and privacy policy.</li>
                            <li><b>SMS and email providers</b> receive the phone number or email address and message content needed to deliver verification codes and notifications a seller or the platform sends.</li>
                            <li><b>Payment providers and mobile-banking services</b> receive the information needed to confirm a payment.</li>
                            <li><b>Hosting, telephony and AI service providers</b> process data on our servers or under contract only to provide infrastructure, calling and reply generation.</li>
                            <li><b>Authorities</b>, where disclosure is required by law or a lawful order.</li>
                        </ul>
                        <p>Every seller connects their own courier and channel accounts. Courier delivery-history checks are made through the seller&rsquo;s own courier account, and the result is shown only inside that seller&rsquo;s shop.</p>

                        <h2>6. Cookies</h2>
                        <p>
                            We use essential cookies to keep users signed in, remember the selected shop and language, and
                            protect against cross-site request forgery. We may use privacy-respecting analytics to understand
                            which pages are used and where errors occur. Blocking essential cookies will prevent sign-in and
                            dashboard use.
                        </p>

                        <h2>7. How long we keep information</h2>
                        <ul>
                            <li>Seller account, shop, order, message and billing records are kept while the shop account is active, and afterwards only as long as needed for accounting, tax, dispute handling, fraud prevention and legal obligations.</li>
                            <li><b>Raw webhook payloads</b> received from connected messaging channels are automatically purged after <b>30 days</b>.</li>
                            <li><b>Encrypted AI context snapshots</b> stored for debugging and quality auditing are automatically purged after <b>90 days</b>.</li>
                            <li>Encrypted conversation summaries are kept only while the conversation is active and are deleted immediately upon a valid contact data deletion request.</li>
                            <li>Call recordings and call logs are kept for the seller&rsquo;s review and dispute handling, then deleted on a rolling basis.</li>
                            <li>Verification codes expire within minutes and are not kept after use.</li>
                            <li>Technical and security logs are kept for a limited period and then deleted or anonymised.</li>
                            <li>When a seller or customer requests deletion, live personal data is deleted or anonymised immediately, and remaining copies in backups are overwritten in the normal backup cycle.</li>
                        </ul>

                        <h2>8. Security</h2>
                        <p>
                            We protect information with encrypted connections (HTTPS), hashed passwords, encrypted storage
                            of channel and courier credentials, role-based staff permissions, login rate limiting and access
                            controls that separate every seller&rsquo;s shop data from every other shop. No online service can
                            promise absolute security, but we investigate suspected unauthorised access and will inform
                            affected sellers without undue delay where their data is involved.
                        </p>

                        <h2>9. Your choices and rights</h2>
                        <ul>
                            <li><b>Sellers</b> can view, correct and export their shop information from the dashboard, disconnect any Facebook, Instagram, WhatsApp, website or courier connection at any time, and request deletion of their shop account.</li>
                            <li><b>Customers</b> who ordered from a seller should contact that seller first to see, correct or delete their order information, because the seller controls that shop&rsquo;s records. If a customer cannot reach the seller, they may contact us and we will pass the request to the seller or act on it where the law requires.</li>
                            <li>Anyone may object to marketing messages. Service messages needed to complete an order, delivery or verification may still be sent.</li>
                            <li>Disconnecting a channel stops new messages and orders from that channel. Information already received stays in the shop records until the seller deletes it or the account is closed.</li>
                        </ul>
                        <div className="pv-note">
                            <p><b>Deleting your data (including Meta Data Deletion Requests):</b> a customer may request deletion of their messaging data directly through Facebook/Meta settings (processed via our verified Meta Data Deletion callback with a confirmation code and status page) or by contacting the seller. A valid deletion request removes or anonymises conversation messages, encrypted conversation summaries, AI context snapshots, contact-linked knowledge and matching webhook payloads. Historical order and financial invoice records are retained only as required by applicable accounting and tax law in Bangladesh. Sellers can also request full deletion of their shop account from their registered mobile number or email.</p>
                        </div>

                        <h2>10. Children</h2>
                        <p>Scalenow Bd is a business service for sellers and is not directed at children under 18. We do not knowingly create shop accounts for children. A customer order placed by a minor is handled by the seller under the seller&rsquo;s own responsibility.</p>

                        <h2>11. International processing</h2>
                        <p>Our servers and some service providers may process information outside Bangladesh. Where that happens, we use providers that apply contractual and technical safeguards, and we transfer only the information needed to provide the service.</p>

                        <h2>12. Changes to this policy</h2>
                        <p>
                            We may update this policy when our features, providers or legal duties change. The updated
                            version will be published on this page with a new &ldquo;Last updated&rdquo; date, and material
                            changes will be announced inside the dashboard or by email before they take effect.
                        </p>

                        <h2>13. Contact us</h2>
                        <p>
                            For privacy questions, data access, correction or deletion requests, contact:
                        </p>
                        <ul>
                            <li><b>Scalenow Bd</b></li>
                            <li>Ward No-07, Pekherchar, Barurbat, Post Office: Pekherchar, Narsingdi Sadar, Narsingdi 1600, Bangladesh</li>
                            <li>Phone: +8801410033782</li>
                            <li>Website: <a href="https://scalenowbd.com">scalenowbd.com</a></li>
                        </ul>
                    </article>
                </div>
            </main>

            <footer className="pv-footer">
                <div className="pv-footer-in">
                    <div className="pv-footer-top">
                        <a className="pv-brand" href="/">
                            <span className="pv-mark">S</span>
                            <span className="pv-brand-name">Scalenow Bd</span>
                        </a>
                        <div className="pv-footer-links">
                            <Link href="/pricing">Pricing</Link>
                            <Link href="/privacy-policy">Privacy Policy</Link>
                            <Link href="/admin/login">Log in</Link>
                            <Link href={route('register')}>Create an account</Link>
                        </div>
                    </div>
                    <div className="pv-legal">
                        <div className="pv-legal-name">Scalenow Bd</div>
                        <div>Ward No-07, Pekherchar, Barurbat, Post Office: Pekherchar, Narsingdi Sadar, Narsingdi 1600, Bangladesh</div>
                        <div>Phone: +8801410033782</div>
                        <div className="pv-copy">&copy; 2026 Scalenow Bd</div>
                    </div>
                </div>
            </footer>
        </div>
    );
}
