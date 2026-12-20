import { useEffect, useState } from 'react';
import { Link, router } from '@inertiajs/react';
import CallCenterShell, { useCallCenter } from '@/Components/CallCenter/CallCenterShell';
import PaymentBlock, { PendingPaymentAlert, RejectedPaymentAlert } from '@/Components/CallCenter/PaymentBlock';
import { AlertBox, Badge, Card, ConfirmDialog, EmptyState, HelpTip, Icon, Modal, PageHeader } from '@/Components/CallCenter/Primitives';
import { d, hrs, isValidBdPhone, money, normalizeBdPhone, trDynamic } from '@/Components/CallCenter/helpers';
import { t } from '@/lib/i18n';

function ContactModal({ onClose }) {
    const [phone, setPhone] = useState('');
    const [err, setErr] = useState('');
    const [busy, setBusy] = useState(false);

    const submit = () => {
        if (!isValidBdPhone(phone)) {
            setErr(t('Enter a valid 11 digit number'));
            return;
        }
        setErr('');
        setBusy(true);
        router.post(
            '/call-center/package-contact',
            { phone: normalizeBdPhone(phone) },
            {
                preserveScroll: true,
                onSuccess: () => onClose(),
                onError: (e) => setErr(e?.phone || t('Enter a valid 11 digit number')),
                onFinish: () => setBusy(false),
            }
        );
    };

    return (
        <Modal
            title={t('Contact us')}
            description={t('For more than 10 staff we will make a custom package.')}
            onClose={busy ? undefined : onClose}
        >
            <label className="cc2-f" htmlFor="cc-contact-ph">{t('Your phone number')}</label>
            <input
                id="cc-contact-ph"
                className="cc2-inp"
                type="tel"
                value={phone}
                onChange={(e) => {
                    setPhone(e.target.value);
                    if (err) setErr('');
                }}
                placeholder="01XXXXXXXXX"
                aria-invalid={!!err}
            />
            {err ? <div className="cc2-err" role="alert">{err}</div> : null}
            <div className="cc2-mact">
                <button type="button" className="cc2-btn out" disabled={busy} onClick={onClose}>
                    {t('Cancel')}
                </button>
                <button type="button" className="cc2-btn" disabled={busy} onClick={submit}>
                    {t('Send')}
                </button>
            </div>
        </Modal>
    );
}

function Step1Packages({ packages, pending, rejected, paymentNumbers, onOpenContact, onDone }) {
    const { notify } = useCallCenter();
    const [pickedPkg, setPickedPkg] = useState(null);

    if (pending) return <PendingPaymentAlert payment={pending} />;

    return (
        <>
            <RejectedPaymentAlert payment={rejected} />
            <div className="cc2-rcs">
                {packages.map((p) => (
                    p.is_contact_only ? (
                        <button
                            key={p.id}
                            type="button"
                            className="cc2-rc"
                            onClick={onOpenContact}
                        >
                            <b>{trDynamic(p.name)}</b>
                            <div className="big" style={{ fontSize: 17 }}>{t('Contact us')}</div>
                            <ul className="cc2-sm cc2-mut" style={{ paddingLeft: 18, margin: '10px 0 0' }}>
                                {(p.features || []).map((f, idx) => <li key={idx}>{trDynamic(f)}</li>)}
                            </ul>
                        </button>
                    ) : (
                        <button
                            key={p.id}
                            type="button"
                            className={`cc2-rc ${pickedPkg?.id === p.id ? 'on' : ''}`}
                            onClick={() => setPickedPkg(p)}
                        >
                            <div className="cc2-row cc2-spb">
                                <b>{trDynamic(p.name)}</b>
                                {p.is_popular ? <Badge tone="in">{t('Popular')}</Badge> : null}
                            </div>
                            <div className="big">
                                {money(p.price_monthly)}
                                <span className="cc2-sm cc2-mut">/{t('mo')}</span>
                            </div>
                            <ul className="cc2-sm cc2-mut" style={{ paddingLeft: 18, margin: '10px 0 0' }}>
                                {(p.features || []).map((f, idx) => <li key={idx}>{trDynamic(f)}</li>)}
                            </ul>
                        </button>
                    )
                ))}
            </div>
            <p className="cc2-sm cc2-mut" style={{ marginTop: 12 }}>
                {t('Minutes are bought separately. Number and installation fees are one-time.')}
            </p>
            {pickedPkg ? (
                <PaymentBlock
                    kind="package"
                    title={`${trDynamic(pickedPkg.name)} ${t('package (monthly)')}`}
                    amount={pickedPkg.price_monthly}
                    payload={{ package_id: pickedPkg.id }}
                    paymentNumbers={paymentNumbers}
                    notify={notify}
                    onCancel={() => setPickedPkg(null)}
                    onSubmitted={() => {
                        setPickedPkg(null);
                        onDone?.();
                    }}
                />
            ) : null}
        </>
    );
}

