import React from 'react';
import { Head, Link } from '@inertiajs/react';
import { Truck, Receipt, Users, AlertTriangle } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import { t } from '@/lib/i18n';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/Components/shadcn/card';
import { Badge } from '@/Components/shadcn/badge';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/Components/shadcn/tabs';
import { Alert, AlertDescription } from '@/Components/shadcn/alert';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/Components/shadcn/table';
import { ReportsShell, MoneyText, useMoneyPrecision, fmtNum } from './parts';

function BucketStrip({ buckets = {}, precision }) {
    return (
        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 mb-4">
            {Object.entries(buckets).map(([label, amount]) => (
                <div key={label} className="rounded-xl border border-border bg-muted/35 p-3">
                    <div className="text-xs text-muted-foreground">{label} {t('days')}</div>
                    <div className="text-lg font-bold mt-1">
                        <MoneyText value={amount || 0} mode={precision} />
                    </div>
                </div>
            ))}
        </div>
    );
}

export default function Aging({
    preset = 'month',
    from = '',
    to = '',
    dateBasis = 'snapshot',
    moneyPrecision = 'whole',
    courier = { total: 0, buckets: {}, rows: [] },
    supplier = { total: 0, buckets: {}, rows: [], damaged: { units: 0, value: 0, bills: 0 } },
    pos = { total: 0, buckets: {}, rows: [] },
}) {
    const [precision, setPrecision] = useMoneyPrecision(moneyPrecision);

    return (
        <AppLayout title={t('Receivables & Payables Aging')}>
            <Head title={t('Receivables & Payables Aging')} />

            <ReportsShell
                title="Receivables & Payables Aging"
                sub="Track overdue courier COD payouts, unpaid supplier bills (plus damaged-on-receive summary), and POS customer dues separately."
                preset={preset}
                from={from}
                to={to}
                base="/reports/aging"
                exportKey="aging"
                dateBasis={dateBasis}
                hideDatePicker
                precision={precision}
                onPrecisionChange={setPrecision}
            >
                {/* Top 3 Totals */}
                <div className="grid grid-cols-1 md:grid-cols-3 gap-3.5">
                    <Card>
                        <CardContent className="p-5 space-y-1">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Courier COD receivable')}</span>
                                <Truck className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold"><MoneyText value={courier.total || 0} mode={precision} /></div>
                            <div className="text-[11px] text-muted-foreground">{fmtNum(courier.rows.length)} {t('unsettled parcels')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('Supplier payable')}</span>
                                <Receipt className="h-4 w-4 text-destructive" />
                            </div>
                            <div className="text-2xl font-bold text-destructive"><MoneyText value={supplier.total || 0} mode={precision} /></div>
                            <div className="text-[11px] text-muted-foreground">{fmtNum(supplier.rows.length)} {t('unpaid bills')}</div>
                        </CardContent>
                    </Card>

                    <Card>
                        <CardContent className="p-5 space-y-1">
                            <div className="flex items-center justify-between text-xs text-muted-foreground">
                                <span>{t('POS customer dues')}</span>
                                <Users className="h-4 w-4 text-primary" />
                            </div>
                            <div className="text-2xl font-bold"><MoneyText value={pos.total || 0} mode={precision} /></div>
                            <div className="text-[11px] text-muted-foreground">{fmtNum(pos.rows.length)} {t('due POS sales')} ({t('separate from courier COD')})</div>
                        </CardContent>
                    </Card>
                </div>

                <Tabs defaultValue="courier">
                    <TabsList className="flex flex-wrap h-auto w-full sm:w-auto gap-1">
                        <TabsTrigger value="courier">{t('Courier COD Aging')}</TabsTrigger>
                        <TabsTrigger value="supplier">{t('Supplier Payable Aging')}</TabsTrigger>
                        <TabsTrigger value="pos">{t('POS Due Aging')}</TabsTrigger>
                    </TabsList>

                    <TabsContent value="courier">
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Courier COD Receivable Aging')}</CardTitle>
                                <CardDescription>{t('Delivered courier parcels still waiting for full settlement')}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <BucketStrip buckets={courier.buckets} precision={precision} />
                                {courier.rows.length === 0 ? (
                                    <p className="py-8 text-center text-sm text-muted-foreground">{t('All delivered courier parcels are settled.')}</p>
                                ) : (
                                    <>
                                        <div className="hidden md:block">
                                            <Table>
                                                <TableHeader>
                                                    <TableRow>
                                                        <TableHead>{t('Invoice')}</TableHead>
                                                        <TableHead>{t('Courier')}</TableHead>
                                                        <TableHead>{t('Delivered')}</TableHead>
                                                        <TableHead className="text-right">{t('Age')}</TableHead>
                                                        <TableHead className="text-right">{t('Expected')}</TableHead>
                                                        <TableHead className="text-right">{t('Settled')}</TableHead>
                                                        <TableHead className="text-right">{t('Owed')}</TableHead>
                                                    </TableRow>
                                                </TableHeader>
                                                <TableBody>
                                                    {courier.rows.map((r) => (
                                                        <TableRow key={r.order_id}>
                                                            <TableCell className="font-medium">
                                                                <Link href={`/orders/${r.order_id}`} className="text-primary hover:underline">{r.invoice}</Link>
                                                            </TableCell>
                                                            <TableCell>{r.courier}</TableCell>
                                                            <TableCell className="text-xs text-muted-foreground fin-num">{r.delivered_date}</TableCell>
                                                            <TableCell className="text-right">
                                                                <Badge variant={r.days > 15 ? 'destructive' : r.days > 7 ? 'warning' : 'secondary'}>
                                                                    {fmtNum(r.days)} {Number(r.days) === 1 ? t('day') : t('days')}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell className="text-right"><MoneyText value={r.expected} mode={precision} /></TableCell>
                                                            <TableCell className="text-right"><MoneyText value={r.settled} mode={precision} /></TableCell>
                                                            <TableCell className="text-right font-bold"><MoneyText value={r.owed} mode={precision} /></TableCell>
                                                        </TableRow>
                                                    ))}
                                                </TableBody>
                                            </Table>
                                        </div>

                                        <div className="md:hidden divide-y divide-border">
                                            {courier.rows.map((r) => (
                                                <div key={r.order_id} className="py-3 space-y-1.5">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <div className="flex items-center gap-2 min-w-0">
                                                            <Link href={`/orders/${r.order_id}`} className="font-semibold text-sm text-primary hover:underline">
                                                                {r.invoice}
                                                            </Link>
                                                            <Badge variant={r.days > 15 ? 'destructive' : r.days > 7 ? 'warning' : 'secondary'} className="text-[10px]">
                                                                {fmtNum(r.days)} {Number(r.days) === 1 ? t('day') : t('days')}
                                                            </Badge>
                                                        </div>
                                                        <span className="font-bold text-sm shrink-0"><MoneyText value={r.owed} mode={precision} /></span>
                                                    </div>
                                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                                        <span>{r.courier} · {r.delivered_date}</span>
                                                        <span>{t('Exp')}: <MoneyText value={r.expected} mode={precision} /></span>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </>
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    <TabsContent value="supplier">
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Supplier Payable Aging')}</CardTitle>
                                <CardDescription>{t('Unpaid purchase bills grouped by age (0-30, 31-60, 60+ days)')}</CardDescription>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <BucketStrip buckets={supplier.buckets} precision={precision} />
                                {supplier.damaged?.units > 0 && (
                                    <Alert variant="warning">
                                        <AlertTriangle className="h-4 w-4 shrink-0 mt-0.5" />
                                        <AlertDescription>
                                            {t('Damaged on receive summary')}: <strong>{fmtNum(supplier.damaged.units)}</strong> {t('units across')} <strong>{fmtNum(supplier.damaged.bills)}</strong> {t('bills')} ({t('value')}: <MoneyText value={supplier.damaged.value} mode={precision} />).
                                        </AlertDescription>
                                    </Alert>
                                )}
                                {supplier.rows.length === 0 ? (
                                    <p className="py-8 text-center text-sm text-muted-foreground">{t('No unpaid supplier bills right now.')}</p>
                                ) : (
                                    <>
                                        <div className="hidden md:block">
                                            <Table>
                                                <TableHeader>
                                                    <TableRow>
                                                        <TableHead>{t('Bill')}</TableHead>
                                                        <TableHead>{t('Supplier')}</TableHead>
                                                        <TableHead>{t('Bill Date')}</TableHead>
                                                        <TableHead className="text-right">{t('Age')}</TableHead>
                                                        <TableHead className="text-right">{t('Bill Total')}</TableHead>
                                                        <TableHead className="text-right">{t('Amount Due')}</TableHead>
                                                    </TableRow>
                                                </TableHeader>
                                                <TableBody>
                                                    {supplier.rows.map((r) => (
                                                        <TableRow key={r.purchase_id}>
                                                            <TableCell className="font-medium">
                                                                <Link href={`/purchases/${r.purchase_id}`} className="text-primary hover:underline">#{r.purchase_id}</Link>
                                                            </TableCell>
                                                            <TableCell>{r.supplier}</TableCell>
                                                            <TableCell className="text-xs text-muted-foreground fin-num">{r.date}</TableCell>
                                                            <TableCell className="text-right">
                                                                <Badge variant={r.days > 60 ? 'destructive' : r.days > 30 ? 'warning' : 'secondary'}>
                                                                    {fmtNum(r.days)} {Number(r.days) === 1 ? t('day') : t('days')}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell className="text-right"><MoneyText value={r.total} mode={precision} /></TableCell>
                                                            <TableCell className="text-right font-bold text-destructive"><MoneyText value={r.due} mode={precision} /></TableCell>
                                                        </TableRow>
                                                    ))}
                                                </TableBody>
                                            </Table>
                                        </div>

                                        <div className="md:hidden divide-y divide-border">
                                            {supplier.rows.map((r) => (
                                                <div key={r.purchase_id} className="py-3 space-y-1.5">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <div className="flex items-center gap-2 min-w-0">
                                                            <Link href={`/purchases/${r.purchase_id}`} className="font-semibold text-sm text-primary hover:underline">
                                                                #{r.purchase_id}
                                                            </Link>
                                                            <Badge variant={r.days > 60 ? 'destructive' : r.days > 30 ? 'warning' : 'secondary'} className="text-[10px]">
                                                                {fmtNum(r.days)} {Number(r.days) === 1 ? t('day') : t('days')}
                                                            </Badge>
                                                        </div>
                                                        <span className="font-bold text-sm text-destructive shrink-0"><MoneyText value={r.due} mode={precision} /></span>
                                                    </div>
                                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                                        <span>{r.supplier} · {r.date}</span>
                                                        <span>{t('Total')}: <MoneyText value={r.total} mode={precision} /></span>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </>
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>

                    <TabsContent value="pos">
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('POS Customer Due Aging')}</CardTitle>
                                <CardDescription>{t('Unpaid counter sales separated strictly from courier receivables')}</CardDescription>
                            </CardHeader>
                            <CardContent>
                                <BucketStrip buckets={pos.buckets} precision={precision} />
                                {pos.rows.length === 0 ? (
                                    <p className="py-8 text-center text-sm text-muted-foreground">{t('No unpaid POS dues right now.')}</p>
                                ) : (
                                    <>
                                        <div className="hidden md:block">
                                            <Table>
                                                <TableHeader>
                                                    <TableRow>
                                                        <TableHead>{t('Invoice')}</TableHead>
                                                        <TableHead>{t('Customer')}</TableHead>
                                                        <TableHead>{t('Sale Date')}</TableHead>
                                                        <TableHead className="text-right">{t('Age')}</TableHead>
                                                        <TableHead className="text-right">{t('Paid')}</TableHead>
                                                        <TableHead className="text-right">{t('Due')}</TableHead>
                                                    </TableRow>
                                                </TableHeader>
                                                <TableBody>
                                                    {pos.rows.map((r) => (
                                                        <TableRow key={r.order_id}>
                                                            <TableCell className="font-medium">
                                                                <Link href={`/orders/${r.order_id}`} className="text-primary hover:underline">{r.invoice}</Link>
                                                            </TableCell>
                                                            <TableCell>
                                                                <div>{r.customer}</div>
                                                                <div className="text-xs text-muted-foreground">{r.phone}</div>
                                                            </TableCell>
                                                            <TableCell className="text-xs text-muted-foreground fin-num">{r.date}</TableCell>
                                                            <TableCell className="text-right">
                                                                <Badge variant={r.days > 15 ? 'destructive' : r.days > 7 ? 'warning' : 'secondary'}>
                                                                    {fmtNum(r.days)} {Number(r.days) === 1 ? t('day') : t('days')}
                                                                </Badge>
                                                            </TableCell>
                                                            <TableCell className="text-right"><MoneyText value={r.paid} mode={precision} /></TableCell>
                                                            <TableCell className="text-right font-bold"><MoneyText value={r.due} mode={precision} /></TableCell>
                                                        </TableRow>
                                                    ))}
                                                </TableBody>
                                            </Table>
                                        </div>

                                        <div className="md:hidden divide-y divide-border">
                                            {pos.rows.map((r) => (
                                                <div key={r.order_id} className="py-3 space-y-1.5">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <div className="flex items-center gap-2 min-w-0">
                                                            <Link href={`/orders/${r.order_id}`} className="font-semibold text-sm text-primary hover:underline">
                                                                {r.invoice}
                                                            </Link>
                                                            <Badge variant={r.days > 15 ? 'destructive' : r.days > 7 ? 'warning' : 'secondary'} className="text-[10px]">
                                                                {fmtNum(r.days)} {Number(r.days) === 1 ? t('day') : t('days')}
                                                            </Badge>
                                                        </div>
                                                        <span className="font-bold text-sm shrink-0"><MoneyText value={r.due} mode={precision} /></span>
                                                    </div>
                                                    <div className="flex items-center justify-between text-xs text-muted-foreground">
                                                        <span>{r.customer} · {r.date}</span>
                                                        <span>{t('Paid')}: <MoneyText value={r.paid} mode={precision} /></span>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </>
                                )}
                            </CardContent>
                        </Card>
                    </TabsContent>
                </Tabs>
            </ReportsShell>
        </AppLayout>
    );
}