function Step2Numbers({ account, availableNumbers, installFee, pending, rejected, paymentNumbers, onDone }) {
    const { notify } = useCallCenter();
    const [browseOwn, setBrowseOwn] = useState(false);
    const [pickedId, setPickedId] = useState(null);
    const [payOpen, setPayOpen] = useState(false);
    const [busyShared, setBusyShared] = useState(false);

    if (account.number_mode === 'own' && account.own_number) {
        return (
            <AlertBox tone="ok" icon="check">
                <b>{t('Your own number is active')}</b>: {account.own_number}
                <div className="cc2-sm">{t('Calls to this number ring only at your shop.')}</div>
            </AlertBox>
        );
    }

    if (pending) return <PendingPaymentAlert payment={pending} />;

    const chooseShared = () => {
        setBusyShared(true);
        router.post(
            '/call-center/number/shared',
            {},
            {
                preserveScroll: true,
                onSuccess: () => onDone?.(),
                onFinish: () => setBusyShared(false),
            }
        );
    };

    if (!browseOwn) {
        return (
            <>
                <RejectedPaymentAlert payment={rejected} />
                <div className="cc2-rcs">
                    <div className={`cc2-rc ${account.number_mode === 'shared' ? 'on' : ''}`} style={{ cursor: 'default' }}>
                        <div className="cc2-row cc2-spb">
                            <b>{t('Shared number')}</b>
                            <Badge tone="ok">{t('Free')}</Badge>
                        </div>
                        <p className="cc2-sm cc2-mut" style={{ margin: '8px 0 14px' }}>
                            {t('Starts now. All shops use one number.')}
                        </p>
                        <button type="button" className="cc2-btn" disabled={busyShared} onClick={chooseShared}>
                            {t('Use this')}
                        </button>
                    </div>

                    <div className="cc2-rc" style={{ cursor: 'default' }}>
                        <div className="cc2-row cc2-spb">
                            <b>{t('Your own number')}</b>
                            <Badge tone="in">{t('Your choice')}</Badge>
                        </div>
                        <p className="cc2-sm cc2-mut" style={{ margin: '8px 0 14px' }}>
                            {t('Calls to it ring only at your shop.')}
                        </p>
                        <button type="button" className="cc2-btn out" onClick={() => setBrowseOwn(true)}>
                            {t('See numbers')}
                        </button>
                    </div>
                </div>
            </>
        );
    }

    const picked = availableNumbers.find((n) => n.id === pickedId) || null;
    const total = picked ? picked.fee + installFee : 0;

    return (
        <>
            <RejectedPaymentAlert payment={rejected} />
            <div className="cc2-row cc2-spb" style={{ marginBottom: 12 }}>
                <b>{t('Available numbers')}</b>
                <button
                    type="button"
                    className="cc2-link cc2-sm"
                    onClick={() => {
                        setBrowseOwn(false);
                        setPickedId(null);
                        setPayOpen(false);
                    }}
                >
                    <Icon name="back" size={13} /> {t('Back')}
                </button>
            </div>

            {availableNumbers.length === 0 ? (
                <EmptyState
                    icon="phone"
                    title={t('No numbers free right now')}
                    description={t('New numbers will show here.')}
                />
            ) : (
                <>
                    {availableNumbers.length === 1 ? (
                        <AlertBox tone="wr" icon="alert">
                            <b>{t('Only 1 number left')}</b>
                        </AlertBox>
                    ) : null}

                    <div className="cc2-rcs">
                        {availableNumbers.map((n) => (
                            <button
                                key={n.id}
                                type="button"
                                className={`cc2-rc ${pickedId === n.id ? 'on' : ''}`}
                                onClick={() => {
                                    setPickedId(n.id);
                                    setPayOpen(false);
                                }}
                            >
                                <div className="big">{n.number}</div>
                                <div className="cc2-sm cc2-mut">{money(n.fee)} {t('number fee')}</div>
                            </button>
                        ))}
                    </div>

                    {picked ? (
                        <>
                            <div className="cc2-brk">
                                <b>{t('First-time total')}</b>
                                <div>
                                    <span>{t('Number fee')}</span>
                                    <span>{money(picked.fee)}</span>
                                </div>
                                <div>
                                    <span>{t('Installation fee (one time)')}</span>
                                    <span>{money(installFee)}</span>
                                </div>
                                <div className="t">
                                    <span>{t('Total')}</span>
                                    <span>{money(total)}</span>
                                </div>
                                <div className="cc2-xs cc2-mut" style={{ marginTop: 6 }}>
                                    {t('After this you only buy minutes.')}
                                </div>
                            </div>

                            {!payOpen ? (
                                <div style={{ marginTop: 14 }}>
                                    <button type="button" className="cc2-btn lg" onClick={() => setPayOpen(true)}>
                                        {t('Pay for this number')}
                                    </button>
                                </div>
                            ) : (
                                <PaymentBlock
                                    kind="number"
                                    title={`${t('Own number')} ${picked.number}`}
                                    amount={total}
                                    payload={{ number_id: picked.id }}
                                    paymentNumbers={paymentNumbers}
                                    notify={notify}
                                    onCancel={() => setPayOpen(false)}
                                    onSubmitted={() => {
                                        setPayOpen(false);
                                        setPickedId(null);
                                        setBrowseOwn(false);
                                        onDone?.();
                                    }}
                                />
                            )}
                        </>
                    ) : null}
                </>
            )}
        </>
    );
}

function Step3Staff({ staff, hrmCandidates, limit, setupDone, onNextStep }) {
    const { notify, shell } = useCallCenter();
    const [userId, setUserId] = useState('');
    const [phone, setPhone] = useState('');
    const [err, setErr] = useState('');
    const [busy, setBusy] = useState(false);
    const [removing, setRemoving] = useState(null);
    const [ringMode, setRingMode] = useState(() => {
        try { return localStorage.getItem('cc2_ring_mode') || 'ring_all'; } catch { return 'ring_all'; }
    });
    const [orderIds, setOrderIds] = useState(() => staff.map((s) => s.id));

    useEffect(() => {
        setOrderIds((prev) => {
            const existing = prev.filter((id) => staff.some((s) => s.id === id));
            const added = staff.filter((s) => !existing.includes(s.id)).map((s) => s.id);
            return [...existing, ...added];
        });
    }, [staff]);

    const orderedStaff = orderIds.length > 0
        ? orderIds.map((id) => staff.find((s) => s.id === id)).filter(Boolean)
        : staff;

    const full = !shell?.is_admin && staff.length >= limit;

    const changeRingMode = (nextMode) => {
        setRingMode(nextMode);
        try { localStorage.setItem('cc2_ring_mode', nextMode); } catch { /* ignore */ }
        notify(t('Call group updated'));
    };

    const movePriority = (idx, dir) => {
        const nextIdx = idx + dir;
        if (nextIdx < 0 || nextIdx >= orderedStaff.length) return;
        const copy = orderedStaff.map((s) => s.id);
        const [item] = copy.splice(idx, 1);
        copy.splice(nextIdx, 0, item);
        setOrderIds(copy);
        notify(t('Call group order updated'));
    };

    const handleAdd = () => {
        if (!userId) {
            setErr(t('Pick a staff member from HRM'));
            return;
        }
        if (!isValidBdPhone(phone)) {
            setErr(t('Enter a valid 11 digit number'));
            return;
        }
        setErr('');
        setBusy(true);
        router.post(
            '/call-center/staff',
            { user_id: Number(userId), phone: normalizeBdPhone(phone) },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setUserId('');
                    setPhone('');
                },
                onError: (errors) => {
                    setErr(errors?.user_id || errors?.phone || t('Could not add staff'));
                },
                onFinish: () => setBusy(false),
            }
        );
    };

    const confirmRemove = () => {
        if (!removing) return;
        const target = removing;
        setBusy(true);
        router.delete(`/call-center/staff/${target.id}`, {
            preserveScroll: true,
            onFinish: () => {
                setBusy(false);
                setRemoving(null);
            },
        });
    };

    return (
        <>
            <div className="cc2-row cc2-spb">
                <span className="cc2-sm cc2-mut">
                    {d(staff.length)}/{d(limit)} {t('added')}{' '}
                    <HelpTip text={t('Whoever answers first gets the order. Two staff cannot take the same order.')} />
                </span>
            </div>

            {staff.length > 1 ? (
                <div className="cc2-rc" style={{ cursor: 'default', margin: '12px 0' }}>
                    <div className="cc2-b6" style={{ fontSize: 13.5, marginBottom: 8 }}>
                        {t('Call group ring order')}
                    </div>
                    <div className="cc2-row" style={{ gap: 10, flexWrap: 'wrap' }}>
                        <label className="cc2-row" style={{ cursor: 'pointer' }}>
                            <input
                                type="radio"
                                name="cc2_ring_mode"
                                checked={ringMode === 'ring_all'}
                                onChange={() => changeRingMode('ring_all')}
                            />
                            <span className="cc2-sm">{t('Ring all phones together')}</span>
                        </label>
                        <label className="cc2-row" style={{ cursor: 'pointer' }}>
                            <input
                                type="radio"
                                name="cc2_ring_mode"
                                checked={ringMode === 'one_by_one'}
                                onChange={() => changeRingMode('one_by_one')}
                            />
                            <span className="cc2-sm">{t('Ring one by one, in order')}</span>
                        </label>
                    </div>
                </div>
            ) : null}

            <div style={{ margin: '10px 0' }}>
                {orderedStaff.length > 0 ? orderedStaff.map((x, idx) => (
                    <div key={x.id} className="cc2-li">
                        <span className="cc2-row">
                            <span className="cc2-av">{(x.name || '?')[0]}</span>
                            <span>
                                <b>{x.name}</b>{' '}
                                {ringMode === 'one_by_one' ? (
                                    <Badge tone="in">#{d(idx + 1)}</Badge>
                                ) : null}
                                <div className="cc2-xs cc2-mut">
                                    {x.phone}{x.extension ? ` · Ext ${d(x.extension)}` : ''}
                                </div>
                            </span>
                        </span>
                        <span className="cc2-row">
                            {ringMode === 'one_by_one' && orderedStaff.length > 1 ? (
                                <>
                                    <button
                                        type="button"
                                        className="cc2-btn sm2 out"
                                        disabled={idx === 0}
                                        aria-label={`${t('Move up')} ${x.name}`}
                                        onClick={() => movePriority(idx, -1)}
                                    >
                                        ↑
                                    </button>
                                    <button
                                        type="button"
                                        className="cc2-btn sm2 out"
                                        disabled={idx === orderedStaff.length - 1}
                                        aria-label={`${t('Move down')} ${x.name}`}
                                        onClick={() => movePriority(idx, 1)}
                                    >
                                        ↓
                                    </button>
                                </>
                            ) : null}
                            <button
                                type="button"
                                className="cc2-btn sm2 out"
                                aria-label={`${t('Remove staff')} ${x.name}`}
                                onClick={() => setRemoving(x)}
                            >
                                <Icon name="trash" size={14} />
                            </button>
                        </span>
                    </div>
                )) : (
                    <div className="cc2-sm cc2-mut">{t('No staff added yet.')}</div>
                )}
            </div>

            {full ? (
                <AlertBox tone="mu" icon="info">
                    {t('Staff limit reached. Upgrade your package for more.')}
                </AlertBox>
            ) : hrmCandidates.length === 0 ? (
                <AlertBox tone="mu" icon="info" action={<Link href="/hrm" className="cc2-btn sm2 out">{t('Open HRM')}</Link>}>
                    {t('No more HRM staff found. Add staff in HRM first.')}
                </AlertBox>
            ) : (
                <>
                    <div className="cc2-grid2e">
                        <div>
                            <label className="cc2-f" htmlFor="cc-st-user">{t('Staff name')}</label>
                            <select
                                id="cc-st-user"
                                className="cc2-inp"
                                value={userId}
                                onChange={(e) => {
                                    setUserId(e.target.value);
                                    if (err) setErr('');
                                }}
                            >
                                <option value="">{t('Pick a staff member from HRM')}</option>
                                {hrmCandidates.map((u) => (
                                    <option key={u.id} value={u.id}>{u.name}</option>
                                ))}
                            </select>
                        </div>
                        <div>
                            <label className="cc2-f" htmlFor="cc-st-phone">{t('Phone')}</label>
                            <input
                                id="cc-st-phone"
                                className="cc2-inp"
                                type="tel"
                                value={phone}
                                onChange={(e) => {
                                    setPhone(e.target.value);
                                    if (err) setErr('');
                                }}
                                placeholder="01XXXXXXXXX"
                            />
                        </div>
                    </div>
                    {err ? <div className="cc2-err" role="alert">{err}</div> : null}
                    <div style={{ marginTop: 12 }}>
                        <button type="button" className="cc2-btn out" disabled={busy} onClick={handleAdd}>
                            <Icon name="plus" size={15} /> {t('Add staff')}
                        </button>
                    </div>
                </>
            )}

            {!setupDone && staff.length > 0 ? (
                <div style={{ marginTop: 16 }}>
                    <button type="button" className="cc2-btn lg" onClick={onNextStep}>
                        {t('Next step')}
                    </button>
                </div>
            ) : null}

            {removing ? (
                <ConfirmDialog
                    title={t('Remove staff?')}
                    body={t('They can no longer call. Past reports stay.')}
                    confirmLabel={t('Yes, remove')}
                    danger
                    busy={busy}
                    onCancel={() => setRemoving(null)}
                    onConfirm={confirmRemove}
                />
            ) : null}
        </>
    );
}

function Step4Minutes({ packs, rate, pending, rejected, paymentNumbers, onDone }) {
    const { notify } = useCallCenter();
    const [picked, setPicked] = useState(null);

    return (
        <>
            <AlertBox tone="in" icon="info">
                {t('Incoming calls are free. Outgoing :rate/min + VAT.', { rate: money(rate) })}
            </AlertBox>

            <PendingPaymentAlert payment={pending} />
            {!pending ? <RejectedPaymentAlert payment={rejected} /> : null}

            <div className="cc2-rcs">
                {packs.map((k) => {
                    const off = !!pending;
                    return (
                        <button
                            key={k.id}
                            type="button"
                            className={`cc2-rc ${off ? 'off' : ''} ${picked?.id === k.id ? 'on' : ''}`}
                            onClick={() => {
                                if (off) {
                                    notify(t('Wait until your previous request is confirmed'), true);
                                    return;
                                }
                                setPicked(k);
                            }}
                        >
                            <div className="cc2-row cc2-spb">
                                <b>{k.name}</b>
                                {k.is_featured ? <Badge tone="ok">{t('Best seller')}</Badge> : null}
                            </div>
                            <div className="big">{money(k.amount)}</div>
                            <div className="cc2-sm cc2-mut">
                                {d(k.minutes)} {t('minutes')} ({t('about')} {hrs(k.minutes)} {t('hours of talk')})
                            </div>
                        </button>
                    );
                })}
            </div>

            {picked && !pending ? (
                <PaymentBlock
                    kind="minutes"
                    title={`${picked.name} ${t('pack')} (${picked.minutes} ${t('min')})`}
                    amount={picked.amount}
                    payload={{ minute_pack_id: picked.id }}
                    paymentNumbers={paymentNumbers}
                    notify={notify}
                    onCancel={() => setPicked(null)}
                    onSubmitted={() => {
                        setPicked(null);
                        onDone?.();
                    }}
                />
            ) : null}
        </>
    );
}

function Step5TestCall() {
    const { notify } = useCallCenter();
    const [calling, setCalling] = useState(false);

    const runTest = () => {
        setCalling(true);
        notify(t('Calling...'));
        setTimeout(() => {
            router.post('/call-center/test-call', {}, {
                preserveScroll: true,
                onFinish: () => setCalling(false),
            });
        }, 1200);
    };

    return (
        <>
            <p className="cc2-mut" style={{ marginBottom: 14 }}>
                {t('Make a test call to check everything works. It does not use balance.')}
            </p>
            <button type="button" className="cc2-btn lg" disabled={calling} onClick={runTest}>
                <Icon name="phone" size={17} /> {calling ? t('Calling...') : t('Make test call')}
            </button>
        </>
    );
}

function PostSetupSettings({
    shell,
    account,
    packages,
    availableNumbers,
    installFee,
    staff,
    hrmCandidates,
    minutePacks,
    rate,
    pendingPayments,
    rejectedPayments,
    justDone,
    onOpenContact,
    renewOpen,
    setRenewOpen,
}) {
    const { notify } = useCallCenter();
    const [showJustDone, setShowJustDone] = useState(justDone);
    const [lateMin, setLateMin] = useState(account.late_minutes || 30);

    const saveLate = (nextVal) => {
        const clamped = Math.max(5, Math.min(1440, Number(nextVal) || 30));
        setLateMin(clamped);
        router.post('/call-center/settings/late-minutes', { late_minutes: clamped }, { preserveScroll: true });
    };

    return (
        <>
            <PageHeader
                title={t('Call Setup')}
                subtitle={t('Manage package, number, staff and minutes.')}
            />

            {showJustDone ? (
                <AlertBox
                    tone="ok"
                    icon="check"
                    action={(
                        <Link
                            href="/call-center/dashboard"
                            className="cc2-btn sm2"
                            onClick={() => setShowJustDone(false)}
                        >
                            {t('Go to dashboard')}
                        </Link>
                    )}
                >
                    <b>{t('Setup complete')}</b>
                    <div className="cc2-sm">{t('The other menus are now unlocked.')}</div>
                </AlertBox>
            ) : null}

            <Card title={t('Package')}>
                <div className="cc2-row cc2-spb">
                    <div>
                        <b style={{ fontSize: 17 }}>{trDynamic(account.package_name)}</b>{' '}
                        {account.fee_overdue ? (
                            <Badge tone="er">{t('Fee due')}</Badge>
                        ) : (
                            <Badge tone="ok">{t('Active')}</Badge>
                        )}
                        <div className="cc2-sm cc2-mut">
                            {money(account.package_price)}/{t('mo')} · {d(staff.length)}/{d(account.staff_limit)} {t('staff')}
                        </div>
                    </div>
                    <div className="cc2-row">
                        {account.fee_overdue && !pendingPayments.renewal ? (
                            <button type="button" className="cc2-btn des" onClick={() => setRenewOpen(true)}>
                                {t('Pay monthly fee')}
                            </button>
                        ) : null}
                        <button type="button" className="cc2-btn out" onClick={onOpenContact}>
                            {t('Upgrade')}
                        </button>
                    </div>
                </div>
                <div style={{ marginTop: pendingPayments.renewal || rejectedPayments.renewal ? 12 : 0 }}>
                    <PendingPaymentAlert payment={pendingPayments.renewal} />
                    {!pendingPayments.renewal ? <RejectedPaymentAlert payment={rejectedPayments.renewal} /> : null}
                </div>
                {renewOpen && !pendingPayments.renewal ? (
                    <PaymentBlock
                        kind="renewal"
                        title={`${t('Monthly fee')} (${trDynamic(account.package_name)})`}
                        amount={account.package_price}
                        paymentNumbers={shell.payment_numbers}
                        notify={notify}
                        onCancel={() => setRenewOpen(false)}
                        onSubmitted={() => setRenewOpen(false)}
                    />
                ) : null}
            </Card>

            <Card
                title={t('Minutes')}
                description={(
                    <>
                        {t('Balance')}: {d(shell.minutes)} {t('min')}{' '}
                        {shell.low_balance ? <>· <Badge tone="wr">{t('Low')}</Badge></> : null}
                    </>
                )}
            >
                <Step4Minutes
                    packs={minutePacks}
                    rate={rate}
                    pending={pendingPayments.minutes}
                    rejected={rejectedPayments.minutes}
                    paymentNumbers={shell.payment_numbers}
                />
            </Card>

            <Card title={t('Call number')}>
                <Step2Numbers
                    account={account}
                    availableNumbers={availableNumbers}
                    installFee={installFee}
                    pending={pendingPayments.number}
                    rejected={rejectedPayments.number}
                    paymentNumbers={shell.payment_numbers}
                />
            </Card>

            <Card
                title={t('Staff')}
                description={t('Staff see only their own report. You see everyone.')}
            >
                <Step3Staff
                    staff={staff}
                    hrmCandidates={hrmCandidates}
                    limit={account.staff_limit}
                    setupDone
                />
            </Card>

            <Card
                title={t('Late time')}
                description={t('An order is marked late if not called within this time.')}
            >
                <div className="cc2-row">
                    <input
                        className="cc2-inp"
                        type="number"
                        min={5}
                        max={1440}
                        style={{ maxWidth: 110 }}
                        value={lateMin}
                        aria-label={t('Late time')}
                        onChange={(e) => setLateMin(e.target.value)}
                        onBlur={(e) => saveLate(e.target.value)}
                    />
                    <span className="cc2-mut">{t('minutes (default 30)')}</span>
                </div>
            </Card>
        </>
    );
}

export default function Setup({
    shell,
    setup,
    account,
    packages = [],
    available_numbers = [],
    install_fee = 300,
    staff = [],
    hrm_candidates = [],
    minute_packs = [],
    rate = 1,
    pending_payments = {},
    rejected_payments = {},
    just_done = false,
}) {
    const [contactOpen, setContactOpen] = useState(false);
    // Keep Step 3 open while adding staff until "Next step" is clicked, matching prototype line 324 & 327.
    const [openOverride, setOpenOverride] = useState(null);
    const [renewOpen, setRenewOpen] = useState(() => {
        if (typeof window === 'undefined') return false;
        return new URLSearchParams(window.location.search).get('pay') === 'renew';
    });

    // When Step 3 gets its first staff member during wizard setup, keep Step 3 expanded until user clicks "Next step".
    const prevStaffLenFound = staff.length;
    useEffect(() => {
        if (!setup.done && openOverride === 3 && prevStaffLenFound === 0) {
            setOpenOverride(null);
        }
    }, [openOverride, prevStaffLenFound, setup.done]);

    const isUnlocked = (stepNo) => {
        if (shell.is_admin) return true;
        for (let i = 0; i < stepNo - 1; i++) {
            if (!setup.steps[i]) return false;
        }
        return true;
    };

    const titles = [
        t('Choose a call package'),
        t('Get a call number'),
        t('Add your staff'),
        t('Buy minutes'),
        t('Make a test call'),
    ];

    const summaries = [
        account.package_name ? trDynamic(account.package_name) : '',
        account.number_mode === 'shared' ? t('Shared number') : (account.own_number || ''),
        `${d(staff.length)} ${t('staff')}`,
        `${d(shell.minutes)} ${t('min left')}`,
        t('Done'),
    ];

    return (
        <CallCenterShell
            title={t('Call Setup')}
            shell={shell}
            onPayRenewal={setup.done ? () => setRenewOpen(true) : undefined}
        >
            {setup.done ? (
                <PostSetupSettings
                    shell={shell}
                    account={account}
                    packages={packages}
                    availableNumbers={available_numbers}
                    installFee={install_fee}
                    staff={staff}
                    hrmCandidates={hrm_candidates}
                    minutePacks={minute_packs}
                    rate={rate}
                    pendingPayments={pending_payments}
                    rejectedPayments={rejected_payments}
                    justDone={just_done}
                    onOpenContact={() => setContactOpen(true)}
                    renewOpen={renewOpen}
                    setRenewOpen={setRenewOpen}
                />
            ) : (
                <>
                    <PageHeader
                        title={t('Call Setup')}
                        subtitle={t('Start calling in 5 easy steps, one at a time.')}
                    />

                    <Card>
                        <div className="cc2-row cc2-spb cc2-sm">
                            <b>{d(setup.done_count)}/{d(5)} {t('steps done')}</b>
                            <span className="cc2-mut">{t('Other menus unlock when setup ends')}</span>
                        </div>
                        <div
                            className="cc2-prog"
                            style={{ marginTop: 10 }}
                            role="progressbar"
                            aria-valuenow={setup.done_count}
                            aria-valuemin={0}
                            aria-valuemax={5}
                        >
                            <i style={{ width: `${(setup.done_count / 5) * 100}%` }} />
                        </div>
                    </Card>

                    {[1, 2, 3, 4, 5].map((n) => {
                        const done = !!setup.steps[n - 1];
                        const unlocked = isUnlocked(n);
                        const activeStep = openOverride ?? setup.current_step;
                        const open = activeStep === n && unlocked;

                        return (
                            <div key={n} className={`cc2-stp ${n === 5 ? 'last' : ''}`}>
                                <div className="cc2-rail">
                                    {done && !open ? (
                                        <div className="cc2-dot done"><Icon name="check" size={16} /></div>
                                    ) : (
                                        <div className={`cc2-dot ${open ? 'cur' : ''}`}>{d(n)}</div>
                                    )}
                                </div>
                                <div className="cc2-stc">
                                    {open ? (
                                        <>
                                            <div className="cc2-stt">
                                                <b style={{ fontSize: 16 }}>{titles[n - 1]}</b>
                                            </div>
                                            <section className="cc2-card">
                                                <div className="cc2-cc">
                                                    {n === 1 ? (
                                                        <Step1Packages
                                                            packages={packages}
                                                            pending={pending_payments.package}
                                                            rejected={rejected_payments.package}
                                                            paymentNumbers={shell.payment_numbers}
                                                            onOpenContact={() => setContactOpen(true)}
                                                            onDone={() => setOpenOverride(null)}
                                                        />
                                                    ) : null}
                                                    {n === 2 ? (
                                                        <Step2Numbers
                                                            account={account}
                                                            availableNumbers={available_numbers}
                                                            installFee={install_fee}
                                                            pending={pending_payments.number}
                                                            rejected={rejected_payments.number}
                                                            paymentNumbers={shell.payment_numbers}
                                                            onDone={() => setOpenOverride(3)}
                                                        />
                                                    ) : null}
                                                    {n === 3 ? (
                                                        <Step3Staff
                                                            staff={staff}
                                                            hrmCandidates={hrm_candidates}
                                                            limit={account.staff_limit}
                                                            setupDone={false}
                                                            onNextStep={() => setOpenOverride(null)}
                                                        />
                                                    ) : null}
                                                    {n === 4 ? (
                                                        <Step4Minutes
                                                            packs={minute_packs}
                                                            rate={rate}
                                                            pending={pending_payments.minutes}
                                                            rejected={rejected_payments.minutes}
                                                            paymentNumbers={shell.payment_numbers}
                                                            onDone={() => setOpenOverride(null)}
                                                        />
                                                    ) : null}
                                                    {n === 5 ? <Step5TestCall /> : null}
                                                </div>
                                            </section>
                                        </>
                                    ) : done ? (
                                        <div className="cc2-stt">
                                            <b>{titles[n - 1]}</b>
                                            <span className="cc2-mut cc2-sm">{summaries[n - 1]}</span>
                                            <button
                                                type="button"
                                                className="cc2-link cc2-sm"
                                                onClick={() => setOpenOverride(n)}
                                            >
                                                {t('Change')}
                                            </button>
                                        </div>
                                    ) : (
                                        <div className="cc2-stt">
                                            <b className="cc2-mut">{titles[n - 1]}</b>
                                            {shell.is_admin ? (
                                                <button
                                                    type="button"
                                                    className="cc2-link cc2-sm"
                                                    onClick={() => setOpenOverride(n)}
                                                >
                                                    {t('Change')}
                                                </button>
                                            ) : (
                                                <span className="cc2-mut cc2-sm">{t('Opens after the previous step')}</span>
                                            )}
                                        </div>
                                    )}
                                </div>
                            </div>
                        );
                    })}
                </>
            )}

            {contactOpen ? <ContactModal onClose={() => setContactOpen(false)} /> : null}
        </CallCenterShell>
    );
}
